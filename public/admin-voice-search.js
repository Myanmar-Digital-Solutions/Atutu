(() => {
    'use strict';

    const LANG_KEY = 'atutu.voice.lang';
    const LANGS = {
        'en-US': { label: 'English', listening: 'Listening in English… speak now.' },
        'my-MM': { label: 'မြန်မာ', listening: 'နားထောင်နေပါသည်… ယခု ပြောပါ။' },
    };
    const MIC_SVG = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2.5" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0"/><path d="M12 17.5V21M8.5 21h7"/></svg>';

    let activeRecognition = null;
    let toastTimer = null;

    const currentLang = () => {
        let stored = null;
        try { stored = localStorage.getItem(LANG_KEY); } catch {}
        return LANGS[stored] ? stored : 'en-US';
    };

    const setLang = (code) => {
        if (!LANGS[code]) return;
        try { localStorage.setItem(LANG_KEY, code); } catch {}
    };

    function toast(message, tone = 'info') {
        let node = document.querySelector('.voice-search-toast');
        if (!node) {
            node = document.createElement('div');
            node.className = 'voice-search-toast';
            node.setAttribute('role', 'status');
            document.body.append(node);
        }
        node.textContent = message;
        node.classList.toggle('is-error', tone === 'error');
        node.hidden = false;
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(() => { node.hidden = true; }, 4200);
    }

    function errorMessage(code) {
        switch (code) {
            case 'not-allowed':
            case 'service-not-allowed':
                return 'Microphone access is blocked. Allow it in your browser settings.';
            case 'no-speech':
                return 'I did not catch that. Try again.';
            case 'audio-capture':
                return 'No microphone was found on this device.';
            case 'network':
                return 'Voice input needs an internet connection.';
            case 'language-not-supported':
            case 'bad-grammar':
                return 'That voice language is not available in this browser. Try the other language or type instead.';
            case 'aborted':
                return null;
            default:
                return 'Could not hear you. Try again.';
        }
    }

    function needsManualSubmit(form) {
        return !form || form.querySelector('[data-auto-search]') !== null;
    }

    function applyTranscript(input, transcript) {
        input.value = transcript;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.focus();
        const form = input.form;
        if (!needsManualSubmit(form) && String(form.method || 'get').toLowerCase() === 'get') {
            window.setTimeout(() => {
                if (typeof form.requestSubmit === 'function') form.requestSubmit();
                else form.submit();
            }, 80);
        }
    }

    function start(input, button) {
        const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (!Recognition) {
            toast('Voice input is not supported in this browser. Try Chrome or Edge.', 'error');
            return;
        }
        if (activeRecognition) {
            try { activeRecognition.abort(); } catch {}
            activeRecognition = null;
        }
        const code = currentLang();
        const recognition = new Recognition();
        activeRecognition = recognition;
        let finished = false;
        const finish = () => {
            if (finished) return;
            finished = true;
            if (activeRecognition === recognition) activeRecognition = null;
            button.classList.remove('is-listening');
            button.setAttribute('aria-pressed', 'false');
        };
        recognition.lang = code;
        recognition.interimResults = false;
        recognition.maxAlternatives = 1;
        recognition.onresult = (event) => {
            const transcript = String(event.results?.[0]?.[0]?.transcript || '').trim();
            if (transcript) applyTranscript(input, transcript);
        };
        recognition.onerror = (event) => {
            const message = errorMessage(event?.error);
            if (message) toast(message, 'error');
        };
        recognition.onend = finish;
        button.classList.add('is-listening');
        button.setAttribute('aria-pressed', 'true');
        try {
            recognition.start();
        } catch {
            finish();
            toast('Could not start voice input. Try again.', 'error');
            return;
        }
        toast(LANGS[code].listening);
    }

    function enhance(input) {
        if (!(input instanceof HTMLInputElement) || input.dataset.voiceSearch) return;
        if (input.type !== 'search' || input.disabled || input.readOnly) return;

        input.dataset.voiceSearch = 'on';

        const control = document.createElement('span');
        control.className = 'voice-search';
        const langButton = document.createElement('button');
        langButton.type = 'button';
        langButton.className = 'voice-lang-btn';
        const micButton = document.createElement('button');
        micButton.type = 'button';
        micButton.className = 'voice-search-btn';
        micButton.innerHTML = MIC_SVG;
        micButton.setAttribute('aria-pressed', 'false');
        control.append(langButton, micButton);

        const paint = () => {
            const code = currentLang();
            const language = LANGS[code];
            const other = code === 'my-MM' ? 'English' : 'Myanmar';
            langButton.textContent = language.label;
            langButton.title = `Voice language: ${language.label} — tap for ${other}`;
            langButton.setAttribute('aria-label', `Voice language: ${language.label}. Switch to ${other}.`);
            micButton.title = `Voice input (${language.label})`;
            micButton.setAttribute('aria-label', `Voice input in ${language.label}`);
        };

        langButton.addEventListener('click', () => {
            setLang(currentLang() === 'my-MM' ? 'en-US' : 'my-MM');
            paint();
        });
        micButton.addEventListener('click', () => {
            if (micButton.classList.contains('is-listening') && activeRecognition) {
                try { activeRecognition.stop(); } catch {}
                return;
            }
            start(input, micButton);
        });

        paint();

        const anchor = input.closest('.filter-search');
        if (anchor && anchor.parentElement) anchor.insertAdjacentElement('afterend', control);
        else input.insertAdjacentElement('afterend', control);
    }

    function enhanceAll() {
        document.querySelectorAll('input[type="search"]').forEach(enhance);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', enhanceAll);
    } else {
        enhanceAll();
    }
})();
