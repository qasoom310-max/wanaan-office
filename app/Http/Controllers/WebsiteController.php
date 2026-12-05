<?php

namespace App\Http\Controllers;

use App\Jobs\PictureWebChange;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\WebChange;
use App\Models\WebJob;
use App\Office\Team;
use App\Office\Website\WebsiteWork;
use App\Office\Website\WordPressClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Website work: what the team asked the IT Manager for, what he changed, what waits
 * for a check, and what he refused and why. Anyone signed in may ask; the owner and
 * the people the owner chose approve and put back changes; only the owner overrules.
 */
class WebsiteController extends Controller
{
    public function index(Request $request, Team $team, WordPressClient $wp, WebsiteWork $work): View
    {
        $user = $request->user();
        $this->onlyOwnerAndApprovers($request);
        $jobs = WebJob::with(['user', 'changes'])->orderByDesc('id')->limit(200)->get();
        $talk = Message::with('user')->whereIn('channel', $jobs->map->channel())->whereNull('owner_id')->orderBy('id')->get()->groupBy('channel');

        return view('website.index', [
            'team' => $team,
            'connected' => $wp->isConnected(),
            'site' => $wp->siteUrl(),
            'mayApprove' => WebsiteWork::mayApprove($user),
            'waiting' => WebChange::with('job')->where('status', 'waiting')->orderBy('id')->get(),
            'sections' => [
                'owner' => $jobs->where('status', 'owner')->values(),
                'mohmd' => $jobs->where('status', 'mohmd')->values(),
                'refused' => $jobs->where('status', 'refused')->values(),
                'new' => $jobs->where('status', 'new')->values(),
                'waiting' => $jobs->where('status', 'waiting')->values(),
                'done' => $jobs->whereIn('status', ['done', 'dropped'])->take(40)->values(),
            ],
            'talk' => $talk,
            'liveToday' => $work->liveToday(),
            'seoWeek' => $this->seoWeek(),
        ]);
    }

    /** A person asks for website work. */
    public function store(Request $request, WebsiteWork $work): RedirectResponse
    {
        $this->onlyOwnerAndApprovers($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'details' => ['required', 'string', 'max:4000'],
            'page' => ['nullable', 'url:https,http', 'max:500'],
        ]);
        $job = WebJob::create(['user_id' => $request->user()->id, 'title' => trim($data['title']), 'details' => trim($data['details']), 'page' => $data['page'] ?? null]);
        $work->start($job);

