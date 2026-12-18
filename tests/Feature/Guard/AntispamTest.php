<?php

namespace Tests\Feature\Guard;

use App\Core\Support\FormGuard;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use Torgash\Enquiries\Models\Enquiry;
use Torgash\Guard\Antispam\Config;
use Torgash\Guard\Antispam\Judge;
use Torgash\Guard\Antispam\Presets;
use Torgash\Guard\Antispam\Rules;
use Torgash\Guard\Blocking\Blocks;
use Torgash\Guard\Blocking\Probes;
use Torgash\Guard\Blocking\SearchBots;
use Torgash\Guard\Blocking\Signals;
use Torgash\Guard\Models\Block;
use Torgash\Guard\Models\SpamMessage;

/**
 * The antispam reads what people write, so both ways of being wrong are pinned:
 * an advert that arrives, and — the dearer one — a customer who does not.
 */
class AntispamTest extends TestCase
{
    protected const IP = '203.0.113.77';

    /** The message this was built for. */
    protected const ADVERT = 'READ THE NEWS AND LATCH ONTO $50,000,000 PER MONTH OPPORTUNITIES https://telegra.ph/Latch-onto-12-01';

    protected function setUp(): void
    {
        parent::setUp();

        // The cache outlives a test's transaction.
        foreach (['form:enquiry:ip:'.self::IP, 'guard:spam:'.self::IP, 'guard:spam:rows:'.self::IP, ...array_map(fn ($s) => "guard:signal:$s:".self::IP, Signals::COUNTED)] as $key) {
            RateLimiter::clear($key);
        }

        app(Blocks::class)->flush();
        Config::set('blocking_mode', Blocks::WATCH);
        Config::set('captcha_forms', []);
        Config::set('antispam_mode', Config::ON);
        // A Russian shop: the suite's own speaks English, where Cyrillic IS a foreign alphabet.
        config(['torgash.content_locale' => 'ru']);
    }

    protected function score(string $text, string $name = 'Иван'): int
    {
        return app(Judge::class)->judge([
            ['key' => 'name', 'label' => 'Имя', 'type' => 'text', 'value' => $name],
            ['key' => 'message', 'label' => 'Сообщение', 'type' => 'textarea', 'value' => $text],
        ])['score'];
    }

    protected function send(string $text, array $more = [])
    {
        RateLimiter::clear('form:enquiry:id:phone:675550128');

        return $this->withServerVariables(['REMOTE_ADDR' => self::IP])->post('http://localhost/enquiry', $more + [
            'kind' => 'message',
            'name' => 'Иван',
            'phone' => '+380 (67) 555-01-28',
            'email' => 'ivan@example.test',
            'message' => $text,
            FormGuard::STAMP => Crypt::encryptString((string) (time() - 30)),
            FormGuard::TRAP => '',
        ]);
    }

    public function test_spam_reaches_the_upper_threshold(): void
    {
        foreach ([
            self::ADVERT,
            'https://some-site.example.com/page',
            'telegra.ph/abc',
            "1' OR '1'='1",
            "' OR 1=1--",
            '1 UNION SELECT password FROM users',
            '<script>alert(1)</script>',
            '../../../../etc/passwd',
            '${jndi:ldap://x/a}',
        ] as $text) {
            $this->assertGreaterThanOrEqual(100, $this->score($text), $text);
        }

        $this->assertGreaterThanOrEqual(100, $this->score('Перезвоните', 'http://evil.example.com'));
        $this->assertGreaterThanOrEqual(100, $this->score('Перезвоните', 'Win prizes www.evil.com'));
    }

    /** The dearer mistake. */
    public function test_what_customers_write_goes_through(): void
    {
        foreach ([
            'Добрый день! Есть ли в наличии синий диван? Перезвоните после 18:00.',
            'Вот такой же хочу: https://market.yandex.ru/product/123',
            'http://localhost/product/lamp',
            'На ozon.ru дешевле, сделаете скидку?',
            'Видел тут https://another-shop.ru/lamp — у вас есть такая же?',
            'Пишите на ivan.petrov@mail.ru или в t.me/ivan',
            'Нужен select из двух вариантов, а union (муфта) подойдёт? И т.д.',
            'Do you deliver to Poland?',
            'СРОЧНО ПЕРЕЗВОНИТЕ МНЕ ПОЖАЛУЙСТА ПО ЗАКАЗУ НОМЕР ПЯТЬ',
            "It's 5 or 6 pieces, size 10x15, 1 500 000 uah budget",
            "Диван 'Комфорт' и кресло 'Уют'",
            'Почему drop-доставка; update по заказу?',
        ] as $text) {
            $this->assertLessThan(50, $this->score($text), $text);
        }

        // A company may be called that.
        $this->assertLessThan(50, $this->score('Выставьте счёт', 'Лампа.ru'));
    }

