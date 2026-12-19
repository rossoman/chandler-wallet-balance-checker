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

        $reply = match (true) {
            $cmd === 'start' && $arg !== '' => $this->link($chatId, $arg, $msg),
            $cmd === 'stop' => $this->unlink($chatId),
            default => "Здесь приходят уведомления о проверках Wallet Checker.\n\n"
                ."Чтобы подключить: откройте свой кабинет на ".url('/')." и нажмите «Подключить Telegram».\n"
                .'/stop — отключить уведомления в этом чате.',
        };

        return response()->json(['method' => 'sendMessage', 'chat_id' => $chatId, 'text' => $reply]);
    }

    private function link(int $chatId, string $code, array $msg): string
    {
        $keyId = preg_match('/^[A-Za-z0-9]{32}$/', $code) ? Cache::pull(self::linkCacheKey($code)) : null;
        $key = $keyId ? ApiKey::find($keyId) : null;
        if (! $key) {
            return 'Ссылка устарела или уже использована. Откройте кабинет и нажмите «Подключить Telegram» ещё раз.';
        }

        $chat = $msg['chat'] ?? [];
        $title = match (true) {
            isset($chat['username']) => '@'.$chat['username'],
            isset($chat['title']) => (string) $chat['title'],
            default => trim(($chat['first_name'] ?? '').' '.($chat['last_name'] ?? '')) ?: null,
        };
        $sub = TelegramChat::firstOrNew(['api_key_id' => $key->id, 'chat_id' => $chatId]);
        $sub->title = $title !== null ? mb_substr($title, 0, 190) : null;
        $sub->notify ??= 'found';
        $sub->save();

        return "Готово: уведомления по доступу «{$key->name}» будут приходить сюда.\n\n"
            .'Сейчас: '.mb_strtolower(TelegramChat::MODES[$sub->notify]).'.'
            .($key->expires_at ? ' Ещё напомню, когда доступ будет заканчиваться.' : '')."\n"
            ."Изменить или отключить — в кабинете, или командой /stop.";
    }

    private function unlink(int $chatId): string
    {
        $n = TelegramChat::where('chat_id', $chatId)->delete();

        return $n > 0 ? 'Уведомления в этом чате отключены.' : 'Этот чат не подписан на уведомления.';
    }
}
