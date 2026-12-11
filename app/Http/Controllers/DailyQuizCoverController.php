<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Services\DailyQuizCover;
use App\Services\StreakProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DailyQuizCoverController extends Controller
{
    public function current(): JsonResponse
    {
        $day = StreakProgress::day()->toDateString();

        return response()->json(['day' => $day, 'cover' => DailyQuizCover::forDay($day)])
            ->header('Cache-Control', 'no-store');
    }

    public function image(string $file): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = 'daily-covers/'.$file;
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Link' => '<'.url('/backend/api/daily/cover-credits').'>; rel="describedby"',
        ]);
    }

    public function defaultImage(Request $request): BinaryFileResponse
    {
        $input = $request->validate(['day' => ['required', 'date_format:Y-m-d']]);

        return response()->file(DailyQuizCover::defaultImage($input['day']), ['Content-Type' => 'image/jpeg']);
    }

    public function save(Request $request): JsonResponse|RedirectResponse
    {
        $input = $request->validate([
            'day' => ['required', 'date_format:Y-m-d'],
            'cover' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=4000,max_height=4000'],
        ]);
        $path = $input['cover']->store('daily-covers', 'local');
        if ($path === false) {
            throw ValidationException::withMessages(['cover' => 'The cover could not be saved. Please try again.']);
        }

        try {
            DB::transaction(function () use ($input, $path) {
                DB::table('daily_quiz_plans')->insertOrIgnore(['day' => $input['day']]);
                DB::table('daily_quiz_plans')->where('day', $input['day'])->update(['cover_path' => $path]);
            }, 3);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        if ($request->expectsJson()) {
            return response()->json(['cover' => DailyQuizCover::url($path)]);
        }

        return redirect()->route(RequireQuizAdmin::routeName('daily'), ['day' => $input['day']])
            ->with('saved', 'Daily Challenge cover saved.');
    }
}
