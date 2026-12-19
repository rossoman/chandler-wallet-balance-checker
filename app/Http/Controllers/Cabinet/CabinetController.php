<?php

namespace App\Http\Controllers\Cabinet;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\CheckedWallet;
use App\Services\GoApi;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CabinetController extends Controller
{
    public const MAX_ADDRESSES = 10_000; // за одну отправку формы

    public function index(Request $request)
    {
        return view('cabinet.index', array_merge($this->common($request), ['results' => null, 'input' => '']));
    }

    public function check(Request $request, GoApi $go)
    {
        $client = $this->client($request);
        $input = (string) $request->input('addresses', '');
        $addresses = self::parseAddresses($input);

        $error = match (true) {
            $addresses === [] => 'Вставьте хотя бы один адрес.',
            count($addresses) > self::MAX_ADDRESSES => 'За один раз — не больше '.number_format(self::MAX_ADDRESSES, 0, '.', ' ').' адресов.',
            ! $client->isUsable() => 'Доступ закончился: пробный период истёк или ключ отключён.',
            default => null,
        };

        $results = null;
        if ($error === null) {
            try {
                $results = $go->checkBatch($addresses, $client->id, $request->ip());
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        if ($results !== null && $request->input('format') === 'csv') {
            return $this->csv($results);
        }

        return view('cabinet.index', array_merge($this->common($request), [
            'results' => $results,
            'summary' => $results ? self::summarize($results) : null,
            'input' => $input,
            'error' => $error,
        ]));
    }

    public function issueKey(Request $request)
    {
        $client = $this->client($request);
        $plain = $client->issueSecret();
        $client->save();

        return redirect()->route('cabinet')->with('new_api_key', $plain);
    }

    public function logout(Request $request)
    {
        $request->session()->forget('client_key_id');
        $request->session()->regenerate();

        return redirect()->route('home');
    }

    /** 1 день, 2 дня, 5 дней — без зависимости от локали приложения. */
    public static function days(int $n): string
    {
        $m10 = $n % 10;
        $m100 = $n % 100;
        $word = match (true) {
            $m10 === 1 && $m100 !== 11 => 'день',
            $m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14) => 'дня',
            default => 'дней',
        };

        return $n.' '.$word;
    }

    /** Адреса через перевод строки, пробел, запятую или «;». Повторы убираем, порядок сохраняем. */
    public static function parseAddresses(string $input): array
    {
        $parts = preg_split('/[\s,;]+/u', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(fn ($a) => mb_substr($a, 0, 120), $parts)));
    }

    /** Итоги по результатам пакета: сколько валидных/найденных и сумма по каждой сети. */
    public static function summarize(array $results): array
    {
        $s = ['total' => count($results), 'valid' => 0, 'found' => 0, 'btc_sat' => 0, 'eth_wei' => '0'];
        foreach ($results as $r) {
            if (! ($r['valid'] ?? false)) {
                continue;
            }
            $s['valid']++;
            if ($r['found'] ?? false) {
                $s['found']++;
            }
            if (($r['network'] ?? null) === 'ethereum') {
                $s['eth_wei'] = bcadd($s['eth_wei'], (string) $r['balance']);
            } else {
                $s['btc_sat'] += (int) $r['balance'];
            }
        }

        return $s;
    }

    private function csv(array $results): StreamedResponse
    {
        return response()->streamDownload(function () use ($results) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['address', 'valid', 'network', 'type', 'found', 'balance', 'balance_formatted', 'as_of']);
            foreach ($results as $r) {
                fputcsv($out, [
                    $r['address'], $r['valid'] ? 1 : 0, $r['network'] ?? '', $r['type'] ?? '', ($r['found'] ?? false) ? 1 : 0,
                    $r['balance'] ?? '', $r['balance_eth'] ?? $r['balance_btc'] ?? '', $r['as_of'] ?? '',
                ]);
            }
            fclose($out);
        }, 'check-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    private function client(Request $request): ApiKey
    {
        return $request->attributes->get('client');
    }

    private function common(Request $request): array
    {
        $client = $this->client($request);

        return [
            'client' => $client,
            'usedThisMonth' => $client->usedThisMonth(),
            'totals' => CheckedWallet::totals($client->id),
            'recent' => $client->checkedWallets()->where('found', true)->where('balance', '>', 0)
                ->orderByDesc('last_checked_at')->limit(50)->get(),
            'jobs' => \App\Models\CheckJob::where('api_key_id', $client->id)->latest('id')->limit(10)->get(),
            'telegramChats' => $client->telegramChats()->orderBy('id')->get(),
            'telegramReady' => \App\Services\Telegram::configured(),
            'maxAddresses' => self::MAX_ADDRESSES,
            'error' => null,
            'summary' => null,
        ];
    }
}
