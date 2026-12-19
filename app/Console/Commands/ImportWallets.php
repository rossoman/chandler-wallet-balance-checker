<?php

namespace App\Console\Commands;

use App\Support\Snapshot;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

#[Signature('wallets:import
    {file : Дамп: адрес<TAB>баланс (TSV или .gz). Bitcoin — сатоши, Ethereum — wei}
    {--network=bitcoin : bitcoin или ethereum}
    {--as-of= : На какую дату балансы (ISO 8601). По умолчанию — дата изменения файла}')]
#[Description('Загрузить новую базу: Go собирает индекс из дампа, API подхватывает его без простоя')]
class ImportWallets extends Command
{
    public function handle(): int
    {
        $network = $this->option('network');
        if (! in_array($network, Snapshot::NETWORKS, true)) {
            $this->error("Неизвестная сеть: {$network} (bitcoin | ethereum)");

            return self::FAILURE;
        }

        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Файл не найден: {$file}");

            return self::FAILURE;
        }

        $bin = config('checker.go_bin');
        if (! $bin || ! is_executable($bin)) {
            $this->error('Не найден бинарник Go API (CHECKER_GO_BIN): '.($bin ?: 'не задан'));

            return self::FAILURE;
        }

        @mkdir(Snapshot::dir(), 0775, true);
        $cmd = [$bin, 'build', '-network', $network, '-in', $file, '-data', Snapshot::dir()];
        if ($asOf = $this->option('as-of')) {
            $cmd[] = '-as-of';
            $cmd[] = \Illuminate\Support\Carbon::parse($asOf)->utc()->format('Y-m-d\TH:i:s\Z');
        }

        $result = Process::forever()->run($cmd, fn (string $type, string $out) => $this->output->write($out));

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }
}
