<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Платный доступ: запрос с действующим ключом идёт без ограничений.
        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->string('name');                       // клиент
            $table->string('email')->nullable();
            $table->string('key_prefix', 16);             // первые символы — чтобы узнавать ключ в списке
            $table->char('key_hash', 64)->unique();       // sha256 ключа; сам ключ не хранится
            $table->boolean('active')->default(true);
            $table->timestamp('expires_at')->nullable();  // «оплачено до»; null — бессрочно
            $table->timestamp('last_used_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Расход по дням — только статистика, ничего не ограничивает. Пишет Go API пачками.
        Schema::create('api_usage', function (Blueprint $table) {
            $table->foreignId('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('addresses')->default(0); // batch на 100 адресов = 100
            $table->unsignedBigInteger('found')->default(0);
            $table->primary(['api_key_id', 'day']);
        });

        Schema::table('lookups', function (Blueprint $table) {
            $table->unsignedBigInteger('api_key_id')->nullable()->after('source')->index();
        });
    }

    public function down(): void
    {
        Schema::table('lookups', fn (Blueprint $table) => $table->dropColumn('api_key_id'));
        Schema::dropIfExists('api_usage');
        Schema::dropIfExists('api_keys');
    }
};
