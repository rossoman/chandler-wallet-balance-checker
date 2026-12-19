<?php

namespace App\Http\Controllers\Cabinet;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use Illuminate\Http\Request;

class InviteController extends Controller
{
    /**
     * Страница приглашения: OpenGraph для красивого превью и автоматический вход.
     * GET ничего не меняет — превью ссылки в мессенджерах (роботы) не запускает пробный период.
     */
    public function show(string $token)
    {
        $key = ApiKey::findByInvite($token);
        if (! $key) {
            return response()->view('cabinet.invalid', [], 404);
        }

        return view('cabinet.invite', ['key' => $key, 'token' => $token]);
    }

    /** Вход по приглашению: первый вход запускает пробный период. */
    public function enter(Request $request, string $token)
    {
        $key = ApiKey::findByInvite($token);
        if (! $key) {
            return response()->view('cabinet.invalid', [], 404);
        }

        $key->activate();
        $request->session()->regenerate();
        $request->session()->put('client_key_id', $key->id);

        return redirect()->route('cabinet');
    }
}
