<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $screen === 'daily' ? 'Daily Challenge' : 'Question bank' }} · Foot90Quiz</title>
    @if($screen === 'daily')<link rel="stylesheet" href="{{ asset('admin-assets/flatpickr/flatpickr.min.css') }}">@endif
    @unless($screen === 'login')<link rel="stylesheet" href="{{ asset('admin-assets/quiz-ai.css') }}">@endunless
    <style>
        :root { color-scheme: dark; --page: #091311; --panel: #12201c; --line: #2b3d35; --text: #f1f5ee; --muted: #a8b9ae; --accent: #c7ff64; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--text); font: 16px/1.5 system-ui, sans-serif; }
        a { color: var(--accent); }
        h1, h2, p { margin: 0; }
        h1 { font-size: clamp(2rem, 6vw, 3.15rem); letter-spacing: -.055em; line-height: 1.05; }
        h2 { font-size: 1.2rem; }
        button, input, select, textarea { font: inherit; }
        :focus-visible { outline: 2px solid var(--accent); outline-offset: 3px; }
        .top, main { width: min(1200px, calc(100% - 32px)); margin-inline: auto; }
        header { border-bottom: 1px solid var(--line); }
        .top { display: flex; align-items: center; justify-content: space-between; min-height: 66px; gap: 12px; }
        .brand { color: var(--text); font-weight: 800; text-decoration: none; letter-spacing: -.04em; }
        .brand span { color: var(--accent); }
        main { padding-block: 36px 70px; }
        .heading { display: flex; justify-content: space-between; align-items: end; gap: 16px; flex-wrap: wrap; margin-bottom: 26px; }
        .heading p { margin-top: 9px; }
        .muted, .meta { color: var(--muted); }
        .layout { display: grid; grid-template-columns: minmax(190px, 230px) minmax(0, 1fr); gap: 20px; align-items: start; }
        .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 16px; }
        .packs { padding: 12px; }
        .packs h2 { padding: 8px 10px 12px; }
        .pack { display: flex; justify-content: space-between; gap: 8px; padding: 10px; margin-bottom: 3px; border-radius: 8px; color: var(--text); text-decoration: none; }
        .pack:hover, .pack[aria-current="page"] { background: #25382d; }
        .pack[aria-current="page"] { color: var(--accent); }
        .pack small { font-variant-numeric: tabular-nums; }
        .content { min-width: 0; }
        .filters { display: grid; grid-template-columns: minmax(0, 1fr) minmax(125px, 180px) auto; gap: 10px; align-items: end; padding: 16px; }
        label { display: grid; gap: 6px; color: var(--muted); font-weight: 600; font-size: .9rem; }
        input, select, textarea { width: 100%; color: var(--text); background: var(--page); border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; }
        textarea { resize: vertical; }
        .button { display: inline-flex; justify-content: center; align-items: center; min-height: 43px; padding: 8px 15px; border: 1px solid var(--line); border-radius: 8px; color: var(--text); background: var(--panel); text-decoration: none; font-weight: 700; cursor: pointer; }
        .primary { background: var(--accent); color: #14220b; border-color: var(--accent); }
        .results { border-top: 1px solid var(--line); padding: 10px 16px; font-size: .9rem; }
        .question { border-top: 1px solid var(--line); }
        .question summary { padding: 14px 16px; cursor: pointer; }
        .question summary:hover { background: #172a22; }
        .meta { display: block; padding-left: 17px; margin-top: 4px; font-size: .83rem; overflow-wrap: anywhere; }
        .question-content { padding: 0 16px 16px 33px; }
        .answers { padding-left: 23px; margin: 0 0 12px; }
        .correct { color: var(--accent); font-weight: 700; }
        .question-content p { margin-bottom: 9px; }
        .pages { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 16px; border-top: 1px solid var(--line); }
        .form-shell { width: min(700px, 100%); margin-inline: auto; }
        .login { max-width: 440px; margin-top: clamp(18px, 8vh, 100px); }
        .editor { padding: 22px; display: grid; gap: 15px; }
        .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .daily-round { display: grid; gap: 10px; margin: 0; padding-left: 26px; }
        .daily-cover { display: block; width: 100%; max-width: 420px; aspect-ratio: 16 / 9; object-fit: cover; border: 1px solid var(--line); border-radius: 10px; }
        .daily-cover-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; gap: 18px; }
        .daily-cover-fields { display: grid; gap: 9px; min-width: 0; }
        @media (max-width: 620px) { .daily-cover-layout { grid-template-columns: 1fr; } }
        .calendar-legend { display: flex; flex-wrap: wrap; gap: 8px 16px; color: var(--muted); font-size: .85rem; }
        .calendar-legend span { display: inline-flex; align-items: center; gap: 6px; }
        .calendar-legend span::before, .flatpickr-day.has-challenge::after { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--marker); }
        .calendar-scheduled { --marker: var(--accent); }
        .calendar-past { --marker: #87bffa; }
        .flatpickr-calendar { background: var(--panel); border: 1px solid var(--line); box-shadow: 0 8px 28px #0006; }
        .flatpickr-calendar.arrowTop::before, .flatpickr-calendar.arrowTop::after { border-bottom-color: var(--line); }
        .flatpickr-calendar.arrowBottom::before, .flatpickr-calendar.arrowBottom::after { border-top-color: var(--line); }
        .flatpickr-months .flatpickr-month, .flatpickr-current-month .flatpickr-monthDropdown-months { background: var(--panel); color: var(--text); }
        .flatpickr-current-month .numInput { border: 0; border-radius: 0; }
        .flatpickr-months .flatpickr-prev-month, .flatpickr-months .flatpickr-next-month { color: var(--text); fill: var(--text); }
        .flatpickr-weekday { color: var(--muted); }
        .flatpickr-day { color: var(--text); }
        .flatpickr-day.prevMonthDay, .flatpickr-day.nextMonthDay { color: var(--muted); }
        .flatpickr-day:hover, .flatpickr-day:focus { background: var(--line); border-color: var(--line); color: var(--text); }
        .flatpickr-day.selected, .flatpickr-day.selected:hover, .flatpickr-day.selected:focus { background: var(--accent); border-color: var(--accent); color: #14220b; }
        .flatpickr-day.has-challenge::after { position: absolute; bottom: 3px; left: 50%; translate: -50% 0; }
        .flatpickr-day.selected.has-challenge::after { background: #14220b; }
        .feedback { margin-bottom: 15px; padding: 12px 16px; background: #293a2b; border-radius: 8px; }
        .error { color: #ffd1c6; }
        @media (max-width: 720px) {
            .layout { grid-template-columns: 1fr; }
            .packs { display: flex; flex-wrap: wrap; gap: 4px; }
            .packs h2 { width: 100%; }
            .pack { background: var(--page); }
        }
        @media (max-width: 470px) { .filters, .pair { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
@php($adminRoute = fn ($page, $params = []) => route(\App\Http\Middleware\RequireQuizAdmin::routeName($page), $params))
<header>
    <div class="top">
        <a class="brand" href="{{ $adminRoute('index') }}">Foot<span>90</span>Quiz</a>
        @unless($screen === 'login')
            <div class="actions">
                <button id="open-quiz-ai" class="button" type="button" aria-haspopup="dialog" aria-controls="quiz-ai">AI drafts</button>
                <form method="post" action="{{ $adminRoute('logout') }}">@csrf<button class="button">Sign out</button></form>
            </div>
        @endunless
    </div>
</header>
<main>
    @if($screen === 'login')
        <section class="form-shell login">
            <div class="heading"><h1>Dashboard sign in</h1></div>
            <form class="panel editor" method="post" action="{{ $adminRoute('login') }}">
                @csrf
                @if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
                <label>Username<input name="username" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" required></label>
                <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                <button class="button primary">Sign in</button>
            </form>
        </section>
    @elseif($screen === 'daily')
        <section class="form-shell">
            <div class="heading">
                <h1>Daily Challenge</h1>
                <a href="{{ $adminRoute('index') }}">Question bank</a>
            </div>
            @if(session('saved'))<p class="feedback" role="status">{{ session('saved') }}</p>@endif
            @if($errors->any())<p class="feedback error" role="alert">{{ $errors->first() }}</p>@endif
            <form class="panel editor" method="get" action="{{ $adminRoute('daily') }}">
                <label>Date<input id="daily-date" name="day" type="date" value="{{ $day }}" aria-describedby="daily-calendar-legend" required></label>
                <div id="daily-calendar-legend" class="calendar-legend">
                    <span class="calendar-scheduled">Published</span>
                    <span class="calendar-past">Past challenge</span>
                </div>
                <div class="actions">
                    <button class="button">View schedule</button>
                    <a class="button primary" href="{{ $adminRoute('daily', ['day' => $nextOpenDay]) }}">New Daily Challenge</a>
                </div>
            </form>
            <form id="daily-cover-form" class="panel editor" style="margin-top: 12px" method="post" enctype="multipart/form-data" action="{{ $adminRoute('daily.cover.save', ['day' => $day]) }}">
                @csrf
                <input type="hidden" name="day" value="{{ $day }}">
                <h2>Daily Challenge cover</h2>
                <div class="daily-cover-layout">
                    <img class="daily-cover" src="{{ $cover ?? $adminRoute('daily.cover.default', ['day' => $day]) }}" alt="{{ $cover ? 'Current cover' : 'Default cover' }}">
                    <div class="daily-cover-fields">
                        <p class="muted" data-default-cover @if($cover) hidden @endif>This date uses the default cover until you upload an image.</p>
                        <label><span data-cover-label>{{ $cover ? 'Choose a replacement image' : 'Choose an image' }}</span>
                            <input type="file" name="cover" accept="image/jpeg,image/png,image/webp" required>
                        </label>
                        <p class="muted">JPG, PNG or WebP, up to 5 MB and 4,000 pixels per side.</p>
                        <div class="actions"><button class="button primary">{{ $cover ? 'Replace cover' : 'Upload cover' }}</button></div>
                        <p class="muted" role="status"></p>
                    </div>
                </div>
            </form>
            <form id="daily-questions-form" class="panel editor" style="margin-top: 12px" method="post" action="{{ $adminRoute('daily.save') }}">
                @csrf
                <input type="hidden" name="day" value="{{ $day }}">
                @php($labels = [1 => 'Easy', 2 => 'Medium', 3 => 'Hard'])
                @if($round)
                    <h2>Published questions</h2>
                    <ol class="daily-round">
                        @foreach($round as $question)
                            <li>{{ $question['prompt'] }}
                                <span class="meta">{{ $labels[\App\Services\QuizQuestionSelection::difficulty($question)] }} · {{ $question['id'] }}</span>
                            </li>
                        @endforeach
                    </ol>
                @elseif($locked)
                    <p class="muted">This date is closed.</p>
                @else
                    <h2>Write 10 original questions</h2>
                    <p class="muted">Write 2 easy, 2 medium and 6 hard questions exclusively for this challenge. Publishing locks the round for everyone, including offline players.</p>
                    <ol class="daily-round">
                        @foreach($levels as $index => $level)
                            <li>
                                <fieldset class="editor" data-ai-daily-slot="{{ $level }}">
                                    <legend>{{ $labels[$level] }}</legend>
                                    <label>Question <input name="questions[{{ $index }}][prompt]" value="{{ old('questions.'.$index.'.prompt') }}" maxlength="400" required></label>
                                    @foreach(['A', 'B', 'C', 'D'] as $choice => $letter)
                                        <label>Choice {{ $letter }} <input name="questions[{{ $index }}][options][]" value="{{ old('questions.'.$index.'.options.'.$choice) }}" maxlength="200" required></label>
                                    @endforeach
                                    <label>Correct choice
                                        <select name="questions[{{ $index }}][answer]" required>
                                            <option value="">Choose the correct answer</option>
                                            @foreach(['A', 'B', 'C', 'D'] as $choice => $letter)
                                                <option value="{{ $choice }}" @selected((string) old('questions.'.$index.'.answer') === (string) $choice)>{{ $letter }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>Answer explanation <textarea name="questions[{{ $index }}][fact]" maxlength="600" required>{{ old('questions.'.$index.'.fact') }}</textarea></label>
                                </fieldset>
                            </li>
                        @endforeach
                    </ol>
                    <button class="button primary">Publish challenge</button>
                @endif
            </form>
        </section>
    @elseif($screen === 'edit')
        @php($content = $question?->content ?? [])
        <section class="form-shell">
            <div class="heading">
                <h1>{{ $question?->exists ? 'Edit question' : 'Add question' }}</h1>
                <a href="{{ $adminRoute('index') }}">Question bank</a>
            </div>
            <form id="question-edit-form" class="panel editor" method="post" action="{{ $question?->exists ? $adminRoute('update', $question) : $adminRoute('store') }}">
                @csrf
                @if($question?->exists) @method('PUT') @endif
                @if($errors->any())
                    <ul class="error" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif
                <div class="pair">
                    <label>Pack<select name="pack" required>
                        @foreach($packs as $id => $name)<option value="{{ $id }}" @selected(old('pack', $content['pack'] ?? request('pack')) === $id)>{{ $name }}</option>@endforeach
                    </select></label>
                    <label>Category<input name="cat" maxlength="100" value="{{ old('cat', $content['cat'] ?? '') }}" required></label>
                </div>
                <label>Difficulty<select name="difficulty" required>
                    <option value="">Choose a level</option>
                    @foreach([1 => 'Easy', 2 => 'Medium', 3 => 'Hard'] as $level => $label)
                        <option value="{{ $level }}" @selected((string) old('difficulty', $content['difficulty'] ?? '') === (string) $level)>{{ $level }} · {{ $label }}</option>
                    @endforeach
                </select></label>
                <label>Question<textarea name="prompt" rows="2" maxlength="500" required>{{ old('prompt', $content['prompt'] ?? '') }}</textarea></label>
                <div class="pair">
                    @foreach(['A', 'B', 'C', 'D'] as $index => $letter)
                        <label>Answer {{ $letter }}<input name="options[]" maxlength="200" value="{{ old('options.'.$index, $content['options'][$index] ?? '') }}" required></label>
                    @endforeach
                </div>
                <label>Correct answer<select name="answer" required>
                    @foreach(['A', 'B', 'C', 'D'] as $index => $letter)<option value="{{ $index }}" @selected((string) old('answer', $content['answer'] ?? 0) === (string) $index)>{{ $letter }}</option>@endforeach
                </select></label>
                <label>Explanation<textarea name="fact" rows="3" maxlength="1500" required>{{ old('fact', $content['fact'] ?? '') }}</textarea></label>
                <label>Image URL<input name="image" type="url" value="{{ old('image', $content['image'] ?? '') }}"></label>
                <label>Who Am I? clues <span>One per line. Enter at least four or leave blank.</span><textarea name="clues" rows="4" maxlength="2000">{{ old('clues', implode("\n", $content['clues'] ?? [])) }}</textarea></label>
                <button class="button primary">Save question</button>
            </form>
        </section>
    @else
        @php($selected = $filters['pack'] ?? '')
        <div class="heading">
            <div><h1>Question bank</h1><p class="muted">{{ number_format($packCounts->sum()) }} questions across {{ count($packs) }} packs</p></div>
            <div class="actions">
                <a class="button" href="{{ $adminRoute('daily') }}">Daily Challenge</a>
                <a class="button primary" href="{{ $adminRoute('create', $selected !== '' ? ['pack' => $selected] : []) }}">Add question</a>
            </div>
        </div>
        @if(session('saved'))<p class="feedback" role="status">{{ session('saved') }}</p>@endif
        <div class="layout">
            <nav class="panel packs" aria-label="Question packs">
                <h2>Packs</h2>
                @foreach(['' => 'All packs'] + $packs as $id => $name)
                    <a class="pack" href="{{ $adminRoute('index', array_filter(['pack' => $id, 'q' => $filters['q'] ?? '', 'kind' => $filters['kind'] ?? ''], fn ($value) => $value !== '')) }}" @if($selected === $id) aria-current="page" @endif>
                        <span>{{ $name }}</span><small>{{ number_format($id === '' ? $packCounts->sum() : $packCounts->get($id, 0)) }}</small>
                    </a>
                @endforeach
            </nav>
            <section class="panel content" aria-label="Questions">
                <form class="filters" action="{{ $adminRoute('index') }}">
                    @if($selected !== '')<input type="hidden" name="pack" value="{{ $selected }}">@endif
                    <label>Search questions<input name="q" type="search" maxlength="120" placeholder="Question, answer, category or ID" value="{{ $filters['q'] ?? '' }}"></label>
                    <label>Question type<select name="kind">
                        <option value="">All types</option>
                        <option value="standard" @selected(($filters['kind'] ?? '') === 'standard')>Standard</option>
                        <option value="clues" @selected(($filters['kind'] ?? '') === 'clues')>Who Am I?</option>
                    </select></label>
                    <button class="button">Filter</button>
                </form>
                <p class="results muted">{{ $packs[$selected] ?? 'All packs' }} · {{ number_format($questions->total()) }} results</p>
                @forelse($questions as $question)
                    @php($content = $question->content)
                    <details class="question">
                        <summary><strong>{{ $content['prompt'] }}</strong><span class="meta">{{ $packs[$question->pack] ?? $question->pack }} · Level {{ $content['difficulty'] ?? 2 }} · {{ $content['cat'] }} · {{ $question->id }}</span></summary>
                        <div class="question-content">
                            <ol class="answers" type="A">
                                @foreach($content['options'] as $index => $option)
                                    <li @class(['correct' => $index === (int) $content['answer']])>{{ $option }} @if($index === (int) $content['answer']) <small>(correct)</small> @endif</li>
                                @endforeach
                            </ol>
                            <p>{{ $content['fact'] }}</p>
                            @if(!empty($content['clues']))<ol>@foreach($content['clues'] as $clue)<li>{{ $clue }}</li>@endforeach</ol>@endif
                            <a href="{{ $adminRoute('edit', $question) }}">Edit question</a>
                        </div>
                    </details>
                @empty
                    <p class="results">No questions found. <a href="{{ $adminRoute('index', $selected !== '' ? ['pack' => $selected] : []) }}">Clear filters</a></p>
                @endforelse
                @if($questions->hasPages())
                    <nav class="pages" aria-label="Results pages">
                        @if($questions->previousPageUrl())<a class="button" href="{{ $questions->previousPageUrl() }}">Previous</a>@endif
                        <span class="muted">Page {{ $questions->currentPage() }} of {{ $questions->lastPage() }}</span>
                        @if($questions->nextPageUrl())<a class="button" href="{{ $questions->nextPageUrl() }}">Next</a>@endif
                    </nav>
                @endif
            </section>
        </div>
    @endif
</main>
@unless($screen === 'login')
    @include('quiz-chatgpt-sidebar')
    <script src="{{ asset('admin-assets/quiz-ai.js') }}" defer></script>
@endunless
@if($screen === 'daily')
    <script src="{{ asset('admin-assets/flatpickr/flatpickr.min.js') }}"></script>
    <script>
        const publishedDays = new Set(@js($publishedDays));
        const today = @js($today);
        if (window.flatpickr) {
            flatpickr('#daily-date', {
                dateFormat: 'Y-m-d',
                disableMobile: true,
                onDayCreate(_selected, _text, picker, element) {
                    const date = picker.formatDate(element.dateObj, 'Y-m-d');
                    if (!publishedDays.has(date)) return;
                    const past = date < today;
                    element.classList.add('has-challenge', past ? 'calendar-past' : 'calendar-scheduled');
                    element.setAttribute('aria-label', element.getAttribute('aria-label') + (past ? ', past challenge' : ', published challenge'));
                },
            });
        }

        const form = document.getElementById('daily-cover-form');
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const button = form.querySelector('button');
            const status = form.querySelector('[role="status"]');
            button.disabled = true;
            status.textContent = 'Uploading cover…';
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                });
                const result = await response.json();
                if (!response.ok || !result.cover) {
                    status.textContent = result.errors?.cover?.[0] ?? 'The cover could not be saved. Please try again.';
                    return;
                }
                const preview = form.querySelector('img');
                preview.src = result.cover;
                preview.alt = 'Current cover';
                form.querySelector('[data-default-cover]').hidden = true;
                form.querySelector('[data-cover-label]').textContent = 'Choose a replacement image';
                form.querySelector('input[type="file"]').value = '';
                button.textContent = 'Replace cover';
                status.textContent = 'Cover saved.';
            } catch {
                status.textContent = 'The cover could not be saved. Please try again.';
            } finally {
                button.disabled = false;
            }
        });
    </script>
@endif
</body>
</html>
