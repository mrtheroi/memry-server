<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Token idle lifetime
    |--------------------------------------------------------------------------
    |
    | Days without use after which an access token stops authenticating
    | (measured from last_used_at, or created_at if never used). A token used
    | regularly never expires. For an absolute lifetime since creation, set
    | the Sanctum `expiration` (minutes) in config/sanctum.php.
    |
    */

    'tokens' => [
        'idle_days' => (int) env('MEMRY_TOKEN_IDLE_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | OAuth
    |--------------------------------------------------------------------------
    |
    | Lets browser-based MCP clients sign in with OAuth (Laravel Passport), next
    | to the Sanctum tokens of the CLI. Off by default: no OAuth route or guard
    | is registered, and the server never needs the Passport keys.
    |
    */

    'oauth' => [
        'enabled' => filter_var(env('MEMRY_OAUTH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

];
