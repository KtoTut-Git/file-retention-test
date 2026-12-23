<?php

namespace App\Console\Commands;

use App\Messaging\FileDeletedNotificationHandler;
use App\Messaging\RabbitMqConnectionFactory;
use App\Messaging\RabbitMqTopology;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

#[Signature('notifications:consume {--max-messages=0 : Stop after N messages (0 = run forever)}')]
#[Description('Consume file-deletion notifications from RabbitMQ and log the email that would be sent')]
class ConsumeNotificationsCommand extends Command
{
    private const WAIT_TIMEOUT_SECONDS = 5;

    private bool $stop = false;
    private int $handled = 0;

    public function handle(RabbitMqConnectionFactory $connections, FileDeletedNotificationHandler $handler): int
    {
        $max = (int) $this->option('max-messages');
        $connection = $connections->make();
        $channel = $connection->channel();
        RabbitMqTopology::declare($channel);
        $channel->basic_qos(0, 1, false);

        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }

        $channel->basic_consume(RabbitMqTopology::queue(), '', false, false, false, false,
            function (AMQPMessage $message) use ($handler, $max) {
                $messageId = $message->has('message_id') ? (string) $message->get('message_id') : null;
                try {
                    $handler->handle($messageId, $message->getBody());
                    $message->ack();
                } catch (Throwable $e) {
                    // No requeue: a message that failed once would fail forever; the queue dead-letters it to .dead.
                    $message->nack(false);
                    Log::error('notification.rejected_to_dead_letter', ['message_id' => $messageId, 'error' => $e->getMessage()]);
                }
                $this->handled++;
                if ($max > 0 && $this->handled >= $max) {
                    $this->stop = true;
                }
            });

        Log::info('notification.consumer.started', ['queue' => RabbitMqTopology::queue()]);
        $this->info('Consuming '.RabbitMqTopology::queue().'...');

        while (! $this->stop && $channel->is_consuming()) {
            try {
                $channel->wait(null, false, self::WAIT_TIMEOUT_SECONDS);
            } catch (AMQPTimeoutException) {
                // Periodic wake-up to check the stop flag.
            }
        }

        $channel->close();
        $connection->close();
        Log::info('notification.consumer.stopped', ['handled' => $this->handled]);

        return self::SUCCESS;
    }
}
