<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 48);
            $table->string('repository')->nullable();
            $table->json('payload');
            $table->string('dedupe_key');
            $table->unsignedBigInteger('origin_automation_id')->nullable();
            $table->unsignedSmallInteger('trigger_depth')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['automation_id', 'dedupe_key']);
            $table->index(['automation_id', 'id']);
        });

        Schema::create('automation_suggestions', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 8)->unique();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->string('setting');
            $table->json('from')->nullable();
            $table->json('to');
            $table->text('why');
            $table->text('evidence')->nullable();
            $table->string('state', 16)->default('open');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('dismiss_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['automation_id', 'setting', 'state']);
        });

        Schema::create('automation_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->string('repository')->nullable();
            $table->string('name');
            $table->double('value');
            $table->string('unit', 32)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['automation_id', 'name', 'created_at']);
        });

        Schema::create('digest_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->string('send_at', 5)->default('08:00');
            $table->string('timezone')->nullable();
            $table->string('channel', 8)->default('yak');
            $table->date('last_sent_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digest_preferences');
        Schema::dropIfExists('automation_readings');
        Schema::dropIfExists('automation_suggestions');
        Schema::dropIfExists('automation_events');
    }
};
