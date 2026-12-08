<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use ZXN\NativeWatch\Core\FileConsent;
use ZXN\NativeWatch\Core\FlushResult;
use ZXN\NativeWatch\Core\Outbox;
use ZXN\NativeWatch\Core\Transport\SendResult;

require_once __DIR__.'/Fixtures/client.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('tracks a particular event from a retryable failure to server acceptance', function (): void {
    Http::fake(['zxguard.test/*' => Http::sequence()->push(status: 503)->push(status: 202)]);
    $client = client();
    $id = $client->captureMessage('Retry this event');
    expect($id)->toBeString()->and($client->deliveryResult($id))->toBeNull();

    $failed = $client->flushReport();
    expect($failed->failed)->toBe(1)->and($failed->remaining)->toBe(1)->and($failed->accepted)->toBe(0)
        ->and($client->deliveryResult($id))->toBe(SendResult::Failed)
        ->and($client->isBackedOff())->toBeTrue();

    // Immediate flush during backoff does not hit the network again.
    $skipped = $client->flushReport();
    expect($skipped->failed)->toBe(0)->and($skipped->remaining)->toBe(1);
    Http::assertSentCount(1);

    $this->travel(16)->seconds();

    $accepted = $client->flushReport();
    expect($accepted->accepted)->toBe(1)->and($accepted->removed)->toBe(1)->and($accepted->remaining)->toBe(0)
        ->and($client->deliveryResult($id))->toBe(SendResult::Sent)
        ->and(FlushResult::fromArray($accepted->toArray()))->toEqual($accepted);
});

it('bounds in-memory delivery receipts and clears them on consent changes', function (): void {
    Http::fake(['zxguard.test/*' => Http::response(status: 202)]);
    $client = client(withOutbox: false, consent: new FileConsent(temporaryOutbox().'/consent.json'));
    $client->setConsent(true);
    $first = $client->captureMessage('First receipt');
    for ($index = 0; $index < 64; $index++) {
        $last = $client->captureMessage('Later receipt '.$index);
    }

    expect($client->deliveryResult($first))->toBeNull()->and($client->deliveryResult($last))->toBe(SendResult::Sent);
    $client->setConsent(false);
    $client->setConsent(true);
    expect($client->deliveryResult($last))->toBeNull();
});

it('does not claim acceptance when a network connection fails', function (): void {
    Http::fake(['zxguard.test/*' => Http::failedConnection()]);
    $client = client();
    $id = $client->captureMessage('Offline');
    $result = $client->flushReport();

    expect($result->failed)->toBe(1)->and($result->accepted)->toBe(0)->and($result->remaining)->toBe(1)
        ->and($client->deliveryResult($id))->toBe(SendResult::Failed);
});

it('locks claimed outbox files so overlapping flushes cannot resend even after a long delay', function (): void {
    $directory = temporaryOutbox();
    $outbox = new Outbox($directory);
    $outbox->push(['type' => 'activities', 'batch_id' => '11111111-1111-4111-8111-111111111111', 'entries' => [['signal' => 'jobs', 'name' => 'Sync']]]);

    $sent = 0;
    $nestedSent = 0;

    $first = $outbox->flushReport(function () use ($directory, $outbox, &$sent, &$nestedSent): SendResult {
        $sent++;

        // Simulate a 301-second-old mtime while this worker is still actively holding its flock.
        foreach (glob($directory.'/*.json.sending') ?: [] as $claim) {
            touch($claim, time() - 301);
        }

        $nested = $outbox->flushReport(function () use (&$nestedSent): SendResult {
            $nestedSent++;

            return SendResult::Sent;
        });

        expect($nested->accepted)->toBe(0)
            ->and($nested->remaining)->toBe(1);

        return SendResult::Sent;
    });

    expect($first->accepted)->toBe(1)
        ->and($sent)->toBe(1)
        ->and($nestedSent)->toBe(0)
        ->and($outbox->count())->toBe(0);
});

it('counts and immediately reclaims unlocked abandoned outbox claims of any age', function (): void {
    $directory = temporaryOutbox();
    $outbox = new Outbox($directory);
    $abandoned = $directory.'/1700000000.000000-abcd1234.json.sending';
    file_put_contents($abandoned, json_encode(['type' => 'activities', 'entries' => []], JSON_THROW_ON_ERROR));

    expect($outbox->count())->toBe(1);

    $sent = 0;
    $result = $outbox->flushReport(function () use (&$sent): SendResult {
        $sent++;

        return SendResult::Sent;
    });

    expect($result->accepted)->toBe(1)
        ->and($result->remaining)->toBe(0)
        ->and($sent)->toBe(1)
        ->and(file_exists($abandoned))->toBeFalse();
});
