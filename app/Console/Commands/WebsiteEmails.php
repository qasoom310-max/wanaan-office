<?php

namespace App\Console\Commands;

use App\Office\Website\WebsiteMail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('office:website-emails')]
#[Description('Email the approvers about waiting website changes, the owner about ones left over a day, and the Thursday week')]
class WebsiteEmails extends Command
{
    public function handle(WebsiteMail $mail): int
    {
        $new = $mail->alertNew();
        $late = $mail->alertOwner();
        $week = $mail->weekly();
        $this->line("New waiting emailed: {$new}; late to the owner: {$late}; week sent: ".($week ? 'yes' : 'no'));

        return self::SUCCESS;
    }
}
