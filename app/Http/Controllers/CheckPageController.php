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
            return [null, 'Сервис проверки временно недоступен — попробуйте через минуту.'];
        }

        return match (true) {
            $response->successful() => [$response->json(), null],
            $response->status() === 429 => [null, 'Слишком много проверок подряд — подождите минуту.'],
            $response->status() === 503 => [null, 'База загружается — попробуйте через несколько секунд.'],
            default => [null, 'Сервис проверки временно недоступен — попробуйте через минуту.'],
        };
    }
}
