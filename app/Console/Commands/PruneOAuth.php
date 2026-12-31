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
    /** Time to finish a first sign-in; passport:purge also keeps ended sign-ins this long. */
    private const KEEP_DAYS = 7;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->callSilently('passport:purge', ['--hours' => self::KEEP_DAYS * 24]);

        // Claude registers a new app on every connection, so they pile up. Apps with a secret were created by
        // the operator, never through /oauth/register.
        $pruned = DB::table('oauth_clients')
            ->whereNull('secret')
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->whereNotExists(fn ($query) => $query->from('oauth_access_tokens')->whereColumn('client_id', 'oauth_clients.id'))
            ->delete();

        $this->line("Pruned {$pruned} OAuth apps.");

        return self::SUCCESS;
    }
}
