<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireQuizSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()->quizSignInMethods()) {
            return response()->json([
                'code' => 'sign_in_required',
                'message' => 'Sign in with Google or Apple to play.',
            ], 403);
        }

        return $next($request);
    }
}
