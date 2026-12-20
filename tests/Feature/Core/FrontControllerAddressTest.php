<?php

namespace Tests\Feature\Core;

use App\Core\PageCache\PageCache;
use App\Core\Settings\SettingsManager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `/index.php/catalog` is `/catalog` with the engine's own file in front. The
 * framework answers it AND writes every link of the page with the file in it,
 * and the page cache files copies by the path, which is the same for both: on
 * a live shop one such visit left a page whose canonical address and links all
 * read `/index.php/…`, and everybody was served it (2026-12-20).
 */
class FrontControllerAddressTest extends TestCase
{
    /** What a web server says when the address names the front controller. */
    protected const THROUGH_FILE = ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/srv/shop/public/index.php', 'PHP_SELF' => '/index.php'];

    public function test_an_address_with_the_front_controller_leads_to_the_clean_one(): void
    {
        foreach ([
            '/index.php/catalog' => '/catalog',
            '/index.php/catalog?page=2&sort=name' => '/catalog?page=2&sort=name',
            '/index.php/ru/catalog' => '/ru/catalog',
            '/index.php' => '/',
            '/index.php/' => '/',
            '/index.php?utm_source=x' => '/?utm_source=x',
            '/index.php//evil.example/x' => '//evil.example/x',
        ] as $asked => $clean) {
            $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost'.$asked)
                ->assertStatus(301)
                ->assertHeader('Location', 'http://localhost'.$clean);
        }
    }

    public function test_a_shop_in_a_folder_keeps_the_folder(): void
    {
        $this->withServerVariables(['SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/srv/shop/index.php', 'PHP_SELF' => '/shop/index.php'])
            ->get('http://localhost/shop/index.php/catalog')
            ->assertStatus(301)
            ->assertHeader('Location', 'http://localhost/shop/catalog');
    }

    public function test_a_clean_address_is_left_alone(): void
    {
        $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost/catalog')->assertOk()->assertDontSee('/index.php', false);
    }

    public function test_the_old_shops_addresses_still_go_where_the_table_says(): void
    {
        app(\App\Core\Seo\RedirectManager::class)->put('/index.php?dispatch=categories.view&category_id=3', '/catalog');

        $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost/index.php?dispatch=categories.view&category_id=3')
            ->assertStatus(301)
            ->assertHeader('Location', 'http://localhost/catalog');
    }

    public function test_what_cannot_be_redirected_writes_clean_links(): void
    {
        // A POST would lose its body, a machine may not follow.
        $answer = $this->withServerVariables(self::THROUGH_FILE)->post('http://localhost/index.php/admin/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);
        $this->assertNotSame(301, $answer->getStatusCode());
        $answer->assertSessionHasErrors('email');
        $this->assertStringNotContainsString('/index.php', url('/catalog'));
        $this->assertStringNotContainsString('/index.php', route('catalog.index'));

        $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost/index.php/admin/login')->assertOk()->assertDontSee('/index.php', false);
    }

    public function test_a_visit_through_the_file_leaves_no_copy_for_others(): void
    {
        app(SettingsManager::class)->set('core', PageCache::ENABLED, true);

        $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost/index.php/catalog')->assertStatus(301);
        $this->assertSame(0, DB::table('page_cache')->count());

        for ($i = 0; $i < 2; $i++) {
            $this->withServerVariables(self::THROUGH_FILE)->get('http://localhost/catalog')->assertOk()->assertDontSee('/index.php', false);
        }
    }
}
