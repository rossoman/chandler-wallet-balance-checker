<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Рассылка в Telegram ищет «законченные и ещё не разосланные», уборка — недавно законченные.
        // Без индексов это полный проход по таблице, а клиенты создают сотни тысяч заданий в сутки.
        Schema::table('check_jobs', function (Blueprint $table) {
            $table->index('notified_at');
            $table->index('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('check_jobs', function (Blueprint $table) {
            $table->dropIndex(['notified_at']);
            $table->dropIndex(['finished_at']);
        });
    }
};
