<?php

namespace App\Jobs;

use App\Models\WebChange;
use App\Office\Website\WebsiteWork;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The "after" picture of a change a person approved, taken once the answer has gone
 * back, so the person pressing Approve does not wait for Google.
 */
class PictureWebChange implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public int $changeId) {}

    public function handle(WebsiteWork $work): void
    {
        $change = WebChange::find($this->changeId);
        if ($change !== null && $change->status === 'applied' && $change->after_shot === null) {
            set_time_limit($this->timeout);
            $work->picture($change, 'after');
        }
    }
}
