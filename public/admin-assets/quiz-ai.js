const sidebar = document.getElementById('quiz-ai');
const openDrafts = document.getElementById('open-quiz-ai');
const draftJson = sidebar.querySelector('[data-ai-json]');
const importPanel = sidebar.querySelector('.quiz-ai-import');
const messages = sidebar.querySelector('.quiz-ai-messages');
const status = sidebar.querySelector('.quiz-ai-status');
const daily = sidebar.dataset.mode === 'daily';
const pendingDraftKey = 'foot90-admin-pending-question';
let history = [];

function readDrafts(text) {
    const json = JSON.parse(text.trim().replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, ''));
    const entries = Array.isArray(json) ? json : json?.questions ?? [json];
    if (!Array.isArray(entries) || entries.length < 1 || entries.length > 10) {
        throw new Error('Use one question object or an array of up to 10 questions.');
    }

    const isText = (value, max) => typeof value === 'string' && value.trim().length > 0 && value.length <= max;
    return entries.map((entry, index) => {
        const { prompt, options, answer, fact, difficulty, cat } = entry ?? {};
        if (!isText(prompt, daily ? 400 : 500) || !isText(fact, daily ? 600 : 1500) ||
            !Array.isArray(options) || options.length !== 4 || !options.every(option => isText(option, 200)) ||
            new Set(options.map(option => option.trim().toLowerCase())).size !== 4 ||
            !Number.isInteger(answer) || answer < 0 || answer > 3 ||
            (difficulty !== undefined && ![1, 2, 3].includes(difficulty)) ||
            (cat !== undefined && !isText(cat, 100))) {
            throw new Error(`Check the prompt, four different options, answer index and explanation in question ${index + 1}.`);
        }
        return { prompt, options, answer, fact, difficulty, cat };
    });
}

function writeQuestion(form, draft) {
    form.querySelector('[name$="prompt"], [name$="[prompt]"]').value = draft.prompt;
    form.querySelectorAll('input[name$="options[]"], input[name$="[options][]"]').forEach((field, index) => {
        field.value = draft.options[index];
    });
    form.querySelector('select[name$="answer"], select[name$="[answer]"]').value = draft.answer;
    form.querySelector('[name$="fact"], [name$="[fact]"]').value = draft.fact;
    if (!daily) {
        if (draft.difficulty !== undefined) form.elements.difficulty.value = draft.difficulty;
        if (draft.cat !== undefined) form.elements.cat.value = draft.cat;
    }
}

function applyDrafts() {
    const drafts = readDrafts(draftJson.value);
    if (daily) {
        const replace = sidebar.querySelector('[data-ai-replace]')?.checked;
        const slots = [...document.querySelectorAll('[data-ai-daily-slot]')].filter(slot =>
            replace || [...slot.querySelectorAll('input, textarea, select')].every(field => !field.value.trim()),
        );
        const placements = [...drafts].sort((a, b) => Number(a.difficulty === undefined) - Number(b.difficulty === undefined)).map(draft => {
            const index = slots.findIndex(slot => draft.difficulty === undefined || Number(slot.dataset.aiDailySlot) === draft.difficulty);
            if (index === -1) throw new Error('There are not enough matching slots. Adjust the difficulties or allow replacing filled slots.');
            return [slots.splice(index, 1)[0], draft];
        });
        placements.forEach(([slot, draft]) => writeQuestion(slot, draft));
        sidebar.close();
        placements[0][0].querySelector('input')?.focus();
        return;
    }

    if (drafts.length !== 1) throw new Error('The question editor accepts one question at a time.');
    const form = document.getElementById('question-edit-form');
    if (!form) {
        sessionStorage.setItem(pendingDraftKey, JSON.stringify(drafts[0]));
        window.location.assign(sidebar.dataset.createUrl);
        return;
    }
    writeQuestion(form, drafts[0]);
    sidebar.close();
    form.elements.prompt.focus();
}

const draftingPrompt = [
    daily
        ? `Write original football trivia exclusively for the Daily Challenge for ${sidebar.dataset.day}. A full round has 2 easy, 2 medium and 6 hard questions. Use prompts up to 400 characters and explanations up to 600.`
        : 'Write football trivia for the Foot90 Quiz question bank. Use prompts up to 500 characters and explanations up to 1500.',
    'Return only a JSON array. Each question must have prompt, options (four plausible strings up to 200 characters each), answer (the correct zero-based index), fact (a factual explanation), difficulty (1 easy, 2 medium, 3 hard) and cat (category).',
].join(' ');

