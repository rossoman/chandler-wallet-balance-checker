<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Клиент = ключ: ссылка-приглашение входит в кабинет, пробный период начинается при первом входе.
        Schema::table('api_keys', function (Blueprint $table) {
            $table->char('invite_hash', 64)->nullable()->unique()->after('key_hash'); // sha256 ссылки; сама ссылка не хранится
            $table->unsignedSmallInteger('trial_days')->nullable()->after('expires_at');
            $table->timestamp('activated_at')->nullable()->after('trial_days');
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropUnique(['invite_hash']);
            $table->dropColumn(['invite_hash', 'trial_days', 'activated_at']);
        });
    }
};
