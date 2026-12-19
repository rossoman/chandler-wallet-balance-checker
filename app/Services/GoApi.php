<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Обращения к Go API на этом же сервере (база адресов — в его памяти). */
class GoApi
{
    public const BATCH = 1000; // столько адресов Go принимает в одном запросе с ключом

    /**
     * Пакетная проверка от имени ключа клиента: без лимитов, с учётом расхода и checked_wallets.
     *
     * @param  list<string>  $addresses
     * @return list<array>
     */
    public function checkBatch(array $addresses, int $keyId, ?string $ip): array
    {
        $out = [];
        foreach (array_chunk($addresses, self::BATCH) as $chunk) {
            try {
                $response = Http::timeout(30)
                    ->withHeaders([
                        'X-Checker-Source' => 'cabinet',
                        'X-Checker-Key-Id' => (string) $keyId,
                        'X-Forwarded-For' => (string) $ip,
                    ])
                    ->post($this->url('/api/v1/check/batch'), ['addresses' => $chunk]);
            } catch (Throwable) {
                throw new RuntimeException(__('The checking service is temporarily unavailable — try again in a minute.'));
            }

            if (! $response->successful()) {
                throw new RuntimeException(match ($response->status()) {
                    503 => __('The database is loading — try again in a few seconds.'),
                    403 => __('Your access has ended: the trial expired or the key was disabled.'),
                    default => __('The checking service returned an error (:status).', ['status' => $response->status()]),
                });
            }
            array_push($out, ...$response->json('data', []));
        }

        return $out;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('checker.go_url'), '/').$path;
    }
}