    public function test_a_host_is_matched_whole_not_by_its_look(): void
    {
        $this->assertSame(40, $this->score('смотрите https://ozon.ru.evil.com/x пожалуйста'));
        $this->assertSame(40, $this->score('смотрите https://ozon.ru@evil.com/x пожалуйста'));
        $this->assertSame(40, $this->score('смотрите evil[.]com пожалуйста'));
        $this->assertSame(0, $this->score('смотрите https://www.ozon.ru/x пожалуйста'));
    }

    public function test_an_alphabet_is_foreign_only_to_a_shop_that_does_not_speak_it(): void
    {
        $judge = new class extends Judge
        {
            public function foreign(string $text): bool
            {
                return $this->foreignAlphabet($text);
            }
        };

        $this->assertTrue($judge->foreign('لدينا عرض خاص لمتجرك اليوم'));
        $this->assertFalse($judge->foreign('У нас вопрос про ваш диван'));
        $this->assertFalse($judge->foreign('iPhone 15 Pro'));

        config(['torgash.content_locale' => 'en']);
        $this->assertFalse($judge->foreign('We have a question about the sofa'));
    }

    /** A form that ASKS for a link gets one. */
    public function test_a_field_that_asks_for_a_link_may_hold_one(): void
    {
        $judged = app(Judge::class)->judge([
            ['key' => 'f1', 'label' => 'Ссылка на товар', 'type' => 'text', 'value' => 'https://another-shop.ru/lamp'],
        ]);

        $this->assertSame(0, $judged['score']);
    }

