<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            // Times the office woke the IT Manager again after he stopped mid-request.
            $table->unsignedTinyInteger('retries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            $table->dropColumn('retries');
        });
    }
};
