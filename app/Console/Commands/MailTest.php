<?php

namespace App\Console\Commands;

use App\Mail\OfficeMail;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Sends one test email to one office user, to prove the office can send email. Prints no address. */
#[Signature('office:mail-test {user : the office user id to send it to}')]
#[Description('Send a test email to one office user')]
class MailTest extends Command
{
    public function handle(): int
    {
        $user = User::find((int) $this->argument('user'));
        if ($user === null || $user->email === null) {
            $this->error('No such user with an email.');

            return self::FAILURE;
        }
        try {
            Mail::to($user->email)->send(new OfficeMail('The office can send email', [
                'This is a test from '.config('office.company.office_name').'. From now on, website changes that wait for a check are emailed to the people who approve them, and the owner gets the Thursday week report.',
            ], [], 'Open the office', route('website')));
        } catch (Throwable $e) {
            $this->error('Not sent: '.mb_substr($e->getMessage(), 0, 300));

            return self::FAILURE;
        }
        $this->info('Test email sent to user '.$user->id.' (mailer: '.config('mail.default').').');

        return self::SUCCESS;
    }
}
