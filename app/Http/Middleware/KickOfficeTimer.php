<?php

namespace App\Http\Middleware;

use App\Console\Commands\Tick;
use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The office's own timer, for when the server's cron does not run: while anyone signed
 * in has the office open, the beat (office:tick) starts after their page is sent, at
 * most once every 10 minutes. A working cron makes this a no-op.
 */
class KickOfficeTimer
{
    public const EVERY_MINUTES = 10;

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($request->user() !== null && ! app()->runningUnitTests()) {
            $this->kick();
        }
    }

    /** Start the beat if it is due and nobody else just started it. Returns whether it ran. */
    public function kick(): bool
    {
        $last = Setting::read(Tick::LAST);
        if ($last !== null && Carbon::parse($last)->gt(now()->subMinutes(self::EVERY_MINUTES))) {
            return false;
        }
        // One request starts it; the others in these ten minutes do nothing.
        if (! Cache::add('office:timer-kick', 1, now()->addMinutes(self::EVERY_MINUTES))) {
            return false;
        }
        ignore_user_abort(true);
        set_time_limit(0);
        try {
            Artisan::call('office:tick');
        } catch (Throwable $e) {
            Log::error('Office timer (from a page) failed', ['error' => $e->getMessage()]);
        }

        return true;
    }
}
