<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\User;
use App\Office\AgentModel;
use App\Office\Spending;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * Each agent thinks with its own model (owner, 2026-12-12): Opus where judgement on
 * money matters, Sonnet for the rest, the owner may change any of them, and every run
 * is priced with the model it really used.
 */
class AgentModelsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);
    }

    public function test_each_agent_has_its_own_model_and_a_turn_uses_it(): void
    {
        $team = app(Team::class);
        $this->assertSame('claude-opus-5-5', $team->modelFor('fin'));
        $this->assertSame('claude-sonnet-5-5', $team->modelFor('mkt'));

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:mkt', 'body' => 'Plan the week.'])->assertOk();

        $this->assertSame('claude-sonnet-5-5', $this->model->lastLimits['model']);
        $this->assertSame('claude-sonnet-5-5', AgentRun::where('agent', 'mkt')->sole()->model);
    }

    public function test_the_owner_changes_a_model_in_settings_but_a_web_searcher_never_gets_one_without_search(): void
    {
        $owner = User::factory()->owner()->create();
        $team = app(Team::class);

        $this->actingAs($owner)->put(route('settings.agents'), [
            'on' => $team->active(),
            'model' => ['acc' => 'claude-haiku-5-5', 'res' => 'claude-haiku-5-5', 'fin' => 'claude-opus-5-5'],
        ])->assertRedirect();

        $this->app->forgetInstance(Team::class);
        $team = app(Team::class);
        $this->assertSame('claude-haiku-5-5', $team->modelFor('acc'));
        // The Trend Researcher searches the web; Haiku cannot, so he keeps his own Sonnet.
        $this->assertSame('claude-sonnet-5-5', $team->modelFor('res'));

        $this->actingAs($owner)->put(route('settings.agents'), ['model' => ['acc' => 'not-a-model']])->assertSessionHasErrors('model.acc');
        $this->actingAs($owner)->get(route('settings'))->assertSee('Sonnet 5.5')->assertDontSee('not-a-model');
    }

    public function test_every_run_is_priced_with_its_own_model(): void
    {
        AgentRun::create(['agent' => 'fin', 'channel' => 'everyone', 'status' => AgentRun::DONE, 'model' => 'claude-opus-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);
        AgentRun::create(['agent' => 'mkt', 'channel' => 'everyone', 'status' => AgentRun::DONE, 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);
        AgentRun::create(['agent' => 'acc', 'channel' => 'everyone', 'status' => AgentRun::DONE, 'model' => 'claude-haiku-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);

        $spending = app(Spending::class);
        $this->assertEqualsWithDelta(4.0, $spending->agentThisMonth('fin'), 0.0001);
        $this->assertEqualsWithDelta(2.0, $spending->agentThisMonth('mkt'), 0.0001);
        $this->assertEqualsWithDelta(0.1, $spending->agentThisMonth('acc'), 0.0001);
        $this->assertEqualsWithDelta(6.1, $spending->thisMonth(), 0.0001);
    }

    public function test_the_cost_report_shows_numbers_only(): void
    {
        AgentRun::create(['agent' => 'mkt', 'channel' => 'direct:mkt', 'status' => AgentRun::DONE, 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0]);

        $this->artisan('office:costs')
            ->expectsOutputToContain('Last 30 days: $2.00 over 1 runs.')
            ->expectsOutputToContain('private chat')
            ->expectsOutputToContain('claude-sonnet-5-5')
            ->assertSuccessful();
    }
}
