<?php

namespace App\Console\Commands;

use App\Jobs\RunAgent;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\User;
use App\Office\Channels;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Monday morning: the SEO recommendations become this week's work without anyone chatting.
 *
 * 1. Website tasks (fixing pages, links, headings, speed) go to Mohmd, the person who
 *    publishes: taken in his name in the SEO system, so they show under "Mine" when he signs in.
 * 2. The Marketing Manager takes the writing tasks, reads the owner's answers, turns them into
 *    planned pieces, writes on each what it will do, and ends with a short list for the owner.
 *    The request is a message in its private chat, so the owner sees it asked and answered.
 *
 * The SEO system checks finished tasks by itself 14 days later; nothing here closes a task.
 */
#[Signature('office:seo-week {--skip-agent : Only hand the website tasks to Mohmd}')]
#[Description('Monday: website SEO tasks to Mohmd, writing tasks to the Marketing Manager, a short list for the owner')]
class SeoWeek extends Command
{
    public const PUBLISHER = 'Mohmd (IT)';

    public function handle(SeoClient $seo, Team $team, Channels $channels): int
    {
        if (! $seo->isConnected() || $seo->writeProjects() === []) {
            $this->warn('The SEO system is not connected with a key that may write; nothing to do.');

            return self::SUCCESS;
        }

        foreach ($seo->writeProjects() as $project) {
            try {
                $handed = $this->handWebsiteTasks($seo, $project);
                $this->line("Project {$project}: {$handed} website tasks handed to ".self::PUBLISHER.'.');
            } catch (Throwable $e) {
                $this->warn("Project {$project}: could not hand website tasks ({$e->getMessage()}).");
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
                .'3. Never mark a website task done and never publish: '.self::PUBLISHER." does those.\n"
                ."4. Reply here with a short list for the owner, at most 8 lines: questions waiting for your answer (with the recommendation's title), what is waiting on ".self::PUBLISHER.' and since when, and anything the SEO system confirmed fixed or reopened as not fixed this week.',
        ]);
        $run = AgentRun::create(['agent' => 'mkt', 'channel' => $channel, 'owner_id' => $owner->id, 'message_id' => $message->id, 'status' => AgentRun::WAITING, 'step' => 'Waiting for their turn', 'heartbeat_at' => now()]);

        app()->call([new RunAgent($run), 'handle']);
        $this->info('Marketing Manager: '.$run->fresh()?->status);

        return self::SUCCESS;
    }

    /** Open website tasks nobody has taken: taken in the publisher's name. */
    private function handWebsiteTasks(SeoClient $seo, int $project): int
    {
        $handed = 0;
        foreach ($seo->get('projects/'.$project.'/recommendations')['data'] ?? [] as $item) {
            $status = $item['task']['status'] ?? null;
            if (($item['for'] ?? null) !== 'website' || in_array($status, ['taken', 'done'], true)) {
                continue;
            }
            $seo->write('POST', 'tasks/take', ['key' => $item['key'], 'by' => self::PUBLISHER], $project);
            $handed++;
        }

        return $handed;
    }
}
