<?php

namespace App\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Durable main queue with a dead-letter exchange/queue for messages the consumer rejects.
 * Declared by both publisher and consumer, so either can start first.
 */
class RabbitMqTopology
{
    public static function queue(): string
    {
        return config('rabbitmq.queue');
    }

    public static function deadLetterExchange(): string
    {
        return self::queue().'.dlx';
    }

    public static function deadLetterQueue(): string
    {
        return self::queue().'.dead';
    }

    public static function declare(AMQPChannel $channel): void
    {
        $channel->exchange_declare(self::deadLetterExchange(), 'direct', false, true, false);
        $channel->queue_declare(self::deadLetterQueue(), false, true, false, false);
        $channel->queue_bind(self::deadLetterQueue(), self::deadLetterExchange(), self::queue());

        $channel->queue_declare(self::queue(), false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => self::deadLetterExchange(),
            'x-dead-letter-routing-key' => self::queue(),
        ]));
    }
}
