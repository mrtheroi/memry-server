<x-oauth-page title="Sign in to memry">
    <p>We will email you a 6-digit code. If you are new, this creates your account.</p>
    <form method="POST" action="{{ route('oauth.login.send') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" maxlength="255" required autofocus @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
        @error('email')<p class="error" id="email-error" role="alert">{{ $message }}</p>@enderror
        <button type="submit">Send code</button>
    </form>
</x-oauth-page>
