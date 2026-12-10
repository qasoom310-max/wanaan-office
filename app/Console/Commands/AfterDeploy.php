<?php

namespace App\Console\Commands;

use App\Jobs\RunAgent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Run by the deploy, once the new files are in place: the agents that were working
 * while the files were swapped get their "cut off" notice at once, not 10 minutes later,
 * and an office without its own SEO project finds or opens it.
 */
#[Signature('office:after-deploy')]
#[Description('Tell the owner at once which agent turns the deploy cut off')]
class AfterDeploy extends Command
{
    public function handle(): int
    {
        $this->info('Turns cut off by the update: '.RunAgent::closeCutByDeploy());
        $this->call('office:seo-project');

        return self::SUCCESS;
    }
}
