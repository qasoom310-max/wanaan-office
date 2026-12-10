<?php

namespace App\Console\Commands;

use App\Office\Website\PageShot;
use App\Office\Website\WebsiteProblem;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Takes one picture of a public page to prove website pictures work, reports its size
 * and removes it again. Prints no key.
 */
#[Signature('office:picture-check {url? : the page to picture (default: the office\'s website home page)}')]
#[Description('Check that website pictures (Google PageSpeed) work')]
class PictureCheck extends Command
{
    public function handle(PageShot $shots): int
    {
        if (! PageShot::ready()) {
            $this->error('No Google PageSpeed key in the office.');

            return self::FAILURE;
        }
        $started = microtime(true);
        try {
            $path = $shots->take((string) ($this->argument('url') ?? rtrim((string) config('office.company.website_url'), '/').'/'), 'mobile', 'web-shots/checks');
        } catch (WebsiteProblem $problem) {
            $this->error('No picture: '.$problem->getMessage().'.');

            return self::FAILURE;
        }
        $raw = (string) Storage::disk('local')->get($path);
        $size = @getimagesizefromstring($raw);
        $readable = @imagecreatefromstring($raw) !== false;
        Storage::disk('local')->delete($path);

        $this->info(sprintf('Picture OK: %s, %dx%d pixels, %d KB, %.0f seconds; the office can %s it for the IT Manager.',
            pathinfo($path, PATHINFO_EXTENSION), $size[0] ?? 0, $size[1] ?? 0, intdiv(strlen($raw), 1024), microtime(true) - $started, $readable ? 'open' : 'NOT open'));

        return self::SUCCESS;
    }
}
