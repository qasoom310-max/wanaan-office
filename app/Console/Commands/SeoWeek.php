<?php

namespace App\Console\Commands;

use App\Jobs\RunAgent;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\User;
use App\Models\WebJob;
use App\Models\WebPage;
use App\Office\Channels;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use App\Office\Website\WebsiteWork;
use App\Office\Website\WordPressClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Monday morning: the SEO recommendations become this week's work without anyone chatting.
 *
 * 1. Website tasks (fixing pages, links, headings, speed) go to the IT Manager as website
 *    requests, each with everything he needs (owner, 2026-12-05). He does the small ones;
 *    big ones (over the request's budget, or beyond his tools) he hands to Mohmd with a
 *    brief. Tasks for a website he cannot change go straight to Mohmd. At most WEEKLY a week.
 * 2. The Marketing Manager takes the writing tasks, reads the owner's answers, turns them into
 *    planned pieces, writes on each what it will do, and ends with a short list for the owner.
 *    The request is a message in its private chat, so the owner sees it asked and answered.
 *
 * A finished request marks its task done; the SEO system checks it again 14 days later.
 */
#[Signature('office:seo-week {--skip-agent : Only file the website tasks}')]
#[Description('Monday: website SEO tasks to the IT Manager (big ones on to Mohmd), writing tasks to the Marketing Manager, a short list for the owner')]
class SeoWeek extends Command
{
    public const PUBLISHER = WebsiteWork::MOHMD;

    /** Website tasks filed in one week, most important first; the rest wait for next Monday. */
    public const WEEKLY = 10;

    public function handle(SeoClient $seo, Team $team, Channels $channels, WordPressClient $wp, WebsiteWork $work): int
    {
        if (! $seo->isConnected() || $seo->writeProjects() === []) {
            $this->warn('The SEO system is not connected with a key that may write; nothing to do.');

            return self::SUCCESS;
        }

        // Run twice in one week (by hand, or a late timer): only what is left of the week's room.
        $room = max(0, self::WEEKLY - WebJob::whereNotNull('seo_key')->where('created_at', '>=', now()->subDays(6))->count());
        foreach ($seo->writeProjects() as $project) {
            try {
                $filed = $this->fileWebsiteTasks($seo, $wp, $work, $project, $room);
                $room -= $filed['it'] + $filed['mohmd'];
                $this->line("Project {$project}: {$filed['it']} website tasks to the IT Manager, {$filed['mohmd']} straight to ".self::PUBLISHER.'.');
            } catch (Throwable $e) {
                $this->warn("Project {$project}: could not file website tasks ({$e->getMessage()}).");
            }
        }

        if ($this->option('skip-agent')) {
            return self::SUCCESS;
        }

        $owner = User::where('is_owner', true)->orderBy('id')->first();
        if ($owner === null || ! $team->exists('mkt')) {
            $this->warn('No owner or no Marketing Manager; the writing tasks wait for the next chat.');

            return self::SUCCESS;
        }

        $channel = $channels->privateWith('mkt');
        $message = Message::create([
            'channel' => $channel,
            'owner_id' => $owner->id,
            'body' => "Monday SEO work. For each website you may write in:\n"
                ."1. Read seo_recommendations. For every task meant for the writer: if it has a question, read the owner's answer (task.reply) first and follow it; if there is no answer yet, do not guess, list the question for the owner.\n"
                ."2. With an answer (or no question): seo_task take, then seo_task work for writing items (writes_as set), then seo_task note saying in one line what you will do because of the answer.\n"
                ."3. Never mark a website task done and never publish: the IT Manager and Mohmd do those (the office already filed this week's website tasks with the IT Manager in your name; do not file them again).\n"
                ."4. Reply here with a short list for the owner, at most 8 lines: questions waiting for your answer (with the recommendation's title), what is waiting on the IT Manager or Mohmd and since when, and anything the SEO system confirmed fixed or reopened as not fixed this week.",
        ]);
        $run = AgentRun::create(['agent' => 'mkt', 'channel' => $channel, 'owner_id' => $owner->id, 'message_id' => $message->id, 'status' => AgentRun::WAITING, 'step' => 'Waiting for their turn', 'heartbeat_at' => now()]);

        app()->call([new RunAgent($run), 'handle']);
        $this->info('Marketing Manager: '.$run->fresh()?->status);

        return self::SUCCESS;
    }

    /**
     * Open website tasks nobody has taken become requests to the IT Manager (owner,
     * 2026-12-05), most important first, at most WEEKLY a week. Each request carries
     * everything he needs, so he does not spend on looking for it: the pages, what the
     * SEO system found, Google's numbers for those pages, their current Google titles
     * and the team's notes on them. Tasks for a website he cannot change go straight to
     * Mohmd. The turns are only lined up; the office timer runs them one by one.
     *
     * @return array{it: int, mohmd: int}
     */
    private function fileWebsiteTasks(SeoClient $seo, WordPressClient $wp, WebsiteWork $work, int $project, int $room): array
    {
        $filed = ['it' => 0, 'mohmd' => 0];
        $site = collect($seo->get('projects')['data'] ?? [])->firstWhere('id', $project)['website'] ?? null;
        $his = $wp->isConnected() && self::sameSite((string) $site, (string) $wp->siteUrl());
        $google = null;
        $titles = null;

        foreach ($seo->get('projects/'.$project.'/recommendations')['data'] ?? [] as $item) {
            if ($room <= $filed['it'] + $filed['mohmd']) {
                break;
            }
            $status = $item['task']['status'] ?? null;
            $key = (string) ($item['key'] ?? '');
            if ($key === '' || ($item['for'] ?? null) !== 'website' || in_array($status, ['taken', 'done'], true)
                || WebJob::where('seo_project', $project)->where('seo_key', $key)->whereIn('status', WebJob::OPEN)->exists()) {
                continue;
            }

            if ($his) {
                $google ??= $this->googleByPage($seo, $project);
                $titles ??= $this->titlesByPage($wp);
            }
            $job = WebJob::create([
                'agent' => 'mkt',
                'title' => mb_substr('SEO: '.(string) ($item['title'] ?? $key), 0, 200),
                'details' => $this->brief($item, (string) $site, $google ?? [], $titles ?? []),
                'page' => self::firstAddress((array) ($item['items'] ?? [])),
                'seo_key' => $key,
                'seo_project' => $project,
            ]);

            if (! $his) {
                $work->handToMohmd($job, "This is for {$site}, which the IT Manager cannot change, so it comes straight to you.\n\n".$job->details);
                $filed['mohmd']++;

                continue;
            }
            $seo->write('POST', 'tasks/take', ['key' => $key, 'by' => WebsiteWork::IT_NAME], $project);
            $work->start($job, queued: true);
            $filed['it']++;
        }

        return $filed;
    }

    /**
     * Everything the IT Manager needs to act on one recommendation, in plain lines.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>  $google
     * @param  array<string, array<string, mixed>>  $titles
     */
    private function brief(array $item, string $site, array $google, array $titles): string
    {
        $lines = [
            'Website: '.($site !== '' ? $site : 'unknown'),
            'What the SEO system found: '.($item['title'] ?? '?'),
            'Why it matters: '.($item['why'] ?? '?'),
            'Expected effort: '.(($item['effort'] ?? '') !== '' ? $item['effort'] : 'not given').' · importance '.($item['importance'] ?? '?').'/100 · '.($item['count'] ?? 0).' case(s)',
        ];
        if (($item['task']['status'] ?? null) === 'not_fixed') {
            $lines[] = 'NOTE: this was marked done before, and the SEO system found it is still not fixed.';
        }
        if (($item['task']['reply'] ?? null) !== null) {
            $lines[] = 'The owner\'s answer on it: '.$item['task']['reply'];
        }
        $cases = array_slice(array_filter((array) ($item['items'] ?? []), 'is_string'), 0, 20);
        if ($cases !== []) {
            $lines[] = '';
            $lines[] = 'The cases (up to 20), with what we already know about each page:';
            foreach ($cases as $case) {
                $line = '- '.$case;
                $url = preg_match('~https://\S+~', $case, $m) === 1 ? WebPage::key(rtrim($m[0], '.,);')) : null;
                if ($url !== null) {
                    if (isset($titles[$url])) {
                        $t = $titles[$url];
                        $line .= "\n  WordPress id {$t['id']} ({$t['type']}, {$t['lang']}); Google title now: ".(($t['seo_title'] ?? '') !== '' ? '"'.$t['seo_title'].'"' : 'none set').'; description: '.(($t['has_description'] ?? false) ? 'set' : 'none').(($t['noindex'] ?? false) ? '; hidden from Google' : '');
                    }
                    if (isset($google[$url])) {
                        $g = $google[$url];
                        $line .= "\n  Google, last 28 days: ".($g['clicks'] ?? 0).' clicks, shown '.($g['impressions'] ?? 0).' times, position '.($g['position'] ?? '?');
                    }
                    $note = WebPage::where('url', $url)->whereNotNull('description')->first();
                    if ($note !== null && $note->noteIsCurrent()) {
                        $line .= "\n  Team note (current, no need to look again): ".mb_substr(str_replace("\n", ' ', (string) $note->description), 0, 300);
                    }
                }
                $lines[] = $line;
            }
        }
        $lines[] = '';
        $lines[] = 'Do it if it is small and your tools can do it; otherwise hand it to Mohmd with website_to_mohmd right away, with a brief he can follow.';

        return mb_substr(implode("\n", $lines), 0, 4000);
    }

    /** @return array<string, array<string, mixed>> Google's numbers per page address. */
    private function googleByPage(SeoClient $seo, int $project): array
    {
        try {
            $rows = $seo->get('projects/'.$project.'/google', ['limit' => 500])['data'] ?? [];
        } catch (Throwable) {
            return [];
        }

        return collect($rows)->filter(fn ($row): bool => is_array($row) && isset($row['url']))
            ->mapWithKeys(fn (array $row): array => [WebPage::key(rawurldecode((string) $row['url'])) => $row])->all();
    }

    /** @return array<string, array<string, mixed>> The live Google title of every page, by address. */
    private function titlesByPage(WordPressClient $wp): array
    {
        $rows = [];
        try {
            $offset = 0;
            for ($pages = 0; $offset !== null && $pages < 10; $pages++) {
                $answer = $wp->get('titles', ['offset' => $offset, 'limit' => 200]);
                array_push($rows, ...array_values((array) ($answer['rows'] ?? [])));
                $offset = isset($answer['next_offset']) ? (int) $answer['next_offset'] : null;
            }
        } catch (Throwable) {
            return [];
        }

        return collect($rows)->filter(fn ($row): bool => is_array($row) && isset($row['link']))
            ->mapWithKeys(fn (array $row): array => [WebPage::key(rawurldecode((string) $row['link'])) => $row])->all();
    }

    /** @param  array<mixed>  $lines */
    private static function firstAddress(array $lines): ?string
    {
        foreach ($lines as $line) {
            if (is_string($line) && preg_match('~https://\S+~', $line, $m) === 1) {
                return mb_substr(rtrim($m[0], '.,);'), 0, 500);
            }
        }

        return null;
    }

    private static function sameSite(string $a, string $b): bool
    {
        $host = fn (string $url): string => preg_replace('/^www\./', '', strtolower((string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST)));

        return $a !== '' && $b !== '' && $host($a) === $host($b);
    }
}
