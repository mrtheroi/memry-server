<?php

namespace App\OAuth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The apps a user has connected by signing in with OAuth. Claude registers a new app on every connection,
 * so one app is one connection.
 */
class OAuthConnections
{
    /**
     * Apps that can still use or renew their access, the most recently active first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function of(int $userId): Collection
    {
        return DB::table('oauth_access_tokens as access')
            ->join('oauth_clients as app', 'app.id', '=', 'access.client_id')
            ->leftJoin('oauth_refresh_tokens as renewal', fn ($join) => $join
                ->on('renewal.access_token_id', '=', 'access.id')
                ->where('renewal.revoked', false)
                ->where('renewal.expires_at', '>', now()))
            ->where('access.user_id', $userId)
            ->where(fn ($query) => $query
                ->whereNotNull('renewal.id')
                ->orWhere(fn ($query) => $query->where('access.revoked', false)->where('access.expires_at', '>', now())))
            ->groupBy('app.id', 'app.name', 'app.redirect_uris', 'app.created_at')
            ->orderByRaw('max(access.created_at) desc, app.id')
            ->selectRaw('app.id, app.name, app.redirect_uris, app.created_at, max(access.created_at) as last_active_at, max(coalesce(renewal.expires_at, access.expires_at)) as expires_at')
            ->get()
            ->map(fn (object $row) => [
                'id' => $row->id,
                'name' => $row->name,
                // Apps choose their own name, so where the access goes is what identifies them.
                'destination' => collect(json_decode($row->redirect_uris, true))->map(AccessDestination::describe(...))->unique()->implode(', '),
                'created_at' => Carbon::make($row->created_at),
                'last_active_at' => Carbon::make($row->last_active_at),
                'expires_at' => Carbon::make($row->expires_at),
            ]);
    }

    /**
     * Ends the access of one app to this user's account. False when the user never connected it.
     */
    public function disconnect(int $userId, string $clientId): bool
    {
        return DB::transaction(function () use ($userId, $clientId) {
            // Takes turns with IssueOAuthTokenController: a renewal under way ends first and its token is deleted
            // below, and a later one finds nothing to renew.
            DB::table('oauth_clients')->where('id', $clientId)->lockForUpdate()->first();

            // Renewals go with their access token.
            $deleted = DB::table('oauth_access_tokens')->where('user_id', $userId)->where('client_id', $clientId)->delete();

            DB::table('oauth_auth_codes')->where('user_id', $userId)->where('client_id', $clientId)->delete();

            // The app stays if the operator created it (it has a secret) or another user connects through it.
            DB::table('oauth_clients')
                ->where('id', $clientId)
                ->whereNull('secret')
                ->whereNotExists(fn ($query) => $query->from('oauth_access_tokens')->whereColumn('client_id', 'oauth_clients.id'))
                ->whereNotExists(fn ($query) => $query->from('oauth_auth_codes')->whereColumn('client_id', 'oauth_clients.id'))
                ->delete();

            return $deleted > 0;
        });
    }

    /**
     * Also cancels sign-ins the user allowed that the app has not finished, which are not counted.
     */
    public function disconnectAll(int $userId): int
    {
        return DB::table('oauth_access_tokens')->where('user_id', $userId)->select('client_id')
            ->union(DB::table('oauth_auth_codes')->where('user_id', $userId)->select('client_id'))
            ->pluck('client_id')
            ->filter(fn (string $clientId) => $this->disconnect($userId, $clientId))
            ->count();
    }
}
