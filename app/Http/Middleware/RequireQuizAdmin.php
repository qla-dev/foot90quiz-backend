<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireQuizAdmin
{
    public const SESSION_KEY = 'quiz_admin';

    public function handle(Request $request, Closure $next): Response
    {
        $fingerprint = self::fingerprint();
        if ($fingerprint === null || ! hash_equals($fingerprint, (string) $request->session()->get(self::SESSION_KEY, ''))) {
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

    public static function fingerprint(): ?string
    {
        $password = config('quiz-admin.password');

        return is_string($password) && $password !== ''
            ? hash_hmac('sha256', $password, (string) config('app.key'))
            : null;
    }
}
