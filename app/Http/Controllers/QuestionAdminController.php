<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireQuizAdmin;
use App\Models\Question;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QuestionAdminController extends Controller
{
    private const PACK_LABELS = [
        'europe' => 'European Football', 'premier' => 'Premier League',
        'laliga' => 'La Liga', 'serie-a' => 'Serie A', 'bundesliga' => 'Bundesliga',
        'ligue-1' => 'Ligue 1', 'champions' => 'UEFA Champions League', 'world' => 'World Football',
    ];

    public function loginForm(): View
    {
        return view('quiz-admin', ['screen' => 'login']);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $guard = Auth::guard(RequireQuizAdmin::GUARD);

        if (strlen($credentials['password']) > 72 || str_contains($credentials['password'], "\0") || ! $guard->attempt($credentials)) {
            throw ValidationException::withMessages(['username' => 'Incorrect username or password.']);
        }

        $request->session()->regenerate();
        $request->session()->put(RequireQuizAdmin::SESSION_KEY, $guard->hashPasswordForCookie($guard->user()->getAuthPassword()));

        return redirect()->route(RequireQuizAdmin::routeName('index'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard(RequireQuizAdmin::GUARD)->logout();
        AdminChatGptController::forget($request);
        $request->session()->forget(RequireQuizAdmin::SESSION_KEY);
        $request->session()->regenerate(true);

        return redirect()->route(RequireQuizAdmin::routeName('login'));
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'pack' => ['nullable', Rule::in(Question::PACKS)],
            'q' => ['nullable', 'string', 'max:120'],
            'kind' => ['nullable', Rule::in(['standard', 'clues'])],
        ]);
        $search = $filters['q'] ?? '';
        $query = Question::query();

        if (isset($filters['pack'])) {
            $query->where('pack', $filters['pack']);
        }
        if (isset($filters['kind'])) {
            $query->where('has_clues', $filters['kind'] === 'clues');
        }
        if ($search !== '') {
            $query->where(fn ($query) => $query->whereLike('id', "%{$search}%")
                ->orWhereLike('content->prompt', "%{$search}%")
                ->orWhereLike('content->cat', "%{$search}%")
                ->orWhereLike('content->options', "%{$search}%"));
        }

        return view('quiz-admin', [
            'screen' => 'library',
            'packs' => self::PACK_LABELS,
            'packCounts' => Question::query()->selectRaw('pack, count(*) as total')->groupBy('pack')->pluck('total', 'pack'),
            'filters' => $filters,
            'questions' => $query->orderBy('pack')->orderBy('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function edit(?Question $question = null): View
    {
        return view('quiz-admin', ['screen' => 'edit', 'question' => $question, 'packs' => self::PACK_LABELS]);
    }

    public function save(Request $request, ?Question $question = null): RedirectResponse
    {
        $input = $request->validate([
            'pack' => ['required', Rule::in(Question::PACKS)],
            'difficulty' => ['required', 'integer', 'between:1,3'],
            'cat' => ['required', 'string', 'max:100'],
            'prompt' => ['required', 'string', 'max:500'],
            'options' => ['required', 'array', 'list', 'size:4'],
            'options.*' => ['required', 'string', 'max:200'],
            'answer' => ['required', 'integer', 'between:0,3'],
            'fact' => ['required', 'string', 'max:1500'],
            'image' => ['nullable', 'url:http,https', 'max:1000'],
            'clues' => ['nullable', 'string', 'max:2000'],
        ]);
        $clues = preg_split('/\R\s*/', $input['clues'] ?? '', -1, PREG_SPLIT_NO_EMPTY);
        if ($clues !== [] && count($clues) < 4) {
            throw ValidationException::withMessages(['clues' => 'Enter at least four clues, one per line.']);
        }

        if ($question === null || ! $question->exists) {
            $question = new Question;
            $question->id = strtolower((string) Str::ulid());
        }
        $content = $question->content ?? [];
        if (($content['image'] ?? null) !== ($input['image'] ?? null)) {
            unset($content['imageAlt'], $content['imageCredit'], $content['imagePage'], $content['photoQuery']);
        }
        $content = array_replace($content, [
            ...$input, 'id' => $question->id, 'answer' => (int) $input['answer'], 'difficulty' => (int) $input['difficulty'],
        ]);
        unset($content['clues']);
        if ($clues !== []) {
            $content['clues'] = $clues;
        }
        if (empty($content['image'])) {
            unset($content['image']);
        }
        $question->pack = $input['pack'];
        $question->has_clues = $clues !== [];
        $question->content = $content;
        $question->save();

        return redirect()->route(RequireQuizAdmin::routeName('index'), ['pack' => $question->pack])->with('saved', 'Question saved.');
    }
}
