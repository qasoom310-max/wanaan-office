<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the live website shows, page by page: the latest picture and the IT Manager's
     * written note of it, so every agent reads the note instead of paying for a picture.
     */
    public function up(): void
    {
        Schema::create('web_pages', function (Blueprint $table) {
            $table->id();
            $table->string('url', 500)->unique();
            $table->string('title', 300)->nullable();
            $table->string('shot', 200)->nullable();
            $table->timestamp('shot_at')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('described_at')->nullable();
            $table->timestamp('changed_at')->nullable(); // last office change on this page
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_pages');
    }
};
