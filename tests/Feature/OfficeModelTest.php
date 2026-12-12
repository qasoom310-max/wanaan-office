<?php

namespace Tests\Feature;

use App\Console\Commands\Tick;
use App\Http\Middleware\KickOfficeTimer;
use App\Mail\OfficeMail;
use App\Models\AgentRun;
use App\Models\Message;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Models\WebJob;
use App\Office\AgentModel;
use App\Office\Routines;
use App\Office\Team;
use App\Office\Website\WebsiteWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * The office's operating model (owner, 2026-12-03): paused agents, agents talking
 * freely, the managers room only the boss reads, and the routines that run the week.
 */
class OfficeModelTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);
    }

    public function test_paused_agents_sit_out_until_the_owner_switches_them_on(): void
    {
        $team = app(Team::class);
        foreach (['txt', 'pic', 'vid', 'pln', 'dev'] as $agent) {
            $this->assertTrue($team->isPaused($agent), $agent);
        }
        $this->assertSame(['fin', 'limo', 'rent', 'it', 'mkt'], $team->managers());

        $team->switchAgent('txt', true);
        $team->switchAgent('res', false);
        $team->forgetNames();
        $this->assertFalse($team->isPaused('txt'));
        $this->assertTrue($team->isPaused('res'));

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->put(route('settings.agents'), ['on' => ['acc', 'fin', 'limo', 'rent', 'it', 'mkt', 'txt', 'pln']])->assertRedirect();
        $team->forgetNames();
        $this->assertSame(['sec', 'acc', 'fin', 'limo', 'rent', 'it', 'mkt', 'txt', 'pln'], $team->active());
    }

    public function test_only_the_boss_reads_and_writes_in_the_managers_room(): void
    {
        $boss = User::factory()->owner()->create();
        $mohmd = User::factory()->owner()->create(['name' => 'Mohmd']);
        $mohmd->forceFill(['approves_website' => true])->save();
        $staff = User::factory()->create();
        $this->assertTrue($boss->isBoss());
        $this->assertFalse($mohmd->isBoss());

        // A meeting in the room: every active manager takes a turn, nobody else.
        $this->actingAs($boss)->postJson(route('office.chat'), ['channel' => 'managers', 'body' => 'What would bring more airport trips?'])->assertOk();
        $this->assertEqualsCanonicalizing(['fin', 'limo', 'rent', 'it', 'mkt'], AgentRun::where('meeting', true)->pluck('agent')->all());
        $this->assertNull(Message::where('channel', 'managers')->first()->owner_id);

        foreach ([$mohmd, $staff] as $other) {
            $this->actingAs($other)->postJson(route('office.chat'), ['channel' => 'managers', 'body' => 'Let me in'])->assertNotFound();
            $this->actingAs($other)->getJson(route('office.history', ['channel' => 'managers']))->assertNotFound();
            $state = $this->actingAs($other)->getJson(route('office.state', ['after' => ['managers' => 0]]))->assertOk();
            $this->assertArrayNotHasKey('managers', $state->json('messages'));
            $this->actingAs($other)->get(route('desk'))->assertForbidden();
        }
        $this->actingAs($boss)->getJson(route('office.state', ['after' => ['managers' => 0]]))
            ->assertJsonPath('messages.managers.0.body', 'What would bring more airport trips?');
    }

    public function test_a_colleague_may_ask_one_more_colleague_but_never_further(): void
    {
        $owner = User::factory()->owner()->create();
        $this->model->useTools = [
            ['office_ask_colleague', ['colleague' => 'mkt', 'question' => 'What do we promote in January?']],
            ['office_ask_colleague', ['colleague' => 'res', 'question' => 'What do people search for in January?']],
            ['office_ask_colleague', ['colleague' => 'fin', 'question' => 'How much may we spend in January?']],
        ];

        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:it', 'body' => 'Plan January.'])->assertOk();

        // IT asked all three; each of them asked the other two (never IT, never itself);
        // those second-hand colleagues could ask nobody: 3 + 3 × 2 turns, no deeper.
        $this->assertSame(9, AgentRun::whereIn('agent', ['mkt', 'res', 'fin'])->count());
        $this->assertSame(3, AgentRun::where('agent', 'mkt')->count());
        $this->assertTrue(Message::where('agent', 'res')->where('body', 'like', '%Marketing Manager asked%')->exists());
    }

    public function test_the_week_runs_by_itself_in_the_managers_room_and_the_owner_gets_one_report(): void
    {
        Mail::fake();
        $boss = User::factory()->owner()->create(['email' => 'boss@example.test']);
        $this->model->answerWith = fn (string $instructions): string => str_contains($instructions, 'You are Secretary')
            ? "**A steady week.**\n**Money**\n- Limousine on target." : 'Done.';
        $routines = app(Routines::class);

        // Sunday 11:30 Bahrain: the sections and the marketing plan are due (Saturday's
        // brief too, one day late); Thursday's report is not.
        $this->travelTo(Carbon::parse('2026-12-06 11:30', 'Asia/Bahrain'));
        $this->assertSame(['trend-brief', 'limo-week', 'rent-week', 'marketing-plan'], $routines->runDue());
        $this->assertSame([], $routines->runDue(), 'Each routine runs once a week.');
        $this->assertSame(['res', 'limo', 'rent', 'mkt'], Message::where('channel', 'managers')->whereNotNull('agent')->orderBy('id')->pluck('agent')->all());
        $this->assertStringContainsString('Routine: Limousine week for Accounts', Message::where('channel', 'managers')->whereNull('agent')->orderBy('id')->skip(1)->first()->body);

        // Thursday: the Secretary's report, kept for the desk and emailed once.
        $this->travelTo(Carbon::parse('2026-12-10 15:20', 'Asia/Bahrain'));
        $this->assertContains('owner-report', $routines->runDue());
        $this->assertStringContainsString('Facts from the office', Message::where('channel', 'managers')->whereNull('agent')->latest('id')->first()->body);
        $this->assertStringContainsString('A steady week', Routines::latestReport()['message']->body);
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $m): bool => $m->hasTo('boss@example.test') && $m->title === 'Your week at Wanaan');
        $this->actingAs($boss)->get(route('desk'))->assertOk()->assertSee('A steady week');

        // A paused agent's routine is skipped, and a routine missed by days is not run late.
        app(Team::class)->switchAgent('res', false);
        $this->travelTo(Carbon::parse('2026-12-20 09:00', 'Asia/Bahrain'));
        $ran = $routines->runDue();
        $this->assertNotContains('trend-brief', $ran);
        $this->assertNotContains('owner-report', $ran);
        $this->assertTrue(Setting::read('routine:owner-report') === '2026-12-17');
    }

    public function test_a_routine_whose_turn_failed_is_tried_again_up_to_three_times(): void
    {
        User::factory()->owner()->create();
        $this->model->problem = 'The AI service is busy.';
        $routines = app(Routines::class);
        $this->travelTo(Carbon::parse('2026-12-06 11:30', 'Asia/Bahrain'));

        $this->assertContains('limo-week', $routines->runDue());
        $this->assertContains('limo-week', $routines->runDue(), 'Failed: tried again on the next beat.');
        $this->assertContains('limo-week', $routines->runDue(), 'Third and last try.');
        $this->assertNotContains('limo-week', $routines->runDue(), 'Three tries, then it waits for next week.');
        $this->assertSame('2026-12-06', Setting::read('routine:limo-week'));

        // One that works the first time is not run again.
        $this->model->problem = null;
        $this->travelTo(Carbon::parse('2026-12-13 11:30', 'Asia/Bahrain'));
        $this->assertContains('limo-week', $routines->runDue());
        $this->assertNotContains('limo-week', $routines->runDue());
    }

    public function test_a_request_the_it_manager_stopped_in_goes_back_to_him_by_itself(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Fix the airport page title', 'details' => 'x', 'status' => 'owner', 'it_reason' => 'The IT Manager stopped without finishing. He said: …']);
        $job->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();

        $this->assertSame(1, app(WebsiteWork::class)->retryStopped());
        $job->refresh();
        $this->assertSame('new', $job->status);
        $this->assertSame(1, $job->retries);
        $this->assertTrue(AgentRun::where('agent', 'it')->where('channel', 'web:'.$job->id)->exists());

        // A request left "with the IT Manager" with nobody working on it is woken too.
        $idle = WebJob::create(['agent' => 'mkt', 'title' => 'Hotel transfers page', 'details' => 'x', 'status' => 'new']);
        $idle->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        $this->app->terminate();
        $this->assertSame(1, app(WebsiteWork::class)->retryStopped());
        $this->assertSame(1, $idle->fresh()->retries);
    }

    public function test_each_person_lands_on_their_own_page_and_only_the_boss_answers_the_managers(): void
    {
        $boss = User::factory()->owner()->create();
        $mohmd = User::factory()->owner()->create();
        $mohmd->forceFill(['approves_website' => true])->save();
        $staff = User::factory()->create();
        $question = Question::create(['agent' => 'fin', 'question' => 'Which bank?', 'why' => 'Books.']);

        $this->actingAs($boss)->get('/')->assertRedirect(route('desk'));
        $this->actingAs($mohmd)->get('/')->assertRedirect(route('website'));
        $this->actingAs($staff)->get('/')->assertRedirect(route('office'));

        $this->actingAs($boss)->get(route('desk'))->assertOk()->assertSee('Which bank?')->assertSee('Managers room');
        $this->actingAs($mohmd)->get(route('website'))->assertOk()->assertSee('My approvals');
        $this->actingAs($staff)->get(route('questions'))->assertForbidden();
        $this->actingAs($staff)->get(route('office'))->assertOk()->assertDontSee('Managers room');
        $this->actingAs($mohmd)->post(route('questions.answer', $question), ['answer' => 'Al Salam'])->assertForbidden();
        $this->actingAs($boss)->post(route('questions.answer', $question), ['answer' => 'Al Salam'])->assertSessionHasNoErrors();
        $this->assertFalse($question->fresh()->isOpen());
    }

    public function test_the_office_starts_its_own_timer_when_the_cron_does_not(): void
    {
        $kick = new KickOfficeTimer;

        $this->assertTrue($kick->kick(), 'Never ran: it starts.');
        $this->assertNotNull(Setting::read(Tick::LAST));
        $this->assertFalse($kick->kick(), 'Just ran: not again for ten minutes.');

        $this->travel(11)->minutes();
        Cache::forget('office:timer-kick');
        $this->assertTrue($kick->kick());
    }
}