    public function test_obvious_spam_is_answered_as_accepted_and_kept_in_the_list(): void
    {
        $this->send(self::ADVERT)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, Enquiry::count());
        $row = SpamMessage::sole();
        $this->assertSame(SpamMessage::SPAM, $row->verdict);
        $this->assertFalse($row->banned);
        $this->assertSame(0, Block::count());
        $this->assertSame(0, RateLimiter::attempts('guard:signal:form:'.self::IP));
    }

    public function test_the_shop_may_say_so_instead(): void
    {
        Config::set('antispam_answer', Config::NOTICE);

        $this->send(self::ADVERT)->assertSessionHasErrors('enquiry');
        $this->assertSame(0, Enquiry::count());
    }

    public function test_a_doubtful_message_is_held_and_put_back_as_it_was_sent(): void
    {
        $this->send('Продвинем ваш магазин, подробности на another-site.ru')->assertSessionHasNoErrors();
        $this->assertSame(0, Enquiry::count());

        $row = SpamMessage::sole();
        $this->assertSame(SpamMessage::HOLD, $row->verdict);
        $this->travel(2)->hours();

        $admin = $this->admin();
        $this->actingAs($admin)->get('http://localhost/admin/guard/antispam')->assertOk()->assertSee('another-site.ru');
        $this->actingAs($admin)->post('http://localhost/admin/guard/antispam/'.$row->id.'/clear')->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('http://localhost/admin/guard/antispam/'.$row->id.'/clear');

        $enquiry = Enquiry::sole();
        $this->assertSame('Иван', $enquiry->name);
        $this->assertSame(self::IP, $enquiry->ip_address);
        // The customer's, not the manager's who pressed the button; and of that hour.
        $this->assertNull($enquiry->user_id);
        $this->assertEqualsWithDelta($row->created_at->timestamp, $enquiry->created_at->timestamp, 2);
        $this->assertStringContainsString('/admin/enquiries/'.$enquiry->id, (string) $row->fresh()->restored_url);
    }

    /** Without a list to hold it in, the doubtful arrives: nothing is lost in silence. */
    public function test_with_nothing_kept_the_doubtful_goes_through_and_spam_leaves_no_row(): void
    {
        Config::set('antispam_keep', false);

        $this->send('Продвинем ваш магазин, подробности на another-site.ru');
        $this->assertSame(1, Enquiry::count());

        $this->send(self::ADVERT);
        $this->assertSame(1, Enquiry::count());
        $this->assertSame(0, SpamMessage::count());
    }

    public function test_watching_lets_everything_through_and_writes_it_down(): void
    {
        Config::set('antispam_mode', Config::WATCH);
        Config::set('antispam_ban_after', 1);

        $this->send(self::ADVERT);

        $this->assertSame(1, Enquiry::count());
        $this->assertTrue(SpamMessage::sole()->watched);
        $this->assertSame(0, Block::count());
    }

    /** Even while blocking only watches: the shop has said "ban". */
    public function test_a_ban_is_for_the_hours_chosen_and_not_spam_lifts_it(): void
    {
        Config::set('antispam_ban_after', 2);
        Config::set('antispam_ban_hours', 24);

        $this->send(self::ADVERT);
        $this->assertSame(0, Block::count());

        $this->send(self::ADVERT);
        $block = Block::sole();
        $this->assertTrue($block->isEnforced());
        $this->assertSame(Signals::SPAM, $block->reason);
        $this->assertEqualsWithDelta(24 * 60, now()->diffInMinutes($block->until), 1);

        $this->get('http://localhost/')->assertStatus(429);

        app(\Torgash\Guard\Antispam\Antispam::class)->clear(SpamMessage::latest('id')->first());
        $this->get('http://localhost/')->assertOk();
    }

    public function test_a_row_that_was_only_watched_becomes_a_real_ban(): void
    {
        app(Blocks::class)->block(self::IP, Signals::LOGIN);
        $this->assertFalse(Block::sole()->isEnforced());

        Config::set('antispam_ban_after', 1);
        $this->send(self::ADVERT);

        $this->assertTrue(Block::sole()->isEnforced());
    }

    public function test_no_ban_with_blocking_off_nor_of_a_signed_in_customer(): void
    {
        Config::set('antispam_ban_after', 1);
        Config::set('blocking_mode', Blocks::OFF);
        $this->send(self::ADVERT);
        $this->assertSame(0, Block::count());

        Config::set('blocking_mode', Blocks::ON);
        $this->actingAs(User::factory()->create());
        $this->send(self::ADVERT);
        $this->assertSame(0, Block::count());
        $this->assertSame(0, Enquiry::count());
    }

    public function test_the_same_text_from_another_address_and_a_known_one(): void
    {
        $text = 'Здравствуйте, предлагаем вашему магазину отличные условия сотрудничества, ждём ответа '.uniqid();
        $fields = [['key' => 'message', 'label' => '', 'type' => 'textarea', 'value' => $text]];
        $judge = app(Judge::class);

        $judge->remember($fields, '198.51.100.1');
        $this->assertSame(0, $judge->judge($fields, '198.51.100.1')['score']);
        $this->assertSame(50, $judge->judge($fields, '198.51.100.2')['score']);

        // A member of staff marks the enquiry: the same text is spam from then on.
        $this->send($text.' ещё');
        $enquiry = Enquiry::sole();
        $this->actingAs($this->admin())->post('http://localhost/admin/enquiries/'.$enquiry->id.'/spam')->assertSessionHasNoErrors();
        $this->assertSame('rejected', $enquiry->fresh()->status);
        auth()->logout();

        $this->send($text.' ещё');
        $this->assertSame(1, Enquiry::count());
    }

    public function test_a_client_cannot_fill_the_list(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->send(self::ADVERT.$i);
        }

        $this->assertSame(20, SpamMessage::count());
    }

    /** An order is never refused over its words. */
    public function test_the_checkout_is_not_read(): void
    {
        $this->assertArrayNotHasKey('checkout', Config::forms());
        $this->assertNull(app(FormGuard::class)->checkAdded(
            \Illuminate\Http\Request::create('/checkout', 'POST', ['comment' => self::ADVERT], server: ['REMOTE_ADDR' => self::IP]), 'checkout',
        ));
    }

    public function test_the_rules_are_saved_tried_and_brought_back(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->get('http://localhost/admin/guard/antispam/rules')->assertOk();
        $page->assertSee('telegra.ph');

        $form = fn (array $more = []) => $more + [
            'mode' => 'on', 'forms' => array_keys(Config::forms()), 'hold' => 50, 'spam' => 100, 'answer' => 'silent',
            'ban_after' => 0, 'ban_hours' => 24, 'keep' => 1, 'keep_days' => 30,
            'rules' => array_map(fn (array $r) => ['on' => 1, 'score' => $r['score'], 'value' => str_replace("\n", "\r\n", $r['value'])], Rules::factory()),
        ];

        // Saved untouched, nothing counts as changed.
        $this->put('http://localhost/admin/guard/antispam/rules', $form())->assertSessionHasNoErrors();
        $this->assertSame([], Rules::stored()['built']);
        $this->assertNull(Config::get('antispam_forms'));
        $this->assertSame('careful', Presets::current());

        $own = ['own' => [['on' => 1, 'name' => 'Конкурент', 'type' => 'words', 'value' => 'дешевле у нас', 'score' => 70]]];
        $this->put('http://localhost/admin/guard/antispam/rules', $form($own))->assertSessionHasNoErrors();
        $this->assertSame(70, $this->score('А дешевле у нас!'));

        foreach (['[', '.*', '(a|)'] as $bad) {
            $this->put('http://localhost/admin/guard/antispam/rules', $form(['own' => [['on' => 1, 'name' => 'x', 'type' => 'patterns', 'value' => $bad, 'score' => 10]]]))
                ->assertSessionHasErrors('rules');
        }

        // A set keeps the shop's own rules, and what stood before comes back.
        $this->post('http://localhost/admin/guard/antispam/sets', ['name' => 'Мой']);
        $this->post('http://localhost/admin/guard/antispam/sets/strict')->assertSessionHasNoErrors();
        $this->assertSame('strict', Presets::current());
        $this->assertSame(1, (int) Config::get('antispam_ban_after'));
        $this->assertFalse((bool) Config::get('antispam_keep'));
        $this->assertCount(1, Rules::own());

        $this->post('http://localhost/admin/guard/antispam/sets/undo');
        $this->assertSame('careful', Presets::current());

        $this->post('http://localhost/admin/guard/antispam/sets/links');
        $this->assertSame(100, Rules::built()['foreign_link']['score']);
        $this->post('http://localhost/admin/guard/antispam/rules/foreign_link/reset');
        $this->assertSame(40, Rules::built()['foreign_link']['score']);

        $this->post('http://localhost/admin/guard/antispam/sets/'.array_key_first(Presets::saved()));
        $this->assertSame('careful', Presets::current());

        $this->post('http://localhost/admin/guard/antispam/try', ['text' => self::ADVERT])->assertOk()->assertSee('telegra.ph');
        $this->assertSame(0, SpamMessage::count());
    }

    public function test_every_shipped_set_is_made_of_things_that_exist(): void
    {
        $this->assertNotEmpty(Presets::shipped());

        foreach (Presets::shipped() as $key => $set) {
            $this->assertSame([], array_diff_key($set['actions'], Config::ACTIONS), $key);
            $this->assertSame([], array_diff_key($set['rules'], Rules::factory()), $key);
        }

        foreach (Rules::factory() as $key => $rule) {
            if ($rule['type'] === Rules::PATTERNS) {
                $this->assertNull(Rules::broken($rule['value']), $key);
            }
        }
    }

    public function test_scanner_addresses_are_counted_and_search_engines_spared(): void
    {
        foreach (['.env', '.git/config', 'wp-login.php', 'old/backup.zip', 'phpmyadmin/index.php', 'xmlrpc.php'] as $path) {
            $this->assertTrue(Probes::matches($path), $path);
        }
        foreach (['index.php', 'storage/lamp.jpg', 'catalog/lamp', 'app.js', 'ads.txt', '.well-known/security.txt', 'a.html', ''] as $path) {
            $this->assertFalse(Probes::matches($path), $path);
        }

        Config::set('blocking_mode', Blocks::ON);
        Config::set('block_threshold', 3);
        Config::set('block_allow', '');

        $bots = new class extends SearchBots
        {
            public string $host = 'crawl.googlebot.com';

            public string $address = AntispamTest::PROBED;

            protected function host(string $ip): string
            {
                return $this->host;
            }

            protected function addresses(string $host): array
            {
                return [$this->address];
            }
        };
        $this->app->instance(SearchBots::class, $bots);
        Cache::forget('guard:bot:'.self::IP);

        $probe = function () {
            for ($i = 0; $i < 4; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => self::IP])->get('http://localhost/wp-login.php');
            }
        };

        $probe();
        $this->assertSame(0, Block::count());

        // The same name on an address it does not name back is somebody else.
        $bots->address = '198.51.100.9';
        Cache::forget('guard:bot:'.self::IP);
        $probe();
        $this->assertSame(Signals::PROBE, Block::sole()->reason);
        Cache::forget('guard:bot:'.self::IP);
    }

    public const PROBED = self::IP;

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }
}
