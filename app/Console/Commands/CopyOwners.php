<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use PDO;

/**
 * A new office starts with the owners of another office (the owner and Mohmd), so they
 * sign in with the passwords they already have and no password is made or printed.
 * The other office's database is only read.
 *
 *   php artisan office:copy-owners /path/to/other-office/database/database.sqlite
 */
#[Signature('office:copy-owners {database : the other office\'s database file}')]
#[Description("Copy another office's owners and website approvers (with their passwords) into this office")]
class CopyOwners extends Command
{
    public function handle(): int
    {
        $file = (string) $this->argument('database');
        if (! is_file($file) || realpath($file) === realpath((string) config('database.connections.sqlite.database'))) {
            $this->error('Give the OTHER office\'s database file.');

            return self::FAILURE;
        }

        $other = new PDO('sqlite:file:'.$file.'?mode=ro', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // The owners and the website approvers (Mohmd), as they are there.
        $rows = $other->query('SELECT name, email, password, is_owner, approves_website, must_change_password FROM users WHERE (is_owner = 1 OR approves_website = 1) AND disabled_at IS NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        $copied = 0;
        foreach ($rows as $row) {
            if (User::where('email', $row['email'])->exists()) {
                continue;
            }
            $user = new User(['name' => $row['name'], 'email' => $row['email']]);
            // Already a hash: stored as it is, so the same password works here.
            $user->setRawAttributes([...$user->getAttributes(), 'password' => $row['password']]);
            $user->is_owner = (bool) $row['is_owner'];
            $user->approves_website = (bool) $row['approves_website'];
            $user->must_change_password = (bool) $row['must_change_password'];
            $user->save();
            $copied++;
            if ($user->is_owner && ! $user->approves_website) {
                CreateOwner::startingWork($user);
            }
        }

        $this->info("Owners copied: {$copied} (of ".count($rows).').');

        return self::SUCCESS;
    }
}
