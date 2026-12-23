<?php

namespace App\Contracts;

interface NotificationPublisher
{
    /**
     * Publishes a persistent message; must throw if the broker did not confirm it.
     *
     * @param array<string, mixed> $payload
     */
    public function publish(string $messageId, array $payload): void;
}
