<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * База адресов теперь целиком в Go (файлы индексов storage/app/data/*.idx),
 * в MySQL остаётся только то, что относится к клиентам.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Какие кошельки проверял клиент и сколько на них: одна строка на (ключ, сеть, адрес).
        // Пишет Go API вместе с журналом; api_key_id = 0 — проверки без ключа.
        Schema::create('checked_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('api_key_id')->default(0);
            $table->string('network', 16);
            $table->string('address', 100);
            $table->decimal('balance', 39, 0)->default(0); // сатоши или wei — последнее известное значение
            $table->boolean('found')->default(false);
            $table->unsignedInteger('checks')->default(0);
            $table->timestamp('first_checked_at')->nullable();
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->unique(['api_key_id', 'network', 'address']);
            $table->index(['network', 'address']);
        });

        Schema::dropIfExists('wallets');
        Schema::dropIfExists('eth_wallets');
        Schema::dropIfExists('wallets_import');
        Schema::dropIfExists('eth_wallets_import');
    }

    public function down(): void
    {
        Schema::dropIfExists('checked_wallets');
        // Таблицы базы не восстанавливаем: источник — дампы и файлы индексов.
    }
};
