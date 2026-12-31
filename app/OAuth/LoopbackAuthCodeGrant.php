<?php

namespace App\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Lets an app on the user's computer come back on any port of http://localhost, as Claude Code does.
 * The parent already allows it for 127.0.0.1 and [::1] (RFC 8252); everything else must still match exactly.
 */
class LoopbackAuthCodeGrant extends AuthCodeGrant
{
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        $asLoopbackIp = fn (string $uri) => preg_replace('#^http://localhost(?=[:/]|$)#D', 'http://127.0.0.1', $uri);
        $isLocalhost = fn (string $uri) => $asLoopbackIp($uri) !== $uri;

        if ($isLocalhost($redirectUri)) {
            // Only addresses registered as localhost, so it never stands in for a registered 127.0.0.1.
            $registered = array_map($asLoopbackIp, array_values(array_filter((array) $client->getRedirectUri(), $isLocalhost)));

            if ((new RedirectUriValidator($registered))->validateRedirectUri($asLoopbackIp($redirectUri))) {
                return;
            }
        }

        parent::validateRedirectUri($redirectUri, $client, $request);
    }
}
