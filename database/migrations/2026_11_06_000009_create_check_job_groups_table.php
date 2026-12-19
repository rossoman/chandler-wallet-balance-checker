<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // POST /api/v1/batches с {"groups": [{"id", "comment", "addresses": [...]}]}: адреса проверяются
        // одним заданием, но в результате у каждого найденного — id и comment его группы, и итоги по группам.
        Schema::table('check_jobs', function (Blueprint $table) {
            $table->unsignedInteger('groups')->nullable()->after('filename'); // null — задание без групп
        });

        Schema::create('check_job_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('check_job_id')->constrained('check_jobs')->cascadeOnDelete();
            $table->unsignedInteger('idx');                     // порядок группы в запросе
            $table->string('ext_id', 191)->default('');         // id группы от клиента
            $table->string('comment', 1000)->nullable();
            $table->unsignedBigInteger('addresses')->default(0);
            $table->unsignedBigInteger('found')->default(0);
            $table->unsignedBigInteger('btc_sat')->default(0);
            $table->decimal('eth_wei', 39, 0)->default(0);
            $table->unique(['check_job_id', 'idx']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('check_job_groups');
        Schema::table('check_jobs', fn (Blueprint $t) => $t->dropColumn('groups'));
    }
};
