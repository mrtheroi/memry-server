@php
    // Passport already checked this address against the ones the client registered.
    $destination = parse_url($request->query('redirect_uri') ?? $client->redirect_uris[0], PHP_URL_HOST);
    $isLocal = in_array($destination, ['localhost', '127.0.0.1', '[::1]'], true);
@endphp
<x-oauth-page title="Allow access to your memry?">
    {{-- Any app can register under any name, so the destination is shown next to it. --}}
    <p>An app that calls itself <strong>{{ $client->name }}</strong> wants to connect to the memry account <strong>{{ $user->email }}</strong>.</p>
    <p>It will be able to:</p>
    <ul>
        @foreach ($scopes as $scope)
            <li>{{ $scope->description }}</li>
        @endforeach
    </ul>
    <p>Access will be sent to <strong>{{ $isLocal ? "an app on this computer ({$destination})" : $destination }}</strong>. Allow it only if you started this and recognize it.</p>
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
    <p class="note"><a href="{{ $request->fullUrlWithQuery(['prompt' => 'login']) }}">Use another account</a></p>
</x-oauth-page>
