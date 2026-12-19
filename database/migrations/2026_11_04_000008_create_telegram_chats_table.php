<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Telegram: чаты, подписанные на уведомления клиента (подключаются из кабинета через /start в боте).
        // Сообщения шлёт Go — сразу после окончания проверки.
        Schema::create('telegram_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->string('title')->nullable();               // @username или имя — показать в кабинете
            $table->string('notify', 8)->default('found');     // found — только если нашлись адреса с балансом; all — о каждой проверке
            $table->timestamps();
            $table->unique(['api_key_id', 'chat_id']);
            $table->index('chat_id');
        });

        Schema::table('check_jobs', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable()->after('finished_at');
        });
        // Уже законченные проверки не рассылаем.
        DB::table('check_jobs')->whereIn('status', ['done', 'failed', 'expired'])->update(['notified_at' => now()]);

        Schema::table('api_keys', function (Blueprint $table) {
            $table->timestamp('expiry_notified_at')->nullable(); // напоминание «доступ заканчивается»
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_chats');
        Schema::table('check_jobs', fn (Blueprint $t) => $t->dropColumn('notified_at'));
        Schema::table('api_keys', fn (Blueprint $t) => $t->dropColumn('expiry_notified_at'));
    }
};
