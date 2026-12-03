<?php

namespace Tests\Feature;

use App\Mail\OfficeMail;
use App\Models\User;
use App\Models\WebChange;
use App\Models\WebJob;
use App\Office\Website\WebsiteMail;
use App\Office\Website\WebsiteWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WebsiteEmailsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $mohmd;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner = User::factory()->owner()->create(['email' => 'owner@example.test']);
        $this->mohmd = User::factory()->create(['name' => 'Mohmd', 'email' => 'mohmd@example.test', 'approves_website' => true]);
    }

    private function waiting(?Carbon $at = null): WebChange
    {
        $job = WebJob::firstOrCreate(['title' => 'Home heading'], ['agent' => 'mkt', 'details' => 'x']);
        $change = WebChange::create(['web_job_id' => $job->id, 'kind' => 'text', 'wp_id' => 1, 'wp_title' => 'Home', 'after' => ['old' => 'a', 'new' => 'Welcome'], 'why_approval' => 'It is on the home page', 'status' => 'waiting']);
        if ($at !== null) {
            $change->forceFill(['created_at' => $at])->save();
        }

        return $change;
    }

    public function test_a_waiting_change_emails_mohmd_once_and_not_the_owner(): void
    {
        $this->waiting();
        $this->waiting();

        $this->assertSame(2, app(WebsiteMail::class)->alertNew());
        $this->assertSame(0, app(WebsiteMail::class)->alertNew());

        Mail::assertSent(OfficeMail::class, 1);
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $mail): bool => $mail->hasTo('mohmd@example.test') && ! $mail->hasTo('owner@example.test')
            && $mail->title === '2 website changes wait for your check' && str_contains($mail->items[0], 'It is on the home page'));
        $this->assertSame(0, WebChange::whereNull('alerted_at')->count());
    }

    public function test_the_it_manager_preparing_a_change_sends_the_email_after_his_turn(): void
    {
        $job = WebJob::create(['agent' => 'mkt', 'title' => 'Price', 'details' => 'x']);
        app(WebsiteWork::class)->propose($job, 'price', ['id' => 30, 'type' => 'product', 'title' => 'Car'], ['regular_price' => '20'], ['regular_price' => '25']);
        Mail::assertNothingSent();

        $this->app->terminate();
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $mail): bool => $mail->hasTo('mohmd@example.test') && str_contains($mail->items[0], 'price 25'));
    }

    public function test_the_owner_hears_only_of_changes_left_over_a_day(): void
    {
        $this->waiting(now()->subHours(3));
        $mail = app(WebsiteMail::class);
        $mail->alertNew();
        $this->assertSame(0, $mail->alertOwner());

        $this->travel(22)->hours();
        $this->assertSame(1, $mail->alertOwner());
        $this->assertSame(0, $mail->alertOwner());
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $m): bool => $m->hasTo('owner@example.test') && ! $m->hasTo('mohmd@example.test')
            && str_contains($m->title, 'Mohmd has not checked 1 website change for over a day'));
    }

    public function test_with_nobody_else_approving_the_owner_gets_the_first_email_and_no_late_one(): void
    {
        $this->mohmd->forceFill(['approves_website' => false])->save();
        $this->waiting(now()->subDays(2));
        $mail = app(WebsiteMail::class);

        $mail->alertNew();
        $this->assertSame(0, $mail->alertOwner());
        Mail::assertSent(OfficeMail::class, 1);
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $m): bool => $m->hasTo('owner@example.test'));
    }

    public function test_thursday_evening_mohmd_gets_the_it_week_with_pictures_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Asia/Bahrain'));
        $quick = $this->waiting(now()->subHours(2));
        $quick->update(['status' => 'applied', 'decided_by' => $this->mohmd->id, 'decided_at' => now()]);
        $slow = $this->waiting(now()->subHours(30));
        $slow->update(['status' => 'rejected', 'decided_by' => $this->mohmd->id, 'decided_at' => now()]);
        $this->waiting(now()->subHours(40));
        $quick->update(['applied_at' => now(), 'before_shot' => 'web-shots/1-before.jpg', 'after_shot' => 'web-shots/1-after.jpg']);
        $mail = app(WebsiteMail::class);

        $this->assertFalse($mail->weekly(Carbon::parse('2026-12-09 18:00', 'Asia/Bahrain'))); // Wednesday
        $this->assertFalse($mail->weekly(Carbon::parse('2026-12-10 12:00', 'Asia/Bahrain'))); // Thursday, too early
        $this->assertTrue($mail->weekly(Carbon::parse('2026-12-10 17:05', 'Asia/Bahrain')));
        $this->assertFalse($mail->weekly(Carbon::parse('2026-12-10 18:00', 'Asia/Bahrain')));

        Mail::assertSent(OfficeMail::class, 1);
        Mail::assertSent(OfficeMail::class, function (OfficeMail $m) use ($quick): bool {
            $text = implode("\n", $m->items);

            // The owner's week goes into the Secretary's Thursday report instead.
            return $m->hasTo('mohmd@example.test') && ! $m->hasTo('owner@example.test')
                && $m->title === 'Website this week: 1 change live, changes have waited over a day'
                && str_contains($text, 'Before: '.route('website.shot', [$quick, 'before']))
                && str_contains($text, 'After: '.route('website.shot', [$quick, 'after']))
                && str_contains($text, 'Mohmd: approved 1, not approved 1, put back 0.')
                && str_contains($text, 'decided within a day: 50%')
                && str_contains($text, 'Still waiting now: 1');
        });
    }

    public function test_a_quiet_week_sends_no_email(): void
    {
        $this->assertFalse(app(WebsiteMail::class)->weekly(Carbon::parse('2026-12-10 17:05', 'Asia/Bahrain')));
        Mail::assertNothingSent();
    }

    public function test_an_owner_marked_as_approver_gets_the_work_emails_and_the_other_owner_only_the_late_ones(): void
    {
        $this->mohmd->forceFill(['is_owner' => true])->save();
        $this->waiting(now()->subHours(25));
        $mail = app(WebsiteMail::class);

        $mail->alertNew();
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $m): bool => $m->hasTo('mohmd@example.test') && ! $m->hasTo('owner@example.test'));

        $this->assertSame(1, $mail->alertOwner());
        Mail::assertSent(OfficeMail::class, fn (OfficeMail $m): bool => $m->hasTo('owner@example.test') && ! $m->hasTo('mohmd@example.test') && str_contains($m->title, 'Mohmd has not checked'));

        // The Users page offers the switch on an owner's line too.
        $this->actingAs($this->owner)->get(route('users'))->assertOk()->assertSee('Stop approving website changes');
    }
}
