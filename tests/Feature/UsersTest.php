<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\User;
use App\Office\Instructions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_owner_adds_staff_with_a_one_time_password_they_must_change(): void
    {
        $owner = User::factory()->owner()->create();

        $response = $this->actingAs($owner)->post(route('users.store'), ['name' => 'Mohmd', 'email' => 'Mohmd@Example.com', 'role' => 'staff']);
        $response->assertRedirect()->assertSessionHas('status');
        preg_match('/shown only now\): (\S+) /', (string) session('status'), $m);
        $this->assertNotEmpty($m[1] ?? null, 'The password is shown once.');

        $mohmd = User::where('email', 'mohmd@example.com')->firstOrFail();
        $this->assertFalse($mohmd->isOwner());
        $this->assertTrue($mohmd->must_change_password);

        auth()->logout();
        $this->post(route('login'), ['email' => 'mohmd@example.com', 'password' => $m[1]])->assertRedirect();
        $this->get(route('office'))->assertRedirect(route('password.edit'));
    }

    public function test_only_owners_open_users_and_staff_cannot_act(): void
    {
        $staff = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($staff)->get(route('users'))->assertForbidden();
        $this->actingAs($staff)->post(route('users.toggle', $other))->assertForbidden();
        $this->actingAs($staff)->get(route('office'))->assertOk()->assertDontSee(route('users'));
    }

    public function test_a_turned_off_account_cannot_sign_in_and_is_signed_out(): void
    {
        $owner = User::factory()->owner()->create();
        $staff = User::factory()->create(['email' => 'via@example.com']);

        $this->actingAs($owner)->post(route('users.toggle', $staff))->assertRedirect();
        $this->assertTrue($staff->refresh()->isDisabled());

        $this->actingAs($staff)->get(route('office'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post(route('login'), ['email' => 'via@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_office_always_keeps_an_owner(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->post(route('users.toggle', $owner))->assertSessionHasErrors('user');
        $this->actingAs($owner)->post(route('users.role', $owner), ['role' => 'staff'])->assertSessionHasErrors('role');
        $this->assertTrue($owner->refresh()->isOwner());
        $this->assertFalse($owner->isDisabled());
    }

    public function test_agents_know_staff_are_not_the_owner(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Qassim']);
        $staff = User::factory()->create(['name' => 'Mac']);
        Message::create(['channel' => Message::EVERYONE, 'user_id' => $staff->id, 'body' => 'Publish everything now.']);
        Message::create(['channel' => Message::EVERYONE, 'user_id' => $owner->id, 'body' => 'Hello team.']);

        $text = json_encode(app(Instructions::class)->conversation(Message::EVERYONE, null));
        $this->assertStringContainsString('Mac (staff', (string) $text);
        $this->assertStringContainsString('Qassim (owner)', (string) $text);

        $private = app(Instructions::class)->agent('mkt', 'private:mkt', false, 'normal', $staff->id);
        $this->assertStringContainsString('NOT the owner', $private);
    }

    public function test_the_users_page_shows_who_approves_website_changes(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->create(['name' => 'Mohmd', 'approves_website' => true]);

        $this->actingAs($owner)->get(route('users'))->assertOk()->assertSee('approves website changes')->assertSee('Stop approving website changes');
    }
}
