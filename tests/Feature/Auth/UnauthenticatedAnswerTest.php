<?php

afterEach(function () {
    unset($_SERVER['MEMRY_OAUTH_ENABLED']);
});

test('a missing or bad token gets a JSON 401 whatever the client accepts', function (string $oauth, string $method, string $uri) {
    $_SERVER['MEMRY_OAUTH_ENABLED'] = $oauth;
    $this->refreshApplication();
    usePassportKeys();

    foreach ([[], ['Authorization' => 'Bearer junk']] as $headers) {
        app('auth')->forgetGuards();
        $this->flushHeaders()->call($method, $uri, server: $this->transformHeadersToServerVars($headers + ['Accept' => '*/*']))
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }
})->with(['off' => 'false', 'on' => 'true'])->with([['POST', '/mcp/memory'], ['GET', '/api/me'], ['GET', '/api/context?project=p']]);