function showMessage(role, text) {
    const message = document.createElement('p');
    message.className = 'quiz-ai-message';
    message.dataset.role = role;
    message.textContent = text;
    messages.append(message);
    message.scrollIntoView({ block: 'nearest' });
}

function currentDraftFields() {
    const question = document.getElementById('question-edit-form');
    const forms = daily ? [...document.querySelectorAll('[data-ai-daily-slot]')] : [question].filter(Boolean);
    return forms.map(form => ({
        prompt: form.querySelector('[name$="prompt"], [name$="[prompt]"]').value,
        options: [...form.querySelectorAll('input[name$="options[]"], input[name$="[options][]"]')].map(field => field.value),
        answer: form.querySelector('select[name$="answer"], select[name$="[answer]"]').value,
        fact: form.querySelector('[name$="fact"], [name$="[fact]"]').value,
        difficulty: form.dataset.aiDailySlot || form.querySelector('[name="difficulty"]')?.value,
        cat: form.querySelector('[name="cat"]')?.value,
    })).filter(draft => draft.prompt || draft.options.some(Boolean) || draft.fact);
}

function run(action) {
    return async () => {
        try {
            await action();
        } catch (error) {
            status.textContent = error instanceof SyntaxError ? 'Enter valid question JSON.' : error.message;
        }
    };
}

openDrafts?.addEventListener('click', () => sidebar.showModal());
sidebar.querySelector('[data-ai-close]').addEventListener('click', () => sidebar.close());
sidebar.querySelector('[data-ai-apply]')?.addEventListener('click', run(applyDrafts));
sidebar.querySelector('[data-ai-copy-prompt]').addEventListener('click', run(async () => {
    await navigator.clipboard.writeText(draftingPrompt);
    status.textContent = 'Drafting prompt copied.';
}));
sidebar.querySelector('[data-ai-copy-json]').addEventListener('click', run(async () => {
    await navigator.clipboard.writeText(JSON.stringify(readDrafts(draftJson.value), null, 2));
    status.textContent = 'Draft JSON copied.';
}));

sidebar.querySelector('.quiz-ai-compose')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const field = form.elements.prompt;
    const prompt = field.value.trim();
    if (!prompt) return;
    const button = form.querySelector('button');
    button.disabled = true;
    field.disabled = true;
    status.textContent = 'Waiting for ChatGPT…';
    const date = daily ? `\nThe Daily Challenge date is ${sidebar.dataset.day}.` : '';
    const context = form.elements.includeForm?.checked ? `\nCurrent question fields\n${JSON.stringify(currentDraftFields())}` : '';
    const input = [...history, { role: 'user', content: prompt + date + context }].slice(-8);

    try {
        const response = await fetch(sidebar.dataset.messageUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': form.elements._token.value,
            },
            body: JSON.stringify({ daily, messages: input }),
        });
        const result = await response.json();
        if (!response.ok || typeof result.text !== 'string') {
            status.textContent = result.message ?? 'ChatGPT could not complete the draft.';
            return;
        }
        history = [...input, { role: 'assistant', content: result.text.slice(0, 16000) }];
        showMessage('user', prompt);
        try {
            const drafts = readDrafts(result.text);
            draftJson.value = JSON.stringify(drafts, null, 2);
            importPanel.open = true;
            showMessage('assistant', drafts.map(draft => draft.prompt).join('\n'));
            status.textContent = `${drafts.length === 1 ? 'Draft ready' : `${drafts.length} drafts ready`}. Review the JSON before filling the form.`;
        } catch {
            showMessage('assistant', result.text);
            status.textContent = '';
        }
        field.value = '';
    } catch {
        status.textContent = 'Could not reach ChatGPT. Please try again.';
    } finally {
        field.disabled = false;
        button.disabled = false;
        field.focus();
    }
});

if (sidebar.dataset.open === 'yes') {
    sidebar.showModal();
    const form = document.getElementById('question-edit-form');
    const pending = form && sessionStorage.getItem(pendingDraftKey);
    if (pending) {
        sessionStorage.removeItem(pendingDraftKey);
        draftJson.value = pending;
        try {
            applyDrafts();
        } catch (error) {
            status.textContent = error.message;
        }
    }
}
