<?php

namespace Tests\Feature;

use App\Console\Commands\Tick;
use App\Models\AgentRun;
use App\Models\Goal;
use App\Models\Message;
use App\Models\Mission;
use App\Models\Scorecard;
use App\Models\User;
use App\Office\AgentModel;
use App\Office\Missions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * Goals and missions (owner, 2026-12-12): a goal behind pace wakes its manager, who starts
 * a mission; the mission wakes its manager by itself, step after step, in a room only the
 * boss reads — without anyone chatting.
 */
class MissionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);
        $this->travelTo(Carbon::parse('2026-12-15 08:00', 'Asia/Bahrain'));
    }

    private function scorecard(float $limousine): void
    {
        Scorecard::create(['day' => '2026-12-15', 'data' => ['all' => ['limousine' => ['month_value' => $limousine]]]]);
    }

    public function test_a_goal_behind_wakes_its_manager_who_starts_a_mission_that_then_runs_by_itself(): void
    {
        $goal = Goal::where('agent', 'limo')->sole();
        $this->assertSame('limousine.month_value', $goal->metric, 'Wanaan starts with the Limousine 20k goal.');
        // Day 15 of 31: 20,000 should be about 9,677 by now; 5,000 is behind.
        $this->scorecard(5000);
        $this->model->useTools = [['mission_start', ['goal_id' => $goal->id, 'title' => 'Win back hotel transfers', 'plan' => 'Call the 5 hotels that booked last year.', 'first_step' => 'List last year\'s hotel customers from the ERP.', 'wake_in_hours' => 3]]];

        $missions = app(Missions::class);
        $this->assertSame([$goal->id], $missions->raiseBehindGoals());
        $this->assertSame([], $missions->raiseBehindGoals(), 'Raised once, not every beat.');
        $this->assertStringContainsString('BEHIND', $this->model->lastInstructions.Message::where('channel', 'managers')->first()->body);

        $mission = Mission::sole();
        $this->assertSame('limo', $mission->agent);
        $this->assertSame(Mission::OPEN, $mission->status);
        $this->assertTrue($mission->wake_at->equalTo(now()->addHours(3)));
        $this->assertStringContainsString('Call the 5 hotels', Message::where('channel', 'mission:'.$mission->id)->first()->body);

        // Not due yet: nothing wakes. Three hours later it wakes by itself in its room.
        $this->model->useTools = [];
        $this->assertSame([], $missions->wakeDue());
        $this->travel(3)->hours();
        $this->model->useTools = [['mission_next', ['next_step' => 'Call the first two hotels.', 'wake_in_hours' => 24]]];
        $this->assertSame([$mission->id], $missions->wakeDue());
        $mission->refresh();
        $this->assertSame('Call the first two hotels.', $mission->next_step);
        $this->assertTrue($mission->wake_at->equalTo(now()->addHours(24)));
        $this->assertStringContainsString('Your plan: Call the 5 hotels', $this->model->lastInstructions);
        $this->assertContains('mission_close', $this->model->offeredTools);
        $this->assertTrue(AgentRun::where('channel', 'mission:'.$mission->id)->where('agent', 'limo')->exists());

        // A turn that says nothing about what is next wakes again in 48 hours.
        $this->travel(24)->hours();
        $this->model->useTools = [];
        $missions->wakeDue();
        $this->assertTrue($mission->refresh()->wake_at->equalTo(now()->addHours(48)));
        $this->assertSame(2, $mission->turns);

        // A goal with a mission working on it is not raised again.
        $this->travel(4)->days();
        Scorecard::create(['day' => now('Asia/Bahrain')->toDateString(), 'data' => ['all' => ['limousine' => ['month_value' => 5000]]]]);
        $this->assertSame([], $missions->raiseBehindGoals());

        // Closed, it never wakes again.
        $this->model->useTools = [['mission_close', ['outcome' => 'done', 'result' => 'Two hotels signed.']]];
        $missions->wakeDue();
        $this->assertSame(Mission::DONE, $mission->refresh()->status);
        $this->assertNull($mission->wake_at);
        $this->travel(5)->days();
        $this->assertSame([], $missions->wakeDue());
    }

    public function test_a_goal_on_pace_raises_nothing_and_employees_cannot_start_missions(): void
    {
        $this->scorecard(12000);
        $this->assertSame([], app(Missions::class)->raiseBehindGoals());

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:res', 'body' => 'Hi'])->assertOk();
        $this->assertNotContains('mission_start', $this->model->offeredTools);
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:limo', 'body' => 'Hi'])->assertOk();
        $this->assertContains('mission_start', $this->model->offeredTools);
        $this->assertStringContainsString('Goal #', $this->model->lastInstructions);
    }

    public function test_only_the_boss_sees_goals_and_mission_rooms_and_can_talk_and_stop(): void
    {
        $mission = Mission::create(['agent' => 'limo', 'title' => 'Hotel transfers', 'plan' => 'Plan', 'status' => Mission::OPEN, 'next_step' => 'Call', 'wake_at' => now()->addDay()]);
        Message::create(['channel' => $mission->channel(), 'owner_id' => null, 'user_id' => null, 'body' => 'Secret mission talk']);
        $staff = User::factory()->create();
        $boss = User::factory()->owner()->create();

        $this->actingAs($staff)->get(route('goals'))->assertForbidden();
        $this->actingAs($staff)->get(route('goals.mission', $mission))->assertForbidden();
        $this->actingAs($staff)->postJson(route('office.chat'), ['channel' => $mission->channel(), 'body' => 'Hi'])->assertNotFound();
        $this->assertArrayNotHasKey($mission->channel(), (array) $this->actingAs($staff)->getJson(route('office.state', ['after' => [$mission->channel() => 0]]))->json('messages'));

        $this->actingAs($boss)->get(route('goals'))->assertOk()->assertSee('Limousine: 20,000 BHD a month')->assertSee('Hotel transfers');
        $this->actingAs($boss)->get(route('goals.mission', $mission))->assertOk()->assertSee('Secret mission talk', false);
        $this->actingAs($boss)->postJson(route('office.chat'), ['channel' => $mission->channel(), 'body' => 'Try the airport hotels first.'])->assertOk();
        $this->assertTrue(AgentRun::where('channel', $mission->channel())->where('agent', 'limo')->exists(), 'The mission\'s manager answers the boss.');

        $this->actingAs($boss)->post(route('goals.mission.drop', $mission))->assertRedirect();
        $this->assertSame(Mission::DROPPED, $mission->refresh()->status);
        $this->assertNull($mission->wake_at);
    }

    public function test_the_boss_adds_and_changes_goals(): void
    {
        $boss = User::factory()->owner()->create();
        $this->actingAs($boss)->post(route('goals.store'), ['title' => 'Rent a car: 20,000 BHD', 'metric' => 'rental.month_value', 'target' => 20000, 'agent' => 'rent'])->assertRedirect(route('goals'));
        $goal = Goal::where('agent', 'rent')->sole();
        $this->actingAs($boss)->post(route('goals.update', $goal), ['title' => 'Rent a car: 25,000 BHD', 'metric' => 'rental.month_value', 'target' => 25000, 'agent' => 'rent', 'paused' => 1])->assertRedirect();
        $this->assertSame(Goal::PAUSED, $goal->refresh()->status);
        $this->assertEquals(25000, (float) $goal->target);
        $this->actingAs($boss)->post(route('goals.store'), ['title' => 'x', 'metric' => 'made.up', 'target' => 1, 'agent' => 'rent'])->assertSessionHasErrors('metric');
        $this->actingAs($boss)->post(route('goals.store'), ['title' => 'x', 'metric' => 'rental.month_value', 'target' => 1, 'agent' => 'res'])->assertSessionHasErrors('agent');
    }

    public function test_the_timer_wakes_missions(): void
    {
        Mission::create(['agent' => 'limo', 'title' => 'A', 'plan' => 'P', 'status' => Mission::OPEN, 'next_step' => 'Go', 'wake_at' => now()->subMinute()]);
        $this->artisan('office:tick')->expectsOutputToContain('Missions woken: 1')->assertSuccessful();
        $this->assertNotNull(Tick::LAST);
    }
}
