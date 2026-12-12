<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Goals and missions (owner, 2026-12-12; Fable's plan, step 1): a goal is a number from
 * the morning scorecard with a monthly target and a manager who owns it; a mission is that
 * manager's own piece of work towards it, with a next step and a time to wake up, so the
 * work goes on for days without anyone chatting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->string('metric', 60);
            $table->decimal('target', 14, 3);
            $table->string('agent', 30);
            $table->string('status', 20)->default('active');
            $table->timestamps();
        });

        Schema::create('missions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('agent', 30)->index();
            $table->string('title', 200);
            $table->text('plan');
            $table->string('status', 20)->default('open')->index();
            $table->text('next_step')->nullable();
            $table->timestamp('wake_at')->nullable()->index();
            $table->text('blocked_on')->nullable();
            $table->text('result')->nullable();
            $table->unsignedInteger('turns')->default(0);
            $table->timestamps();
        });

        // Wanaan's first goal: Limousine to 20,000 BHD a month, owned by the Limousine Manager.
        if (array_key_exists('limo', (array) config('office.agents'))) {
            DB::table('goals')->insert([
                'title' => 'Limousine: 20,000 BHD a month', 'metric' => 'limousine.month_value', 'target' => 20000,
                'agent' => 'limo', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('missions');
        Schema::dropIfExists('goals');
    }
};
