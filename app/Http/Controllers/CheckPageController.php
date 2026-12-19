<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

class CheckPageController extends Controller
{
    public function __invoke(Request $request)
    {
        $address = mb_substr(trim((string) $request->query('address', '')), 0, 120);
        [$result, $error] = $address === '' ? [null, null] : $this->check($address, $request->ip());

        return view('check', compact('address', 'result', 'error'));
    }

    /**
     * Проверка идёт через Go API: база адресов — в его памяти.
     *
     * @return array{0: ?array, 1: ?string} [результат, ошибка для показа]
     */
    private function check(string $address, ?string $ip): array
    {
        try {
            $response = Http::timeout(3)
                ->withHeaders(['X-Checker-Source' => 'web', 'X-Forwarded-For' => (string) $ip])
                ->get(rtrim((string) config('checker.go_url'), '/').'/api/v1/check/'.rawurlencode($address));
        } catch (Throwable) {
            return [null, __('The checking service is temporarily unavailable — try again in a minute.')];
        }

        return match (true) {
            $response->successful() => [$response->json(), null],
            $response->status() === 429 => [null, __('Too many checks in a row — wait a minute.')],
            $response->status() === 503 => [null, __('The database is loading — try again in a few seconds.')],
            default => [null, __('The checking service is temporarily unavailable — try again in a minute.')],
        };
    }
}
