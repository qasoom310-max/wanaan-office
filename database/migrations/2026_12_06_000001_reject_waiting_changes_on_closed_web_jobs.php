<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A change still "waiting for a check" on a request that is already closed (done,
 * dropped, refused) can never be approved: it only made the waiting count wrong.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('web_changes')
            ->where('status', 'waiting')
            ->whereIn('web_job_id', DB::table('web_jobs')->select('id')->whereIn('status', ['done', 'dropped', 'refused']))
            ->update(['status' => 'rejected', 'reject_reason' => 'Its request was already closed.', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to put back: those changes could not be approved anyway.
    }
};
