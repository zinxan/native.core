<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use ZXN\NativeWatch\Core\Config;
use ZXN\NativeWatch\Core\Outbox;
use ZXN\NativeWatch\Core\Transport\HttpTransport;
use ZXN\NativeWatch\Core\Transport\RetryAfter;
use ZXN\NativeWatch\Core\Transport\SendResult;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('retains throttled events and respects retry after across processes', function (string $header): void {
    Http::fake(['zxguard.test/*' => Http::sequence()->push(status: 429, headers: ['Retry-After' => $header])->push(status: 202)]);
    $path = temporaryOutbox();
    $outbox = new Outbox($path);
    $config = new Config('nw_test', 'https://zxguard.test');
    $makeTransport = fn (): HttpTransport => new HttpTransport(Http::getFacadeRoot(), $config, new RetryAfter($path.'/.retry-after'));
    $outbox->push(['message' => 'Retry me']);

    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0)
        ->and($outbox->count())->toBe(1)
        ->and($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0);
    Http::assertSentCount(1);

    file_put_contents($path.'/.retry-after', (string) (time() - 1));

    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(1)
        ->and($outbox->count())->toBe(0);
    Http::assertSentCount(2);
})->with(['seconds' => '60', 'http date' => fn (): string => gmdate(DATE_RFC7231, time() + 60)]);

it('backs off exponentially across processes on network and server failures and resets on success', function (): void {
    Http::fake([
        'zxguard.test/*' => Http::sequence()
            ->pushFailedConnection()
            ->push(status: 503)
            ->push(status: 202)
            ->pushFailedConnection(),
    ]);
    $path = temporaryOutbox();
    $outbox = new Outbox($path);
    $config = new Config('nw_test', 'https://zxguard.test');
    $makeTransport = fn (): HttpTransport => new HttpTransport(Http::getFacadeRoot(), $config, new RetryAfter($path.'/.retry-after'));
    $outbox->push(['message' => 'First failure']);

    // Failure #1 -> 15s backoff
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0)
        ->and($makeTransport()->isBackedOff())->toBeTrue();
    Http::assertSentCount(1);

    // Still backed off after 14s -> 0 additional HTTP requests
    $this->travel(14)->seconds();
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0);
    Http::assertSentCount(1);

    // At 15s -> attempts again, hits 503 -> doubles backoff to 30s
    $this->travel(1)->seconds();
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0)
        ->and($makeTransport()->isBackedOff())->toBeTrue();
    Http::assertSentCount(2);

    // Still backed off after 29s
    $this->travel(29)->seconds();
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0);
    Http::assertSentCount(2);

    // At 30s -> succeeds (202) and resets backoff
    $this->travel(1)->seconds();
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(1)
        ->and($outbox->count())->toBe(0)
        ->and($makeTransport()->isBackedOff())->toBeFalse()
        ->and(is_file($path.'/.retry-after'))->toBeFalse();
    Http::assertSentCount(3);

    // Next failure starts back at 15s (not 60s)
    $outbox->push(['message' => 'Fresh failure']);
    expect($outbox->flush(fn (array $event): SendResult => $makeTransport()->send($event)))->toBe(0);
    $this->travel(14)->seconds();
    expect($makeTransport()->isBackedOff())->toBeTrue();
    $this->travel(1)->seconds();
    expect($makeTransport()->isBackedOff())->toBeFalse();
});

it('backs off on an unclassified 429 without a retry header', function (): void {
    Http::fake(['zxguard.test/*' => Http::response(status: 429)]);
    $path = temporaryOutbox();
    $transport = new HttpTransport(Http::getFacadeRoot(), new Config('nw_test', 'https://zxguard.test'), new RetryAfter($path.'/.retry-after'));

    expect($transport->send(['message' => 'Throttled']))->toBe(SendResult::Failed)
        ->and($transport->isBackedOff())->toBeTrue()
        ->and($transport->send(['message' => 'Throttled']))->toBe(SendResult::Failed);

    Http::assertSentCount(1);
});
