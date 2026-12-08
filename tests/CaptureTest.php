<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use ZXN\NativeWatch\Core\Client;

final class NativeWatchExceptionWithContext extends RuntimeException
{
    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return ['note_id' => 7, 'api_token' => 'secret'];
    }
}

it('adds the context of the exception and scrubs it', function (): void {
    fakeNativeWatch();

    report(new NativeWatchExceptionWithContext('The note could not be saved.'));

    expect(sentOccurrences()[0]['context']['exception'])->toBe(['note_id' => 7, 'api_token' => '[filtered]']);
});

it('reports an exception that the app only logs', function (): void {
    fakeNativeWatch();

    try {
        throw new RuntimeException('The sync server is down.');
    } catch (RuntimeException $exception) {
        Log::error('Sync failed', ['exception' => $exception]);
    }

    expect(sentOccurrences())->toHaveCount(1)
        ->and(sentOccurrences()[0]['exception']['value'])->toBe('The sync server is down.');
});

it('reports a logged exception once when the handler also reports it', function (): void {
    fakeNativeWatch();

    report(new RuntimeException('The sync server is down.'));

    expect(sentOccurrences())->toHaveCount(1);
});

it('can leave logged exceptions alone', function (): void {
    fakeNativeWatch(['nativewatch.logs.capture_exceptions' => false]);

    Log::error('Sync failed', ['exception' => new RuntimeException('The sync server is down.')]);

    expect(sentOccurrences())->toBe([]);
});

it('starts each job of a queue worker with an empty scope and boot-level beforeSend', function (): void {
    fakeNativeWatch();
    $client = app(Client::class);
    $client->beforeSend(function (array $event): array {
        $event['context']['boot_tag'] = 'default';

        return $event;
    });
    $client->snapshotBeforeSend();

    $client->scope->setUser(['id' => 1]);
    $client->addBreadcrumb('log', 'From the last job');
    $client->beforeSend(function (array $event): array {
        $event['context']['job_one_only'] = true;

        return $event;
    });

    event(new JobProcessing('database', Mockery::mock(Job::class, ['payload' => [], 'getJobId' => '1'])));

    expect($client->scope->toContext())->not->toHaveKey('user')
        ->and($client->scope->breadcrumbs->all())->toBe([]);

    $client->captureMessage('Second job failure');
    $event = sentOccurrences()[0];

    expect($event['context'])->toHaveKey('boot_tag', 'default')
        ->and($event['context'])->not->toHaveKey('job_one_only');
});

it('keeps the scope and beforeSend of the request for sync, custom-sync and deferred in-process jobs', function (): void {
    fakeNativeWatch();
    config([
        'queue.connections.inline_sync' => ['driver' => 'sync'],
        'queue.connections.deferred' => ['driver' => 'deferred'],
    ]);

    $client = app(Client::class);
    $client->scope->setUser(['id' => 1]);
    $client->beforeSend(fn (): null => null);
    app()->instance('nativewatch.test.jobs_ran', new ArrayObject);

    dispatch(static function (): void {
        app('nativewatch.test.jobs_ran')->append('inline_sync');
        app(Client::class)->captureMessage('From custom sync job');
    })->onConnection('inline_sync');

    dispatch(static function (): void {
        app('nativewatch.test.jobs_ran')->append('deferred');
        app(Client::class)->captureMessage('From deferred job');
    })->onConnection('deferred');

    new InvokeDeferredCallbacks()->terminate(HttpRequest::create('/'), new SymfonyResponse('', 200));
    $client->captureMessage('After in-process jobs');
    $client->flush();

    expect(app('nativewatch.test.jobs_ran')->getArrayCopy())->toBe(['inline_sync', 'deferred'])
        ->and($client->scope->toContext())->toHaveKey('user')
        ->and(sentOccurrences())->toBe([]);
});