        return redirect()->route('website')->with('status', 'Sent to the IT Manager. He does it or tells you why not, here.');
    }

    /** A comment in a request's discussion; the IT Manager answers. */
    public function reply(Request $request, WebJob $job, WebsiteWork $work): RedirectResponse
    {
        $this->mayTalk($request, $job);
        $body = trim($request->validate(['body' => ['required', 'string', 'max:4000']])['body']);
        $user = $request->user();
        // An answer to the IT Manager's question brings the request back to him; after
        // three refusals only the owner (or an approver) can.
        $reopens = $job->status === 'owner' && (WebsiteWork::mayApprove($user) || $job->refusals < WebJob::MAX_REFUSALS);
        if ($reopens) {
            // Sent back by a person: he gets a fresh set of turns for it.
            $job->update(['status' => 'new', 'carry_ons' => 0]);
            $job->refresh();
        }
        if ($job->status !== 'new') {
            // Writing to the IT Manager about a closed request does not reopen it.
            Message::create(['channel' => $job->channel(), 'owner_id' => null, 'user_id' => $request->user()->id, 'body' => $body]);

            return back()->with('status', 'Comment saved.');
        }
        $work->toIt($job, $body, $request->user());

        return back()->with('status', 'Sent. The IT Manager answers here.');
    }

    /** The person who asked changes a refused request; it goes back to the IT Manager. */
    public function change(Request $request, WebJob $job, WebsiteWork $work): RedirectResponse
    {
        $this->onlyOwnerAndApprovers($request);
        abort_unless($job->user_id === $request->user()->id || $request->user()->isOwner(), 403);
        if ($job->status !== 'refused') {
            return back()->withErrors(['job' => 'This request is not waiting to be changed.']);
        }
        $details = trim($request->validate(['details' => ['required', 'string', 'max:4000']])['details']);
        $job->update(['status' => 'new', 'details' => $details]);
        $work->toIt($job, "The request was changed after your refusal.\n\nRequest: {$job->title}\n\nDetails: {$details}", $request->user());

        return back()->with('status', 'Changed and sent back to the IT Manager.');
    }

    public function drop(Request $request, WebJob $job, WebsiteWork $work): RedirectResponse
    {
        $this->onlyOwnerAndApprovers($request);
        abort_unless($job->user_id === $request->user()->id || $request->user()->isOwner(), 403);
        if (! in_array($job->status, ['refused', 'owner'], true)) {
            return back()->withErrors(['job' => 'Only a refused request can be dropped.']);
        }
        $work->cancelWaiting($job, 'The request was dropped.');
        $job->update(['status' => 'dropped', 'finished_at' => now()]);

        return back()->with('status', 'Dropped.');
    }

    /**
     * This week's SEO tasks in one line each, for the box at the top of the page (owner,
     * 2026-12-05: "I will not read all of this"): where each one is, its page, and the
     * pictures of its last live change.
     *
     * @return list<array{job: WebJob, state: string, icon: string, label: string, change: ?WebChange}>
     */
    private function seoWeek(): array
    {
        $jobs = WebJob::with('changes')->whereNotNull('seo_key')->where('created_at', '>=', now()->subDays(7))->orderBy('id')->get();
        $working = AgentRun::whereIn('channel', $jobs->map->channel())->where('status', AgentRun::WORKING)->pluck('channel')->all();

        return $jobs->map(function (WebJob $job) use ($working): array {
            [$state, $icon, $label] = match (true) {
                $job->status === 'done' => ['done', '✅', 'Done'],
                $job->status === 'dropped' => ['done', '➖', 'Not needed'],
                $job->status === 'mohmd' => ['mohmd', '👷', 'With Mohmd'],
                $job->status === 'waiting' => ['check', '👀', 'Waiting for a check'],
                in_array($job->status, ['owner', 'refused'], true) => ['you', '❗', 'Needs you'],
                in_array($job->channel(), $working, true) => ['working', '⏳', 'Working now'],
                default => ['waiting', '🕒', 'Waiting its turn'],
            };
            $change = $job->changes->where('status', 'applied')->sortByDesc('id')->first() ?? $job->changes->sortByDesc('id')->first();

            return ['job' => $job, 'state' => $state, 'icon' => $icon, 'label' => $label, 'change' => $change];
        })->all();
    }

    /** Mohmd (or the owner) finished a request handed to him; its SEO task is marked done. */
    public function finished(Request $request, WebJob $job, WebsiteWork $work): RedirectResponse
    {
        $this->onlyOwnerAndApprovers($request);
        $note = trim((string) ($request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? ''));
        if (WebJob::whereKey($job->id)->where('status', 'mohmd')->update(['status' => 'done', 'finished_at' => now(), 'result' => mb_substr('Done by '.$request->user()->name.($note !== '' ? ': '.$note : '.'), 0, 3000)]) !== 1) {
            return back()->withErrors(['job' => 'This request is not with Mohmd.']);
        }
        $work->closeSeoTask($job->refresh(), WebsiteWork::MOHMD);

        return back()->with('status', 'Marked done. The SEO system checks it again in 14 days.');
    }

    /** The owner overrules a refusal (or decides a request handed to him): the IT Manager does it. */
    public function overrule(Request $request, WebJob $job, WebsiteWork $work): RedirectResponse
    {
        if (! in_array($job->status, ['refused', 'owner'], true)) {
            return back()->withErrors(['job' => 'This request is not refused or waiting for you.']);
        }
        $note = trim($request->validate(['note' => ['required', 'string', 'max:2000']])['note']);
        $job->update(['status' => 'new', 'owner_note' => $note]);
        $work->toIt($job, "The owner decided: {$note}\n\nDo the request accordingly.", $request->user());

        return back()->with('status', 'The IT Manager is doing it as you said.');
    }

    public function approve(Request $request, WebChange $change, WebsiteWork $work): RedirectResponse
    {
        abort_unless(WebsiteWork::mayApprove($request->user()), 403);
        if ($change->status !== 'waiting' || ! in_array($change->job->status, ['new', 'waiting'], true)) {
            return back()->withErrors(['change' => 'This change was already decided, or its request is closed.']);
        }
        $ok = $work->apply($change, $request->user());
        $change->refresh();
        if (! $ok && $change->status === 'applying') {
            return back()->withErrors(['change' => 'Someone else is approving this change right now.']);
        }
        $work->settle($change->job, $change, $request->user());
        if ($ok && $change->canPicture()) {
            PictureWebChange::dispatchAfterResponse($change->id);
        }

        return $ok ? back()->with('status', 'Approved: it is live now. The "after" picture follows in a minute.') : back()->withErrors(['change' => 'Not made: '.$change->error.' The IT Manager has been told.']);
    }

    /** A picture of the page before or after a change, for the people who see this page. */
    public function shot(Request $request, WebChange $change, string $which): StreamedResponse
    {
        abort_unless(WebsiteWork::mayApprove($request->user()), 403);
        $path = $which === 'before' ? $change->before_shot : $change->after_shot;
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function reject(Request $request, WebChange $change, WebsiteWork $work): RedirectResponse
    {
        abort_unless(WebsiteWork::mayApprove($request->user()), 403);
        if ($change->status !== 'waiting') {
            return back()->withErrors(['change' => 'This change was already decided.']);
        }
        $reason = trim($request->validate(['reason' => ['required', 'string', 'max:2000']])['reason']);
        if (WebChange::whereKey($change->id)->where('status', 'waiting')->update(['status' => 'rejected', 'reject_reason' => $reason, 'decided_by' => $request->user()->id, 'decided_at' => now()]) !== 1) {
            return back()->withErrors(['change' => 'This change was already decided.']);
        }
        $change->refresh();
        $job = $change->job;
        if (in_array($job->status, ['waiting', 'new'], true)) {
            // Back to the IT Manager, with the reason, to do it differently or explain
            // (if he is still working on it, he reads it on his next turn).
            $job->update(['status' => 'new', 'finished_at' => null]);
            $work->toIt($job, $request->user()->name.' did not approve the change'.($change->wp_title ? ' on "'.$change->wp_title.'"' : '').".\n\nWhy: {$reason}\n\nDo it differently, or finish the request saying what was left out.", $request->user());
        }

        return back()->with('status', 'Not approved. The IT Manager has your reason.');
    }

    public function undo(Request $request, WebChange $change, WebsiteWork $work): RedirectResponse
    {
        abort_unless(WebsiteWork::mayApprove($request->user()), 403);
        if (! $change->canUndo()) {
            return back()->withErrors(['change' => 'This change cannot be put back.']);
        }

        return $work->undo($change, $request->user())
            ? back()->with('status', 'Put back as it was.')
            : back()->withErrors(['change' => (string) $change->fresh()->error]);
    }

    /** The WordPress plugin, zipped, to upload under Plugins → Add New → Upload. */
    public function plugin(): Response
    {
        $dir = base_path('wp-plugin/wanaan-office-it');
        $path = tempnam(sys_get_temp_dir(), 'wp');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach (glob($dir.'/*.php') ?: [] as $file) {
            $zip->addFile($file, 'wanaan-office-it/'.basename($file));
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return response($bytes, 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="wanaan-office-it.zip"']);
    }

    private function mayTalk(Request $request, WebJob $job): void
    {
        $this->onlyOwnerAndApprovers($request);
    }

    /** For now (owner, 2026-12-03) only the owner and the approvers (Mohmd) see website work. */
    private function onlyOwnerAndApprovers(Request $request): void
    {
        abort_unless(WebsiteWork::mayApprove($request->user()), 403);
    }
}
