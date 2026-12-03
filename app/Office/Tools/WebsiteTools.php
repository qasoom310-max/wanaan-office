<?php

namespace App\Office\Tools;

use App\Models\WebChange;
use App\Models\WebJob;
use App\Office\Team;
use App\Office\Website\WebsiteProblem;
use App\Office\Website\WebsiteWork;
use App\Office\Website\WordPressClient;
use Closure;

/**
 * The website (wanaan-bh.com) as tools. The IT Manager reads it anywhere, and changes
 * it only while working on a website request, so every change belongs to a request
 * and shows on the Website work page. Everyone may ask for website work.
 */
class WebsiteTools
{
    /** Open requests one agent may have at once. */
    public const OPEN_PER_AGENT = 5;

    /** The most text one page read returns, so a long page does not flood the answer. */
    private const READ_LIMIT = 30000;

    public function __construct(private WordPressClient $wp, private WebsiteWork $work, private Team $team) {}

    /** @return list<AgentTool> */
    public function reading(): array
    {
        return [
            new AgentTool('wp_find', 'Find pages, blog posts and products on wanaan-bh.com by words, by id or by their address. Gives id, type, title, status, language, address, and whether it is the home page or built with Elementor.',
                ['type' => 'object', 'properties' => [
                    'q' => ['type' => 'string', 'description' => 'Words, an id, or a full address (https://…).'],
                    'type' => ['type' => 'string', 'enum' => ['page', 'post', 'product'], 'description' => 'Only this kind; leave out for all.'],
                ], 'required' => ['q']],
                fn (array $in): string => 'Searching the website',
                fn (array $in): string => $this->safely(fn (): array => $this->wp->get('find', array_filter(['q' => (string) ($in['q'] ?? ''), 'type' => $in['type'] ?? null])))),
            new AgentTool('wp_read', 'Read one page, post or product: its texts as they are stored (copy from here exactly when you change text), its Google title and description (Rank Math), its translations (other language versions) and, for a product, its price.',
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                fn (array $in): string => 'Reading a page of the website',
                function (array $in): string {
                    $text = $this->safely(fn (): array => $this->wp->get('item/'.(int) ($in['id'] ?? 0)));

                    return mb_strlen($text) > self::READ_LIMIT ? mb_substr($text, 0, self::READ_LIMIT).'… (cut: the page is long)' : $text;
                }),
        ];
    }