it('reports errors of the web view', function (): void {
    fakeNativeWatch();

    $this->postJson('/_nativewatch/browser-errors', [
        'type' => 'TypeError',
        'message' => "Cannot read properties of undefined (reading 'title')",
        'stack' => "TypeError: Cannot read properties of undefined (reading 'title')\n    at renderNote (http://127.0.0.1/build/assets/app.js:12:5)\n    at https://cdn.example.com/lib.js:1:200",
        'url' => 'http://127.0.0.1/notes/7',
    ])->assertNoContent();

    $event = sentOccurrences()[0];

    expect($event['exception']['type'])->toBe('TypeError')
        ->and($event['exception']['frames'][0])->toMatchArray(['file' => '/build/assets/app.js', 'line' => 12, 'function' => 'renderNote', 'in_app' => true])
        ->and($event['exception']['frames'][1])->toMatchArray(['file' => 'https://cdn.example.com/lib.js', 'line' => 1, 'in_app' => false])
        ->and($event['context']['browser']['url'])->toBe('http://127.0.0.1/notes/7')
        ->and($event['context']['crash']['mechanism'])->toBe('webview');
});

it('reads the stack of Safari', function (): void {
    fakeNativeWatch();

    $this->postJson('/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'Boom',
        'stack' => "renderNote@http://127.0.0.1/build/assets/app.js:12:5\n@http://127.0.0.1/build/assets/app.js:40:1",
        'url' => 'http://127.0.0.1/',
    ])->assertNoContent();

    expect(sentOccurrences()[0]['exception']['frames'][0])->toMatchArray(['file' => '/build/assets/app.js', 'line' => 12, 'function' => 'renderNote']);
});

it('preserves whether a manually reported browser error was handled', function (): void {
    fakeNativeWatch();

    $this->postJson('/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'That file is not a supported media or 3D format.',
        'handled' => true,
    ])->assertNoContent();

    expect(sentOccurrences()[0]['context']['crash']['handled'])->toBeTrue();
});

it('rejects a browser error without a message', function (): void {
    fakeNativeWatch();

    $this->postJson('/_nativewatch/browser-errors', ['type' => 'Error'])->assertUnprocessable();
});

it('can leave errors of the web view alone', function (): void {
    fakeNativeWatch(['nativewatch.browser.enabled' => false]);

    $this->postJson('/_nativewatch/browser-errors', ['type' => 'Error', 'message' => 'Boom'])->assertNotFound();
});

it('renders the script that reports errors of the web view', function (): void {
    fakeNativeWatch();

    $html = Blade::render('@nativewatchScripts');

    expect($html)->toContain('<script')
        ->toContain('/_nativewatch/browser-errors')
        ->toContain('unhandledrejection');
});

it('reports an error of a Blade view by its template, not its compiled file', function (): void {
    fakeNativeWatch();
    $directory = temporaryOutbox();
    mkdir($directory.'/views', 0755, true);
    file_put_contents($directory.'/views/note.blade.php', "<h1>{{ \$note->title }}</h1>\n");
    View::addLocation($directory.'/views');

    try {
        view('note', ['note' => null])->render();
    } catch (Throwable $exception) {
        report($exception);
    }

    $event = sentOccurrences()[0];

    expect($event['exception']['value'])->toBe('Attempt to read property "title" on null')
        ->and($event['exception']['frames'][0]['file'])->toEndWith('views/note.blade.php')
        ->and($event['exception']['frames'][0]['code'])->toBeNull()
        ->and($event['context']['view'])->toEndWith('views/note.blade.php');
});

it('strips query strings, fragments and userinfo from browser URLs and stack frames', function (): void {
    fakeNativeWatch();

    $this->postJson('/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'Checkout failed',
        'stack' => "Error: Checkout failed\n    at pay (https://user:pa)ss@127.0.0.1/(public)/app.js?build=secret#hash:12:5)\n    at https://cdn.example.com/lib.js?token=abc:1:200",
        'url' => 'https://user:pa)ss@127.0.0.1/checkout?token=secret#step-3',
    ])->assertNoContent();

    $event = sentOccurrences()[0];

    expect($event['context']['browser']['url'])->toBe('https://127.0.0.1/checkout')
        ->and($event['exception']['frames'][0]['file'])->toBe('/(public)/app.js')
        ->and($event['exception']['frames'][1]['file'])->toBe('https://cdn.example.com/lib.js');
});

