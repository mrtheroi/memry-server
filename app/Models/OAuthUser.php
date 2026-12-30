<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A users row as Passport sees it. Passport and Sanctum both name their trait HasApiTokens with
 * incompatible methods, so User keeps Sanctum's and OAuth sign-ins use this model.
 */
class OAuthUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'users';

    protected $hidden = ['password', 'remember_token'];
}