    /**
     * Changing the website, for the IT Manager working on one request.
     *
     * @return list<AgentTool>
     */
    public function changing(WebJob $job): array
    {
        $askFirst = ['type' => 'boolean', 'description' => 'True to have Mohmd or the owner check it before it goes live, when you are not sure.'];

        return [
            new AgentTool('wp_change_text', 'Replace one exact piece of text on a page, post or product (Elementor pages too). Copy "old" exactly from wp_read; it must appear only once on that page, so give a longer piece if needed. Each language is its own page: change the other language with its own id. Home page and products wait for a person\'s check; other pages go live at once.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'old' => ['type' => 'string', 'description' => 'The exact text now on the page.'],
                    'new' => ['type' => 'string', 'description' => 'The text to put instead (simple HTML allowed where the old text had it).'],
                    'ask_first' => $askFirst,
                ], 'required' => ['id', 'old', 'new']],
                fn (): string => 'Changing text on the website',
                fn (array $in): string => $this->change($job, 'text', (int) ($in['id'] ?? 0), fn (array $item): array => [
                    ['old' => (string) ($in['old'] ?? '')], ['old' => (string) ($in['old'] ?? ''), 'new' => (string) ($in['new'] ?? '')],
                ], (bool) ($in['ask_first'] ?? false), function (array $item) use ($in): ?string {
                    $old = (string) ($in['old'] ?? '');
                    if ($old === '' || $old === (string) ($in['new'] ?? '')) {
                        return 'Give the exact old text and a different new text.';
                    }
                    // The website checks the text is there exactly once, without changing anything.
                    try {
                        $this->wp->post('item/'.(int) $item['id'].'/text', ['old' => $old, 'new' => (string) ($in['new'] ?? ''), 'check_only' => true]);
                    } catch (WebsiteProblem $problem) {
                        return $problem->getMessage();
                    }

                    return null;
                })),
            new AgentTool('wp_set_seo', 'Set the Google title, description and focus keyword (Rank Math) of a page, post or product. Give only what changes; an empty text removes it. Follow the SEO system\'s keywords for that page. The home page and products wait for a check.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'title' => ['type' => 'string', 'description' => 'About 50–60 characters.'],
                    'description' => ['type' => 'string', 'description' => 'About 140–160 characters.'],
                    'focus' => ['type' => 'string', 'description' => 'The main keyword.'],
                    'ask_first' => $askFirst,
                ], 'required' => ['id']],
                fn (): string => 'Setting a Google title and description',
                fn (array $in): string => $this->change($job, 'seo', (int) ($in['id'] ?? 0), function (array $item) use ($in): array {
                    $after = array_intersect_key($in, array_flip(['title', 'description', 'focus']));
                    $before = array_intersect_key((array) ($item['seo'] ?? []), $after);

                    return [$before, array_map('strval', $after)];
                }, (bool) ($in['ask_first'] ?? false), fn (): ?string => array_intersect_key($in, array_flip(['title', 'description', 'focus'])) === [] ? 'Give a title, description or focus keyword.' : null)),
            new AgentTool('wp_new_draft', 'Write a new blog post as a DRAFT (never public by itself). To publish it later use wp_publish, which waits for a person. Use the Marketing Manager\'s or Content Writer\'s text; give its language (en or ar).',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'content' => ['type' => 'string', 'description' => 'The post in simple HTML: <h2>, <p>, <ul>, <a>.'],
                    'excerpt' => ['type' => 'string'],
                    'lang' => ['type' => 'string', 'enum' => ['en', 'ar']],
                ], 'required' => ['title', 'content']],
                fn (): string => 'Writing a blog draft on the website',
                function (array $in) use ($job): string {
                    if (($stop = $this->stopped($job)) !== null) {
                        return $stop;
                    }
                    if ($this->work->draftsToday() >= WebsiteWork::DRAFTS_PER_DAY) {
                        return 'Not done: '.WebsiteWork::DRAFTS_PER_DAY.' blog drafts were already written in the last 24 hours. Finish the request and say so.';
                    }
                    $after = array_map('strval', array_intersect_key($in, array_flip(['title', 'content', 'excerpt', 'lang'])));
                    $change = $this->work->propose($job, 'draft', ['title' => $after['title'] ?? '', 'type' => 'post'], null, $after);

                    return $this->outcome($change);
                }),
            new AgentTool('wp_publish', 'Publish a page or post, or take it back to draft. Always waits for Mohmd or the owner to approve.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'status' => ['type' => 'string', 'enum' => ['publish', 'draft']],
                ], 'required' => ['id', 'status']],
                fn (): string => 'Asking to publish on the website',
                fn (array $in): string => $this->change($job, 'status', (int) ($in['id'] ?? 0),
                    fn (array $item): array => [['status' => (string) ($item['status'] ?? 'draft')], ['status' => (string) ($in['status'] ?? '')]])),
            new AgentTool('wp_set_price', 'Change a simple product\'s normal or sale price. Always waits for Mohmd or the owner. Only when the request says the new price; never decide a price yourself.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'regular_price' => ['type' => 'string'],
                    'sale_price' => ['type' => 'string', 'description' => 'Empty text removes the sale price.'],
                ], 'required' => ['id']],
                fn (): string => 'Asking to change a price',
                fn (array $in): string => $this->change($job, 'price', (int) ($in['id'] ?? 0), function (array $item) use ($in): array {
                    $after = array_map('strval', array_intersect_key($in, array_flip(['regular_price', 'sale_price'])));

                    return [array_intersect_key((array) ($item['product'] ?? []), $after), $after];
                }, false, fn (array $item): ?string => ($item['type'] ?? '') !== 'product' ? 'That is not a product.' : null)),
            new AgentTool('website_refuse', 'Refuse this request because it does not make sense as asked: it would hurt the site, contradict the SEO system or a fact, is unclear, or is not website work. Give a clear reason and what would work instead; the one who asked then changes it or drops it. Do not refuse just because it is work.',
                ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'description' => 'Why, and what would make it acceptable.']], 'required' => ['reason']],
                fn (): string => 'Refusing the request with a reason',
                function (array $in) use ($job): string {
                    $job->refresh();
                    $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 2000);
                    if ($job->status !== 'new') {
                        return 'Not refused: this request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
                    }
                    if ($reason === '') {
                        return 'Not refused: give the reason.';
                    }
                    if ($job->changes()->where('status', 'applied')->exists()) {
                        return 'Not refused: you already changed the website for it. Finish it with website_finish and say what you left out and why.';
                    }
                    $refusals = $job->refusals + 1;
                    $toOwner = $refusals >= WebJob::MAX_REFUSALS;
                    $this->work->cancelWaiting($job, 'The IT Manager refused the request.');
                    $job->update(['status' => $toOwner ? 'owner' : 'refused', 'it_reason' => $reason, 'refusals' => $refusals, 'owner_note' => null]);
                    if ($toOwner) {
                        return 'Refused '.$refusals.' times: it now goes to the owner, who decides.';
                    }
                    $this->work->toRequester($job, "The IT Manager refused this request.\n\nWhy: {$reason}\n\n"
                        .'Rethink it. If a changed request would make sense, change it with office_change_website_request. If you agree it is not needed, drop it with office_drop_website_request.');

                    return 'Refused. The one who asked has your reason and will change it or drop it.';
                }),
            new AgentTool('website_finish', 'Finish this request: say in a few lines what you changed (or why nothing needed changing). Changes waiting for a check keep the request open until a person decides.',
                ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary']],
                fn (): string => 'Finishing the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'new') {
                        return 'This request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
                    }
                    $waiting = $job->changes()->where('status', 'waiting')->count();
                    $failed = $job->changes()->whereIn('status', ['failed', 'unknown'])->count();
                    if ($failed > 0 && trim((string) ($in['summary'] ?? '')) !== '' && ! str_contains(mb_strtolower((string) $in['summary']), 'fail')) {
                        $in['summary'] .= "\n({$failed} change(s) could not be made.)";
                    }
                    $job->update(['result' => mb_substr(trim((string) ($in['summary'] ?? '')), 0, 3000), 'status' => $waiting > 0 ? 'waiting' : 'done', 'finished_at' => $waiting > 0 ? null : now()]);

                    return $waiting > 0 ? "Finished; {$waiting} change(s) wait for Mohmd or the owner." : 'Finished and marked done.';
                }),
            new AgentTool('website_to_owner', 'Hand this request to the owner when only the owner can decide it (money, prices not given, a rule, something risky). Say what the owner must decide.',
                ['type' => 'object', 'properties' => ['question' => ['type' => 'string']], 'required' => ['question']],
                fn (): string => 'Handing the request to the owner',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'new') {
                        return 'This request is no longer with you.';
                    }
                    $this->work->cancelWaiting($job, 'Handed to the owner.');
                    $job->update(['status' => 'owner', 'it_reason' => mb_substr(trim((string) ($in['question'] ?? '')), 0, 2000), 'owner_note' => null]);

                    return 'Handed to the owner; it shows under "Needs the owner" on the Website work page.';
                }),
        ];
    }

    /**
     * For every agent: ask for website work, and see their own requests.
     *
     * @return list<AgentTool>
     */
    public function asking(string $agent): array
    {
        return [
            new AgentTool('office_request_website', 'Ask the IT Manager for work on the website wanaan-bh.com: change text, fix a mistake, set a Google title and description, put a blog draft up, publish something, change a price. Be exact: which page, what now, what instead, and why. He does it or refuses with a reason.',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string', 'description' => 'The work, in a short line.'],
                    'details' => ['type' => 'string', 'description' => 'Exactly what to change, and why.'],
                    'page' => ['type' => 'string', 'description' => 'The page address, if you know it.'],
                ], 'required' => ['title', 'details']],
                fn (): string => 'Asking IT for website work',
                function (array $in) use ($agent): string {
                    $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 200);
                    $details = mb_substr(trim((string) ($in['details'] ?? '')), 0, 4000);
                    if ($title === '' || $details === '') {
                        return 'Not asked: give a title and the details.';
                    }
                    if (WebJob::where('agent', $agent)->whereIn('status', ['new', 'refused', 'owner', 'waiting'])->count() >= self::OPEN_PER_AGENT) {
                        return 'Not asked: you already have '.self::OPEN_PER_AGENT.' website requests open. Wait for them first (office_website_requests).';
                    }
                    if (WebJob::where('agent', $agent)->where('title', $title)->whereIn('status', ['new', 'refused', 'owner', 'waiting'])->exists()) {
                        return 'Not asked: you already have this request open.';
                    }
                    $job = WebJob::create(['agent' => $agent, 'title' => $title, 'details' => $details, 'page' => mb_substr(trim((string) ($in['page'] ?? '')), 0, 500) ?: null]);
                    $this->work->start($job);

                    return 'Sent to the IT Manager as website request #'.$job->id.'. He does it or refuses it with a reason.';
                }),
            new AgentTool('office_website_requests', 'Your website requests to the IT Manager and where each one is.',
                ['type' => 'object', 'properties' => new \stdClass],
                fn (): string => 'Checking my website requests',
                fn (): string => $this->json(WebJob::where('agent', $agent)->latest('id')->limit(20)->get()->map(fn (WebJob $job): array => [
                    'id' => $job->id, 'title' => $job->title, 'status' => WebJob::STATUSES[$job->status] ?? $job->status,
                    'it_reason' => $job->it_reason, 'result' => $job->result,
                ])->all())),
        ];
    }

    /**
     * For the agent who asked, in the request's discussion after a refusal.
     *
     * @return list<AgentTool>
     */
    public function rethinking(WebJob $job): array
    {
        return [
            new AgentTool('office_change_website_request', 'Change your refused website request so it makes sense, taking the IT Manager\'s reason into account. It goes back to him.',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'details' => ['type' => 'string', 'description' => 'The changed request in full.'],
                ], 'required' => ['details']],
                fn (): string => 'Changing the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'refused') {
                        return 'Not changed: it is not waiting for you to rethink it.';
                    }
                    $details = mb_substr(trim((string) ($in['details'] ?? '')), 0, 4000);
                    if ($details === '') {
                        return 'Not changed: give the changed request.';
                    }
                    $job->update(['status' => 'new', 'details' => $details, 'title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 200) ?: $job->title]);
                    $this->work->toIt($job, "The request was changed after your refusal.\n\nRequest: {$job->title}\n\nDetails: {$details}");

                    return 'Changed and sent back to the IT Manager.';
                }),
            new AgentTool('office_drop_website_request', 'Drop your refused website request: you agree it is not needed.',
                ['type' => 'object', 'properties' => ['why' => ['type' => 'string']]],
                fn (): string => 'Dropping the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'refused') {
                        return 'Not dropped: it is not waiting for you.';
                    }
                    $job->update(['status' => 'dropped', 'finished_at' => now(), 'result' => mb_substr(trim((string) ($in['why'] ?? 'Dropped after the refusal.')), 0, 1000)]);

                    return 'Dropped.';
                }),
        ];
    }

    /**
     * Read the page, check, then propose the change (live or waiting, the office decides).
     *
     * @param  Closure(array<string, mixed>): array{0: array<string, mixed>|null, 1: array<string, mixed>}  $values  [before, after]
     * @param  (Closure(array<string, mixed>): ?string)|null  $check  a reason to stop, or null
     */
    private function change(WebJob $job, string $kind, int $id, Closure $values, bool $askFirst = false, ?Closure $check = null): string
    {
        if (($stop = $this->stopped($job)) !== null) {
            return $stop;
        }
        try {
            $item = $this->wp->get('item/'.$id);
        } catch (WebsiteProblem $problem) {
            return 'Not done: '.$problem->getMessage().'.';
        }
        if ($check !== null && ($problem = $check($item)) !== null) {
            return 'Not done: '.$problem;
        }
        [$before, $after] = $values($item);
        $change = $this->work->propose($job, $kind, $item, $before, $after, $askFirst);

        return $this->outcome($change);
    }

    private function stopped(WebJob $job): ?string
    {
        $job->refresh();

        return $job->status === 'new' ? null : 'Not done: this request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
    }

    private function outcome(WebChange $change): string
    {
        return match ($change->status) {
            'applied' => 'Done, live now'.($change->wp_link ? ' ('.$change->wp_link.')' : '').'. Check it reads well; it can be put back from the Website work page.',
            'waiting' => 'Prepared; it waits for Mohmd or the owner to approve ('.$change->why_approval.').',
            default => 'Not done: '.($change->error ?? 'the website refused it').'.',
        };
    }

    /** @param  Closure(): array<mixed>  $read */
    private function safely(Closure $read): string
    {
        try {
            return $this->json($read());
        } catch (WebsiteProblem $problem) {
            return 'Could not read the website: '.$problem->getMessage().'.';
        }
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
