<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;

/** Кабинет клиента: вход по ссылке-приглашению кладёт id ключа в сессию. */
class EnsureClient
{
    public function handle(Request $request, Closure $next)
    {
        $key = ApiKey::find($request->session()->get('client_key_id'));
        if (! $key || $key->invite_hash === null) {
            $request->session()->forget('client_key_id');

            return redirect()->route('home')->with('cabinet_error', __('Open the dashboard using your invitation link.'));
        }
        $request->attributes->set('client', $key);

        return $next($request);
    }
}
