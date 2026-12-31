<?php

namespace App\Console\Commands;

use App\Models\User;
use App\OAuth\OAuthConnections;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('memory:revoke {email : Email of the user whose tokens are revoked}')]
#[Description('Revoke every token and OAuth connection of a user, disconnecting all their agents')]
class RevokeMemoryTokens extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OAuthConnections $connections): int
    {
        $email = Str::lower(trim($this->argument('email')));
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error("User {$email} not found.");

            return self::FAILURE;
        }

        $revoked = $user->tokens()->delete();

        $this->line("Revoked {$revoked} tokens.");

        if ($removed = $connections->disconnectAll($user->id)) {
            $this->line("Removed {$removed} OAuth connections.");
        }

        return self::SUCCESS;
    }
}
