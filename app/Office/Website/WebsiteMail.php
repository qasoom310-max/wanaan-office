<?php

namespace App\Office\Website;

use App\Mail\OfficeMail;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebChange;
use App\Models\WebJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Website emails (owner, 2026-12-03):
 *
 * 1. A change starts waiting: the approvers (Mohmd, marked "approves website changes",
 *    owner or staff) are emailed at once. When nobody is marked, the owners are.
 * 2. Still waiting after a day: the owners who are not approvers are emailed. Otherwise
 *    they get no email about single changes.
 * 3. Thursday evening: the approvers (Mohmd) get the IT Manager's week: every change
 *    that went live, with its before and after pictures, and what still waits. The
 *    owner's own week (same numbers) is folded into the Secretary's Thursday report.
 */
class WebsiteMail
{
    /** A change waiting longer than this goes to the owner. */
    public const OWNER_AFTER_HOURS = 24;

    /** The week's report goes out on Thursday from this hour (Bahrain). */
    public const WEEK_HOUR = 17;

    private const WEEK_SENT = 'website_week_sent';

    public const TZ = 'Asia/Bahrain';

    /** The people marked "approves website changes", owner or staff: they do the checking. */
    public function approvers(): Collection
    {
        return User::where('approves_website', true)->whereNull('disabled_at')->whereNotNull('email')->get();
    }

    /** The owners who watch from above: owners not marked as approvers (all owners when nobody is). */
    public function owners(): Collection
    {
        $owners = User::where('is_owner', true)->whereNull('disabled_at')->whereNotNull('email')->get();
        $watching = $owners->where('approves_website', false)->values();

        return $watching->isEmpty() ? $owners : $watching;
    }

    /** Every change that started waiting and nobody was told about yet: one email. */
    public function alertNew(): int
    {
        $changes = WebChange::with('job')->where('status', 'waiting')->whereNull('alerted_at')->orderBy('id')->get();
        if ($changes->isEmpty()) {
            return 0;
        }
        $to = $this->approvers();
        $to = $to->isEmpty() ? $this->owners() : $to;
        $count = $changes->count();
        $sent = $this->send($to, new OfficeMail(
            $count === 1 ? 'A website change waits for your check' : "{$count} website changes wait for your check",
            ['The IT Manager prepared '.($count === 1 ? 'a change that needs' : 'changes that need').' a person before going live. Open Website work, look at the "Before" picture and the change, then approve it or say why not.'],
            $changes->map(fn (WebChange $c): string => $this->describe($c))->all(),
            'Open Website work',
            route('website'),
        ));
        if ($sent) {
            WebChange::whereKey($changes->pluck('id'))->update(['alerted_at' => now()]);
        }

        return $sent ? $count : 0;
    }

    /** Requests handed to Mohmd that nobody told him about yet: one email with each brief. */
    public function alertHanded(): int
    {
        $jobs = WebJob::where('status', 'mohmd')->whereNull('mohmd_alerted_at')->orderBy('id')->get();
        if ($jobs->isEmpty()) {
            return 0;
        }
        $to = $this->approvers();
        $to = $to->isEmpty() ? $this->owners() : $to;
        $count = $jobs->count();
        $sent = $this->send($to, new OfficeMail(
            $count === 1 ? 'Website work for you' : "{$count} website jobs for you",
            ['The IT Manager handed '.($count === 1 ? 'a job' : 'jobs').' to you: too big for him, or not on his website. Each comes with what to do. When one is finished, press "Done" on Website work; the SEO system checks it again in 14 days.'],
            $jobs->map(fn (WebJob $job): string => '#'.$job->id.' '.$job->title.': '.mb_substr(str_replace("\n", ' ', (string) $job->it_reason), 0, 400))->all(),
            'Open Website work',
            route('website'),
        ));
        if ($sent) {
            WebJob::whereKey($jobs->pluck('id'))->update(['mohmd_alerted_at' => now()]);
        }

        return $sent ? $count : 0;
    }

