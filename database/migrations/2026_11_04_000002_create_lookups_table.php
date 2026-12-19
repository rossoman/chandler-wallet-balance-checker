<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lookups', function (Blueprint $table) {
            $table->id();
            $table->string('address', 120)->index();
            $table->boolean('valid');
            $table->string('type', 16)->nullable();
            $table->boolean('found')->default(false);
            $table->unsignedBigInteger('balance')->nullable();
            $table->string('source', 8); // web | api
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lookups');
    }
};
