<?php

namespace Tests\Feature;

use App\Console\Commands\SeoWeek;
use App\Jobs\RunAgent;
use App\Mail\OfficeMail;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebChange;
use App\Models\WebJob;
use App\Models\WebPage;
use App\Office\AgentModel;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use App\Office\Tools\AgentTool;
use App\Office\Tools\WebsiteTools;
use App\Office\Website\PageShot;
use App\Office\Website\WebsiteWork;
use App\Office\Website\WordPressClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

class WebsiteWorkTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    /** @var array<int, array<string, mixed>> Pages on the fake website. */
    private array $pages = [];

    private bool $admin = false;

    /** @var list<string> Pages Google was asked to picture. */
    private array $pictured = [];

    private int $pageHeight = 2000;

    /** @var array<string, mixed>|null What WordPress answers to every change when it breaks. */
    private ?array $broken = null;

    /** @var array<int, list<array<string, mixed>>> The SEO system's recommendations, per project. */
    private array $seoRecommendations = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);

        Setting::write(WordPressClient::URL, 'https://www.site.test');
        Setting::write(WordPressClient::USER, 'office-it');
        Setting::write(WordPressClient::PASSWORD, 'abcd efgh');

        $this->pages = [
            10 => ['id' => 10, 'type' => 'page', 'title' => 'Airport transfer', 'link' => 'https://www.site.test/airport/', 'front_page' => false, 'status' => 'publish', 'texts' => ['Book your airport ride today'], 'seo' => ['title' => 'Old title', 'description' => '', 'focus' => '', 'noindex' => false]],
            40 => ['id' => 40, 'type' => 'rbfw_item', 'title' => 'Toyota Crown', 'link' => 'https://www.site.test/rent/toyota-crown/', 'front_page' => false, 'status' => 'publish', 'texts' => [], 'seo' => ['title' => '', 'description' => '', 'focus' => '', 'noindex' => false]],
            50 => ['id' => 50, 'type' => 'page', 'title' => 'demo', 'link' => 'https://www.site.test/demo-2/', 'front_page' => false, 'status' => 'publish', 'texts' => [], 'seo' => ['title' => '', 'description' => '', 'focus' => '', 'noindex' => true]],
            1 => ['id' => 1, 'type' => 'page', 'title' => 'Home', 'link' => 'https://www.site.test/', 'front_page' => true, 'status' => 'publish', 'texts' => ['Welcome to Wanaan'], 'seo' => []],
            30 => ['id' => 30, 'type' => 'product', 'title' => 'Car', 'link' => 'https://www.site.test/car/', 'front_page' => false, 'status' => 'publish', 'texts' => [], 'product' => ['regular_price' => '20', 'sale_price' => '']],
        ];

        Http::fake(function (Request $request) {
            // The SEO system: project 1 is this website, project 2 another one.
            if (str_starts_with($request->url(), 'https://seo.test/')) {
                $path = (string) parse_url($request->url(), PHP_URL_PATH);

                return match (true) {
                    str_ends_with($path, '/projects') => Http::response(['data' => [['id' => 1, 'website' => 'https://site.test'], ['id' => 2, 'website' => 'https://bahrainhands.test']]]),
                    preg_match('~/projects/(\d+)/recommendations$~', $path, $p) === 1 => Http::response(['data' => $this->seoRecommendations[(int) $p[1]] ?? []]),
                    str_ends_with($path, '/google') => Http::response(['data' => [['url' => 'https://www.site.test/airport/', 'clicks' => 4, 'impressions' => 900, 'position' => 11.2]]]),
                    str_contains($path, '/tasks/') => Http::response(['status' => 'taken']),
                    default => Http::response([], 404),
                };
            }
            if (str_contains($request->url(), 'pagespeedonline')) {
                $this->pictured[] = (string) $request->data()['url'];

                return Http::response(['lighthouseResult' => ['fullPageScreenshot' => ['screenshot' => ['data' => 'data:image/png;base64,'.base64_encode($this->png())]]]]);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (! preg_match('~^/wp-json/wanaan-office/v1/(.*)$~', (string) $path, $m)) {
                return Http::response([], 404);
            }
            if (preg_match('~^item/(\d+)$~', $m[1], $id)) {
                return isset($this->pages[(int) $id[1]]) ? Http::response($this->pages[(int) $id[1]]) : Http::response(['code' => 'not_found', 'message' => 'No page'], 404);
            }
            if ($this->broken !== null && $request->method() === 'POST') {
                return Http::response($this->broken, 500);
            }
            if (preg_match('~^item/(\d+)/text$~', $m[1])) {
                $data = $request->data();
                $found = str_contains(implode("\n", array_merge(...array_map(fn ($p) => $p['texts'], $this->pages))), (string) $data['old']);
                if ($found && empty($data['check_only'])) {
                    foreach ($this->pages as $id => $page) {
                        $this->pages[$id]['texts'] = array_map(fn ($t) => str_replace((string) $data['old'], (string) $data['new'], $t), $page['texts']);
                    }
                }

                return $found ? Http::response(['done' => empty($data['check_only']), 'ok' => true, 'new' => $data['new'] ?? null]) : Http::response(['code' => 'not_found', 'message' => 'That exact text is not on this page.'], 409);
            }
            if (preg_match('~^item/(\d+)/seo$~', $m[1], $id)) {
                $before = $this->pages[(int) $id[1]]['seo'];
                $this->pages[(int) $id[1]]['seo'] = array_merge($before, $request->data());

                return Http::response(['done' => true, 'before' => $before]);
            }
            if (preg_match('~^(item/\d+/(price|status)|draft)$~', $m[1])) {
                return Http::response(['done' => true, 'id' => 99, 'preview' => 'https://www.site.test/?p=99']);
            }
            if ($m[1] === 'titles') {
                // Two at a time, so the office has to page through them.
                $offset = (int) ($request->data()['offset'] ?? 0);
                $all = array_values(array_map(fn (array $p): array => ['id' => $p['id'], 'type' => $p['type'], 'name' => $p['title'], 'link' => $p['link'], 'lang' => 'en', 'seo_title' => (string) ($p['seo']['title'] ?? ''), 'has_description' => false, 'noindex' => (bool) ($p['seo']['noindex'] ?? false)], $this->pages));

                return Http::response(['rows' => array_slice($all, $offset, 2), 'total' => count($all), 'next_offset' => $offset + 2 < count($all) ? $offset + 2 : null]);
            }
            if ($m[1] === 'status') {
                return Http::response(['can' => ['manage_options' => $this->admin, 'edit_others_pages' => true, 'edit_products' => true], 'has' => ['elementor' => true, 'rank_math' => true]]);
            }

            return Http::response([], 404);
        });
    }

    /** A tall page picture: two pieces for the agent. */
    private function png(): string
    {
        $image = imagecreatetruecolor(400, $this->pageHeight);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function tool(string $agent, string $name, ?string $channel = null): AgentTool
    {
        $tool = collect(app(Team::class)->toolsFor($agent, $channel))->firstWhere('name', $name);
        $this->assertNotNull($tool, "{$agent} has no {$name} in ".($channel ?? 'its chat'));

        return $tool;
    }

    private function sentTo(string $path): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $path) && $request->method() === 'POST' && empty($request->data()['check_only']))->count();
    }

    public function test_an_agent_asks_the_it_manager_does_it_live_and_finishes(): void
    {
        $this->model->useTools = [
            ['wp_change_text', ['id' => 10, 'old' => 'Book your airport ride today', 'new' => 'Book your airport transfer today']],
            ['website_finish', ['summary' => 'Changed the heading on the airport page.']],
        ];
        $this->model->answer = 'Done: the airport page heading is changed.';

        $result = ($this->tool('mkt', 'office_request_website')->run)(['title' => 'Airport heading', 'details' => 'Use the word transfer, it is our keyword.', 'page' => 'https://www.site.test/airport/']);
        $this->app->terminate();
        $this->assertStringContainsString('Sent to the IT Manager', $result);

        $job = WebJob::sole();
        $this->assertSame('done', $job->status);
        $this->assertSame('Changed the heading on the airport page.', $job->result);
        $change = WebChange::sole();
        $this->assertSame('applied', $change->status);
        $this->assertSame(['old' => 'Book your airport ride today'], $change->before);
        $this->assertSame(1, $this->sentTo('item/10/text'));
        $this->assertSame('it', AgentRun::sole()->agent);
        $this->assertTrue(Message::where('channel', 'web:'.$job->id)->where('agent', 'it')->exists());
        $this->assertStringContainsString('Judge the request first', $this->model->lastInstructions);
    }

    public function test_home_page_products_prices_and_publishing_wait_for_a_person_who_may_approve(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Home and price', 'details' => 'x']);
        $channel = $job->channel();

        $this->assertStringContainsString('waits for Mohmd', ($this->tool('it', 'wp_change_text', $channel)->run)(['id' => 1, 'old' => 'Welcome to Wanaan', 'new' => 'Welcome to Wanaan Bahrain']));
        $this->assertStringContainsString('waits for Mohmd', ($this->tool('it', 'wp_set_price', $channel)->run)(['id' => 30, 'regular_price' => '25']));
        $this->assertStringContainsString('waits for Mohmd', ($this->tool('it', 'wp_publish', $channel)->run)(['id' => 10, 'status' => 'draft']));
        $this->assertSame(0, $this->sentTo('item/1/text') + $this->sentTo('item/30/price') + $this->sentTo('item/10/status'));
        $this->assertSame(['regular_price' => '20'], WebChange::where('kind', 'price')->sole()->before);

        ($this->tool('it', 'website_finish', $channel)->run)(['summary' => 'Prepared three changes.']);
        $this->assertSame('waiting', $job->fresh()->status);

        $staff = User::factory()->create();
        $mohmd = User::factory()->create(['approves_website' => true]);
        $owner = User::factory()->owner()->create();
        $text = WebChange::where('kind', 'text')->sole();

        $this->actingAs($staff)->post(route('website.approve', $text))->assertForbidden();
        $this->actingAs($mohmd)->post(route('website.approve', $text))->assertSessionHas('status');
        $this->assertSame('applied', $text->fresh()->status);
        $this->assertSame($mohmd->id, $text->fresh()->decided_by);
        $this->assertSame(1, $this->sentTo('item/1/text'));

        $this->actingAs($owner)->post(route('website.approve', WebChange::where('kind', 'price')->sole()));
        $this->assertSame('waiting', $job->fresh()->status);
        $this->actingAs($owner)->get(route('website'))->assertOk()->assertSee('Waiting for a check')->assertSee('Publishing or unpublishing always waits for a person');

        // Not approving sends it back to the IT Manager with the reason.
        $this->model->answer = 'Understood, I leave the page published.';
        $this->actingAs($mohmd)->post(route('website.reject', WebChange::where('kind', 'status')->sole()), ['reason' => 'That page brings bookings.']);
        $this->assertSame('rejected', WebChange::where('kind', 'status')->sole()->status);
        $this->assertTrue(Message::where('channel', $channel)->where('body', 'like', '%That page brings bookings.%')->exists());
        // He answered but neither finished nor refused it: the owner sees it, it never hangs.
        $this->assertSame('owner', $job->fresh()->status);
        $this->assertStringContainsString('stopped without finishing', $job->fresh()->it_reason);

        // A second press on a decided change does nothing.
        $this->actingAs($mohmd)->post(route('website.approve', $text))->assertSessionHasErrors('change');
        $this->assertSame(1, $this->sentTo('item/1/text'));
    }

    public function test_the_it_manager_refuses_with_a_reason_the_agent_rethinks_and_after_three_refusals_the_owner_decides(): void
    {
        $job = WebJob::create(['agent' => 'limo', 'title' => 'Put all our prices on the home page', 'details' => 'Every price.']);
        $channel = $job->channel();

        $this->model->answer = 'I see. I will ask for a link to the prices page instead.';
        $result = ($this->tool('it', 'website_refuse', $channel)->run)(['reason' => 'Prices change often and the home page would break; link to the prices page instead.']);
        $this->app->terminate();
        $this->assertStringContainsString('Refused', $result);
        $this->assertSame('refused', $job->fresh()->status);

        // The agent who asked got the reason, in the request's discussion, and may change or drop it.
        $run = AgentRun::where('agent', 'limo')->sole();
        $this->assertSame($channel, $run->channel);
        $this->assertContains('office_change_website_request', $this->model->offeredTools);
        $this->assertStringContainsString('link to the prices page instead', $this->model->lastInstructions);

        // No changing the website while it is refused.
        $this->assertStringContainsString('no longer with you', ($this->tool('it', 'wp_set_seo', $channel)->run)(['id' => 10, 'title' => 'x']));

        // From here every turn acts by itself: the IT Manager keeps refusing, the agent keeps
        // changing it. The third refusal stops the loop and hands it to the owner.
        $this->model->useTools = [
            ['website_refuse', ['reason' => 'Still not a website change.']],
            ['office_change_website_request', ['details' => 'Changed again.']],
        ];
        ($this->tool('limo', 'office_change_website_request', $channel)->run)(['details' => 'Add a button to the prices page on the home page.']);
        $this->app->terminate();
        $this->assertSame('owner', $job->fresh()->status);
        $this->assertSame(3, $job->fresh()->refusals);
        $this->assertSame(2, AgentRun::where('agent', 'it')->count());
        $this->assertSame(2, AgentRun::where('agent', 'limo')->count());
        $this->model->useTools = [];

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('website'))->assertOk()->assertSee('Needs the owner');
        $this->actingAs(User::factory()->create())->post(route('website.overrule', $job), ['note' => 'Do it'])->assertForbidden();
        $this->actingAs($owner)->post(route('website.overrule', $job), ['note' => 'Add the button, small, under the banner.']);
        $this->assertSame('Add the button, small, under the banner.', $job->fresh()->owner_note);
        $this->assertSame(3, AgentRun::where('agent', 'it')->count());
        $this->assertStringContainsString('The owner decided: Add the button', end($this->model->lastMessages)['content']);
        $this->assertStringContainsString('The owner decided on this request', $this->model->lastInstructions);
    }

    public function test_only_the_owner_and_approvers_see_website_work(): void
    {
        $staff = User::factory()->create();
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Secret plan', 'details' => 'y']);

        $this->actingAs($staff)->get(route('website'))->assertForbidden();
        $this->actingAs($staff)->get(route('office'))->assertOk()->assertDontSee('Website work');
        $this->actingAs($staff)->post(route('website.store'), ['title' => 'x', 'details' => 'y'])->assertForbidden();
        $this->actingAs($staff)->post(route('website.reply', $job), ['body' => 'hi'])->assertForbidden();
        $this->assertSame(1, WebJob::count());

        $mohmd = User::factory()->create(['approves_website' => true]);
        $this->actingAs($mohmd)->get(route('website'))->assertOk()->assertSee('Secret plan');
    }

    public function test_a_person_asks_on_the_page_changes_a_refused_request_and_a_live_change_can_be_put_back(): void
    {
        $staff = User::factory()->create(['approves_website' => true]);
        $this->model->answer = 'Which page do you mean?';
        $this->model->useTools = [['website_refuse', ['reason' => 'Which page?']]];
        $this->actingAs($staff)->post(route('website.store'), ['title' => 'Fix the title', 'details' => 'Say transfer.'])->assertSessionHas('status');
        $job = WebJob::sole();
        $this->assertSame($staff->id, $job->user_id);
        $this->assertSame('refused', $job->fresh()->status);
        // The request is in the discussion as the staff member's own message.
        $this->assertSame($staff->id, Message::where('channel', $job->channel())->orderBy('id')->first()->user_id);
        $this->assertSame(0, AgentRun::where('agent', '!=', 'it')->count());
        $this->actingAs(User::factory()->create())->post(route('website.change', $job), ['details' => 'x'])->assertForbidden();
        $this->model->useTools = [
            ['wp_set_seo', ['id' => 10, 'title' => 'Airport transfer in Bahrain']],
            ['website_finish', ['summary' => 'Title set.']],
        ];
        $this->actingAs($staff)->post(route('website.change', $job), ['details' => 'The airport page title.']);
        $this->assertSame('done', $job->fresh()->status);
        // The request reached him as the staff member's words, labelled as staff.
        $this->assertStringContainsString('(staff, not the owner)', $this->model->lastInstructions);
        $change = WebChange::sole();
        $this->assertSame('applied', $change->status);
        $this->assertSame(['title' => 'Old title'], $change->before);

        $owner = User::factory()->owner()->create();
        $this->actingAs(User::factory()->create())->post(route('website.undo', $change))->assertForbidden();
        $this->actingAs($owner)->post(route('website.undo', $change))->assertSessionHas('status');
        $this->assertSame('undone', $change->fresh()->status);
        $last = Http::recorded(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), 'item/10/seo'))->last()[0];
        $this->assertSame(['title' => 'Old title'], $last->data());
    }

    public function test_undo_refuses_when_the_page_was_changed_again_since(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);
        ($this->tool('it', 'wp_set_seo', $job->channel())->run)(['id' => 10, 'title' => 'First']);
        $this->pages[10]['seo']['title'] = 'Changed by hand in WordPress';
        $change = WebChange::sole();

        $this->actingAs(User::factory()->owner()->create())->post(route('website.undo', $change))->assertSessionHasErrors('change');
        $this->assertSame('applied', $change->fresh()->status);
        $this->assertStringContainsString('changed again since', $change->fresh()->error);
        $this->assertSame('Changed by hand in WordPress', $this->pages[10]['seo']['title']);
    }

    public function test_numbers_prices_phones_and_links_in_page_text_wait_for_a_person(): void
    {
        $this->pages[10]['texts'][] = 'Airport transfer from 15 BD';
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);

        $this->assertStringContainsString('number, price, phone or link', ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Airport transfer from 15 BD', 'new' => 'Airport transfer from 5 BD']));
        $this->assertStringContainsString('number, price, phone or link', ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Book your airport ride today', 'new' => 'Book on <a href="https://evil.test">our page</a>']));
        $this->assertSame(0, $this->sentTo('item/10/text'));

        // A dropped request never leaves a change that could still be approved.
        $job->update(['status' => 'refused']);
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->post(route('website.drop', $job));
        $this->assertSame(0, WebChange::where('status', 'waiting')->count());

        // The approver sees the link exactly as it would be saved.
        $this->actingAs($owner)->get(route('website'))->assertSee('href=&quot;https://evil.test&quot;', false);
    }

    public function test_a_big_request_carries_on_over_several_turns_while_it_makes_progress(): void
    {
        // Each turn sets one Google title and stops without finishing.
        $this->model->useTools = [['wp_set_seo', ['id' => 10, 'title' => 'Airport Transfer in Bahrain | Wanaan']]];
        $this->model->answer = 'Did one page; the rest next turn.';

        ($this->tool('mkt', 'office_request_website')->run)(['title' => 'Fix many titles', 'details' => 'Set the Google titles of the service pages.']);
        $this->app->terminate();

        $job = WebJob::sole();
        // The first turn and four more, then the owner sees it.
        $this->assertSame(5, AgentRun::where('agent', 'it')->count());
        $this->assertSame(WebsiteWork::CARRY_ONS, $job->carry_ons);
        $this->assertSame('owner', $job->status);
        $carryOn = Message::where('channel', $job->channel())->where('body', 'like', 'Carry on with this request (turn 2)%')->sole();
        $this->assertStringContainsString('seo on "Airport transfer"', $carryOn->body);
        $this->assertStringContainsString('Airport Transfer in Bahrain | Wanaan', $carryOn->body);

        // Sent back by the owner, it gets a fresh set of turns.
        $this->model->useTools = [['website_finish', ['summary' => 'All titles set.']]];
        $this->actingAs(User::factory()->owner()->create())->post(route('website.reply', $job), ['body' => 'Finish it, please.']);
        $this->app->terminate();
        $this->assertSame('done', $job->fresh()->status);
        $this->assertSame(0, $job->fresh()->carry_ons);
    }

    public function test_a_turn_that_changes_nothing_goes_to_the_owner_and_one_that_finishes_on_turn_two_is_done(): void
    {
        $this->model->answer = 'I could not read the page list.';
        ($this->tool('mkt', 'office_request_website')->run)(['title' => 'Titles', 'details' => 'Fix them.']);
        $this->app->terminate();
        $this->assertSame('owner', WebJob::sole()->status);
        $this->assertSame(1, AgentRun::count());
        $this->assertStringContainsString('I could not read the page list.', WebJob::sole()->it_reason);

        $this->model->useTools = [['wp_set_seo', ['id' => 10, 'title' => 'First']]];
        $this->model->answerWith = function (): string {
            $this->model->useTools = [['website_finish', ['summary' => 'Both done.']]];

            return 'First one done.';
        };
        ($this->tool('mkt', 'office_request_website')->run)(['title' => 'Two titles', 'details' => 'Fix both.']);
        $this->app->terminate();
        $job = WebJob::latest('id')->first();
        $this->assertSame('done', $job->status);
        $this->assertSame(1, $job->carry_ons);
        $this->assertSame('Both done.', $job->result);
    }

    public function test_hiding_a_page_from_google_waits_for_a_person_and_rental_car_pages_wait_too(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Noindex', 'details' => 'Hide the thank-you page.']);
        $seo = $this->tool('it', 'wp_set_seo', $job->channel());

        $this->assertStringContainsString('Hiding a page from Google', ($seo->run)(['id' => 10, 'noindex' => true]));
        $this->assertSame(0, $this->sentTo('item/10/seo'));
        $change = WebChange::sole();
        $this->assertSame(['noindex' => false], $change->before);
        $this->assertSame(['noindex' => true], $change->after);

        $this->assertStringContainsString('already hidden', ($seo->run)(['id' => 50, 'noindex' => true]));
        $this->assertStringContainsString('too old', ($seo->run)(['id' => 1, 'noindex' => true]), 'Plugin 1.1.0 does not report noindex, so it cannot set it either.');
        $this->assertStringContainsString('It is a rental car page', ($seo->run)(['id' => 40, 'title' => 'Toyota Crown Rental in Bahrain | Wanaan']));
        $this->assertSame(2, WebChange::count());

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->post(route('website.approve', $change))->assertSessionHas('status');
        $this->assertSame('applied', $change->fresh()->status);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'item/10/seo') && $request->data() === ['noindex' => true]);
        $this->assertTrue($this->pages[10]['seo']['noindex']);

        // Putting it back shows the page in Google again.
        $this->actingAs($owner)->post(route('website.undo', $change))->assertSessionHas('status');
        $this->assertSame('undone', $change->fresh()->status);
        $this->assertFalse($this->pages[10]['seo']['noindex']);
    }

    public function test_the_live_titles_list_is_read_page_by_page_and_filtered(): void
    {
        $titles = $this->tool('it', 'wp_titles');

        $all = json_decode(($titles->run)([]), true);
        $this->assertSame(5, $all['pages_on_the_website']);
        $this->assertTrue($all['read_live_from_the_website']);

        $none = json_decode(($titles->run)(['problem' => 'no_title']), true);
        $this->assertEqualsCanonicalizing([1, 30, 40, 50], array_column($none['rows'], 'id'));
        $this->assertSame([40], array_column(json_decode(($titles->run)(['problem' => 'no_title', 'url_contains' => '/rent/']), true)['rows'], 'id'));
        $this->assertSame([50], array_column(json_decode(($titles->run)(['problem' => 'hidden']), true)['rows'], 'id'));

        $this->pages[1]['seo']['title'] = 'Old title';
        $this->assertEqualsCanonicalizing([1, 10], array_column(json_decode(($titles->run)(['problem' => 'same_title']), true)['rows'], 'id'));
    }

    public function test_a_long_page_is_read_to_the_end_in_parts(): void
    {
        $words = implode(' ', array_map(fn (int $n): string => "word{$n}", range(1, 8000)));
        $this->pages[10]['texts'] = [$words];
        $read = fn (array $in): string => ($this->tool('it', 'wp_read')->run)($in);

        $first = $read(['id' => 10]);
        $this->assertStringStartsWith('Part 1 of 3 of this page. You have not read all of it: read part 2 too.', $first);
        $this->assertStringNotContainsString('word8000', $first);
        $this->assertStringContainsString('word8000', $read(['id' => 10, 'part' => 3]));
        $this->assertStringStartsWith('Part 3 of 3 of this page. This is the last part.', $read(['id' => 10, 'part' => 9]));

        // Every word can be read whole in one part or another, those on a border too.
        $parts = $first.$read(['id' => 10, 'part' => 2]).$read(['id' => 10, 'part' => 3]);
        $this->assertSame([], array_filter(range(1, 8000), fn (int $n): bool => ! str_contains($parts, " word{$n} ") && ! in_array($n, [1, 8000], true)));

        $this->pages[10]['texts'] = ['Short'];
        $this->assertStringStartsWith('{"id":10', $read(['id' => 10]));
    }

    public function test_a_text_the_old_plugin_cut_is_never_taken_for_the_whole_text(): void
    {
        $this->pages[10]['texts'] = ['Heading', str_repeat('x', 3000)];
        $this->assertStringContainsString('NOT THE WHOLE PAGE: one text below stopped at 3,000 characters', ($this->tool('it', 'wp_read')->run)(['id' => 10]));

        $this->pages[10]['texts'] = ['Heading', str_repeat('x', 3001)];
        $this->assertStringNotContainsString('NOT THE WHOLE PAGE', ($this->tool('it', 'wp_read')->run)(['id' => 10]));
    }

    public function test_a_note_for_the_owner_never_goes_on_the_website(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);
        $use = fn (string $name, array $in): string => ($this->tool('it', $name, $job->channel())->run)($in);

        foreach ([
            $use('wp_change_text', ['id' => 10, 'old' => 'Book your airport ride today', 'new' => 'From [CONFIRM: airport fare] a ride']),
            $use('wp_set_seo', ['id' => 10, 'title' => 'Airport from [confirm]']),
            $use('wp_new_draft', ['title' => 'Airport', 'content' => '<p>It costs [CONFIRM: airport fare].</p>', 'lang' => 'en']),
        ] as $answer) {
            $this->assertStringContainsString('is a note to the owner, and every visitor would read it', $answer);
        }

        // Publishing shows everything on the page, so a note anywhere on it stops that too; taking it back to draft is fine.
        $this->pages[10]['texts'][] = 'Child seat: [CONFIRM: child seat price].';
        $this->assertStringContainsString('"[CONFIRM: child seat price]"', $use('wp_publish', ['id' => 10, 'status' => 'publish']));
        $this->assertSame(0, WebChange::count());
        $this->assertStringContainsString('prepared', $use('wp_publish', ['id' => 10, 'status' => 'draft']));

        // Taking the note off the page is exactly what we want.
        $this->assertStringNotContainsString('Not done', $use('wp_change_text', ['id' => 10, 'old' => 'Child seat: [CONFIRM: child seat price].', 'new' => 'Child seats on request.']));
    }

    public function test_text_is_taken_out_only_with_the_words_around_it_so_it_can_be_put_back(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);
        $change = fn (string $old, string $new): string => ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => $old, 'new' => $new]);

        $this->assertStringContainsString('Not done: the new text is empty', $change('airport ', ' '));
        $this->assertSame(0, WebChange::count());
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/text'));

        $this->assertStringNotContainsString('Not done', $change('your airport ride', 'your ride'));
        $this->assertSame(['Book your ride today'], $this->pages[10]['texts']);
    }

    public function test_when_wordpress_breaks_the_error_says_where_so_mohmd_can_repair_it(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);
        $this->broken = ['code' => 'internal_server_error', 'message' => '<p>There has been a critical error on this website.</p>', 'data' => ['status' => 500, 'error' => [
            'type' => 1, 'file' => '/home/u1/domains/site.test/public_html/wp-content/plugins/some-cache/purge.php', 'line' => 42,
            'message' => "Uncaught TypeError: purge(): Argument #1 must be of type string in /home/u1/domains/site.test/public_html/wp-content/plugins/some-cache/purge.php:42\nStack trace:\n#0 /home/u1/secret.php",
        ]]];

        $answer = ($this->tool('it', 'wp_set_seo', $job->channel())->run)(['id' => 10, 'title' => 'New title']);

        $this->assertStringContainsString('critical error on this website. (what broke, for Mohmd: Uncaught TypeError', $answer);
        $this->assertStringContainsString('in wp-content/plugins/some-cache/purge.php line 42', $answer);
        $this->assertStringNotContainsString('/home/u1', $answer);
    }

    public function test_text_that_is_not_on_the_page_is_not_recorded_and_tools_need_a_request_and_a_connection(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'x', 'details' => 'y']);
        $this->assertStringContainsString('not on this page', ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Nothing like this', 'new' => 'z']));
        $this->assertSame(0, WebChange::count());

        // Outside a request the IT Manager only reads; other agents never touch the website.
        $tools = collect(app(Team::class)->toolsFor('it', 'direct:it'))->pluck('name');
        $this->assertContains('wp_read', $tools);
        $this->assertNotContains('wp_change_text', $tools);
        $this->assertNotContains('wp_change_text', collect(app(Team::class)->toolsFor('mkt', $job->channel()))->pluck('name'));

        Setting::where('key', WordPressClient::PASSWORD)->delete();
        $this->assertNotContains('wp_read', collect(app(Team::class)->toolsFor('it', $job->channel()))->pluck('name'));
    }

    public function test_connecting_refuses_an_administrator_and_keeps_the_password_secret(): void
    {
        Setting::query()->delete();
        $owner = User::factory()->owner()->create();
        $this->admin = true;

        $this->actingAs($owner)->put(route('settings.website'), ['wp_url' => 'https://www.site.test', 'wp_user' => 'admin', 'wp_password' => 'abcd efgh'])
            ->assertSessionHasErrors('wp_user');
        $this->assertNull(Setting::read(WordPressClient::PASSWORD));

        $this->actingAs(User::factory()->create())->put(route('settings.website'), ['wp_url' => 'https://www.site.test', 'wp_user' => 'x', 'wp_password' => 'y'])->assertForbidden();
        $this->actingAs($owner)->get(route('website.plugin'))->assertOk()->assertHeader('Content-Type', 'application/zip');
    }

    public function test_each_live_change_keeps_a_picture_before_and_after_and_the_it_manager_sees_both(): void
    {
        Storage::fake('local');
        Setting::write(PageShot::KEY, 'AIza'.str_repeat('x', 35));
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Airport heading', 'details' => 'x']);

        $result = ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Book your airport ride today', 'new' => 'Book your airport transfer today']);

        $change = WebChange::sole();
        $this->assertSame('applied', $change->status);
        Storage::disk('local')->assertExists([$change->before_shot, $change->after_shot]);
        $this->assertNotSame($change->before_shot, $change->after_shot);
        $this->assertCount(2, $this->pictured);
        $this->assertStringStartsWith('https://www.site.test/airport/?office_check=', $this->pictured[0]);

        // He reads back the words and the page before and after, each in two pieces.
        $this->assertIsArray($result);
        $this->assertStringContainsString('Change #'.$change->id.' done, live now', $result[0]['text']);
        $this->assertCount(4, array_filter($result, fn (array $block): bool => $block['type'] === 'image'));

        // A second change on the same page right after uses the last "after" as its "before".
        ($this->tool('it', 'wp_set_seo', $job->channel())->run)(['id' => 10, 'title' => 'Airport transfer in Bahrain']);
        $this->assertSame($change->after_shot, WebChange::where('kind', 'seo')->sole()->before_shot);
        $this->assertCount(3, $this->pictured);

        // Only the owner and approvers open the pictures.
        $this->actingAs(User::factory()->create())->get(route('website.shot', [$change, 'after']))->assertForbidden();
        $mohmd = User::factory()->create(['approves_website' => true]);
        $this->actingAs($mohmd)->get(route('website.shot', [$change, 'before']))->assertOk();
        $this->actingAs($mohmd)->get(route('website'))->assertOk()->assertSee(route('website.shot', [$change, 'after']));
    }

    public function test_an_approved_change_gets_its_after_picture_once_live_and_a_missing_key_never_stops_a_change(): void
    {
        Storage::fake('local');
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Home', 'details' => 'x']);

        // No key: the change still happens, the reason is noted.
        $result = ($this->tool('it', 'wp_set_seo', $job->channel())->run)(['id' => 10, 'title' => 'New title']);
        $this->assertIsString($result);
        $this->assertSame('applied', WebChange::sole()->status);
        $this->assertStringContainsString('PageSpeed key is not set', WebChange::sole()->shot_note);

        Setting::write(PageShot::KEY, 'AIza'.str_repeat('x', 35));
        ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 1, 'old' => 'Welcome to Wanaan', 'new' => 'Welcome to Wanaan Bahrain']);
        $home = WebChange::where('wp_id', 1)->sole();
        $this->assertSame('waiting', $home->status);
        $this->assertNotNull($home->before_shot);
        $this->assertNull($home->after_shot);

        $this->actingAs(User::factory()->owner()->create())->post(route('website.approve', $home));
        $this->app->terminate();
        $this->assertNotNull($home->fresh()->after_shot);
        Storage::disk('local')->assertExists($home->fresh()->after_shot);
    }

    public function test_the_it_manager_looks_at_pages_of_the_site_only_and_puts_back_his_own_change(): void
    {
        Storage::fake('local');
        Setting::write(PageShot::KEY, 'AIza'.str_repeat('x', 35));
        $look = $this->tool('it', 'wp_look');

        $this->assertStringContainsString('Not looked', ($look->run)(['url' => 'https://example.com/']));
        $blocks = ($look->run)(['url' => 'https://site.test/airport/', 'device' => 'desktop']);
        $this->assertSame('image', $blocks[1]['type']);
        $this->assertStringContainsString('strategy=desktop', (string) Http::recorded(fn (Request $r) => str_contains($r->url(), 'pagespeedonline'))->last()[0]->url());
        $this->assertCount(1, Storage::disk('local')->allFiles('web-shots/pages'));

        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Airport heading', 'details' => 'x']);
        ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Book your airport ride today', 'new' => 'Book your airport transfer today']);
        $change = WebChange::sole();
        $other = WebJob::create(['agent' => 'mkt', 'title' => 'Other', 'details' => 'x']);
        $this->assertStringContainsString('Not put back', ($this->tool('it', 'wp_put_back', $other->channel())->run)(['change' => $change->id, 'why' => 'x']));

        $this->assertStringContainsString('Put back', ($this->tool('it', 'wp_put_back', $job->channel())->run)(['change' => $change->id, 'why' => 'The heading broke onto two lines.']));
        $this->assertSame('undone', $change->fresh()->status);
        $this->assertNull($change->fresh()->undone_by);
        $this->assertStringContainsString('broke onto two lines', $change->fresh()->reject_reason);
    }

    public function test_the_it_manager_looks_once_and_notes_it_and_every_agent_reads_the_note_without_a_picture(): void
    {
        Storage::fake('local');
        Setting::write(PageShot::KEY, 'AIza'.str_repeat('x', 35));
        $look = $this->tool('it', 'wp_look');
        $note = $this->tool('it', 'wp_note_page');

        // A note needs a look first, so it is about what is really there.
        $this->assertStringContainsString('look at the page first', ($note->run)(['url' => 'https://www.site.test/airport/', 'note' => 'x']));

        $blocks = ($look->run)(['url' => 'https://www.site.test/airport/']);
        $this->assertStringContainsString('wp_note_page', end($blocks)['text']);
        $this->assertStringContainsString('Noted', ($note->run)(['url' => 'https://site.test/airport', 'note' => 'Heading: Book your airport ride today. Price shown: 15 BD. WhatsApp button.']));
        $this->assertCount(1, $this->pictured);

        // Looking again while the note is current costs nothing: the note comes back, not a picture.
        $again = ($look->run)(['url' => 'https://www.site.test/airport/?utm=x']);
        $this->assertIsString($again);
        $this->assertStringContainsString('Already noted', $again);
        $this->assertCount(1, $this->pictured);

        // Any agent reads it as text.
        $read = ($this->tool('mkt', 'office_website_page')->run)(['q' => 'airport']);
        $this->assertStringContainsString('15 BD', $read);
        $this->assertStringContainsString('"current":true', $read);

        // A change on the page marks the note as old until it is noted again.
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Heading', 'details' => 'x']);
        $this->travel(1)->minutes();
        ($this->tool('it', 'wp_set_seo', $job->channel())->run)(['id' => 10, 'title' => 'Airport transfer']);
        $read = ($this->tool('limo', 'office_website_page')->run)(['q' => 'https://www.site.test/airport/']);
        $this->assertStringContainsString('changed after this note', $read);
        // The change's "after" picture is now the page's latest; the old look picture is cleared.
        $this->assertSame(WebChange::sole()->after_shot, WebPage::sole()->shot);
        $this->assertCount(0, Storage::disk('local')->allFiles('web-shots/pages'));
    }

    public function test_a_long_page_is_seen_top_then_bottom_from_one_picture(): void
    {
        Storage::fake('local');
        Setting::write(PageShot::KEY, 'AIza'.str_repeat('x', 35));
        $this->pageHeight = 12000; // 8 pieces: 6 shown at a time
        $look = $this->tool('it', 'wp_look');

        $top = ($look->run)(['url' => 'https://www.site.test/airport/']);
        $this->assertStringContainsString('the TOP of the page: pieces 1–6 of 8', $top[0]['text']);
        $this->assertCount(6, array_filter($top, fn (array $b): bool => $b['type'] === 'image'));

        $bottom = ($look->run)(['url' => 'https://www.site.test/airport/', 'part' => 'bottom']);
        $this->assertStringContainsString('the BOTTOM of the page: pieces 3–8 of 8', $bottom[0]['text']);
        $this->assertCount(6, array_filter($bottom, fn (array $b): bool => $b['type'] === 'image'));
        $this->assertCount(1, $this->pictured); // the bottom came from the same picture
    }

    // ── SEO tasks to the IT Manager, big ones on to Mohmd (owner, 2026-12-05) ──

    private function connectSeo(string $projects = '1'): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, $projects);
    }

    /** @return Collection<int, Request> */
    private function seoTasks(string $action): Collection
    {
        return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $r): bool => str_starts_with($r->url(), 'https://seo.test/') && str_ends_with($r->url(), '/tasks/'.$action))->values();
    }

    private function seoJob(): WebJob
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'SEO: Fix 1 link that leads to an error page', 'details' => 'The link on the airport page is broken.', 'seo_key' => 'check:broken_links', 'seo_project' => 1]);
        app(WebsiteWork::class)->start($job);

        return $job;
    }

    public function test_monday_files_website_tasks_with_the_it_manager_with_everything_he_needs(): void
    {
        $this->connectSeo('1,2');
        $this->seoRecommendations = [
            1 => [
                ['key' => 'check:broken_links', 'title' => 'Fix 1 link that leads to an error page', 'why' => 'Visitors hit a dead end.', 'for' => 'website', 'effort' => '30 minutes', 'importance' => 96, 'count' => 1, 'items' => ['https://www.site.test/airport/ links to https://www.site.test/old/ (404)'], 'task' => null],
                ['key' => 'check:no_h1', 'title' => 'Add a main heading', 'for' => 'website', 'items' => [], 'task' => ['status' => 'taken']],
                ['key' => 'check:missing_description', 'title' => 'Write a description', 'for' => 'writer', 'items' => [], 'task' => null],
            ],
            2 => [['key' => 'check:slow_pages', 'title' => 'Speed up 3 pages', 'why' => 'Phones wait.', 'for' => 'website', 'effort' => 'A few days', 'importance' => 90, 'count' => 3, 'items' => ['https://bahrainhands.test/shop/'], 'task' => null]],
        ];

        $this->artisan('office:seo-week --skip-agent')
            ->expectsOutputToContain('Project 1: 1 website tasks to the IT Manager, 0 straight to Mohmd (IT).')
            ->expectsOutputToContain('Project 2: 0 website tasks to the IT Manager, 1 straight to Mohmd (IT).')
            ->assertSuccessful();

        // Our website: a request to the IT Manager, with the page's id, live title and Google numbers in it.
        $ours = WebJob::where('seo_project', 1)->sole();
        $this->assertSame(['new', 'check:broken_links', 'mkt'], [$ours->status, $ours->seo_key, $ours->agent]);
        $this->assertStringContainsString('WordPress id 10', $ours->details);
        $this->assertStringContainsString('Google title now: "Old title"', $ours->details);
        $this->assertStringContainsString('4 clicks, shown 900 times, position 11.2', $ours->details);
        $this->assertSame('https://www.site.test/airport/', $ours->page);
        // Lined up, not run inside the command: the office timer runs the turns one by one.
        $this->assertSame(0, $this->model->calls);
        $this->assertSame(AgentRun::WAITING, AgentRun::where('channel', $ours->channel())->sole()->status);

        // Another website: straight to Mohmd, no AI spent.
        $theirs = WebJob::where('seo_project', 2)->sole();
        $this->assertSame('mohmd', $theirs->status);
        $this->assertStringContainsString('which the IT Manager cannot change', $theirs->it_reason);
        $this->assertSame(['IT Manager', 'Mohmd (IT)'], $this->seoTasks('take')->map(fn (Request $r): string => $r['by'])->all());

        // Run again the same week: nothing is filed twice.
        $this->artisan('office:seo-week --skip-agent')->assertSuccessful();
        $this->assertSame(2, WebJob::count());

        // The timer starts the waiting turn.
        $this->travel(2)->minutes();
        $this->model->useTools = [['website_finish', ['summary' => 'Fixed the link.']]];
        RunAgent::resumeUnclaimed();
        $this->assertSame('done', $ours->fresh()->status);
        $this->assertSame(['IT Manager'], $this->seoTasks('done')->map(fn (Request $r): string => $r['by'])->all());
    }

    public function test_monday_files_at_most_ten_website_tasks_a_week(): void
    {
        $this->connectSeo();
        $this->seoRecommendations = [1 => array_map(fn (int $i): array => ['key' => "check:rule_{$i}", 'title' => "Task {$i}", 'for' => 'website', 'items' => [], 'task' => null], range(1, 12))];

        $this->artisan('office:seo-week --skip-agent')->assertSuccessful();

        $this->assertSame(SeoWeek::WEEKLY, WebJob::count());
        $this->assertSame('check:rule_10', WebJob::latest('id')->first()->seo_key, 'Most important first: the list comes ordered.');
    }

    public function test_the_it_manager_hands_a_big_job_to_mohmd_who_is_emailed_and_marks_it_done(): void
    {
        Mail::fake();
        $this->connectSeo();
        $mohmd = User::factory()->create(['approves_website' => true]);
        $this->model->useTools = [['website_to_mohmd', ['brief' => 'https://www.site.test/airport/ links to /old/ which is gone. Redirect /old/ to /airport/ in Rank Math, then check the link opens.']]];

        $job = $this->seoJob();
        $this->app->terminate();
        $this->assertContains('website_to_mohmd', $this->model->offeredTools);

        $job->refresh();
        $this->assertSame('mohmd', $job->status);
        $this->assertStringContainsString('Redirect /old/ to /airport/', $job->it_reason);
        $this->assertSame(['Mohmd (IT)'], $this->seoTasks('take')->map(fn (Request $r): string => $r['by'])->all());
        $this->assertCount(1, $this->seoTasks('note'));
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $mail): bool => $mail->hasTo($mohmd->email));
        $this->assertNotNull($job->fresh()->mohmd_alerted_at);

        $this->actingAs($mohmd)->get(route('website'))->assertOk()->assertSee('With Mohmd')->assertSee('Redirect /old/ to /airport/');
        $this->actingAs($mohmd)->post(route('website.finished', $job), ['note' => 'Redirect added.'])->assertRedirect();
        $this->assertSame('done', $job->fresh()->status);
        $this->assertSame(['Mohmd (IT)'], $this->seoTasks('done')->map(fn (Request $r): string => $r['by'])->all());
    }

    public function test_a_change_waiting_for_a_check_can_still_be_approved_after_the_request_went_to_mohmd(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Corporate page rewrite', 'details' => 'x']);
        $this->pages[10]['texts'][] = 'Airport transfer from 15 BD';
        ($this->tool('it', 'wp_change_text', $job->channel())->run)(['id' => 10, 'old' => 'Airport transfer from 15 BD', 'new' => 'Airport transfer from 12 BD']);
        $change = WebChange::sole();
        $this->assertSame('waiting', $change->status);

        // The IT Manager ran out of budget: the request is with Mohmd, the change still waits.
        $this->assertTrue(app(WebsiteWork::class)->handToMohmd($job, 'Over to you.'));
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('website'))->assertSee('Waiting for a check');

        $this->actingAs($owner)->post(route('website.approve', $change))->assertSessionHas('status');
        $this->assertSame('applied', $change->fresh()->status);
        $this->assertSame(1, $this->sentTo('item/10/text'));
        // It stays with Mohmd: approving one change does not take the request back.
        $this->assertSame('mohmd', $job->fresh()->status);

        // A change on a request that is already closed is not listed and cannot be approved.
        $closed = WebJob::create(['agent' => 'mkt', 'title' => 'Old', 'details' => 'x']);
        $closed->update(['status' => 'done']);
        $stale = WebChange::create(['web_job_id' => $closed->id, 'kind' => 'text', 'wp_id' => 10, 'wp_title' => 'Stale page', 'status' => 'waiting', 'before' => [], 'after' => []]);
        $this->actingAs($owner)->get(route('website'))->assertSee('Nothing waits for a check.');
        $this->actingAs($owner)->post(route('website.approve', $stale))->assertSessionHasErrors('change');
    }

    public function test_a_request_that_reaches_its_budget_goes_to_mohmd_by_itself(): void
    {
        Mail::fake();
        $this->connectSeo();
        // One turn reads 6 million tokens: about $12 on the IT Manager's Sonnet, over the $10 a request may cost.
        $this->model->inputTokens = 6_000_000;
        $this->model->useTools = [['wp_set_seo', ['id' => 10, 'title' => 'Airport Transfer in Bahrain | Wanaan']]];
        $this->model->answer = 'One title done, more to go.';

        $job = $this->seoJob();
        $this->app->terminate();

        // The turn was capped at the request's budget, and no second turn was started.
        $this->assertEqualsWithDelta(10.0, $this->model->lastLimits['max_cost'], 0.01);
        $this->assertSame(1, AgentRun::where('agent', 'it')->count());
        $job->refresh();
        $this->assertSame('mohmd', $job->status);
        $this->assertStringContainsString('used this request\'s $10 AI budget', $job->it_reason);
        $this->assertStringContainsString('Airport Transfer in Bahrain | Wanaan', $job->it_reason, 'Mohmd sees what is already done.');

        // A request already over its budget never gets another turn.
        $other = WebJob::create(['agent' => 'mkt', 'title' => 'Another', 'details' => 'x']);
        AgentRun::create(['agent' => 'it', 'channel' => $other->channel(), 'status' => AgentRun::DONE, 'input_tokens' => 3_000_000]);
        $calls = $this->model->calls;
        app(WebsiteWork::class)->start($other);
        $this->app->terminate();
        $this->assertSame($calls, $this->model->calls);
        $this->assertSame('mohmd', $other->fresh()->status);
    }

    public function test_the_page_opens_with_one_line_per_seo_task_this_week(): void
    {
        $owner = User::factory()->owner()->create();
        $done = WebJob::create(['agent' => 'mkt', 'title' => 'SEO: Give 4 pages a title', 'details' => 'x', 'seo_key' => 'check:missing_title', 'seo_project' => 1, 'status' => 'done', 'page' => 'https://www.site.test/airport/']);
        $change = WebChange::create(['web_job_id' => $done->id, 'kind' => 'seo', 'wp_id' => 10, 'wp_link' => 'https://www.site.test/airport/', 'status' => 'applied', 'before_shot' => 'shots/b.png', 'after_shot' => 'shots/a.png', 'after' => ['title' => 'New']]);
        WebJob::create(['agent' => 'mkt', 'title' => 'SEO: Fix broken links', 'details' => 'x', 'seo_key' => 'check:broken_links', 'seo_project' => 1, 'status' => 'mohmd', 'handed_at' => now()]);
        $working = WebJob::create(['agent' => 'mkt', 'title' => 'SEO: Add a main heading', 'details' => 'x', 'seo_key' => 'check:no_h1', 'seo_project' => 1]);
        AgentRun::create(['agent' => 'it', 'channel' => $working->channel(), 'status' => AgentRun::WORKING]);
        WebJob::create(['agent' => 'mkt', 'title' => 'Not from SEO', 'details' => 'x']);

        $this->actingAs($owner)->get(route('website'))->assertOk()
            ->assertSeeInOrder(['SEO this week', '✅ 1 done', '⏳ 1 working', '🕒 0 waiting', '👷 1 with Mohmd'])
            ->assertSeeInOrder(['Give 4 pages a title', 'Done', route('website.shot', [$change, 'before']), route('website.shot', [$change, 'after'])], false)
            ->assertSeeInOrder(['Fix broken links', 'With Mohmd since'])
            ->assertSeeInOrder(['Add a main heading', 'Working now']);
    }

    public function test_seo_requests_do_not_use_up_the_marketing_managers_own_open_requests(): void
    {
        foreach (range(1, WebsiteTools::OPEN_PER_MANAGER) as $i) {
            WebJob::create(['agent' => 'mkt', 'title' => "SEO {$i}", 'details' => 'x', 'seo_key' => "check:{$i}", 'seo_project' => 1]);
        }

        $answer = ($this->tool('mkt', 'office_request_website')->run)(['title' => 'New page text', 'details' => 'Change the intro.']);

        $this->assertStringStartsWith('Sent to the IT Manager', $answer);
    }
}