    /** Changes left waiting more than a day: the owner hears of them, once each. */
    public function alertOwner(): int
    {
        $approvers = $this->approvers();
        if ($approvers->isEmpty()) {
            return 0; // the owner is the approver and was told when it started waiting
        }
        $changes = WebChange::with('job')->where('status', 'waiting')->whereNull('owner_alerted_at')
            ->where('created_at', '<=', now()->subHours(self::OWNER_AFTER_HOURS))->orderBy('id')->get();
        if ($changes->isEmpty()) {
            return 0;
        }
        $names = $approvers->pluck('name')->implode(' or ');
        $count = $changes->count();
        $sent = $this->send($this->owners(), new OfficeMail(
            "{$names} has not checked {$count} website ".($count === 1 ? 'change' : 'changes').' for over a day',
            ['These changes have waited more than '.self::OWNER_AFTER_HOURS." hours for {$names}. You can approve them yourself, or remind {$names}."],
            $changes->map(fn (WebChange $c): string => $this->describe($c).' · waiting '.$this->hours($c->created_at, now()))->all(),
            'Open Website work',
            route('website'),
        ));
        if ($sent) {
            WebChange::whereKey($changes->pluck('id'))->update(['owner_alerted_at' => now()]);
        }

        return $sent ? $count : 0;
    }

    /** Thursday evening, once: the IT Manager's week on the website, to the approvers (Mohmd). */
    public function weekly(?Carbon $now = null): bool
    {
        $local = ($now ?? now())->copy()->timezone(self::TZ);
        if (! $local->isThursday() || $local->hour < self::WEEK_HOUR || Setting::read(self::WEEK_SENT) === $local->toDateString()) {
            return false;
        }
        $report = $this->week($local);
        Setting::write(self::WEEK_SENT, $local->toDateString());
        if ($report === null) {
            return false; // nothing happened and nothing waits: no email
        }
        $to = $this->approvers();
        $to = $to->isEmpty() ? $this->owners() : $to;
        $live = $this->liveThisWeek($local);
        $items = [...$live->map(fn (WebChange $c): string => $this->describe($c)
            .($c->decided_by === null ? ' · made live by the IT Manager himself' : '')
            .($c->before_shot ? "\nBefore: ".route('website.shot', [$c, 'before']) : '')
            .($c->after_shot ? "\nAfter: ".route('website.shot', [$c, 'after']) : ''))->all(), ...$report['items']];

        return $this->send($to, new OfficeMail(
            'Website this week: '.$live->count().' '.($live->count() === 1 ? 'change' : 'changes').' live, '.$report['headline'],
            [...$report['lines'], 'Every change that went live this week, with its pictures. Open a picture to check the page; put back anything that is wrong on Website work.'],
            $items, 'Open Website work', route('website'),
        ));
    }

    /**
     * Changes that went live in the 7 days up to now.
     *
     * @return Collection<int, WebChange>
     */
    public function liveThisWeek(Carbon $now): Collection
    {
        $now = $now->copy()->timezone(config('app.timezone'));

        return WebChange::with('job')->where('status', 'applied')->whereBetween('applied_at', [$now->copy()->subDays(7), $now])->orderBy('applied_at')->get();
    }

