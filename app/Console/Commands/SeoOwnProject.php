<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Office\Erp\ErpProblem;
use App\Office\Seo\SeoClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every office has its own project in the SEO system, for its own website. Once the SEO
 * system is connected, this finds it among the projects the office key may read, or
 * opens it (the key must be allowed to open one: office:key … --may-create=1 on the SEO
 * system). Run by every deploy; it does nothing once the project is known.
 */
#[Signature('office:seo-project')]
#[Description("Find or open this office's own project in the SEO system")]
class SeoOwnProject extends Command
{
    /** The id of this office's own SEO project, once known. */
    public const SETTING = 'seo_own_project';

    public function handle(SeoClient $seo): int
    {
        if (! $seo->isConnected()) {
            $this->line('SEO system not connected yet: nothing to do.');

            return self::SUCCESS;
        }
        if (filled(Setting::read(self::SETTING))) {
            $this->line('Own SEO project: '.Setting::read(self::SETTING).'.');

            return self::SUCCESS;
        }

        $website = (string) config('office.company.website_url');
        $host = SeoClient::host($website);

        try {
            foreach ($seo->get('projects')['data'] ?? [] as $project) {
                if (is_array($project) && is_string($project['website'] ?? null) && SeoClient::host($project['website']) === $host) {
                    Setting::write(self::SETTING, (string) $project['id']);
                    $this->info("Own SEO project found: {$project['id']} ({$project['name']}).");

                    return self::SUCCESS;
                }
            }

            $result = $seo->openProject((string) config('office.company.name'), $website);
        } catch (ErpProblem $problem) {
            // Never fails the deploy: the next deploy or a manual run tries again.
            $this->warn('Own SEO project not set: '.$problem->getMessage().'.');

            return self::SUCCESS;
        }

        if (isset($result['refused'])) {
            $this->warn('Own SEO project not opened: '.$result['refused']);

            return self::SUCCESS;
        }

        Setting::write(self::SETTING, (string) $result['id']);
        $this->info(($result['created'] ? 'Opened' : 'Found').' own SEO project '.$result['id'].' for '.$website.'.');

        return self::SUCCESS;
    }
}
