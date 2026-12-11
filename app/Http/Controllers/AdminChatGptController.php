<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Services\ChatGptPlan;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class AdminChatGptController extends Controller
{
    private const SESSION_KEY = 'quiz_admin_chatgpt';

    private const ATTEMPT_KEY = 'quiz_admin_chatgpt_attempt';

    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION_KEY, self::ATTEMPT_KEY]);
    }

    public static function account(Request $request): ?string
    {
        return self::connection($request)['account'] ?? null;
    }

    public function connect(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $returnTo = $this->returnUrl($request);
        if (! $plan->configured()) {
            return redirect($returnTo)->with('chatgpt_status', 'ChatGPT plan access hasn’t been configured for this CMS.');
        }

        $attempt = [
            'admin' => (string) Auth::guard(RequireQuizAdmin::GUARD)->id(),
            'state' => Str::random(48),
            'nonce' => Str::random(48),
            'verifier' => Str::random(64),
            'expires' => now()->addMinutes(10)->timestamp,
            'return' => $returnTo,
        ];
        $request->session()->put(self::ATTEMPT_KEY, $attempt);

        return redirect()->away($plan->authorize($attempt));
    }

    public function callback(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $attempt = $request->session()->pull(self::ATTEMPT_KEY);
        $state = $request->query('state');
        $returnTo = $attempt['return'] ?? route(RequireQuizAdmin::routeName('index'), ['ai' => 1]);
        if (! $plan->configured() || ! $attempt || ! is_string($state) || ! hash_equals($attempt['state'], $state) ||
            $attempt['expires'] < now()->timestamp || $attempt['admin'] !== (string) Auth::guard(RequireQuizAdmin::GUARD)->id()) {
            return redirect($returnTo)->with('chatgpt_status', 'That connection attempt expired. Start again from the sidebar.');
        }
        $code = $request->query('code');
        if ($request->query('error') || ! is_string($code) || $code === '') {
            return redirect($returnTo)->with('chatgpt_status', 'ChatGPT plan access wasn’t granted.');
        }

        try {
            $connection = $plan->connect($code, $attempt);
            if ($connection === null) {
                return redirect($returnTo)->with('chatgpt_status', 'This account did not grant permission to use its ChatGPT plan.');
            }
            $request->session()->put(self::SESSION_KEY, Crypt::encrypt($connection + ['admin' => $attempt['admin']]));
        } catch (Throwable) {
            return redirect($returnTo)->with('chatgpt_status', 'Could not connect your ChatGPT account. Please try again.');
        }

        return redirect($returnTo)->with('chatgpt_status', 'ChatGPT plan connected.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        self::forget($request);

        return redirect($this->returnUrl($request))->with('chatgpt_status', 'ChatGPT disconnected.');
    }

    public function message(Request $request, ChatGptPlan $plan): JsonResponse
    {
        $connection = self::connection($request);
        if (! $connection || ! $plan->configured()) {
            return response()->json(['message' => 'Connect your ChatGPT plan before sending a prompt.'], 403);
        }
        $input = $request->validate([
            'daily' => ['required', 'boolean'],
            'messages' => ['required', 'array', 'list', 'max:8'],
            'messages.*' => ['required', 'array:role,content'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:30000'],
        ]);
        if (end($input['messages'])['role'] !== 'user') {
            return response()->json(['message' => 'Enter a prompt to continue.'], 422);
        }

        if ($connection['expires'] <= now()->timestamp + 20) {
            try {
                if (! $connection['refresh']) {
                    throw new \RuntimeException('The connection cannot be refreshed.');
                }
                $connection = $plan->renew($connection);
                $request->session()->put(self::SESSION_KEY, Crypt::encrypt($connection));
            } catch (Throwable) {
                self::forget($request);

                return response()->json(['message' => 'Reconnect ChatGPT to continue.'], 401);
            }
        }

        try {
            $text = $plan->draft($connection['access'], $input['messages'], $input['daily']);

            return response()->json(['text' => $text]);
        } catch (RequestException $error) {
            if (in_array($error->response->status(), [401, 403], true)) {
                self::forget($request);

                return response()->json(['message' => 'ChatGPT plan access was refused. Reconnect to continue.'], 401);
            }
            if ($error->response->status() === 429) {
                return response()->json(['message' => 'ChatGPT is rate-limited or your plan limit has been reached.'], 429);
            }
        } catch (Throwable) {
            // Responses can fail or end before returning a complete draft.
        }

        return response()->json(['message' => 'ChatGPT could not complete the draft. Please try again.'], 502);
    }

    private static function connection(Request $request): ?array
    {
        $stored = $request->session()->get(self::SESSION_KEY);
        if (! is_string($stored)) {
            return null;
        }
        try {
            $connection = Crypt::decrypt($stored);

            return ($connection['admin'] ?? null) === (string) Auth::guard(RequireQuizAdmin::GUARD)->id() ? $connection : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function returnUrl(Request $request): string
    {
        $target = $request->validate([
            'screen' => ['nullable', Rule::in(['daily', 'edit', 'library'])],
            'day' => ['nullable', 'date_format:Y-m-d'],
            'question' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9-]+$/'],
        ]);
        $params = ['ai' => 1];
        $page = match ($target['screen'] ?? 'library') {
            'daily' => 'daily',
            'edit' => isset($target['question']) ? 'edit' : 'create',
            default => 'index',
        };
        if ($page === 'daily' && isset($target['day'])) {
            $params['day'] = $target['day'];
        }
        if ($page === 'edit') {
            $params['question'] = $target['question'];
        }

        return route(RequireQuizAdmin::routeName($page), $params);
    }
}