    /**
     * The week up to now: per approver, the IT Manager, and what still waits. Null
     * when nothing happened at all.
     *
     * @return array{headline: string, lines: list<string>, items: list<string>}|null
     */
    public function week(Carbon $now): ?array
    {
        $now = $now->copy()->timezone(config('app.timezone')); // compared with stored times
        $from = $now->copy()->subDays(7);
        $before = $from->copy()->subDays(7);
        $decided = WebChange::whereNotNull('decided_by')->whereBetween('decided_at', [$from, $now])->get();
        $earlier = WebChange::whereNotNull('decided_by')->whereBetween('decided_at', [$before, $from])->get();
        $waiting = WebChange::where('status', 'waiting')->orderBy('created_at')->get();
        $auto = WebChange::whereNull('decided_by')->where('kind', '!=', 'draft')->whereBetween('applied_at', [$from, $now])->count();
        $undone = WebChange::where('status', 'undone')->whereBetween('updated_at', [$from, $now])->get();
        $jobs = WebJob::whereBetween('updated_at', [$from, $now])->get();
        $shownToApprove = WebChange::whereNotNull('why_approval')->whereBetween('created_at', [$from, $now])->count();

        if ($decided->isEmpty() && $waiting->isEmpty() && $auto === 0 && $jobs->isEmpty()) {
            return null;
        }

        $items = [];
        $people = $this->approvers()->merge($this->owners())->unique('id');
        $slow = [];
        foreach ($people as $person) {
            $mine = $decided->where('decided_by', $person->id);
            $put = $undone->where('undone_by', $person->id)->count();
            $checker = (bool) $person->approves_website;
            $label = $person->name;
            if ($mine->isEmpty() && $put === 0) {
                if ($checker) {
                    $hadWork = $shownToApprove > 0 || $waiting->isNotEmpty();
                    $items[] = $label.($hadWork ? ': did not check any website change this week.' : ': nothing waited for a check this week.');
                    if ($hadWork) {
                        $slow[] = $person->name;
                    }
                }

                continue;
            }
            $hours = $mine->map(fn (WebChange $c): float => max(0, $c->created_at->diffInMinutes($c->decided_at)) / 60);
            $inDay = $mine->isEmpty() ? 0 : (int) round($hours->filter(fn (float $h): bool => $h <= self::OWNER_AFTER_HOURS)->count() * 100 / $mine->count());
            $avg = $hours->avg();
            $was = $earlier->where('decided_by', $person->id)->map(fn (WebChange $c): float => max(0, $c->created_at->diffInMinutes($c->decided_at)) / 60)->avg();
            $trend = $was === null || $avg === null ? '' : ($avg < $was ? ' (faster than last week: '.$this->fmt($was).')' : ($avg > $was ? ' (slower than last week: '.$this->fmt($was).')' : ''));
            $items[] = "{$label}: approved ".$mine->where('status', '!=', 'rejected')->count().', not approved '.$mine->where('status', 'rejected')->count().', put back '.$put.'.'
                .($mine->isNotEmpty() ? "\nAverage time to decide: ".$this->fmt((float) $avg).$trend.'; slowest: '.$this->fmt((float) $hours->max()).'; decided within a day: '.$inDay.'%.' : '');
            if ($inDay < 100 && $mine->isNotEmpty() && $checker) {
                $slow[] = $person->name;
            }
        }

        if ($waiting->isNotEmpty()) {
            $items[] = 'Still waiting now: '.$waiting->count().'; the oldest for '.$this->hours($waiting->first()->created_at, $now).'.';
        }
        $items[] = 'The IT Manager: '.$jobs->where('status', 'done')->count().' requests finished, '.$jobs->where('status', 'refused')->count().' refused, '
            .$auto.' changes made live by himself, '.$shownToApprove.' changes sent for a check this week.';

        $headline = match (true) {
            $waiting->filter(fn (WebChange $c): bool => $c->created_at->lessThan($now->copy()->subHours(self::OWNER_AFTER_HOURS)))->isNotEmpty() => 'changes have waited over a day',
            $slow !== [] => implode(' and ', array_unique($slow)).' needs a look',
            default => 'all checked in time',
        };

        return ['headline' => $headline, 'lines' => ['The week from '.$from->copy()->timezone(self::TZ)->format('l j M').' to now.'], 'items' => $items];
    }

    private function describe(WebChange $change): string
    {
        $after = (array) $change->after;
        $what = match ($change->kind) {
            'text' => '"'.mb_strimwidth((string) ($after['new'] ?? ''), 0, 120, '…').'"',
            'price' => 'price '.implode(' / ', array_filter([(string) ($after['regular_price'] ?? ''), (string) ($after['sale_price'] ?? '')], 'strlen')),
            'status' => (($after['status'] ?? '') === 'publish' ? 'publish' : 'unpublish'),
            'seo' => 'Google title or description',
            default => WebChange::KINDS[$change->kind] ?? $change->kind,
        };

        return (WebChange::KINDS[$change->kind] ?? $change->kind).($change->wp_title ? ' on "'.$change->wp_title.'"' : '').': '.$what."\nWhy it waits: ".$change->why_approval.'. Request: '.$change->job?->title;
    }

    private function hours(Carbon $from, Carbon $to): string
    {
        return $this->fmt($from->diffInMinutes($to) / 60);
    }

    private function fmt(float $hours): string
    {
        return $hours < 1 ? round($hours * 60).' minutes' : ($hours < 48 ? round($hours, 1).' hours' : round($hours / 24, 1).' days');
    }

    /** @param  Collection<int, User>  $to */
    private function send(Collection $to, OfficeMail $mail): bool
    {
        if ($to->isEmpty()) {
            return false;
        }
        try {
            Mail::to($to->pluck('email')->all())->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::error('Website email not sent', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
