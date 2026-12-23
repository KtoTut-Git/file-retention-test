<?php

return [
    // Seconds between a manual delete click and the actual deletion (the Undo window). 0 = delete immediately.
    'delete_grace_seconds' => max(0, (int) env('DELETE_GRACE_SECONDS', 120)),
];
