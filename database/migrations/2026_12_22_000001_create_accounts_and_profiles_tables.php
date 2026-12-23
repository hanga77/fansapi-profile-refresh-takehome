<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // One row per upstream username: duplicate jobs cannot create a second profile.
            $table->string('username')->unique();
            $table->string('display_name')->nullable();

            // Last VALID data. Only written by an accepted response.
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->string('payload_format')->nullable();

            // Attempt / success / failure are tracked separately on purpose.
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_attempt_outcome')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_kind')->nullable();
            $table->string('last_failure_detail', 500)->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);

            // Scheduling.
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('refresh_pending_since')->nullable()->index();

            $table->timestamps();
        });

        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->uuid('run_id')->index();
            $table->unsignedInteger('attempt');
            $table->string('handler');
            $table->string('outcome')->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->string('detail', 500)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            // Time between the run being queued and this attempt starting.
            $table->unsignedBigInteger('queue_wait_ms')->default(0);
            $table->string('workload')->nullable()->index();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('accounts');
    }
};
