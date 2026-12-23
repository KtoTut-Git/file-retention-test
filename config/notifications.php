<?php

return [
    // Recipient of file-deletion notifications (the consumer only logs, no SMTP).
    'email' => env('NOTIFY_EMAIL', 'admin@example.com'),
];
