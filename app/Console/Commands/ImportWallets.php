<?php

namespace App\Console\Commands;

use App\Support\Snapshot;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

#[Signature('wallets:import
    {file : Dump: address<TAB>balance (TSV or .gz). Bitcoin in satoshi, Ethereum in wei}
    {--network=bitcoin : bitcoin or ethereum}
    {--as-of= : Date the balances are current as of (ISO 8601). Defaults to the file modification time}')]
#[Description('Load a new database: Go builds the index from a dump and the API picks it up with no downtime')]
class ImportWallets extends Command
{
    public function handle(): int
    {
        $network = $this->option('network');
        if (! in_array($network, Snapshot::NETWORKS, true)) {
            $this->error(__('Unknown network: :network (bitcoin | ethereum)', ['network' => $network]));

            return self::FAILURE;
        }

        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error(__('File not found: :file', ['file' => $file]));

            return self::FAILURE;
        }

        $bin = config('checker.go_bin');
        if (! $bin || ! is_executable($bin)) {
            $this->error(__('Go API binary not found (CHECKER_GO_BIN): :bin', ['bin' => $bin ?: __('not set')]));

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
