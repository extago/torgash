<?php

namespace Torgash\Automations\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Torgash\Automations\Models\RuleAction;
use Torgash\Automations\Models\RuleRun;
use Torgash\Automations\Subjects\Subjects;
use Torgash\Automations\Telegram\Bot;
use Torgash\Automations\Telegram\Buttons;
use Torgash\Automations\Telegram\Message;
use Torgash\Automations\Template;

/**
 * A message to a Telegram chat — "a new order" on the manager's phone.
 *
 * It IS a webhook (one POST to the Bot API), and could be typed as one. It is
 * an action of its own for the one thing a webhook cannot do safely: the bot
 * token is part of the Bot API's URL, so as a webhook it would sit in the URL
 * field, be printed in the run log beside every message, and travel in an
 * exported template. Here it is a credential — never drawn back into the form,
 * kept when the box is left blank, masked in the log, and asked for by name
 * when a template is imported.
 *
 * The text is written the way a person writes a message, with the template's
 * {{ variables }}, and sent with `parse_mode=HTML` so <b> and <i> work; values
 * are HTML-escaped (Template::HTML), so a customer's name can never become
 * markup — nor break the message, which Telegram refuses outright when the
 * HTML does not parse.
 */
class TelegramAction implements Action
{
    /** Telegram refuses a longer message outright. */
    public const MAX_LENGTH = 4096;

    public static function label(): string
    {
        return 'Send a Telegram message';
    }

    public static function subjects(): array
    {
        return [];
    }

    public function run(RuleAction $action, Model $order, array $context, string $idempotencyKey): array
    {
        $token = trim((string) $action->config('token'));
        $chat = trim((string) $action->config('chat_id'));

        if ($token === '' || $chat === '') {
            return [
                'status' => RuleRun::FAILED,
                'summary' => __('The bot token or the chat id is not set.'),
                'detail' => [],
            ];
        }

        $text = mb_substr(trim(Template::render((string) $action->config('text', ''), $context, Template::HTML)), 0, self::MAX_LENGTH);

        // The token is in the path, so the log gets the address without it.
        $shownUrl = 'https://api.telegram.org/bot…/sendMessage';

        // Buttons (PLAN §64.1): the message is written down BEFORE it goes —
        // a button carries the row's id — and forgotten again if it never went.
        $buttons = array_values(array_filter((array) $action->config('buttons', []), 'is_array'));
        $kept = null;

        // A link opens the subject's page; it needs no row to be pressed.
        $subjectKey = (string) ($action->rule?->subjectKey() ?? 'order');
        $links = count(Buttons::pressable($buttons)) === count($buttons) ? []
            : Buttons::links($buttons, Subjects::get($subjectKey)?->refs([(int) $order->getKey()])[$order->getKey()]['url'] ?? null);

        if (Buttons::pressable($buttons) !== []) {
            $kept = Message::create([
                'bot_id' => Bot::for($token)->id,
                'rule_id' => $action->rule_id,
                'rule_name' => $action->rule?->name,
                'subject' => $subjectKey,
                'subject_id' => $order->getKey(),
                'chat_id' => $chat,
                'text' => $text,
                'buttons' => $buttons,
            ]);
        }

        $keyboard = [...($kept ? Buttons::keyboard($kept->id, $buttons) : []), ...$links];
        // `throw: false`: a refusal is an ANSWER, read below; only a connection
        // that failed every time still throws.
        $send = fn (string $text, array $keyboard) => Http::timeout((int) setting('torgash.automations', 'timeout') ?: 10)
            ->connectTimeout(5)
            ->retry(3, 500, fn (\Throwable $e) => $e instanceof ConnectionException, throw: false)
            ->withoutRedirecting()
            ->asJson()
            ->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
                'chat_id' => $chat,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ] + ($keyboard !== [] ? ['reply_markup' => ['inline_keyboard' => $keyboard]] : []));

        try {
            // A connection that drops on the way (from some networks one in
            // forty does) is tried again at once, twice; what still fails is
            // handed back with `retry` and comes round again after the shop's
            // interval (RunRule). Only connection errors: a message Telegram
            // took but did not confirm in time would otherwise be sent twice.
            $response = $send($text, $keyboard);

            // Telegram refuses the whole message over an address it does not
            // take for a button (a shop on localhost): the address then goes
            // as text, and the message arrives.
            if ($links !== [] && $response->status() === 400 && preg_match('/button|url/i', (string) $response->json('description'))) {
                $written = implode('', array_map(fn (array $row) => "\n".e($row[0]['text'].': '.$row[0]['url']), $links));
                $text = mb_substr($text, 0, self::MAX_LENGTH - mb_strlen($written)).$written;
                $kept?->update(['text' => $text]);
                $response = $send($text, $kept ? Buttons::keyboard($kept->id, $buttons) : []);
            }

            $detail = [
                'url' => $shownUrl,
                'method' => 'POST',
                'request' => $text,
                'code' => $response->status(),
                'response' => mb_substr(str_replace($token, '…', $response->body()), 0, 2000),
            ];

            if ($response->successful() && $response->json('ok') === true) {
                $kept?->update(['message_id' => (int) $response->json('result.message_id')]);

                return ['status' => RuleRun::SENT, 'summary' => __('Delivered to chat :chat', ['chat' => $chat]), 'detail' => $detail];
            }

            $kept?->delete();

            // Telegram explains itself in `description` ("chat not found",
            // "bot was blocked by the user") — that sentence is the fix. "Too
            // many requests" and its own 5xx are not: those come round again.
            return [
                'status' => RuleRun::FAILED,
                'summary' => 'HTTP '.$response->status().': '.((string) $response->json('description') ?: __('Telegram refused the message')),
                'detail' => $detail,
                'retry' => $response->status() === 429 || $response->serverError(),
            ];
        } catch (ConnectionException $e) {
            $kept?->delete();

            return [
                'status' => RuleRun::FAILED,
                'summary' => __('Telegram could not be reached: :error', ['error' => str_replace($token, '…', $e->getMessage())]),
                'detail' => ['url' => $shownUrl, 'method' => 'POST', 'request' => $text],
                'retry' => true,
            ];
        } catch (\Throwable $e) {
            $kept?->delete();

            return [
                'status' => RuleRun::FAILED,
                'summary' => str_replace($token, '…', $e->getMessage()),
                'detail' => ['url' => $shownUrl, 'method' => 'POST', 'request' => $text],
            ];
        }
    }
}
