<?php

namespace Tests\Feature;

use App\Jobs\WriteRequirement;
use App\Models\Fact;
use App\Models\Idea;
use App\Models\Message;
use App\Models\MonthlyReport;
use App\Models\User;
use App\Office\AgentModel;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

class BoardAndReportsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);
    }

    public function test_approving_has_the_it_manager_write_the_requirement_then_it_moves_through_the_board(): void
    {
        $owner = User::factory()->owner()->create();
        $idea = Idea::create(['agent' => 'limo', 'title' => 'Record the destination country on every trip', 'why' => 'Gulf demand.', 'size' => 'Small']);
        $this->model->answer = "## What to build\nA country field on every trip.";

        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'yes']);

        $idea->refresh();
        $this->assertSame('ready', $idea->status);
        $this->assertStringContainsString('A country field', $idea->requirement);
        $this->assertStringContainsString('Write its requirement', $this->model->lastMessages[0]['content']);
        $this->assertStringContainsString('Requirement written by the IT Manager', $idea->forClaudeCode());

        $this->actingAs($owner)->get(route('ideas'))->assertOk()->assertSee('Ready to build')->assertSee('Copy for Claude Code');

        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'building']);
        $this->assertSame('building', $idea->fresh()->status);
        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'yes'])->assertSessionHasErrors('status');

        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'done']);
        $this->assertSame('done', $idea->fresh()->status);
        $this->assertTrue(Fact::where('text', 'like', 'Done on the IT board: Record the destination%')->exists());
    }

    public function test_reconsider_sends_the_reason_to_the_agent_who_asked_and_a_changed_request_replaces_it(): void
    {
        $owner = User::factory()->owner()->create();
        $idea = Idea::create(['agent' => 'limo', 'title' => 'GPS tracker in every car', 'why' => 'Real route costs.', 'size' => 'Large']);
        $this->model->answer = 'Understood. A cheaper way: the driver picks the route from a list.';

        $this->actingAs($owner)->post(route('ideas.reconsider', $idea), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($owner)->post(route('ideas.reconsider', $idea), ['reason' => 'Trackers cost too much for 12 cars this year.'])->assertSessionHas('status');

        $idea->refresh();
        $this->assertSame('rethink', $idea->status);
        $this->assertSame('Trackers cost too much for 12 cars this year.', $idea->owner_reason);

        // The reason and the answer are in the request's own discussion, for good.
        $sent = Message::where('channel', 'idea:'.$idea->id)->whereNotNull('user_id')->sole();
        $this->assertStringContainsString('Trackers cost too much', $sent->body);
        $this->assertTrue(Message::where('channel', 'idea:'.$idea->id)->where('agent', 'limo')->where('body', 'like', 'Understood.%')->exists());

        $this->actingAs($owner)->get(route('ideas'))->assertOk()->assertSee('Sent back to rethink')->assertSee('Trackers cost too much');

        // Another agent cannot file it again as it is; they are told why.
        $tool = fn (string $agent) => collect(app(Team::class)->toolsFor($agent))->firstWhere('name', 'office_request_it');
        $this->assertStringContainsString('Trackers cost too much', ($tool('dev')->run)(['title' => 'GPS tracker in every car', 'why' => 'Real route costs.', 'size' => 'Large']));

        // The agent who asked files it changed: it replaces the old request.
        $this->assertStringContainsString('Filed again', ($tool('limo')->run)(['title' => 'GPS tracker in every car, replaced by a route pick list', 'why' => 'Real route costs without hardware.', 'size' => 'Small']));
        $this->assertSame(1, Idea::count());
        $this->assertSame('wait', $idea->fresh()->status);
        $this->assertSame('Small', $idea->fresh()->size);

        // Only from "waiting" or "not now".
        $idea->update(['status' => 'done']);
        $this->actingAs($owner)->post(route('ideas.reconsider', $idea), ['reason' => 'x'])->assertSessionHasErrors('status');
    }

    public function test_a_manager_closes_his_own_request_with_a_reason_and_never_a_colleagues(): void
    {
        $this->travelTo('2026-12-23 10:00:00');
        $owner = User::factory()->owner()->create();
        $built = Idea::create(['agent' => 'mkt', 'title' => 'Backlink data for competitors', 'why' => 'A named target list.', 'size' => 'Medium', 'status' => 'building']);
        $waiting = Idea::create(['agent' => 'mkt', 'title' => 'A weekly ads report', 'why' => 'To follow ad spend.', 'size' => 'Small', 'status' => 'wait']);
        $colleagues = Idea::create(['agent' => 'limo', 'title' => 'GPS tracker in every car', 'why' => 'Real route costs.', 'size' => 'Large', 'status' => 'ready']);
        $close = collect(app(Team::class)->toolsFor('mkt'))->firstWhere('name', 'office_close_it_request');

        // With no id he is given his own open requests, so he never needs someone to look one up for him.
        $list = ($close->run)([]);
        $this->assertStringContainsString('id '.$built->id.': "Backlink data for competitors" (Being built)', $list);
        $this->assertStringContainsString('id '.$waiting->id.':', $list);
        $this->assertStringNotContainsString('GPS tracker', $list);

        $this->assertStringContainsString('not by you', ($close->run)(['id' => $colleagues->id, 'because' => 'already_have_it', 'reason' => 'I think this one is not needed any more.']));
        $this->assertStringContainsString('give the reason', ($close->run)(['id' => $built->id, 'because' => 'already_have_it', 'reason' => 'dup']));
        $this->assertSame(['building', 'ready'], [$built->fresh()->status, $colleagues->fresh()->status]);

        $this->assertStringContainsString('from "Being built" to "Not now"', ($close->run)(['id' => $built->id, 'because' => 'already_have_it', 'reason' => 'The SEO system reads who links to each competitor and I can read it myself.']));
        $this->assertSame('later', $built->fresh()->status, 'Never "Done": nothing was built for it.');
        $this->assertNull($built->fresh()->done_at);
        $this->assertSame('Already there, nothing to build (Marketing Manager, 23 Dec 2026): The SEO system reads who links to each competitor and I can read it myself.', $built->fresh()->note);

        $this->assertStringContainsString('to "Not now"', ($close->run)(['id' => $waiting->id, 'because' => 'no_longer_needed', 'reason' => 'The ads are paused until March, so there is nothing to report.']));
        $this->assertSame('later', $waiting->fresh()->status);
        $this->assertStringContainsString('Nothing to close', ($close->run)(['id' => $built->id, 'because' => 'already_have_it', 'reason' => 'The SEO system already has this page.']));

        // The reason shows on the board, and the owner can still bring back what was put off.
        $this->actingAs($owner)->get(route('ideas'))->assertOk()->assertSee('Already there, nothing to build (Marketing Manager, 23 Dec 2026)')->assertSee('No longer needed (Marketing Manager, 23 Dec 2026)');
        Bus::fake([WriteRequirement::class]);
        $this->actingAs($owner)->post(route('ideas.decide', $built), ['status' => 'yes'])->assertSessionHasNoErrors();
        $this->assertSame('yes', $built->fresh()->status);

        // Employees, who cannot ask IT, cannot close either.
        $this->assertNull(collect(app(Team::class)->toolsFor('txt'))->firstWhere('name', 'office_close_it_request'));
    }

    public function test_the_owner_discusses_a_request_with_the_agent_who_asked_then_approves_what_was_agreed(): void
    {
        $owner = User::factory()->owner()->create();
        $staff = User::factory()->create();
        $idea = Idea::create(['agent' => 'limo', 'title' => 'GPS tracker in every car', 'why' => 'Real route costs.', 'size' => 'Large']);
        $channel = 'idea:'.$idea->id;

        // Only the owner talks requests over.
        $this->actingAs($staff)->postJson(route('office.chat'), ['channel' => $channel, 'body' => 'Hi'])->assertForbidden();

        // The agent agrees a cheaper way and changes its own request.
        $this->model->useTools = [['office_improve_request', ['title' => 'Route pick list on every trip', 'why' => 'Route costs without hardware, as agreed.', 'size' => 'Small']]];
        $this->model->answer = 'Agreed: a route list instead of trackers. I changed the request.';
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => $channel, 'body' => 'Trackers are too costly. Is there a cheaper way?'])->assertOk();

        $idea->refresh();
        $this->assertSame('Route pick list on every trip', $idea->title);
        $this->assertSame('Small', $idea->size);
        $this->assertStringContainsString('discussion on your IT request', $this->model->lastInstructions);
        $this->assertSame(2, Message::where('channel', $channel)->count());

        $history = $this->actingAs($owner)->getJson(route('office.history', ['channel' => $channel]))->assertOk()->json();
        $this->assertCount(2, $history['messages']);
        $this->assertNull($history['working']);

        // Another agent never gets the tool for someone else's request.
        $this->assertFalse(collect(app(Team::class)->toolsFor('dev', $channel, $owner->id))->contains('name', 'office_improve_request'));

        // Approve closes the topic; the requirement is written from what was agreed.
        $this->model->useTools = [];
        $this->model->answer = '## What to build';
        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'yes']);
        $this->assertStringContainsString('Trackers are too costly', $this->model->lastMessages[0]['content']);
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => $channel, 'body' => 'One more thing'])->assertStatus(422);
        $this->actingAs($owner)->get(route('ideas'))->assertOk()->assertSee('The discussion');
    }

    public function test_without_the_ai_key_the_request_waits_with_a_note(): void
    {
        $this->model->configured = false;
        $owner = User::factory()->owner()->create();
        $idea = Idea::create(['agent' => 'limo', 'title' => 'X', 'why' => 'Y', 'size' => 'Small']);

        $this->actingAs($owner)->post(route('ideas.decide', $idea), ['status' => 'yes']);

        $this->assertSame('yes', $idea->fresh()->status);
        $this->assertStringContainsString('waits for the AI key', $idea->fresh()->note);
    }

    public function test_only_managers_write_monthly_reports_one_per_month(): void
    {
        $this->assertTrue(collect(app(Team::class)->toolsFor('limo'))->contains('name', 'office_monthly_report'));
        $this->assertFalse(collect(app(Team::class)->toolsFor('txt'))->contains('name', 'office_monthly_report'));

        $tool = collect(app(Team::class)->toolsFor('limo'))->firstWhere('name', 'office_monthly_report');
        $body = "## Summary\n".str_repeat('Trips grew and invoices were paid faster. ', 10);

        $this->assertStringContainsString('Not saved', ($tool->run)(['month' => '2020-01', 'title' => 'Old', 'report' => $body]));
        $this->assertStringContainsString('Not saved', ($tool->run)(['month' => now()->format('Y-m'), 'title' => 'Short', 'report' => 'Too short.']));
        $this->assertStringContainsString('Saved', ($tool->run)(['month' => now()->format('Y-m'), 'title' => 'Limousine, first', 'report' => $body]));
        $this->assertStringContainsString('Saved', ($tool->run)(['month' => now()->format('Y-m'), 'title' => 'Limousine, revised', 'report' => $body]));

        $this->assertSame(1, MonthlyReport::count());
        $this->assertSame('Limousine, revised', MonthlyReport::sole()->title);
    }

    public function test_the_monthly_run_asks_every_manager_in_its_private_chat_and_the_reports_can_be_read_and_downloaded(): void
    {
        $owner = User::factory()->owner()->create();
        $this->model->useTools = [['office_monthly_report', ['month' => now()->subMonthNoOverflow()->format('Y-m'), 'title' => 'Improvement report', 'report' => "## Summary\n".str_repeat('Numbers and findings. ', 20)]]];

        $this->artisan('office:monthly-reports')->assertSuccessful();

        // Paused managers (Gulf Planner, Company Developer) are skipped.
        $managers = count(app(Team::class)->managers());
        $this->assertSame(5, $managers);
        $this->assertSame($managers, MonthlyReport::count());
        $this->assertTrue(Message::where('channel', 'direct:limo')->whereNull('user_id')->whereNull('agent')->exists());

        $report = MonthlyReport::where('agent', 'limo')->sole();
        $this->actingAs($owner)->get(route('reports'))->assertOk()->assertSee('Improvement report');
        $this->actingAs($owner)->get(route('reports.show', $report))->assertOk()->assertSee('Numbers and findings', false);
        $this->actingAs($owner)->get(route('reports.download', $report))->assertOk()->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');

        // Running again the same month asks nobody twice.
        $calls = $this->model->calls;
        $this->artisan('office:monthly-reports')->assertSuccessful();
        $this->assertSame($calls, $this->model->calls);
    }
}
