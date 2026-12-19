<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Interface language: ?lang=en|ru (remembered in the `lang` cookie) → cookie → Accept-Language → config('app.locale').
 * Supported languages are listed in config('checker.locales').
 */
class SetLocale
{
    public const COOKIE = 'lang';

    public const COOKIE_MINUTES = 60 * 24 * 365 * 5;

    public function handle(Request $request, Closure $next)
    {
        $supported = array_keys((array) config('checker.locales', ['en' => 'English']));

        $fromQuery = $request->query('lang');
        $fromQuery = is_string($fromQuery) && in_array($fromQuery, $supported, true) ? $fromQuery : null;
        $fromCookie = $request->cookie(self::COOKIE);
        $fromCookie = is_string($fromCookie) && in_array($fromCookie, $supported, true) ? $fromCookie : null;

        // app()->setLocale() also overwrites config('app.locale'), so the default is put back once the response
        // is built: the visitor's language must not leak into the next request of a long-lived worker (or test).
        $default = (string) config('app.locale');
        app()->setLocale($fromQuery ?? $fromCookie ?? self::fromHeader($request, $supported) ?? $default);

        try {
            $response = $next($request);
        } finally {
            app()->setLocale($default);
        }

        // An explicit choice is remembered. Plain cookie: `lang` is excluded from encryption in bootstrap/app.php.
        if ($fromQuery !== null && $fromQuery !== $fromCookie && $response instanceof Response) {
            $response->headers->setCookie(Cookie::make(self::COOKIE, $fromQuery, self::COOKIE_MINUTES, '/', null, null, false, false, 'lax'));
        }

        return $response;
    }

    /**
     * The first language of Accept-Language that we support (in the client's order of preference).
     * No header, or nothing in it matches — null: the application default applies.
     *
     * @param  list<string>  $supported
     */
    public static function fromHeader(Request $request, array $supported): ?string
    {
        $header = trim((string) $request->headers->get('Accept-Language', ''));
        if ($header === '') {
            return null;
        }

        $langs = [];
        foreach (explode(',', $header) as $i => $part) {
            $bits = explode(';', trim($part));
            $tag = strtolower(trim($bits[0]));
            if ($tag === '' || $tag === '*') {
                continue;
            }
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/i', $param, $m)) {
                    $q = (float) $m[1];
                }
            }
            if ($q > 0) {
                $langs[] = [$q, -$i, strtok($tag, '-_')];
            }
        }
        rsort($langs);

        foreach ($langs as [, , $lang]) {
            if (in_array($lang, $supported, true)) {
                return $lang;
            }
        }

        return null;
    }
}
