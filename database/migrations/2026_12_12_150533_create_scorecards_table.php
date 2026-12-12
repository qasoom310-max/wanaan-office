<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The office's morning numbers (owner, 2026-12-12): one row a day, written by code from
 * the ERP, never by an agent. Goals, reports and agents read these numbers; they do not
 * type their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scorecards', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->json('data');
            $table->json('problems')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scorecards');
    }
};
