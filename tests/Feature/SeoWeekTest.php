<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\WebJob;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SEO recommendations as the week's work: website tasks to Mohmd (the person who publishes),
 * writing tasks to the Marketing Manager, who works from the owner's answers.
 */
class SeoWeekTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, '1');
    }

    public function test_the_marketing_manager_works_on_a_task_in_its_own_name(): void
    {
        Http::fake(['seo.test/api/office/v1/projects/1/tasks/*' => Http::response(['status' => 'taken'])]);
        $tools = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');
        $this->assertArrayHasKey('seo_task', $tools->all());

        ($tools['seo_task']->run)(['action' => 'note', 'key' => 'search:no-page:0123456789', 'text' => 'Planning the two you said yes to.']);
        ($tools['seo_task']->run)(['action' => 'reply', 'key' => 'search:no-page:0123456789', 'text' => 'Yes to Khobar, no to Dubai.']);
        $this->assertStringContainsString('action must be', ($tools['seo_task']->run)(['action' => 'delete', 'key' => 'x']));

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/tasks/note') && $r['by'] === 'Marketing Manager' && $r['text'] === 'Planning the two you said yes to.');
        // An answer the owner gave in the chat is recorded as the owner's, passed on by the agent.
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/tasks/reply') && $r['by'] === 'Owner (via Marketing Manager)');
        Http::assertSentCount(2);
    }

    public function test_without_the_website_connected_monday_hands_open_website_tasks_straight_to_mohmd(): void
    {
        Http::fake([
            'seo.test/api/office/v1/projects' => Http::response(['data' => [['id' => 1, 'website' => 'https://site.test']]]),
            'seo.test/api/office/v1/projects/1/tasks/*' => Http::response(['status' => 'taken']),
            'seo.test/api/office/v1/projects/1/recommendations' => Http::response(['data' => [
                ['key' => 'check:broken_links', 'for' => 'website', 'task' => null],
                ['key' => 'check:no_h1', 'for' => 'website', 'task' => ['status' => 'taken']],
                ['key' => 'check:slow_pages', 'for' => 'website', 'task' => ['status' => 'not_fixed']],
                ['key' => 'search:low-ctr:0123456789', 'for' => 'writer', 'task' => null],
            ]]),
        ]);

        // The IT Manager cannot change a website that is not connected, so Mohmd gets them, with no AI spent.
        $this->artisan('office:seo-week --skip-agent')->expectsOutputToContain('0 website tasks to the IT Manager, 2 straight to Mohmd (IT)')->assertSuccessful();
        $this->assertSame(['mohmd', 'mohmd'], WebJob::orderBy('id')->pluck('status')->all());

        // Not the one already taken, not the writer's; a task reopened as not fixed goes back to him.
        $taken = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (Request $r): bool => str_ends_with($r->url(), '/tasks/take'));
        $this->assertSame(['check:broken_links', 'check:slow_pages'], $taken->map(fn (Request $r): string => $r['key'])->values()->all());
        $this->assertTrue($taken->every(fn (Request $r): bool => $r['by'] === 'Mohmd (IT)'));
    }

    public function test_nothing_happens_without_a_key_that_may_write(): void
    {
        Setting::write(SeoClient::WRITE_PROJECT, null);
        Http::fake();

        $this->artisan('office:seo-week')->expectsOutputToContain('not connected with a key that may write')->assertSuccessful();
        Http::assertNothingSent();
    }
}
