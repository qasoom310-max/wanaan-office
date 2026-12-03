<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            // Extra turns the IT Manager took on a big request (WebsiteWork::CARRY_ONS).
            $table->unsignedTinyInteger('carry_ons')->default(0)->after('retries');
        });
    }

    public function down(): void
    {
        Schema::table('web_jobs', function (Blueprint $table) {
            $table->dropColumn('carry_ons');
        });
    }
};
