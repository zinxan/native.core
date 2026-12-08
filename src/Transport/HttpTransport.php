<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Core\Transport;

use Illuminate\Http\Client\Factory;
use Throwable;
use ZXN\NativeWatch\Core\Config;

final readonly class HttpTransport implements Transport
{
    private const string QUOTA_EXCEEDED = 'event_quota_exceeded';

    public function __construct(
        private Factory $http,
        private Config $config,
        private RetryAfter $retryAfter = new RetryAfter,
    ) {}

    public function isBackedOff(): bool
    {
        return $this->retryAfter->isActive();
    }

    /**
     * Send one event to the ingest API.
     *
     * @param  array<string, mixed>  $event
     */
    public function send(array $event): SendResult
    {
        try {
            if ($this->retryAfter->isActive()) {
                return SendResult::Failed;
            }

            $response = $this->http
                ->withHeaders(['X-NativeWatch-Key' => $this->config->key])
                ->acceptJson()
                ->timeout($this->config->timeout)
                ->connectTimeout(min($this->config->timeout, 5.0))
                ->post($this->config->endpoint($event['type'] ?? 'occurrences'), $event);
        } catch (Throwable) {
            $this->retryAfter->recordFailure();

            return SendResult::Failed;
        }

        if ($response->status() === 429 && $response->json('code') !== self::QUOTA_EXCEEDED) {
            if ($response->header('Retry-After') !== '') {
                $this->retryAfter->remember($response->header('Retry-After'));
            } else {
                $this->retryAfter->recordFailure();
            }

            return SendResult::Failed;
        }

        if ($response->successful()) {
            $this->retryAfter->reset();

            return SendResult::Sent;
        }

        if ($response->clientError()) {
            return SendResult::Rejected;
        }

        $this->retryAfter->recordFailure();

        return SendResult::Failed;
    }
}
