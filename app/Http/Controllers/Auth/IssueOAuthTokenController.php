<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport revokes the old tokens and stores the new ones in separate steps. This makes them one step, and makes it
 * take turns with the removal of the connection, so a renewal under way cannot outlive the removal.
 */
class IssueOAuthTokenController extends AccessTokenController
{
    public function issueToken(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse): Response
    {
        // Read as Passport does. A client id in the query string is ignored there, so it must not decide the lock.
        $clientId = ((array) $psrRequest->getParsedBody())['client_id'] ?? request()->getUser();

        return DB::transaction(function () use ($clientId, $psrRequest, $psrResponse) {
            if (Str::isUuid($clientId)) {
                // The counterpart is the lock in OAuthConnections::disconnect().
                DB::table('oauth_clients')->where('id', $clientId)->sharedLock()->first();
            }

            return parent::issueToken($psrRequest, $psrResponse);
        });
    }
}
