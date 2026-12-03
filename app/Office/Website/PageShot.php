<?php

namespace App\Office\Website;

use App\Models\Setting;
use App\Models\WebPage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pictures of public pages, as a visitor sees them, taken by Google (PageSpeed
 * Insights opens the page in a real Chrome and returns a full-page screenshot).
 * Stored on the private disk; people see them on the Website work page and the
 * IT Manager reads them as pictures to check his own work.
 */
class PageShot
{
    public const KEY = 'google_pagespeed_key';

    private const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** Tall pages are cut into pieces this high for the agent (wider pieces are shrunk by Claude). */
    private const SLICE_HEIGHT = 1500;

    /** The most pieces of one page the agent gets back, top first. */
    private const MAX_SLICES = 6;

    public static function ready(): bool
    {
        return (string) Setting::read(self::KEY) !== '';
    }

    /**
     * Take a picture of a public page and keep it. Returns the stored path.
     *
     * @param  'mobile'|'desktop'  $device
     * @param  string  $folder  'web-shots' for pictures kept with a change; looks are cleared after a few days
     *
     * @throws WebsiteProblem when the picture cannot be taken
     */
    public function take(string $url, string $device = 'mobile', string $folder = 'web-shots'): string
    {
        $key = (string) Setting::read(self::KEY);
        if ($key === '') {
            throw new WebsiteProblem('pictures are not set up: the office has no Google PageSpeed key yet');
        }
        if (preg_match('#^https://#i', $url) !== 1) {
            throw new WebsiteProblem('only public https pages can be pictured');
        }

        // A fresh address each time, so neither Google nor the site's cache shows an old copy.
        $fresh = $url.(str_contains($url, '?') ? '&' : '?').'office_check='.now()->timestamp.Str::lower(Str::random(4));

        try {
            $response = Http::timeout(75)->get(self::ENDPOINT, [
                'url' => $fresh,
                'strategy' => $device === 'desktop' ? 'desktop' : 'mobile',
                'category' => 'performance',
                'key' => $key,
            ]);
        } catch (ConnectionException) {
            throw new WebsiteProblem('Google did not answer in time');
        }

        if (! $response->successful()) {
            $reason = (string) ($response->json('error.message') ?? '');
            throw new WebsiteProblem(match (true) {
                $response->status() === 429 => 'Google\'s daily picture limit is reached; try again later',
                in_array($response->status(), [400, 403], true) && str_contains(strtolower($reason), 'key') => 'Google refused the PageSpeed key',
                $response->status() >= 500 || str_contains($reason, 'FAILED_DOCUMENT_REQUEST') || str_contains($reason, 'ERRORED_DOCUMENT_REQUEST') => 'Google could not open the page (is it public?)',
                default => 'Google could not take the picture ('.$response->status().')',
            });
        }

        // The whole page (WebP) when this server can open WebP, else the first screen (JPEG).
        $full = (string) $response->json('lighthouseResult.fullPageScreenshot.screenshot.data', '');
        $first = (string) $response->json('lighthouseResult.audits.final-screenshot.details.data', '');
        $data = $full !== '' && (! str_starts_with($full, 'data:image/webp') || (imagetypes() & IMG_WEBP)) ? $full : ($first !== '' ? $first : $full);
        if (preg_match('#^data:image/(webp|jpeg|png);base64,(.+)$#s', $data, $m) !== 1 || ($raw = base64_decode($m[2], true)) === false) {
            throw new WebsiteProblem('Google returned no picture of the page');
        }

        $path = $folder.'/'.now()->format('Y/m').'/'.Str::random(32).'.'.($m[1] === 'jpeg' ? 'jpg' : $m[1]);
        Storage::disk('local')->put($path, $raw);

        return $path;
    }

    /**
     * Make this the page's latest picture in the shared library. The page's previous
     * library-only picture is removed; pictures kept with a change are never removed.
     */
    public function keepForPage(string $url, string $path, ?string $title = null): WebPage
    {
        $page = WebPage::at($url);
        $old = $page->shot;
        $page->fill(['shot' => $path, 'shot_at' => now(), 'title' => $title ?? $page->title])->save();
        if ($old !== null && $old !== $path && str_starts_with($old, 'web-shots/pages/')) {
            Storage::disk('local')->delete($old);
        }

        return $page;
    }

    /**
     * A stored picture as content blocks the agent can look at: the page cut into
     * pieces, top first, as JPEG. A long page is shown in parts: the top pieces, or the
     * bottom ones.
     *
     * @param  'top'|'bottom'  $part
     * @return list<array<string, mixed>>
     */
    public function forAgent(string $path, string $label, string $part = 'top'): array
    {
        $raw = Storage::disk('local')->get($path);
        $image = $raw !== null ? @imagecreatefromstring($raw) : false;
        if ($image === false) {
            return [['type' => 'text', 'text' => $label.': the picture could not be opened.']];
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $pieces = max(1, (int) ceil($height / self::SLICE_HEIGHT));
        $shown = min($pieces, self::MAX_SLICES);
        $first = $part === 'bottom' ? $pieces - $shown : 0;
        $left = $pieces - $shown;
        $where = match (true) {
            $pieces === 1 => '',
            $left === 0 => " (the whole page in {$pieces} pieces, top first)",
            $part === 'bottom' => ' (the BOTTOM of the page: pieces '.($first + 1)."–{$pieces} of {$pieces}; the top {$left} are left out, wp_look with part top shows them)",
            default => " (the TOP of the page: pieces 1–{$shown} of {$pieces}; the bottom {$left} are left out, wp_look with part bottom shows them)",
        };
        if ($height >= 16383) {
            $where .= ' Google stops pictures at this height, so the very end of this long page may be missing; the computer view (device desktop) is shorter.';
        }
        $blocks = [['type' => 'text', 'text' => $label.$where.':']];

        for ($i = $first; $i < $first + $shown; $i++) {
            $top = $i * self::SLICE_HEIGHT;
            $h = min(self::SLICE_HEIGHT, $height - $top);
            $piece = imagecreatetruecolor($width, $h);
            imagecopy($piece, $image, 0, 0, 0, $top, $width, $h);
            ob_start();
            imagejpeg($piece, null, 80);
            $jpeg = (string) ob_get_clean();
            imagedestroy($piece);
            $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]];
        }
        imagedestroy($image);

        return $blocks;
    }
}
