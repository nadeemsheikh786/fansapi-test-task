<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->uuid('job_uuid')->index();
            $table->unsignedSmallInteger('attempt_no');
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('response_format', 16)->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedInteger('retry_delay_s')->nullable();
            $table->unsignedInteger('cooldown_until')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('peak_memory_kb')->nullable();
            $table->unsignedInteger('worker_pid');
            $table->timestamp('started_at', 3);
            $table->timestamp('finished_at', 3);

            $table->index(['profile_id', 'started_at']);
            $table->index(['account_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
