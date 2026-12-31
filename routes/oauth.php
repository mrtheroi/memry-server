<?php

use App\Http\Controllers\Auth\OAuthSignInController;
use App\Http\Middleware\ProtectOAuthPages;
use Illuminate\Support\Facades\Route;

// Browser pages of the OAuth sign-in, loaded by OAuthServiceProvider only when OAuth is on.
Route::middleware([ProtectOAuthPages::class, 'web'])->prefix('oauth/login')->name('oauth.login')->group(function () {
    Route::view('/', 'oauth.login');
    Route::post('/', [OAuthSignInController::class, 'sendCode'])->middleware('throttle:auth-code')->name('.send');
    Route::get('/code', [OAuthSignInController::class, 'askForCode'])->name('.code');
    Route::post('/code', [OAuthSignInController::class, 'signIn'])->middleware('throttle:auth-token')->name('.verify');
    Route::post('/switch', [OAuthSignInController::class, 'switchAccount'])->name('.switch');
});
