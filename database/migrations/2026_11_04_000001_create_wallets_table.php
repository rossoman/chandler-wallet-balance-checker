<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            // ascii_bin: компактно и регистрозависимо (base58 различает регистр).
            $table->string('address', 100)->charset('ascii')->collation('ascii_bin')->primary();
            // Баланс в сатоши.
            $table->unsignedBigInteger('balance')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
