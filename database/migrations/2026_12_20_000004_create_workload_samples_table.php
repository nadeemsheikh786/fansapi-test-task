<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workload_samples', function (Blueprint $table) {
            $table->id();
            $table->string('run_label', 32)->index();
            $table->unsignedInteger('elapsed_ms');
            $table->unsignedInteger('queue_ready');
            $table->unsignedInteger('queue_delayed');
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('oldest_pending_age_s')->nullable();
            $table->unsignedInteger('successes');
            $table->unsignedInteger('upstream_calls');
            $table->timestamp('sampled_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workload_samples');
    }
};
