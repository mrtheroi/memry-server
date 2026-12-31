<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('memory:prune-oauth')]
#[Description('Delete ended OAuth sign-ins, and self-registered apps left with none')]
class PruneOAuth extends Command
{
    /** Time for a new app to finish its first sign-in. */
    private const KEEP_DAYS = 7;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Apps go before tokens. A renewal revokes its old tokens before storing the new ones, so purging first could
        // leave an app in use looking abandoned.
        //
        // Claude registers a new app on every connection, so they pile up. Apps with a secret were created by
        // the operator, never through /oauth/register.
        $pruned = DB::table('oauth_clients')
            ->whereNull('secret')
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->whereNotExists(fn ($query) => $query->from('oauth_access_tokens')->whereColumn('client_id', 'oauth_clients.id'))
            ->whereNotExists(fn ($query) => $query->from('oauth_auth_codes')->whereColumn('client_id', 'oauth_clients.id'))
            ->delete();

        $this->callSilently('passport:purge');

        $this->line("Pruned {$pruned} OAuth apps.");

        return self::SUCCESS;
    }
}
