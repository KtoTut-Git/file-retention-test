<?php

namespace App\Messaging;

use App\Contracts\NotificationPublisher;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Throwable;

/**
 * Short-lived connection per publish (called from web requests and the scheduler).
 * Publisher confirms make a broker-side failure visible as an exception, so the operation log can retry.
 */
class RabbitMqPublisher implements NotificationPublisher
{
    public function __construct(private readonly RabbitMqConnectionFactory $connections)
    {
    }

    public function publish(string $messageId, array $payload): void
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        Log::info('rabbitmq.publish.request', ['message_id' => $messageId, 'payload' => $payload]);

        $connection = $this->connections->make();
        try {
            $channel = $connection->channel();
            RabbitMqTopology::declare($channel);
            $channel->confirm_select();

            $nacked = false;
            $channel->set_nack_handler(function () use (&$nacked) {
                $nacked = true;
            });

            $channel->basic_publish(new AMQPMessage($body, [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'content_type' => 'application/json',
                'message_id' => $messageId,
                'timestamp' => time(),
            ]), '', RabbitMqTopology::queue());

            $channel->wait_for_pending_acks(config('rabbitmq.confirm_timeout'));
            if ($nacked) {
                throw new RuntimeException('RabbitMQ did not confirm the message (nack).');
            }

            Log::info('rabbitmq.publish.confirmed', ['message_id' => $messageId]);
        } finally {
            try {
                $connection->close();
            } catch (Throwable) {
                // Closing errors do not affect an already confirmed publish.
            }
        }
    }
}
