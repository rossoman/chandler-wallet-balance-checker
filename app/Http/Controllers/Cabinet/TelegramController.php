<?php

namespace App\Http\Controllers\Cabinet;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TelegramWebhookController;
use App\Models\TelegramChat;
use App\Services\Telegram;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Кабинет: подключение чатов Telegram к уведомлениям клиента. */
class TelegramController extends Controller
{
    /** Одноразовый код → t.me/<бот>?start=<код>; бот по нему привязывает чат к клиенту. */
    public function link(Request $request)
    {
        $client = $request->attributes->get('client');
        try {
            $bot = Telegram::username();
        } catch (Throwable) {
            $bot = null;
        }
        if (! $bot) {
            return redirect()->route('cabinet')->with('telegram_error', __('The Telegram bot is unavailable right now. Try again later.'));
        }

        $code = Str::random(32);
        // Вместе с клиентом запоминаем язык кабинета: на нём бот будет писать в этот чат.
        Cache::put(
            TelegramWebhookController::linkCacheKey($code),
            ['key_id' => $client->id, 'locale' => app()->getLocale()],
            now()->addMinutes(TelegramWebhookController::LINK_TTL_MINUTES),
        );

        // startgroup — Telegram предложит выбрать группу и добавит туда бота с этим же кодом.
        $param = $request->boolean('group') ? 'startgroup' : 'start';

        return redirect()->away("https://t.me/{$bot}?{$param}={$code}");
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['notify' => ['required', Rule::in(array_keys(TelegramChat::MODES))]]);
        $this->chat($request, $id)->update($data);

        return redirect()->to(route('cabinet').'#telegram');
    }

    public function destroy(Request $request, int $id)
    {
        $this->chat($request, $id)->delete();

        return redirect()->to(route('cabinet').'#telegram');
    }

    private function chat(Request $request, int $id): TelegramChat
    {
        return TelegramChat::where('api_key_id', $request->attributes->get('client')->id)->findOrFail($id);
    }
}
