<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Проверка файлом: клиент загружает список адресов частями, Go проверяет его в фоне.
        // Файлы лежат в storage/app/jobs/<id>/ (input, found.csv.gz, all.csv.gz).
        Schema::create('check_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->string('filename');
            $table->unsignedBigInteger('size');                      // ожидаемый размер файла
            $table->unsignedBigInteger('uploaded')->default(0);      // сколько уже загружено
            $table->string('status', 16)->default('uploading');      // uploading | queued | processing | done | failed | expired
            $table->unsignedBigInteger('processed_bytes')->default(0);
            $table->unsignedBigInteger('lines')->default(0);         // адресов (строк) обработано
            $table->unsignedBigInteger('valid')->default(0);
            $table->unsignedBigInteger('found')->default(0);
            $table->unsignedBigInteger('btc_sat')->default(0);
            $table->decimal('eth_wei', 39, 0)->default(0);
            $table->unsignedBigInteger('found_size')->nullable();    // размеры файлов результата
            $table->unsignedBigInteger('all_size')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['api_key_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_jobs');
    }
};
