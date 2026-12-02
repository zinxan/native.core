<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Core\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use ZXN\NativeWatch\Core\BrowserStack;
use ZXN\NativeWatch\Core\Client;
use ZXN\NativeWatch\Core\Contracts\ContextProvider;
use ZXN\NativeWatch\Core\Level;

/**
 * Receives the JavaScript errors that @nativewatchScripts reports from the web view or browser.
 */
final readonly class BrowserErrorController
{
    public function __construct(
        private Client $client,
        private ContextProvider $contextProvider,
    ) {}

    public function __invoke(Request $request): Response
    {
        $this->enforceSameOrigin($request);

        $error = $request->validate([
            'type' => ['nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:8192'],
            'stack' => ['nullable', 'string', 'max:16384'],
            'url' => ['nullable', 'string', 'max:2048'],
            'unhandled_rejection' => ['nullable', 'boolean'],
            'handled' => ['nullable', 'boolean'],
        ]);

        $url = BrowserStack::stripQueryAndFragment((string) ($error['url'] ?? ''));
        $prefix = $this->contextProvider->platform() === 'web' ? 'browser' : 'webview';

        $this->client->captureEvent([
            'level' => Level::Error->value,
            'exception' => [
                'type' => $error['type'] ?? 'Error',
                'value' => $error['message'],
                'frames' => new BrowserStack(BrowserStack::originOf($url))->frames((string) ($error['stack'] ?? '')),
            ],
            'context' => [
                'browser' => ['url' => $url, 'user_agent' => $request->userAgent()],
                'crash' => [
                    'mechanism' => ($error['unhandled_rejection'] ?? false) ? $prefix.'.unhandledrejection' : $prefix,
                    'handled' => $error['handled'] ?? false,
                ],
            ],
        ]);

        return response()->noContent();
    }

    private function enforceSameOrigin(Request $request): void
    {
        $setting = config('nativewatch.browser.same_origin');
        $enforce = is_bool($setting) ? $setting : $this->contextProvider->platform() === 'web';

        if (! $enforce) {
            return;
        }

        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if (is_string($fetchSite) && mb_strtolower($fetchSite) === 'cross-site') {
            abort(Response::HTTP_FORBIDDEN, 'Cross-site browser error reports are not allowed.');
        }

        $source = $request->headers->get('Origin') ?? $request->headers->get('Referer');
        $expected = mb_strtolower(BrowserStack::originOf($request->getSchemeAndHttpHost()));
        $actual = is_string($source) && $source !== '' ? mb_strtolower(BrowserStack::originOf($source)) : '';

        if ($actual === '' || $actual !== $expected) {
            abort(Response::HTTP_FORBIDDEN, 'Cross-origin browser error reports are not allowed.');
        }
    }
}
