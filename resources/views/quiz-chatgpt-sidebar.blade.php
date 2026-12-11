@php
    $planConfigured = app(\App\Services\ChatGptPlan::class)->configured();
    $chatgptAccount = $planConfigured ? \App\Http\Controllers\AdminChatGptController::account(request()) : null;
    $chatgptReturn = array_filter(['screen' => $screen, 'day' => $day ?? null, 'question' => $question->id ?? null]);
@endphp
<dialog id="quiz-ai" class="quiz-ai" aria-labelledby="quiz-ai-title"
    data-open="{{ request()->boolean('ai') ? 'yes' : 'no' }}"
    data-message-url="{{ $adminRoute('chatgpt.message') }}"
    data-create-url="{{ $adminRoute('create', ['ai' => 1]) }}"
    data-mode="{{ $screen }}"
    data-day="{{ $day ?? '' }}">
    <div class="quiz-ai-shell">
        <header class="quiz-ai-heading">
            <h2 id="quiz-ai-title">AI drafts</h2>
            <button class="button" type="button" data-ai-close>Close</button>
        </header>
        <div class="quiz-ai-account">
            @if(session('chatgpt_status'))<p role="status">{{ session('chatgpt_status') }}</p>@endif
            @if($chatgptAccount)
                <div class="actions">
                    <p>Connected as <strong>{{ $chatgptAccount }}</strong></p>
                    <form method="post" action="{{ $adminRoute('chatgpt.disconnect') }}">
                        @csrf
                        @foreach($chatgptReturn as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <button class="button">Disconnect</button>
                    </form>
                </div>
                <a href="https://chatgpt.com/#settings/Usage" target="_blank" rel="noopener noreferrer">Manage ChatGPT usage</a>
            @elseif($planConfigured)
                <p>Connect your ChatGPT account to draft questions using your plan.</p>
                <a class="button primary" data-oai-siwc-button data-oai-siwc-button-client="{{ config('services.chatgpt_plan.client_id') }}"
                    href="{{ $adminRoute('chatgpt.connect', $chatgptReturn) }}">Continue with ChatGPT</a>
            @else
                <p>This CMS needs approved ChatGPT plan access to connect. You can draft in ChatGPT and paste the JSON below.</p>
                <a href="https://help.openai.com/en/articles/20001542-using-your-chatgpt-plan-in-other-apps-and-sites" target="_blank" rel="noopener noreferrer">How ChatGPT plan access works</a>
            @endif
        </div>

        <div class="quiz-ai-messages" role="log" aria-label="Drafting conversation" aria-live="polite"></div>

        <details class="quiz-ai-import" @unless($chatgptAccount) open @endunless>
            <summary>Draft JSON</summary>
            <label>Paste or edit JSON
                <textarea data-ai-json rows="6" spellcheck="false" placeholder='[{"prompt":"…","options":["…","…","…","…"],"answer":0,"fact":"…","difficulty":2,"cat":"Football history"}]'></textarea>
            </label>
            @if($screen === 'daily' && !$locked)
                <label class="quiz-ai-replace"><input type="checkbox" data-ai-replace> Allow replacing filled question slots</label>
            @endif
            <div class="actions">
                <button class="button" type="button" data-ai-copy-prompt>Copy drafting prompt</button>
                <button class="button" type="button" data-ai-copy-json>Copy JSON</button>
                @unless($screen === 'daily' && $locked)
                    <button class="button primary" type="button" data-ai-apply>{{ $screen === 'library' ? 'Open question draft' : 'Fill form' }}</button>
                @endunless
            </div>
        </details>

        @if($chatgptAccount)
            <form class="quiz-ai-compose">
                @csrf
                <label>Message<textarea name="prompt" rows="2" required maxlength="3000" placeholder="{{ $screen === 'daily' ? 'Draft a hard question about the 2004 Euros' : 'Draft a question about a Champions League final' }}"></textarea></label>
                @if($screen === 'edit' || ($screen === 'daily' && !$locked))
                    <label class="quiz-ai-replace"><input type="checkbox" name="includeForm"> Include current question fields</label>
                @endif
                <button class="button primary">Send</button>
            </form>
        @endif
        <p class="quiz-ai-status muted" role="status"></p>
    </div>
</dialog>
