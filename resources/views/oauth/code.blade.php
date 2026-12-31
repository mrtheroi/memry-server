<x-oauth-page title="Check your email">
    <p>Enter the 6-digit code we sent to <strong>{{ $email }}</strong>. It expires in {{ \App\Models\LoginCode::TTL_MINUTES }} minutes.</p>
    <form method="POST" action="{{ route('oauth.login.verify') }}">
        @csrf
        <label for="code">Code</label>
        <input id="code" class="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
        @error('code')<p class="error" id="code-error" role="alert">{{ $message }}</p>@enderror
        <button type="submit">Sign in</button>
    </form>
    <p class="note"><a href="{{ route('oauth.login') }}">Use another email or get a new code</a></p>
</x-oauth-page>
