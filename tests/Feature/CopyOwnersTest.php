<?php

namespace Tests\Feature;

use App\Models\Fact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PDO;
use Tests\TestCase;

/** A new office starts with the other office's owners, same passwords, nothing printed. */
class CopyOwnersTest extends TestCase
{
    use RefreshDatabase;

    public function test_owners_are_copied_with_their_passwords_and_staff_are_not(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'office').'.sqlite';
        $other = new PDO('sqlite:'.$file);
        $other->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, password TEXT, is_owner INTEGER, approves_website INTEGER, must_change_password INTEGER, disabled_at TEXT)');
        $insert = $other->prepare('INSERT INTO users (name, email, password, is_owner, approves_website, must_change_password, disabled_at) VALUES (?, ?, ?, ?, ?, 0, ?)');
        $insert->execute(['Boss', 'boss@example.com', Hash::make('boss-secret'), 1, 0, null]);
        $insert->execute(['Mohmd', 'it@example.com', Hash::make('it-secret'), 1, 1, null]);
        $insert->execute(['Staff', 'staff@example.com', Hash::make('x'), 0, 0, null]);
        $insert->execute(['Approver', 'approver@example.com', Hash::make('x'), 0, 1, null]);
        $insert->execute(['Gone', 'gone@example.com', Hash::make('x'), 1, 0, '2026-12-01']);
        unset($other, $insert);

        $this->artisan('office:copy-owners', ['database' => $file])->expectsOutputToContain('Owners copied: 3')->assertSuccessful();
        $this->artisan('office:copy-owners', ['database' => $file])->expectsOutputToContain('Owners copied: 0')->assertSuccessful();

        $this->assertSame(['approver@example.com', 'boss@example.com', 'it@example.com'], User::orderBy('email')->pluck('email')->all());
        $this->assertFalse((bool) User::where('email', 'approver@example.com')->value('is_owner'), 'An approver stays an approver, not an owner.');
        $this->assertTrue(Hash::check('boss-secret', User::where('email', 'boss@example.com')->value('password')));
        $this->assertTrue((bool) User::where('email', 'it@example.com')->value('approves_website'));
        $this->assertTrue(User::where('email', 'boss@example.com')->firstOrFail()->isBoss());
        $this->assertTrue(Fact::exists(), 'The office starts with its basic facts.');
        @unlink($file);
    }
}
