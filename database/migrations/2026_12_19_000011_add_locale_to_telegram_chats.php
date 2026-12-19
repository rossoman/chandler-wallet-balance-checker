<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Language of the bot's messages in this chat: 'en' | 'ru'. Set when the chat is connected
        // (the language of the dashboard at that moment); Go reads it for its notifications.
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->string('locale', 5)->default('en')->after('notify');
        });
        // Chats connected before the site became bilingual were all served in Russian.
        DB::table('telegram_chats')->update(['locale' => 'ru']);
    }

    public function down(): void
    {
        Schema::table('telegram_chats', fn (Blueprint $t) => $t->dropColumn('locale'));
    }
};
