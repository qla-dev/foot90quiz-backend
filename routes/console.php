<?php

use App\Models\QuizAdmin;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('quiz-admin:password {username=qla.dev}', function (string $username) {
    $username = trim($username);
    if ($username === '' || mb_strlen($username) > 100) {
        $this->error('Enter a username of up to 100 characters.');

        return 1;
    }

    $password = $this->secret('Dashboard password', false);
    if (! is_string($password) || trim($password) === '' || strlen($password) > 72 || str_contains($password, "\0")) {
        $this->error('Enter a password of up to 72 bytes.');

        return 1;
    }

    QuizAdmin::upsert([
        'username' => $username,
        'password' => Hash::make($password),
    ], ['username'], ['password']);

    $this->info('Dashboard credentials saved.');

    return 0;
})->purpose('Create a dashboard admin or change their password');
