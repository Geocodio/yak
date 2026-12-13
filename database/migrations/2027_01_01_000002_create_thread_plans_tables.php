<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('thread_plans')) {
            Schema::create('thread_plans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('headline');
                $table->boolean('waits_for_approval')->default(false);
                $table->boolean('needs_joint_test')->default(false);
                $table->timestamp('started_at')->nullable();
                $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('joint_test_state', 16)->nullable();
                $table->text('joint_test_summary')->nullable();
                $table->json('checklist')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('thread_plan_parts')) {
            Schema::create('thread_plan_parts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_plan_id')->constrained()->cascadeOnDelete();
                $table->string('key', 64);
                $table->unsignedSmallInteger('position');
                $table->string('name', 80);
                $table->string('title', 160);
                $table->string('repo');
                $table->text('brief');
                $table->string('model')->nullable();
                $table->string('effort')->nullable();
                $table->json('merge_after')->nullable();
                $table->string('why')->nullable();
                $table->foreignId('child_thread_id')->nullable()->constrained('threads')->nullOnDelete();
                $table->string('start_error')->nullable();
                $table->timestamp('left_out_at')->nullable();
                $table->timestamps();

                $table->unique(['thread_plan_id', 'key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_plan_parts');
        Schema::dropIfExists('thread_plans');
    }
};
