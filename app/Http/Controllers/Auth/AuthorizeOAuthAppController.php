<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Support\Arr;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Passport's consent page, but an earlier permission is reused only for websites. Any program on the user's
 * computer can listen on a local port and pose as an app allowed before (RFC 8252, section 8.6).
 */
class AuthorizeOAuthAppController extends AuthorizationController
{
    protected function canReuseConsent(ServerRequestInterface $psrRequest, AuthorizationRequestInterface $authRequest): bool
    {
        $redirectUri = $authRequest->getRedirectUri() ?? Arr::first(Arr::wrap($authRequest->getClient()->getRedirectUri()));

        return str_starts_with(strtolower($redirectUri), 'https://') && parent::canReuseConsent($psrRequest, $authRequest);
    }
}
