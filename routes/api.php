<?php

use App\Http\Controllers\DailyQuizCoverController;
use App\Http\Controllers\OfflineQuizController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\SocialSignInController;
use App\Http\Middleware\RequireQuizSignIn;
use App\Models\Question;
use App\Services\Foot90Pro;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['status' => 'ok']);
Route::get('/daily/cover', [DailyQuizCoverController::class, 'current'])->middleware('throttle:60,1');
Route::view('/daily/cover-credits', 'daily-cover-credits');
Route::get('/daily/covers/{file}', [DailyQuizCoverController::class, 'image'])
    ->where('file', '[a-zA-Z0-9]{40}\.(jpg|jpeg|png|webp)');
Route::get('/questions', fn () => [
    'questions' => Question::query()->whereIn('pack', ['europe', 'world'])
        ->orderBy('id')->get(['content'])->pluck('content'),
])->middleware('throttle:60,1');
Route::post('/guest', [PlayerController::class, 'guest'])->middleware('throttle:20,1');
Route::get('/leaderboard', [PlayerController::class, 'leaderboard'])->middleware('throttle:60,1');
Route::get('/auth/providers', [SocialSignInController::class, 'providers'])->middleware('throttle:60,1');
Route::get('/auth/native/providers', [SocialSignInController::class, 'nativeProviders'])->middleware('throttle:60,1');
Route::match(['get', 'post'], '/auth/social/{provider}/callback', [SocialSignInController::class, 'callback'])
    ->whereIn('provider', ['google', 'apple'])->middleware('throttle:30,1');
Route::post('/auth/social/finish', [SocialSignInController::class, 'finish'])->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    Route::post('/auth/social/{provider}/start', [SocialSignInController::class, 'start'])
        ->whereIn('provider', ['google', 'apple'])->middleware('throttle:12,1');
    Route::post('/auth/native/apple/start', [SocialSignInController::class, 'startApple'])->middleware('throttle:12,1');
    Route::post('/auth/native/{provider}', [SocialSignInController::class, 'nativeSignIn'])
        ->whereIn('provider', ['google', 'apple'])->middleware('throttle:12,1');
    Route::post('/auth/logout', [SocialSignInController::class, 'logout'])->middleware('throttle:12,1');
    Route::get('/profile', [PlayerController::class, 'show']);
    Route::get('/leaderboard/country', [PlayerController::class, 'countryLeaderboard']);
    Route::patch('/profile', [PlayerController::class, 'update']);
    Route::delete('/profile', [PlayerController::class, 'destroy']);
    Route::get('/subscription', fn (Request $request, Foot90Pro $pro) => $pro->status($request->user()))
        ->middleware('throttle:30,1');
    Route::middleware(RequireQuizSignIn::class)->group(function () {
        Route::post('/matches', [QuizController::class, 'start']);
        Route::post('/party/questions', [QuizController::class, 'partyQuestions']);
        Route::get('/offline/catalog/{pack}', [OfflineQuizController::class, 'catalog'])
            ->middleware('throttle:12,1');
        Route::post('/offline/matches', [OfflineQuizController::class, 'sync'])
            ->middleware('throttle:45,1');
        Route::post('/matches/{id}/{action}', [QuizController::class, 'advance'])
            ->whereUuid('id')->whereIn('action', ['answer', 'next', 'clue']);
        Route::post('/rooms', [RoomController::class, 'create']);
        Route::post('/rooms/{code}/realtime/auth', [RoomController::class, 'authorizeRealtime'])->where('code', '[A-Za-z0-9]{6}');
        Route::get('/rooms/{code}', [RoomController::class, 'show'])->where('code', '[A-Za-z0-9]{6}');
        Route::post('/rooms/{code}/{action}', [RoomController::class, 'advance'])
            ->where('code', '[A-Za-z0-9]{6}')->whereIn('action', ['join', 'start', 'answer', 'next', 'leave']);
    });
});
