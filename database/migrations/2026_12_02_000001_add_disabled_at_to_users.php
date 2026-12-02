<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A user the owner turned off: cannot sign in, and is signed out on the next page. Never deleted (their messages stay). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'disabled_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('disabled_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'disabled_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('disabled_at');
            });
        }
    }
};
