<x-oauth-page title="Allow access to your memry?">
    {{-- Any app can register under any name, so the destination is shown next to it. --}}
    <p>An app that calls itself <strong><bdi>{{ $client->name }}</bdi></strong> wants to connect to the memry account <strong>{{ $user->email }}</strong>.</p>
    <p>It will be able to:</p>
    <ul>
        {{-- Every scope, not only the requested ones: an app may ask for none or for "*". --}}
        @foreach (\Laravel\Passport\Passport::scopes() as $scope)
            <li>{{ $scope->description }}</li>
        @endforeach
    </ul>
    <p>Access will be sent to <strong id="destination">{{ \App\OAuth\AccessDestination::describe($request->query('redirect_uri') ?? $client->redirect_uris[0]) }}</strong>. Allow it only if you started this and recognize it.</p>
    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
        @csrf
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Allow access</button>
    </form>
    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button class="secondary" type="submit">Cancel</button>
    </form>
    <form method="POST" action="{{ route('oauth.login.switch', $request->query()) }}">
        @csrf
        <button class="link" type="submit">Use another account</button>
    </form>
</x-oauth-page>
