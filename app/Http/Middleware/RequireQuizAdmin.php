<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireQuizAdmin
{
    public const GUARD = 'quiz-admin';

    public const SESSION_KEY = 'quiz_admin_password_hash';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard(self::GUARD);
        $admin = $guard->user();
        if (! $admin || ! hash_equals($guard->hashPasswordForCookie($admin->getAuthPassword()), (string) $request->session()->get(self::SESSION_KEY, ''))) {
            $guard->logoutCurrentDevice();
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route(self::routeName('login'));
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public static function routeName(string $page): string
    {
        return (request()->routeIs('backend.quiz-admin.*') ? 'backend.quiz-admin.' : 'quiz-admin.').$page;
    }
}
