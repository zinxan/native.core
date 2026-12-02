<script @if(isset($nonce))nonce="{{ $nonce }}"@endif>
(() => {
    if (window.__nativewatch) return;
    window.__nativewatch = true;

    const endpoint = {{-- A relative URL: NativePHP mobile serves pages from php://127.0.0.1, so an absolute http:// URL would be cross-origin and blocked. --}}{!! json_encode('/'.ltrim((string) config('nativewatch.browser.path', '_nativewatch/browser-errors'), '/'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!};
    const seen = new Map();
    const stripUrl = (value) => String(value || '').replace(/[?#][\s\S]*$/, '').replace(/^((?:[a-z][a-z0-9+.-]*:)?\/\/)[^/?#\s]+@/i, '$1');
    const stripStack = (stack) => String(stack || '').replace(/(?:(?:[a-z][a-z0-9+.-]*:)?\/\/\S+|[^\s(@]+[?#]\S*:\d+(?::\d+)?[\),]*)/gi, (token) => {
        const match = token.match(/^([\s\S]*?)(:\d+(?::\d+)?[\),]*|[\),]+)$/);
        return match ? stripUrl(match[1]) + match[2] : stripUrl(token);
    });

    const isDuplicate = (key) => {
        const now = Date.now();
        for (const [entryKey, timestamp] of seen.entries()) {
            if (now - timestamp >= 60_000) seen.delete(entryKey);
        }
        if (seen.has(key)) return true;
        if (seen.size >= 50) seen.delete(seen.keys().next().value);
        seen.set(key, now);
        return false;
    };

    const describeError = (error) => {
        if (typeof error === 'string') return error || 'Unknown error';
        if (error && typeof error === 'object') {
            if (typeof error.message === 'string' && error.message) return error.message;
            try {
                const json = JSON.stringify(error);
                if (json && json !== '{}') return json;
            } catch (e) {}
        }
        return String(error || 'Unknown error');
    };

    const send = (error, rejection, filename, lineno) => {
        let stack = stripStack((error && error.stack) || '');
        if (filename && !/:\d+(?::\d+)?\)?$/m.test(stack)) {
            stack = (stack ? stack + '\n' : '') + '    at ' + stripUrl(filename) + ':' + (lineno || 0) + ':0';
        }
        const report = {
            type: (error && error.name) || 'Error',
            message: describeError(error).slice(0, 8000),
            stack: stack.slice(0, 16000),
            url: stripUrl(location.href),
            unhandled_rejection: rejection,
        };
        const key = report.type + report.message + report.stack.slice(0, 200);

        if (isDuplicate(key)) return;

        try {
            const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
            const csrf = document.querySelector('meta[name="csrf-token"]');
            if (csrf && csrf.content) headers['X-CSRF-TOKEN'] = csrf.content;

            fetch(endpoint, {
                method: 'POST',
                headers,
                body: JSON.stringify(report),
            }).catch(() => {});
        } catch (e) {}
    };

    window.addEventListener('error', (event) => {
        if (event.error || event.message) send(event.error || { message: event.message }, false, event.filename, event.lineno);
    });
    window.addEventListener('unhandledrejection', (event) => send(event.reason, true));
})();
</script>
