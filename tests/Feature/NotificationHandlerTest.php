<?php

namespace Tests\Feature;

use App\Messaging\FileDeletedNotificationHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use Mockery;
use Tests\TestCase;

/**
 * The consumer command acks when handle() returns/skips and nacks (-> dead-letter queue) when it throws;
 * the ack/nack wiring itself was verified manually against RabbitMQ (see README).
 */
class NotificationHandlerTest extends TestCase
{
    use RefreshDatabase;

    private function body(array $overrides = []): string
    {
        return json_encode(array_merge([
            'event' => 'file.deleted',
            'operation_id' => 42,
            'file_uuid' => '7c1b6a52-6c2f-4d0e-9a51-2d1f6f0b7e11',
            'original_name' => 'contract.pdf',
            'size' => 1234,
            'reason' => 'expired',
            'deleted_at' => '2026-12-23T12:00:00+00:00',
            'notify_email' => 'notify@example.com',
        ], $overrides));
    }

    public function test_valid_message_logs_the_email_and_is_marked_processed(): void
    {
        Log::spy();

        $this->assertTrue(app(FileDeletedNotificationHandler::class)->handle('42', $this->body()));

        $this->assertDatabaseHas('processed_notifications', ['message_id' => '42']);
        Log::shouldHaveReceived('info')->with('notification.email_would_be_sent', Mockery::on(
            fn ($ctx) => $ctx['to'] === 'notify@example.com' && $ctx['reason'] === 'expired' && $ctx['subject'] === 'File deleted: contract.pdf'
        ))->once();
    }

    public function test_duplicate_message_is_skipped(): void
    {
        $handler = app(FileDeletedNotificationHandler::class);
        $handler->handle('42', $this->body());

        Log::spy();
        $this->assertFalse($handler->handle('42', $this->body()));

        $this->assertDatabaseCount('processed_notifications', 1);
        Log::shouldNotHaveReceived('info', ['notification.email_would_be_sent', Mockery::any()]);
    }

    public function test_broken_json_throws_and_is_not_marked_processed(): void
    {
        try {
            app(FileDeletedNotificationHandler::class)->handle('43', '{not json');
            $this->fail('Expected JsonException');
        } catch (JsonException) {
        }

        $this->assertDatabaseCount('processed_notifications', 0);
    }

    public function test_message_without_message_id_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no message_id');

        app(FileDeletedNotificationHandler::class)->handle(null, $this->body());
    }

    public function test_message_with_missing_field_or_bad_email_throws(): void
    {
        $handler = app(FileDeletedNotificationHandler::class);

        foreach ([['notify_email' => 'not-an-email'], ['file_uuid' => null], ['event' => 'file.created']] as $override) {
            try {
                $handler->handle('44', $this->body($override));
                $this->fail('Expected InvalidArgumentException for '.json_encode($override));
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertDatabaseCount('processed_notifications', 0);
    }
}
