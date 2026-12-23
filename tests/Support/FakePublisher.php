<?php

namespace Tests\Support;

use App\Contracts\NotificationPublisher;
use RuntimeException;

/** Records published messages; can be told to fail the next N publishes. */
class FakePublisher implements NotificationPublisher
{
    /** @var list<array{id: string, payload: array<string, mixed>}> */
    public array $published = [];
    public int $failuresLeft = 0;
    public int $calls = 0;

    public function publish(string $messageId, array $payload): void
    {
        $this->calls++;
        if ($this->failuresLeft > 0) {
            $this->failuresLeft--;
            throw new RuntimeException('Simulated broker failure');
        }

        $this->published[] = ['id' => $messageId, 'payload' => $payload];
    }
}
