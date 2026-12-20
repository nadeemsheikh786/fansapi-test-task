<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('username')->unique();
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->string('avatar_url', 1024)->nullable();

            // Null means "never fetched". A missing value is never stored as 0.
            $table->unsignedBigInteger('likes_count')->nullable();
            $table->unsignedBigInteger('posts_count')->nullable();
            $table->unsignedBigInteger('photos_count')->nullable();
            $table->unsignedBigInteger('videos_count')->nullable();
            $table->unsignedBigInteger('subscribers_count')->nullable();

            $table->unsignedBigInteger('upstream_revision')->nullable();

            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_attempt_outcome', 32)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->string('last_failure_message', 500)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);

            $table->timestamp('next_refresh_at')->nullable();
            $table->timestamp('refresh_pending_since')->nullable();

            $table->timestamps();

            $table->index(['next_refresh_at', 'refresh_pending_since'], 'profiles_due_index');
            $table->index(['account_id', 'next_refresh_at'], 'profiles_account_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
