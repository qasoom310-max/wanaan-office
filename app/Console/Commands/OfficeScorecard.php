<?php

namespace App\Console\Commands;

use App\Office\Scorecard\ScorecardMaker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Make today's scorecard from the ERP now (the timer makes it every morning by itself).
 * Prints numbers only, never names, so it may run in a public log.
 */
#[Signature('office:scorecard')]
#[Description("Read today's numbers from the ERP (sales, cash, idle cars, website chats) into the scorecard")]
class OfficeScorecard extends Command
{
    public function handle(ScorecardMaker $maker): int
    {
        $card = $maker->make();
        if ($card === null) {
            $this->line('The ERP is not connected: no scorecard.');

            return self::SUCCESS;
        }
        foreach (array_keys(ScorecardMaker::METRICS) as $metric) {
            $this->line(sprintf('%-28s %s', $metric, $card->value($metric) ?? '-'));
        }
        foreach ($card->problems ?? [] as $problem) {
            $this->warn('Could not read: '.$problem);
        }

        return self::SUCCESS;
    }
}
