<?php

namespace App\Console\Commands;

use App\Models\RegistrationInvite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Registration is closed (D22): a new association signs up through a
 * single-use link, bound to the email of its first organizer. The link is
 * printed once, to send by hand.
 */
class InviteAssociation extends Command
{
    protected $signature = 'tenants:invite
        {email : The email of the association\'s first organizer}
        {--days=14 : How many days the invite stays valid}';

    protected $description = 'Invite a new association to sign up, and print its link';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));

        // The same email rules as the sign-up form: an invite it would refuse is no use.
        $validator = Validator::make(
            ['email' => $email, 'days' => $this->option('days')],
            ['email' => 'required|email|max:255|unique:people,email', 'days' => 'required|integer|min:1|max:90'],
            ['email.unique' => 'This email already belongs to a person, and the sign-up form would refuse it.'],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $expiresAt = now()->addDays((int) $this->option('days'));
        $token = RegistrationInvite::issue($email, $expiresAt);

        $this->info("Invite for {$email}, valid until {$expiresAt->format('d/m/Y H:i T')}. Send this link; it is shown only now:");
        $this->line(route('register', ['invite' => $token]));

        return self::SUCCESS;
    }
}
