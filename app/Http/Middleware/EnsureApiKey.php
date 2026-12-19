<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;

/**
 * API по ключу (проверка файлом): X-API-Key или Authorization: Bearer — как в Go API.
 * В URL ключ не принимаем: он оседал бы в логах.
 */
class EnsureApiKey
{
    public function handle(Request $request, Closure $next)
    {
        // The machine API always answers in English, whatever APP_LOCALE is
        // (the default is put back afterwards: setLocale() overwrites config('app.locale')).
        $default = (string) config('app.locale');
        app()->setLocale('en');
        try {
            return $this->check($request, $next);
        } finally {
            app()->setLocale($default);
        }
    }

    private function check(Request $request, Closure $next)
    {
        $plain = trim((string) $request->header('X-API-Key'));
        if ($plain === '' && preg_match('/^Bearer\s+(\S+)$/i', (string) $request->header('Authorization'), $m)) {
            $plain = $m[1];
        }
        if ($plain === '') {
            return response()->json(['message' => 'API key required.'], 401);
        }

        $key = ApiKey::where('key_hash', ApiKey::hash($plain))->first();
        if (! $key) {
            return response()->json(['message' => 'Invalid API key.'], 401);
        }
        if (! $key->active) {
            return response()->json(['message' => 'API key is disabled.'], 403);
        }
        if (! $key->isUsable()) {
            return response()->json(['message' => 'API key has expired.'], 403);
        }
        $request->attributes->set('client', $key);

        return $next($request);
    }
}
