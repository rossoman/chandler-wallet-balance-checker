<?php

namespace Tests\Feature;

use Tests\TestCase;

class ImportCommandTest extends TestCase
{
    public function test_import_runs_go_build_with_arguments(): void
    {
        $dir = sys_get_temp_dir().'/wc-import-'.uniqid();
        mkdir($dir);
        $bin = $dir.'/checker';
        // Подставной бинарник: печатает свои аргументы.
        file_put_contents($bin, "#!/bin/sh\necho \"ARGS: \$*\"\n");
        chmod($bin, 0755);
        $dump = $dir.'/eth.tsv';
        file_put_contents($dump, "c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2\t7\n");
        config(['checker.go_bin' => $bin]);

        $this->artisan('wallets:import', ['file' => $dump, '--network' => 'ethereum', '--as-of' => '2026-11-03 22:59:23+03:00'])
            ->expectsOutputToContain("ARGS: build -network ethereum -in {$dump} -data ".storage_path('app/data').' -as-of 2026-11-03T19:59:23Z')
            ->assertSuccessful();
    }

    public function test_import_rejects_unknown_network_and_missing_binary(): void
    {
        $this->artisan('wallets:import', ['file' => __FILE__, '--network' => 'dogecoin'])->assertFailed();
        config(['checker.go_bin' => '/nonexistent/checker']);
        $this->artisan('wallets:import', ['file' => __FILE__])->assertFailed();
    }
}
