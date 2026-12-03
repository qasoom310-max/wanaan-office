<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Website work the team asks the IT Manager for.
        Schema::create('web_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('agent', 20)->nullable(); // the agent who asked, or null when a person asked
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // the person who asked
            $table->string('title', 200);
            $table->text('details');
            $table->string('page', 500)->nullable();
            $table->string('status', 20)->default('new')->index();
            $table->text('it_reason')->nullable(); // why the IT Manager refused it
            $table->unsignedTinyInteger('refusals')->default(0);
            $table->text('result')->nullable(); // what was done, in the IT Manager's words
            $table->text('owner_note')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // Every change made (or proposed) on the website, with what was there before.
        Schema::create('web_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('web_job_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20); // text, seo, draft, status, price
            $table->unsignedBigInteger('wp_id')->nullable();
            $table->string('wp_title', 300)->nullable();
            $table->string('wp_link', 500)->nullable();
            $table->json('before')->nullable();
            $table->json('after');
            $table->string('why_approval', 200)->nullable(); // set when it must wait for a person
            $table->string('status', 20)->index(); // waiting, applying, applied, rejected, undone, failed, unknown
            $table->text('error')->nullable();
            $table->text('reject_reason')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('approves_website')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('approves_website'));
        Schema::dropIfExists('web_changes');
        Schema::dropIfExists('web_jobs');
    }
};
