<?php

namespace App\Console\Commands;

use App\Jobs\RunAgent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The office's catch-up beat, for when the server has no cron: every step works by
 * "the time has passed and it was not done yet", so running it every few minutes, at
 * any minute, is safe. (Monthly reports and the Monday SEO week need the real cron.)
 */
#[Signature('office:tick')]
#[Description('Close stuck agent turns, start waiting ones, and send the website emails')]
class Tick extends Command
{
    public function handle(): int
    {
        // One beat at a time: a resumed agent turn may take minutes.
        $lock = Cache::lock('office:tick', 1200);
        if (! $lock->get()) {
            $this->line('The previous beat is still running.');

            return self::SUCCESS;
        }
        try {
            return $this->beat();
        } finally {
            $lock->release();
        }
    }

    private function beat(): int
    {
        $closed = RunAgent::closeAbandoned();
        // Emails first, so a long resumed turn never holds them up.
        $this->call('office:website-emails');
        $this->line("Stuck turns closed: {$closed}");
        $resumed = RunAgent::resumeUnclaimed();
        $this->line("Waiting turns started: {$resumed}");

        return self::SUCCESS;
    }
}
