<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Core\Transport;

use Illuminate\Support\Carbon;
use JsonException;

final class RetryAfter
{
    private const int BASE_BACKOFF_SECONDS = 15;

    private const int MAX_BACKOFF_SECONDS = 300;

    private int $until = 0;

    private int $failures = 0;

    private bool $persisted = false;

    public function __construct(private readonly ?string $path = null) {}

    public function isActive(): bool
    {
        return $this->state()['until'] > $this->now();
    }

    public function remember(string $header): void
    {
        $header = mb_trim($header);
        $now = $this->now();
        $until = ctype_digit($header) ? $now + (int) $header : strtotime($header, $now);

        if ($until === false) {
            return;
        }

        $state = $this->state();
        $this->persist(max($state['until'], $until), $state['failures']);
    }

    public function recordFailure(): void
    {
        $state = $this->state();
        $failures = $state['failures'] + 1;
        $delay = min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** min($failures - 1, 5)));
        $until = max($state['until'], $this->now() + $delay);

        $this->persist($until, $failures);
    }

    public function reset(): void
    {
        $this->until = 0;
        $this->failures = 0;
        $this->persisted = false;

        if ($this->path !== null && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /**
     * @return array{until: int, failures: int}
     */
    private function state(): array
    {
        if ($this->path !== null) {
            $stored = @file_get_contents($this->path);

            if ($stored !== false) {
                $parsed = $this->parse($stored);
                $this->until = $parsed['until'];
                $this->failures = $parsed['failures'];
                $this->persisted = true;

                return $parsed;
            }

            if ($this->persisted) {
                $this->until = 0;
                $this->failures = 0;
                $this->persisted = false;
            }
        }

        return ['until' => $this->until, 'failures' => $this->failures];
    }

    /**
     * @return array{until: int, failures: int}
     */
    private function parse(string $stored): array
    {
        $trimmed = mb_trim($stored);

        if ($trimmed === '') {
            return ['until' => 0, 'failures' => 0];
        }

        if (ctype_digit($trimmed)) {
            return ['until' => (int) $trimmed, 'failures' => 0];
        }

        try {
            $decoded = json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['until' => (int) $trimmed, 'failures' => 0];
        }

        if (! is_array($decoded)) {
            return ['until' => 0, 'failures' => 0];
        }

        return [
            'until' => is_numeric($decoded['until'] ?? null) ? (int) $decoded['until'] : 0,
            'failures' => is_numeric($decoded['failures'] ?? null) ? max(0, (int) $decoded['failures']) : 0,
        ];
    }

    private function persist(int $until, int $failures): void
    {
        $this->until = $until;
        $this->failures = $failures;

        if ($this->path === null) {
            return;
        }

        $directory = dirname($this->path);

        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        try {
            $payload = json_encode(['until' => $until, 'failures' => $failures], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        $this->persisted = @file_put_contents($this->path, $payload, LOCK_EX) !== false;
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }
}
