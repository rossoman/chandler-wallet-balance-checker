<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use App\Models\TelegramChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * POST /telegram/webhook — сообщения боту. Ответ отдаём прямо в ответе на вебхук (method: sendMessage),
 * без отдельного запроса к Telegram.
 *
 * /start <код> — подписать чат на уведомления клиента (код выдаёт кабинет, живёт 30 минут, одноразовый);
 * /stop — отписать чат от всего.
 */
class TelegramWebhookController extends Controller
{
    public const LINK_TTL_MINUTES = 30;

    public static function linkCacheKey(string $code): string
    {
        return 'telegram:link:'.$code;
    }

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.telegram.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(404);
        }

        $msg = $request->input('message');
        $chatId = is_array($msg) ? ($msg['chat']['id'] ?? null) : null;
        if (! is_int($chatId) && ! (is_string($chatId) && preg_match('/^-?\d+$/', $chatId))) {
            return response()->json([]); // не сообщение (правка, вступление в группу…) — молча принимаем
        }
        $chatId = (int) $chatId;
        $text = trim((string) ($msg['text'] ?? ''));
        preg_match('~^/([a-z_]+)(?:@\w+)?(?:\s+(\S+))?~i', $text, $m);
        $cmd = strtolower($m[1] ?? '');
        $arg = $m[2] ?? '';

        // Язык ответа: у подключённого чата — сохранённый; иначе язык Telegram у написавшего; иначе язык приложения.
        app()->setLocale($this->chatLocale($chatId, $msg));

        $reply = match (true) {
            $cmd === 'start' && $arg !== '' => $this->link($chatId, $arg, $msg),
            $cmd === 'stop' => $this->unlink($chatId),
            default => __('This is where Wallet Checker sends notifications about your checks.')."\n\n"
                .__('To connect, open your dashboard at :url and click “Connect Telegram”.', ['url' => url('/')])."\n"
                .__('/stop — turn off notifications in this chat.'),
        };

        return response()->json(['method' => 'sendMessage', 'chat_id' => $chatId, 'text' => $reply]);
    }

    private function chatLocale(int $chatId, array $msg): string
    {
        $saved = TelegramChat::where('chat_id', $chatId)->latest('id')->value('locale');
        if (in_array($saved, TelegramChat::LOCALES, true)) {
            return $saved;
        }
        $lang = strtolower((string) ($msg['from']['language_code'] ?? ''));
        if ($lang === '') {
            $default = (string) config('app.locale');

            return in_array($default, TelegramChat::LOCALES, true) ? $default : 'en';
        }

        return str_starts_with($lang, 'ru') ? 'ru' : 'en';
    }

    private function link(int $chatId, string $code, array $msg): string
    {
        // В кэше — ['key_id' => …, 'locale' => …]; просто число — код, выданный до появления языков.
        $link = preg_match('/^[A-Za-z0-9]{32}$/', $code) ? Cache::pull(self::linkCacheKey($code)) : null;
        $keyId = is_array($link) ? ($link['key_id'] ?? null) : $link;
        $key = $keyId ? ApiKey::find($keyId) : null;
        if (! $key) {
            return __('This link has expired or was already used. Open your dashboard and click “Connect Telegram” again.');
        }
        // Чат пишет на языке кабинета, из которого его подключили.
        $locale = is_array($link) ? ($link['locale'] ?? null) : null;
        if (! in_array($locale, TelegramChat::LOCALES, true)) {
            $locale = in_array(app()->getLocale(), TelegramChat::LOCALES, true) ? app()->getLocale() : 'en';
        }
        app()->setLocale($locale);

        $chat = $msg['chat'] ?? [];
        $title = match (true) {
            isset($chat['username']) => '@'.$chat['username'],
            isset($chat['title']) => (string) $chat['title'],
            default => trim(($chat['first_name'] ?? '').' '.($chat['last_name'] ?? '')) ?: null,
        };
        $sub = TelegramChat::firstOrNew(['api_key_id' => $key->id, 'chat_id' => $chatId]);
        $sub->title = $title !== null ? mb_substr($title, 0, 190) : null;
        $sub->notify ??= 'found';
        $sub->locale = $locale;
        $sub->save();

        return __('Done: notifications for “:name” will arrive here.', ['name' => $key->name])."\n\n"
            .__('Current setting: :mode.', ['mode' => mb_strtolower(TelegramChat::modes()[$sub->notify])])
            .($key->expires_at ? ' '.__('I’ll also remind you when your access is about to expire.') : '')."\n"
            .__('Change or turn this off in your dashboard, or send /stop.');
    }

    private function unlink(int $chatId): string
    {
        $n = TelegramChat::where('chat_id', $chatId)->delete();

        return $n > 0 ? __('Notifications in this chat are turned off.') : __('This chat isn’t subscribed to notifications.');
    }
}
