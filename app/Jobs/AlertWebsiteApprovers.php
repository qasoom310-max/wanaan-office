<?php

namespace App\Jobs;

use App\Office\Website\WebsiteMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Emails the approvers about every change that started waiting (one email for all of them). */
class AlertWebsiteApprovers implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(WebsiteMail $mail): void
    {
        $mail->alertNew();
        $mail->alertHanded();
    }
}
