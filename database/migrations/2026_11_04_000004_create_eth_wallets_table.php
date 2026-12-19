<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ethereum: адрес — 20 байт (BINARY), баланс в wei (до 39 цифр; в BIGINT не влезает уже 19 ETH).
        if (DB::getDriverName() === 'mysql') {
            DB::statement('CREATE TABLE eth_wallets (
                address BINARY(20) NOT NULL PRIMARY KEY,
                balance DECIMAL(39,0) UNSIGNED NOT NULL
            ) ENGINE=InnoDB');
        } else {
            Schema::create('eth_wallets', function (Blueprint $table) {
                $table->binary('address', 20)->primary();
                $table->decimal('balance', 39, 0);
            });
        }

        // Журнал: баланс ETH не помещается в BIGINT, плюс нужна сеть.
        Schema::table('lookups', function (Blueprint $table) {
            $table->string('network', 16)->nullable()->after('valid');
            $table->decimal('balance', 39, 0)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('lookups', function (Blueprint $table) {
            $table->dropColumn('network');
            $table->unsignedBigInteger('balance')->nullable()->change();
        });
        Schema::dropIfExists('eth_wallets');
    }
};
