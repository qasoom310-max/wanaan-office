<?php

namespace App\Office\Website;

use App\Jobs\AlertWebsiteApprovers;
use App\Jobs\RunAgent;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\User;
use App\Models\WebChange;
use App\Models\WebJob;
use App\Models\WebPage;
use App\Office\Channels;
use App\Office\Seo\SeoClient;
use App\Office\Spending;
use App\Office\Team;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The website work flow. The office, not the agent, decides what may go live by
 * itself and what waits for a person (the owner's rule of 2026-12-03):
 *
 * - live: page text, Google titles and descriptions, new blog drafts;
 * - waits for Mohmd or the owner: the home page and the shop pages, products and rental
 *   car pages, prices, hiding a page from Google or showing it again,
 *   (also prices, phone numbers and links written in page text), publishing or
 *   unpublishing, and everything past the daily limit.
 *
 * Every change keeps what was there before, so a person can put it back, and a
 * picture of the page before and after it (owner, 2026-12-03), so anyone can see
 * what changed without opening WordPress.
 */
class WebsiteWork
{
    /** Changes that may go live by themselves in 24 hours; the rest wait. */
    public const LIVE_PER_DAY = 25;

    /** Blog drafts the IT Manager may write in 24 hours. */
    public const DRAFTS_PER_DAY = 10;

    /** Extra turns the IT Manager gets on one request while he keeps making progress. */
    public const CARRY_ONS = 4;

    /** The name a website task is taken in when it goes to Mohmd (as the SEO system shows it under "Mine"). */
    public const MOHMD = 'Mohmd (IT)';

    /** The name the IT Manager takes and closes SEO tasks in. */
    public const IT_NAME = 'IT Manager';

    public function __construct(private WordPressClient $wp, private Team $team, private PageShot $shots, private Spending $spending, private SeoClient $seo) {}

    // ── What one request may cost (owner, 2026-12-05) ──

    /** The most the IT Manager may spend on one request (USD) before it goes to Mohmd. */
    public static function jobBudget(): float
    {
        return (float) config('office.website_job_budget', 10);
    }

    /** What the agents have spent on this request so far (USD, estimated from tokens). */
    public function jobCost(WebJob $job): float
    {
        return $this->spending->forChannel($job->channel());
    }

    public function budgetLeft(WebJob $job): float
    {
        return max(0.0, self::jobBudget() - $this->jobCost($job));
    }

    /**
     * Hand a request to Mohmd: too big for the IT Manager, over its budget, or not on his
     * website. The brief says what Mohmd must do; changes already waiting stay for him to
     * approve. Its SEO task is taken in Mohmd's name, with the brief on it.
     */
    public function handToMohmd(WebJob $job, string $brief): bool
    {
        $brief = mb_substr(trim($brief), 0, 3000);
        if ($brief === '' || WebJob::whereKey($job->id)->where('status', 'new')->update(['status' => 'mohmd', 'it_reason' => $brief, 'handed_at' => now(), 'mohmd_alerted_at' => null]) !== 1) {
            return false;
        }
        $job->refresh();
        if ($job->isSeo()) {
            try {
                $this->seo->write('POST', 'tasks/take', ['key' => $job->seo_key, 'by' => self::MOHMD], $job->seo_project);
                $this->seo->write('POST', 'tasks/note', ['key' => $job->seo_key, 'by' => self::IT_NAME, 'text' => mb_substr($brief, 0, 2000)], $job->seo_project);
            } catch (Throwable $e) {
                Log::warning('SEO task not moved to Mohmd', ['job' => $job->id, 'error' => $e->getMessage()]);
            }
        }
        AlertWebsiteApprovers::dispatchAfterResponse();

        return true;
    }

    /** A request from the SEO week is finished: its task is marked done (the SEO system checks it in 14 days). */
    public function closeSeoTask(WebJob $job, string $by = self::IT_NAME): void
    {
        if (! $job->isSeo()) {
            return;
        }
        try {
            $this->seo->write('POST', 'tasks/done', ['key' => $job->seo_key, 'by' => $by], $job->seo_project);
        } catch (Throwable $e) {
            Log::warning('SEO task not closed', ['job' => $job->id, 'error' => $e->getMessage()]);
        }
    }

    /** What the IT Manager did on a request so far, one line per change, for a brief or a carry-on. */
    public function doneSoFar(WebJob $job): string
    {
        return $job->changes()->oldest('id')->get()->map(fn (WebChange $change): string => '- '.$change->kind.' on "'.($change->wp_title ?? '?').'"'
            .($change->wp_link ? ' ('.$change->wp_link.')' : '').': '.$change->status
            .($change->kind === 'seo' ? ' '.json_encode($change->after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''))->implode("\n");
    }

    /** The budget is used: the office hands the request to Mohmd itself, with what is done and what is left. */
    public function overBudget(WebJob $job, string $said = ''): void
    {
        $done = $this->doneSoFar($job);
        $this->handToMohmd($job, 'The IT Manager used this request\'s $'.number_format(self::jobBudget(), 0).' AI budget before finishing, so it is yours.'
            ."\n\nThe request: {$job->title}"
            .($done !== '' ? "\n\nAlready done:\n{$done}" : "\n\nNothing was changed on the website yet.")
            .(trim($said) !== '' ? "\n\nThe IT Manager's last words: ".mb_substr(trim($said), 0, 1200) : ''));
    }

    /**
     * The reason a change must wait for a person, or null when it may go live now.
     *
     * @param  array<string, mixed>  $item  what the plugin says about the page
     * @param  array<string, mixed>  $after
     */
    public function needsApproval(string $kind, array $item, array $after = [], bool $askedFirst = false, ?array $before = null): ?string
    {
        $words = implode(' ', array_map('strval', array_merge(array_values($after), array_values((array) $before))));

        return match (true) {
            $askedFirst => 'The IT Manager asked for a check first',
            $kind === 'price' => 'Prices always wait for a person',
            $kind === 'status' => 'Publishing or unpublishing always waits for a person',
            $kind === 'seo' && array_key_exists('noindex', $after) => 'Hiding a page from Google, or showing it again, always waits for a person',
            $kind !== 'draft' && (! isset($item['id'], $item['type'])) => 'The website did not say what this page is',
            (bool) ($item['front_page'] ?? false) => 'It is on the home page',
            (bool) ($item['shop_page'] ?? false) => 'It is a shop, cart or checkout page',
            ($item['type'] ?? '') === 'product' => 'It is a product',
            ($item['type'] ?? '') === 'rbfw_item' => 'It is a rental car page',
            $kind === 'text' && self::touchesMoneyOrContact($words) => 'It changes a number, price, phone or link',
            $kind !== 'draft' && $this->liveToday() >= self::LIVE_PER_DAY => 'Today\'s limit of '.self::LIVE_PER_DAY.' changes without a check is reached',
            default => null,
        };
    }

    /** Prices, offers, phone numbers and links written in page text are checked by a person. */
    public static function touchesMoneyOrContact(string $text): bool
    {
        return preg_match('/\d|[٠-٩]|\b(bd|bhd|sar|aed|qar|kwd|omr|usd)\b|د\.ب|دينار|ريال|%|href|wa\.me|whatsapp|tel:|mailto:|@/iu', $text) === 1;
    }

    public function liveToday(): int
    {
        return WebChange::whereNull('decided_by')->where('status', 'applied')
            ->where('applied_at', '>=', now()->subDay())->where('kind', '!=', 'draft')->count();
    }

    public function draftsToday(): int
    {
        return WebChange::where('kind', 'draft')->where('created_at', '>=', now()->subDay())->count();
    }

    /**
     * Record a change and either make it now or leave it waiting for a person.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    public function propose(WebJob $job, string $kind, array $item, ?array $before, array $after, bool $askFirst = false): WebChange
    {
        $why = $this->needsApproval($kind, $item, $after, $askFirst, $before);
        $change = WebChange::create([
            'web_job_id' => $job->id,
            'kind' => $kind,
            'wp_id' => isset($item['id']) ? (int) $item['id'] : null,
            'wp_title' => isset($item['title']) ? mb_substr((string) $item['title'], 0, 300) : null,
            'wp_link' => isset($item['link']) ? mb_substr((string) $item['link'], 0, 500) : null,
            'before' => $before,
            'after' => $after,
            'why_approval' => $why,
            'status' => 'waiting',
        ]);
        $this->picture($change, 'before');

        if ($why === null && $this->apply($change)) {
            $this->picture($change, 'after');
        } elseif ($why !== null) {
            // Mohmd (or the owner) hears of it by email once this turn is over.
            AlertWebsiteApprovers::dispatchAfterResponse();
        }

        return $change->refresh();
    }

    /**
     * Make a waiting change on the website. Claimed first, so two presses (or two
     * people) never make it twice. A failure is kept on the change, not thrown.
     */
    public function apply(WebChange $change, ?User $by = null): bool
    {
        if (WebChange::whereKey($change->id)->where('status', 'waiting')->update(['status' => 'applying']) !== 1) {
            return false;
        }
        $change->refresh();

        try {
            $result = $this->send($change->kind, (int) $change->wp_id, (array) $change->after);
        } catch (WebsiteProblem $problem) {
            $change->update([
                'status' => $problem->noAnswer ? 'unknown' : 'failed',
                'decided_at' => $by !== null ? now() : null,
                'error' => $problem->noAnswer ? 'The website did not answer in time: the change may or may not be live. Open the page to check.' : $problem->getMessage(),
                'decided_by' => $by?->id,
            ]);

            return false;
        }
        if (($result['done'] ?? false) !== true) {
            $change->update(['status' => 'failed', 'error' => 'The website did not confirm the change.', 'decided_by' => $by?->id, 'decided_at' => $by !== null ? now() : null]);

            return false;
        }

        $after = (array) $change->after;
        if ($change->kind === 'text' && isset($result['new'])) {
            $after['new'] = (string) $result['new']; // as WordPress saved it, so it can be found again to undo
        }
        if ($change->kind === 'draft' && isset($result['id'])) {
            $after['id'] = (int) $result['id'];
            $change->wp_id = (int) $result['id'];
            $change->wp_link = isset($result['preview']) ? mb_substr((string) $result['preview'], 0, 500) : null;
        }
        // What was really there at the moment of the change (a change may wait days for approval).
        $before = $change->before;
        if (in_array($change->kind, ['seo', 'price'], true) && is_array($result['before'] ?? null)) {
            $before = array_intersect_key($result['before'], (array) $change->after);
        } elseif ($change->kind === 'status' && isset($result['before'])) {
            $before = ['status' => (string) $result['before']];
        }
        $change->fill(['status' => 'applied', 'before' => $before, 'after' => $after, 'applied_at' => now(), 'decided_by' => $by?->id, 'decided_at' => $by !== null ? now() : null, 'error' => null])->save();
        $this->pageChanged($change);

        return true;
    }

    /**
     * Put back what was there before, only if the page still shows this change (so a
     * later edit, by the office or by a person in WordPress, is never overwritten).
     */
    public function undo(WebChange $change, ?User $by = null): bool
    {
        if (! $change->canUndo() || WebChange::whereKey($change->id)->where('status', 'applied')->update(['status' => 'applying']) !== 1) {
            return false;
        }
        $change->refresh();
        $before = (array) $change->before;
        $after = (array) $change->after;

        try {
            if (in_array($change->kind, ['seo', 'price', 'status'], true)) {
                $item = $this->wp->get('item/'.(int) $change->wp_id);
                $now = match ($change->kind) {
                    'seo' => (array) ($item['seo'] ?? []),
                    'price' => (array) ($item['product'] ?? []),
                    default => ['status' => $item['status'] ?? null],
                };
                foreach ($after as $key => $value) {
                    if ((string) ($now[$key] ?? '') !== (string) $value) {
                        throw new WebsiteProblem('it was changed again since, so putting it back would undo the later change. Change it by hand or ask the IT Manager');
                    }
                }
            }
            $reverse = $change->kind === 'text' ? ['old' => (string) ($after['new'] ?? ''), 'new' => (string) ($before['old'] ?? '')] : $before;
            $result = $this->send($change->kind, (int) $change->wp_id, $reverse);
            if (($result['done'] ?? false) !== true) {
                throw new WebsiteProblem('the website did not confirm it');
            }
        } catch (WebsiteProblem $problem) {
            $change->update(['status' => 'applied', 'error' => 'Could not put it back: '.rtrim($problem->getMessage(), '.').'.']);

            return false;
        }
        $change->update(['status' => 'undone', 'error' => null, 'undone_by' => $by?->id]);
        $this->pageChanged($change);

        return true;
    }

    /** The page's shared note no longer matches it: marked so, until the IT Manager notes it again. */
    private function pageChanged(WebChange $change): void
    {
        if ($change->kind !== 'draft' && preg_match('#^https://#i', (string) $change->wp_link) === 1) {
            $page = WebPage::at((string) $change->wp_link);
            $page->fill(['changed_at' => now(), 'title' => $change->wp_title ?? $page->title])->save();
        }
    }

    /**
     * Take the picture of the page before or after the change. A picture that cannot be
     * taken never stops the change: the reason is noted on it instead.
     *
     * @param  'before'|'after'  $which
     */
    public function picture(WebChange $change, string $which): void
    {
        $reason = match (true) {
            $change->kind === 'draft' => 'A draft is not public, so it has no picture.',
            ! $change->canPicture() => 'The page has no public address to picture.',
            ! PageShot::ready() => 'No pictures: the Google PageSpeed key is not set in Settings.',
            default => null,
        };
        // The page was just pictured after an earlier change on it: that is its "before" now.
        if ($reason === null && $which === 'before') {
            $recent = WebChange::where('wp_link', $change->wp_link)->whereKeyNot($change->id)->where('status', 'applied')
                ->whereNotNull('after_shot')->where('updated_at', '>=', now()->subMinutes(10))->latest('updated_at')->value('after_shot');
            if ($recent !== null) {
                $change->update(['before_shot' => $recent]);

                return;
            }
        }
        if ($reason === null) {
            try {
                $change->update([$which.'_shot' => $path = $this->shots->take((string) $change->wp_link)]);
                if ($which === 'after') {
                    $this->shots->keepForPage((string) $change->wp_link, $path, $change->wp_title);
                }

                return;
            } catch (WebsiteProblem $problem) {
                $reason = 'No '.$which.' picture: '.$problem->getMessage().'.';
            }
        }
        $notes = array_filter([$change->shot_note, $reason]);
        $change->update(['shot_note' => mb_substr(implode(' ', array_unique($notes)), 0, 500)]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $kind, int $id, array $data): array
    {
        return match ($kind) {
            'text' => $this->wp->post("item/{$id}/text", ['old' => (string) ($data['old'] ?? ''), 'new' => (string) ($data['new'] ?? '')]),
            'seo' => $this->wp->post("item/{$id}/seo", array_intersect_key($data, array_flip(['title', 'description', 'focus', 'noindex']))),
            'status' => $this->wp->post("item/{$id}/status", ['status' => (string) ($data['status'] ?? '')]),
            'price' => $this->wp->post("item/{$id}/price", array_intersect_key($data, array_flip(['regular_price', 'sale_price']))),
            'draft' => $this->wp->post('draft', array_intersect_key($data, array_flip(['title', 'content', 'excerpt', 'lang']))),
            default => throw new WebsiteProblem('unknown kind of change'),
        };
    }

    /** Waiting changes of a request that will not go ahead are closed, never left to be approved. */
    public function cancelWaiting(WebJob $job, string $reason): void
    {
        $job->changes()->where('status', 'waiting')->update(['status' => 'rejected', 'reject_reason' => $reason]);
    }

    /**
     * After a person decided a waiting change: a change that could not be made goes
     * back to the IT Manager; otherwise the request closes when nothing waits any more.
     */
    public function settle(WebJob $job, WebChange $decided, ?User $by = null): void
    {
        $job->refresh();
        // A request with Mohmd or the owner stays with them: they see the change failed on the page.
        if (in_array($decided->fresh()->status, ['failed', 'unknown'], true) && in_array($job->status, ['new', 'waiting'], true)) {
            $job->update(['status' => 'new', 'finished_at' => null]);
            $this->toIt($job, 'The approved change'.($decided->wp_title ? ' on "'.$decided->wp_title.'"' : '').' could not be made: '.$decided->fresh()->error."\n\nRead the page again and do it again, or finish the request saying what was left out.", $by);

            return;
        }
        if ($job->status === 'waiting' && ! $job->changes()->whereIn('status', ['waiting', 'applying'])->exists()) {
            $job->update(['status' => 'done', 'finished_at' => now()]);
            $this->closeSeoTask($job);
        }
    }

    // ── Who works next ──

    /**
     * A message in the request's discussion, then the IT Manager works on it. When he
     * is already working on this request, the message is only saved: no second run.
     */
    public function toIt(WebJob $job, string $body, ?User $from = null, bool $queued = false): void
    {
        $this->post($job, $body, $from, 'it', $queued);
    }

    /** The IT Manager's reason goes to the agent who asked, who rethinks the request. */
    public function toRequester(WebJob $job, string $body): void
    {
        if ($job->agent !== null && $this->team->exists($job->agent)) {
            $this->post($job, $body, null, $job->agent);
        }
    }

    /**
     * @param  bool  $queued  only line the turn up; the office timer starts it (office:tick),
     *                        so a batch of requests (the SEO week) runs one after the other
     *                        instead of all inside the command that filed them
     */
    private function post(WebJob $job, string $body, ?User $from, string $agent, bool $queued = false): void
    {
        $message = Message::create(['channel' => $job->channel(), 'owner_id' => null, 'user_id' => $from?->id, 'body' => $body]);

        $busy = AgentRun::where('channel', $job->channel())->where('agent', $agent)
            ->whereIn('status', [AgentRun::WAITING, AgentRun::WORKING])->exists();
        if ($busy) {
            return;
        }

        if ($queued) {
            AgentRun::create([
                'agent' => $agent, 'channel' => $job->channel(), 'owner_id' => null, 'message_id' => $message->id,
                'status' => AgentRun::WAITING, 'step' => 'Waiting for their turn', 'heartbeat_at' => now(),
            ]);

            return;
        }

        RunAgent::dispatchAfterResponse(AgentRun::create([
            'agent' => $agent,
            'channel' => $job->channel(),
            'owner_id' => null,
            'message_id' => $message->id,
            'status' => AgentRun::WORKING,
            'step' => 'Reading the request',
            'heartbeat_at' => now(),
        ]));
    }

    /** The first message of a new job, written by whoever asked (labelled as them). */
    public function start(WebJob $job, bool $queued = false): void
    {
        $from = match (true) {
            $job->isSeo() => 'Website request from the SEO system (Monday SEO week), filed for the Marketing Manager',
            $job->agent !== null && $this->team->exists($job->agent) => 'Website request from '.$this->team->label($job->agent).' (an agent)',
            default => 'Website request',
        };
        $this->toIt($job, "{$from}.\n\nRequest: {$job->title}\n\nDetails: {$job->details}".($job->page ? "\n\nPage: {$job->page}" : ''), $job->user, $queued);
    }

    /**
     * After the IT Manager's turn on a request. A big request does not fit in one turn:
     * while he keeps changing the website he carries on in a new turn (up to CARRY_ONS
     * times), with what is already done in front of him. If he stopped without doing
     * anything, refusing it or handing it on, the owner sees it instead of it waiting
     * forever.
     */
    public function afterItRun(AgentRun $run, string $said): void
    {
        if ($run->agent !== 'it' || ($jobId = Channels::webJobId($run->channel)) === null) {
            return;
        }
        $job = WebJob::find($jobId);
        if ($job === null || $job->status !== 'new') {
            return;
        }

        // The request's budget is used: Mohmd takes over, no more turns.
        if ($this->budgetLeft($job) <= 0) {
            $this->overBudget($job, $said);

            return;
        }

        $madeProgress = $run->created_at !== null && $job->changes()->where('created_at', '>=', $run->created_at)->exists();
        if ($madeProgress && $job->carry_ons < self::CARRY_ONS
            && WebJob::whereKey($job->id)->where('status', 'new')->where('carry_ons', $job->carry_ons)->update(['carry_ons' => $job->carry_ons + 1]) === 1) {
            $done = $this->doneSoFar($job);
            $this->toIt($job, 'Carry on with this request (turn '.($job->carry_ons + 2).'). Already done on it, do not repeat it:'."\n".$done
                ."\n\nDo what is left, then finish with website_finish. If something cannot be done, say so in website_finish.");

            return;
        }

        $this->cancelWaiting($job, 'The IT Manager stopped before finishing the request.');
        $job->update(['status' => 'owner', 'it_reason' => 'The IT Manager stopped without finishing. He said: '.mb_substr(trim($said), 0, 2000)]);
    }

    /** Times a stopped request is handed back to the IT Manager before a person must look. */
    public const RETRIES = 2;

    /**
     * Requests the IT Manager stopped in the middle of (a cut connection, a timeout) go
     * back to him by themselves, a few times, instead of waiting on the owner's desk.
     * Returns how many were handed back.
     */
    public function retryStopped(): int
    {
        $retried = 0;
        WebJob::where('status', 'owner')->where('it_reason', 'like', 'The IT Manager stopped without finishing%')
            ->where('retries', '<', self::RETRIES)->where('updated_at', '<', now()->subMinutes(15))
            ->orderBy('id')->get()
            ->each(function (WebJob $job) use (&$retried): void {
                $job->update(['status' => 'new', 'it_reason' => null, 'retries' => $job->retries + 1]);
                $this->toIt($job, 'Automatic: you stopped before finishing this request. Carry on from where you stopped: do it, refuse it with a reason, or say what blocks you.');
                $retried++;
            });

        // Requests still "with the IT Manager" but nobody is working on them (his turn was cut off).
        WebJob::where('status', 'new')->where('retries', '<', self::RETRIES)->where('updated_at', '<', now()->subMinutes(30))
            ->orderBy('id')->get()
            ->reject(fn (WebJob $job): bool => AgentRun::where('channel', $job->channel())->whereIn('status', [AgentRun::WAITING, AgentRun::WORKING])->exists())
            ->each(function (WebJob $job) use (&$retried): void {
                $job->update(['retries' => $job->retries + 1]);
                $this->toIt($job, 'Automatic: this request is still open and nobody is working on it. Do it, refuse it with a reason, or say what blocks you.');
                $retried++;
            });

        return $retried;
    }

    /** The people who may approve or put back website changes: the owner and those the owner chose. */
    public static function mayApprove(User $user): bool
    {
        return $user->isOwner() || (bool) $user->approves_website;
    }
}
