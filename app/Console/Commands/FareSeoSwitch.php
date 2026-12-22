<?php

namespace App\Console\Commands;

use App\Office\Erp\FareSeo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Rent Car Fares SEO by the Marketing Manager: on, off, or check the ERP now.
 * The ERP's office key must also be allowed to write drafts there
 * (php artisan office:key fare-seo "<key>" on the ERP).
 *
 *   php artisan office:fare-seo on | off | check
 */
#[Signature('office:fare-seo {action : on, off or check}')]
#[Description('Switch Rent Car Fares SEO by the Marketing Manager on or off, or check the ERP for requests now')]
class FareSeoSwitch extends Command
{
    public function handle(FareSeo $fareSeo): int
    {
        return match ($this->argument('action')) {
            'on' => $this->turn($fareSeo, true),
            'off' => $this->turn($fareSeo, false),
            'check' => $this->check($fareSeo),
            default => $this->wrong(),
        };
    }

    private function turn(FareSeo $fareSeo, bool $on): int
    {
        $fareSeo->switchOn($on);
        $this->info($on ? 'Rent Car Fares SEO: ON. The office checks the ERP for requests every '.FareSeo::CHECK_MINUTES.' minutes, and at once when the ERP page rings.' : 'Rent Car Fares SEO: off.');
        if ($on && ! $fareSeo->isOn()) {
            $this->warn('Switched on, but not running yet: the ERP is not connected, or the Marketing Manager is paused.');
        }

        return self::SUCCESS;
    }

    private function check(FareSeo $fareSeo): int
    {
        if (! $fareSeo->isOn()) {
            $this->warn('Rent Car Fares SEO is off (office:fare-seo on), or the ERP is not connected.');

            return self::SUCCESS;
        }
        $this->info('Cars handed to the Marketing Manager: '.$fareSeo->check(true));

        return self::SUCCESS;
    }

    private function wrong(): int
    {
        $this->error('Use on, off or check.');

        return self::FAILURE;
    }
}
