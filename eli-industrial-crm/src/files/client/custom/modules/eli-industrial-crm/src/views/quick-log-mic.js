define('eli-industrial-crm:views/quick-log-mic', [], () => (input, container) => {
    const Recognition = typeof window.SpeechRecognition === 'function' ? window.SpeechRecognition : window.webkitSpeechRecognition;

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default';
    button.textContent = '🎙 Dictate';
    button.setAttribute('aria-pressed', 'false');
    const status = document.createElement('span');
    status.setAttribute('role', 'status');
    container.append(button, status);
    if (typeof Recognition !== 'function') {
        const hint = 'Dictation needs a browser with speech recognition, such as Chrome.';
        button.disabled = true;
        container.title = hint;
        status.textContent = hint;
        return () => {};
    }
    let active;
    let denied = false;
    const reset = () => {
        active = null;
        button.textContent = '🎙 Dictate';
        button.setAttribute('aria-pressed', 'false');
    };
    button.onclick = () => {
        if (active) {
            try {
                active.stop();
            } catch {
                reset();
            }
            return;
        }
        if (denied) {
            status.textContent = 'Microphone access is blocked. Change your browser permissions or type your activity.';
            return;
        }
        try {
            const session = new Recognition();
            active = session;
            session.lang = 'en-US';
            session.interimResults = false;
            session.continuous = false;
            let message = '';
            session.onresult = event => {
                if (active !== session) return;
                const text = event.results[event.resultIndex ?? 0]?.[0]?.transcript?.trim();
                if (!text) return;
                input.value = [input.value.trim(), text].filter(Boolean).join(' ').slice(0, input.maxLength);
                input.dispatchEvent(new Event('input', {bubbles: true}));
                message = 'Dictation added. Review or edit it before continuing.';
            };
            session.onerror = event => {
                if (active !== session) return;
                denied = ['not-allowed', 'service-not-allowed'].includes(event.error);
                message = denied ? 'Microphone access was denied. You can still type.' :
                    event.error === 'no-speech' ? 'No speech detected. Try again or type your activity.' :
                        'Dictation is unavailable. You can still type.';
                status.textContent = message;
                reset();
            };
            session.onend = () => {
                if (active !== session) return;
                status.textContent = message || 'Listening stopped.';
                reset();
            };
            button.textContent = 'Stop listening';
            button.setAttribute('aria-pressed', 'true');
            status.textContent = 'Listening…';
            session.start();
        } catch {
            reset();
            status.textContent = 'Could not start dictation. You can still type.';
        }
    };
    return () => {
        const session = active;
        reset();
        if (!session) return;
        session.onend = session.onresult = session.onerror = null;
        try { session.abort(); } catch { /* Session already ended. */ }
    };
});
