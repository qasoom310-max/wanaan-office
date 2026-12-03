<?php

use App\Jobs\RunAgent;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// An agent that stopped moving gets closed with a message, never left hanging.
Schedule::call(fn () => RunAgent::closeAbandoned())->everyMinute()->name('office:close-abandoned-runs')->withoutOverlapping();

// Turns a cut-off web request never started are picked up here, so meetings finish.
Schedule::call(fn () => RunAgent::resumeUnclaimed())->everyMinute()->name('office:resume-turns')->withoutOverlapping();

// On the 1st of each month, every manager writes its improvement report on the month before.
Schedule::command('office:monthly-reports')->monthlyOn(1, '08:00')->timezone('Asia/Bahrain')->name('office:monthly-reports')->withoutOverlapping(120);

// Monday morning: SEO recommendations become the week's work (website tasks to Mohmd,
// writing tasks to the Marketing Manager, a short list for the owner) — see SeoWeek.
Schedule::command('office:seo-week')->weeklyOn(1, '08:30')->timezone('Asia/Bahrain')->name('office:seo-week')->withoutOverlapping(120);

// Pictures the IT Manager took only to look at a page are cleared after three days.
// Pictures kept with a website change (before and after) are never cleared.
Schedule::call(function (): void {
    $disk = Storage::disk('local');
    foreach ($disk->allFiles('web-shots/looks') as $file) {
        if ($disk->lastModified($file) < now()->subDays(3)->timestamp) {
            $disk->delete($file);
        }
    }
})->dailyAt('03:30')->name('office:clear-page-looks')->withoutOverlapping();