it('renders a supplied CSP nonce without allowing it to change script attributes', function (string $nonce): void {
    fakeNativeWatch();

    $html = Blade::render('@nativewatchScripts($nonce)', ['nonce' => $nonce]);

    expect($html)->toContain('<script nonce="'.e($nonce).'">');
})->with(['request-nonce', 'nonce" onload="alert(1)']);

it('redacts credentials, queries and fragments from the serialized Blade fetch body before transport', function (): void {
    if (! Process::run(['node', '--version'])->successful()) {
        $this->markTestSkipped('Node.js is not available.');
    }

    fakeNativeWatch();
    $html = Blade::render('@nativewatchScripts');
    preg_match('/<script[^>]*>(.*)<\/script>/s', $html, $match);
    $script = $match[1] ?? '';

    $probe = <<<'JS'
        const vm = require('vm');
        const script = process.env.NW_SCRIPT;
        const sent = [];
        const listeners = {};
        const ctx = vm.createContext({
            window: { addEventListener: (ev, cb) => { listeners[ev] = cb; } },
            document: { querySelector: () => null },
            location: { href: 'https://user:pa)ss@app.example.com/checkout?reset=secret#step-3' },
            Date, Map, JSON,
            fetch: (url, init) => { sent.push(init.body); return Promise.resolve({ ok: true }); },
        });
        vm.runInContext(script, ctx);
        const err = new Error('Boom');
        err.stack = [
            'Error: Boom',
            '    at pay (https://user:pa)ss@app.example.com/bundle.js?build=secret#h:12:5)',
            '    at fn (https://app.example.com/(public)/app.js?path_secret=1:24:3)',
            '    at eval (eval at foo (https://user:pa)ss@app.example.com/(public)/eval.js?eval_secret=1#frag:33:9), <anonymous>:1:1)',
            '    at mod (webpack-internal:///./src/app.js?marker=sample#demo:44:7)',
            '    at rel (app.js?rel_marker=sample#rel_demo:8:2)',
            '    at proto (//alice:demo@site.test/app.js?sample=1#example:1:1)',
            '    at protoPlain (//alice:demo@site.test/plain.js:2:3)',
        ].join('\n');
        listeners.error({ error: err, message: err.message });
        listeners.unhandledrejection({ reason: { status: 502, detail: 'Bad gateway' } });
        process.stdout.write(JSON.stringify(sent));
    JS;

    $result = Process::env(['NW_SCRIPT' => $script])->run(['node', '-e', $probe]);
    $bodies = json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    $body = $bodies[0] ?? '';
    $rejection = json_decode($bodies[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

    expect($result->successful())->toBeTrue()
        ->and($body)->not->toBe('')
        ->and($body)->not->toContain('pa)ss', 'alice:demo', 'reset=secret', 'build=secret', 'path_secret', 'eval_secret', 'marker=sample', 'rel_marker=sample', 'sample=1', '#step-3', '#frag', '#demo', '#rel_demo', '#example')
        ->and($body)->toContain('https://app.example.com/checkout')
        ->and($body)->toContain('https://app.example.com/bundle.js:12:5')
        ->and($body)->toContain('https://app.example.com/(public)/app.js:24:3')
        ->and($body)->toContain('https://app.example.com/(public)/eval.js:33:9')
        ->and($body)->toContain('webpack-internal:///./src/app.js:44:7')
        ->and($body)->toContain('app.js:8:2')
        ->and($body)->toContain('//site.test/app.js:1:1')
        ->and($body)->toContain('//site.test/plain.js:2:3')
        ->and($rejection['message'])->toBe('{"status":502,"detail":"Bad gateway"}');
});
