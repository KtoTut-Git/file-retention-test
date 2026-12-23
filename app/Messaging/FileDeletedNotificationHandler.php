<?php

namespace App\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Handles one "file.deleted" message. Sending real email is out of scope: it is logged instead.
 * Returns false when the message was already processed (duplicate delivery).
 */
class FileDeletedNotificationHandler
{
    private const REQUIRED = ['event', 'file_uuid', 'original_name', 'reason', 'notify_email'];

    public function handle(?string $messageId, string $body): bool
    {
        if ($messageId === null || $messageId === '') {
            throw new InvalidArgumentException('Message has no message_id.');
        }

        if (DB::table('processed_notifications')->where('message_id', $messageId)->exists()) {
            Log::info('notification.duplicate_skipped', ['message_id' => $messageId]);

            return false;
        }

        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new InvalidArgumentException('Message body is not a JSON object.');
        }
        foreach (self::REQUIRED as $key) {
            if (empty($payload[$key])) {
                throw new InvalidArgumentException("Message field '{$key}' is missing.");
            }
        }
        if ($payload['event'] !== 'file.deleted') {
            throw new InvalidArgumentException("Unsupported event '{$payload['event']}'.");
        }
        if (! filter_var($payload['notify_email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('notify_email is not a valid address.');
        }

        Log::info('notification.email_would_be_sent', [
            'message_id' => $messageId,
            'to' => $payload['notify_email'],
            'subject' => "File deleted: {$payload['original_name']}",
            'file_uuid' => $payload['file_uuid'],
            'reason' => $payload['reason'],
        ]);

        // Marked after "sending": a crash in between means at-least-once delivery (a possible repeat), never a loss.
        DB::table('processed_notifications')->insertOrIgnore([
            'message_id' => $messageId,
            'processed_at' => now(),
        ]);

        return true;
    }
}
