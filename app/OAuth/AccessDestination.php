<?php

namespace App\OAuth;

/**
 * Where a redirect URI sends the access, in words for the consent page.
 */
class AccessDestination
{
    /**
     * Names the host only when every URL parser would agree on it. parse_url reads https://evil.test\@claude.ai
     * as claude.ai while browsers go to evil.test, so anything unusual is shown whole instead.
     */
    public static function describe(string $redirectUri): string
    {
        if (preg_match('~^https?://(?<host>[a-z0-9.-]+|\[[0-9a-f:.]+\])(?<port>:\d+)?(?:[/?#]|$)~iD', $redirectUri, $match) !== 1) {
            return $redirectUri;
        }

        $address = $match['host'].($match['port'] ?? '');

        return in_array(strtolower($match['host']), ['localhost', '127.0.0.1', '[::1]'], true)
            ? "an app on this computer ({$address})"
            : $address;
    }
}
