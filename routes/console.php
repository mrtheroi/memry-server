<?php

use App\Models\LoginCode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [LoginCode::class]])->daily();
Schedule::command('memory:prune-tokens')->daily();
Schedule::command('memory:prune-oauth')->daily()->when(fn () => config('memry.oauth.enabled'));
