<?php

use App\Http\Controllers\AdminChatGptController;
use App\Http\Controllers\DailyQuizCoverController;
use App\Http\Controllers\DailyQuizPlanController;
use App\Http\Controllers\QuestionAdminController;
use App\Http\Middleware\RequireQuizAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

foreach (['admin' => 'quiz-admin.', 'backend/admin' => 'backend.quiz-admin.'] as $path => $name) {
    Route::prefix($path)->name($name)->controller(QuestionAdminController::class)->group(function () {
        Route::get('/login', 'loginForm')->name('login');
        Route::post('/login', 'login')->middleware('throttle:8,1');

        Route::middleware(RequireQuizAdmin::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/daily', [DailyQuizPlanController::class, 'show'])->name('daily');
            Route::post('/daily', [DailyQuizPlanController::class, 'save'])->name('daily.save');
            Route::get('/daily/default-image', [DailyQuizCoverController::class, 'defaultImage'])->name('daily.cover.default');
            Route::post('/daily/cover', [DailyQuizCoverController::class, 'save'])->name('daily.cover.save');
            Route::post('/logout', 'logout')->name('logout');
            Route::get('/chatgpt/connect', [AdminChatGptController::class, 'connect'])->middleware('throttle:12,1')->block(100, 10)->name('chatgpt.connect');
            Route::get('/chatgpt/callback', [AdminChatGptController::class, 'callback'])->middleware('throttle:12,1')->block(100, 10)->name('chatgpt.callback');
            Route::post('/chatgpt/disconnect', [AdminChatGptController::class, 'disconnect'])->block(100, 10)->name('chatgpt.disconnect');
            Route::post('/chatgpt/message', [AdminChatGptController::class, 'message'])->middleware('throttle:10,1')->block(100, 10)->name('chatgpt.message');
            Route::get('/questions/new', 'edit')->name('create');
            Route::post('/questions', 'save')->name('store');
            Route::get('/questions/{question}/edit', 'edit')->name('edit');
            Route::put('/questions/{question}', 'save')->name('update');
        });
    });
}
