<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            // The SEO recommendation this request came from (Monday SEO week), so it is
            // never sent twice and its task is closed in the SEO system when it is done.
            $table->string('seo_key', 191)->nullable()->index();
            $table->unsignedInteger('seo_project')->nullable();
            // Handed to Mohmd (too big for the IT Manager, or not his website).
            $table->timestamp('handed_at')->nullable();
            $table->timestamp('mohmd_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            $table->dropIndex(['seo_key']);
            $table->dropColumn(['seo_key', 'seo_project', 'handed_at', 'mohmd_alerted_at']);
        });
    }
};
