<?php

namespace App\Console\Commands;

use App\Jobs\RunAgent;
use App\Models\Setting;
use App\Models\User;
use App\Office\Erp\FareSeo;
use App\Office\Missions;
use App\Office\Routines;
use App\Office\Scorecard\ScorecardMaker;
use App\Office\Website\WebsiteWork;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The office's catch-up beat, for when the server has no cron: every step works by
 * "the time has passed and it was not done yet", so running it every few minutes, at
 * any minute, is safe. It runs the routines too (the weekly cycle and the monthly
 * reports); the Monday SEO week has its own GitHub timer.
 */
#[Signature('office:tick')]
#[Description('Close stuck agent turns, start waiting ones, send the website emails and run the routines')]
class Tick extends Command
{
    public function handle(): int
    {
        // One beat at a time: a resumed agent turn may take minutes.
        // Every start counts, even when the previous beat is still busy: the timer works.
        Setting::write(self::LAST, now()->toIso8601String());
        // Routines may take several agent turns in a row: the lock outlasts them.
        $lock = Cache::lock('office:tick', 3600);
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

    /** When the last beat started, so the owner is warned when the timer stops. */
    public const LAST = 'office_tick_at';

    private function beat(): int
    {
        $closed = RunAgent::closeAbandoned();
        // Emails first, so a long resumed turn never holds them up.
        $this->call('office:website-emails');
        $this->line("Stuck turns closed: {$closed}");
        $retried = app(WebsiteWork::class)->retryStopped();
        $this->line("Website requests handed back to the IT Manager: {$retried}");
        $fareSeo = app(FareSeo::class)->check();
        $this->line("Rent Car Fares SEO requests handed to the Marketing Manager: {$fareSeo}");
        $resumed = RunAgent::resumeUnclaimed();
        $this->line("Waiting turns started: {$resumed}");
        $ran = app(Routines::class)->runDue();
        $this->line('Routines run: '.($ran === [] ? 'none' : implode(', ', $ran)));
        $this->monthlyReports();
        $this->scorecard();
        $missions = app(Missions::class);
        $raised = $missions->raiseBehindGoals();
        $this->line('Goals behind raised: '.($raised === [] ? 'none' : implode(', ', $raised)));
        $woken = $missions->wakeDue();
        $this->line('Missions woken: '.($woken === [] ? 'none' : implode(', ', $woken)));

        return self::SUCCESS;
    }

    /** Once a day from 05:00 Bahrain: the morning numbers from the ERP (code, no AI). */
    private function scorecard(): void
    {
        $local = now(Routines::TZ);
        $maker = app(ScorecardMaker::class);
        // Once a day, and again every half hour while the ERP left something out.
        if ($local->hour < 5 || (Setting::read('scorecard_day') === $local->toDateString() && ! $maker->shouldTryAgain())) {
            return;
        }
        Setting::write('scorecard_day', $local->toDateString());
        try {
            $card = $maker->make();
            $this->line('Scorecard: '.($card === null ? 'ERP not connected' : ($card->problems === null ? 'made' : 'made, '.count($card->problems).' not read yet')));
        } catch (Throwable $e) {
            Log::error('Scorecard failed', ['error' => $e->getMessage()]);
        }
    }

    /** From the 1st (08:00 Bahrain), once a month: every manager's report on last month. */
    private function monthlyReports(): void
    {
        $local = now(Routines::TZ);
        $month = $local->copy()->subMonthNoOverflow()->format('Y-m');
        if (($local->day === 1 && $local->hour < 8) || Setting::read('routine:monthly-reports') === $month) {
            return;
        }
        // A new office (nobody signed up yet) has no month to report on: wait for its first month.
        if (! User::where('is_owner', true)->exists()) {
            return;
        }
        Setting::write('routine:monthly-reports', $month);
        $this->call('office:monthly-reports', ['--month' => $month]);
    }
}
