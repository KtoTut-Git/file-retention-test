# File Storage (PDF/DOCX with 24-hour retention)

A Laravel application for uploading PDF and DOCX files that are deleted automatically 24 hours after upload.
Every deletion, manual or automatic, publishes a notification message to RabbitMQ; a consumer "sends" the
email by logging it (no SMTP, as allowed by the task) to the address from `NOTIFY_EMAIL` in `.env`.

Stack: Laravel 13 (PHP 8.4), MySQL 8.4, RabbitMQ 3.13 (php-amqplib), Bootstrap 5 + Bootstrap Icons + jQuery 4,
Docker Compose.

The task statement is in [TASK.md](TASK.md). The AI prompts used to build this project and the reasoning behind
them are in [docs/PROMPTS.md](docs/PROMPTS.md).

## Quick start

Requirements: Docker with Docker Compose v2. Host ports used: 8000 (app), 3307 (MySQL), 5672 and 15672 (RabbitMQ).

```bash
git clone https://github.com/KtoTut-Git/file-retention-test.git && cd file-retention-test
docker compose up -d --build
```

The first start takes a few minutes: the `app` container runs `composer install`, creates `.env` from
`.env.example`, generates `APP_KEY` and runs migrations. `scheduler` and `consumer` start once `app` is healthy.

```bash
docker compose ps            # app, mysql, rabbitmq should be "healthy"
curl http://localhost:8000/health
# {"status":"ok","database":"ok"}
```

| URL | What |
|-----|------|
| http://localhost:8000/ | Upload page: "Choose files" button or drag and drop onto the card; valid files upload automatically, one after another, with a progress bar; each uploaded file gets a download link and a delete icon. Each row has a status icon (uploaded / rejected / deleted / delete failed), the outcome on the left ("Will be deleted at ..." or the reason) and the time of the event under the size |
| http://localhost:8000/files | File list: download link, upload and auto-delete times, manual delete with Undo (see "Delayed manual deletion"); open tabs stay in sync; error messages stay until closed |
| http://localhost:15672/ | RabbitMQ management UI (guest / guest) |
| http://localhost:8000/health | Health check (`SELECT 1` against MySQL) |

How to see it working:

1. Upload a PDF or DOCX on `/` (button or drag and drop). With `/files` open in another tab, the file appears
   there without a reload. Click the trash icon (in either tab): the row turns grey with "Deleting in 2 min" and an
   Undo icon in both tabs; Undo restores it; without Undo the file is deleted about 2 minutes later.
2. Watch the consumer: `docker compose logs -f consumer` shows nothing per message by design;
   the "email" is in the application log:
   ```bash
   docker compose exec app grep notification.email_would_be_sent storage/logs/laravel.log
   ```
3. Automatic deletion runs every 10 seconds (`files:process`). To see it without waiting 24 hours, create an
   already expired file:
   ```bash
   docker compose exec app php artisan tinker --execute='
   $u = (string) Str::uuid();
   Storage::disk("local")->put(App\Models\StoredFile::pathFor($u), "%PDF-1.4 test");
   App\Models\StoredFile::create(["uuid" => $u, "original_name" => "expired.pdf", "extension" => "pdf",
       "mime_type" => "application/pdf", "size" => 13, "expires_at" => now()->subMinute()]);'
   ```
   Within about 10 seconds it is deleted (an open `/files` tab shows it within 30 s), and the operation log has a `delete` row with `reason = expired`.

Useful commands:

```bash
docker compose exec app php artisan files:process        # run the scheduler job manually
docker compose exec app php artisan schedule:list
docker compose exec mysql mysql -uapp -psecret file_storage \
  -e "SELECT id, action, reason, status_id, attempt, next_attempt_at FROM file_operation_logs"
```

## Architecture

```
 Browser (jQuery)          app container (php artisan serve)              RabbitMQ
 ───────────────           ─────────────────────────────────              ────────
 POST /files ───────────►  UploadFileRequest (extension + real MIME)
                           FileUploadService ── log: upload in_process → done/error
 DELETE /files/{uuid} ──►  scheduled (Undo window) ── POST /files/{uuid}/restore removes it
                           FileDeletionService ─┐
                                                │  log: delete in_process
 scheduler container                            │  1. delete file (idempotent)
 files:process (every 10 s) ────────────────────┤  2. delete DB row
   - due scheduled manual deletions             │
   - expired files → new delete operations      │  3. publish ──────────────► file_deleted_notifications
   - retry due "error" operations               │  log: done / error + backoff       │ (durable, persistent)
   - recover stuck "in_process"                 ┘                                    │
                                                                                     ▼
 consumer container: notifications:consume ── ack ── logs "email would be sent to NOTIFY_EMAIL"
                                             └ nack (no requeue) ──► .dlx ──► file_deleted_notifications.dead
```

### Upload and validation

- Accepted: `.pdf` and `.docx`, at most 10 MB (`max:10240`). The extension must match the **real** MIME type
  detected from the file content with `finfo`, not the browser-supplied type.
- PDF is checked by content: `finfo` must report `application/pdf`.
- DOCX is decided by the archive structure: the file must open with `ZipArchive` and contain both
  `[Content_Types].xml` and `word/document.xml`. `finfo` recognises DOCX only when the document parts come early in
  the archive; files saved by Word often start with directory entries (`_rels/`, `customXml/`, ...), and then
  `finfo` reports `application/zip` or even `application/octet-stream`. So for `.docx` the `finfo` result is only
  used to reject content that is clearly something else (text, PDF, images, other OOXML such as `.xlsx`):
  `application/zip`, `application/octet-stream` and the DOCX type pass to the structure check.
- The browser checks extension and size only to show errors immediately (those files are listed with an error and
  never sent); the server validates every file again, so dropping arbitrary files is safe.
- Files are stored on the `local` disk as `storage/app/private/uploads/{uuid}`. The original name is kept only in
  the database and is served sanitized (ASCII, safe characters, extension from the record).
- Validation errors happen before any service code runs, so rejected files create no rows and no retries.
- Writing the file uses Laravel's `retry(3, ..., 200)`; a failure leaves the upload operation in `error`
  with the message in `details` (uploads are not retried by the scheduler: the temporary file is gone).

### Narrow screens

- File names on both pages take at most two lines (`line-clamp: 2`); long words wrap only where they do not fit
  (`overflow-wrap: anywhere`, no `break-all`); the full name is in the `title` of the link.
- `/files` below 768 px (Bootstrap `md`): the Size and Uploaded columns are hidden and the size is shown under the
  name with the type ("PDF · 335 KB"); cells are tighter, the auto-delete date is slightly smaller and the relative
  hint goes under it (also below 992 px). The name column keeps a minimum width of 12rem (10rem below 768 px, so
  that the table fits 375 px). From 768 px up the columns are the same as before.
- Upload page: the time column on the right has a fixed width and does not shrink; the status icon stays next to
  the first line of the name.

### Operation log

Two tables, modelled on an approach I used in a previous production project:

- `operation_statuses` - lookup table: `1 in_process`, `2 done`, `3 error`, `4 scheduled` (mirrored by the
  `OperationStatus` enum; `4` is added by its own migration).
- `file_operation_logs` - one row per operation: `batch_id`, `file_uuid`, `original_name`, `size`,
  `action` (`upload` | `delete`, PHP enum), `reason` (`manual` | `expired`), `status_id`, `attempt`,
  `next_attempt_at`, `details` (all errors, one line per attempt), `uniq_key` (UNIQUE, `md5(action:file_uuid)`).

The row is written **before** the work (`in_process`) and updated to `done` or `error` afterwards. Because the
notification is published by the same operation, the table doubles as a simple outbox: if RabbitMQ is down the
fact that a notification is owed is not lost.

### Deletion, retries, scheduler

- `FileDeletionService` is the single path for manual (UI) and automatic (scheduler) deletion.
  A run is: delete the file (already missing = success) → delete the DB row → publish → `done`.
- `uniq_key` guarantees one delete operation per file. A call that finds an existing operation does not run it;
  retries belong to the scheduler.
- On failure: `attempt + 1`, `status = error`, `next_attempt_at = now + backoff`. Backoff after the 1st, 2nd and
  3rd failed run: **10 s, 60 s, 300 s**. `MAX_RETRIES = 3`, i.e. **at most 4 runs**. After the 4th failure the
  operation stays `error`, `next_attempt_at` is empty, and `file.delete.retries_exhausted` is logged at error level.
- `files:process` runs every 10 seconds (`everyTenSeconds()`, `withoutOverlapping(10)`):
  0. runs due scheduled manual deletions first (see below), claimed atomically
     (`scheduled → in_process WHERE next_attempt_at <= now`);
  1. creates delete operations (`reason = expired`) for files whose `expires_at` has passed;
  2. retries due `error` operations. Each one is claimed with an atomic
     `UPDATE ... SET status = in_process WHERE id = ? AND status = error AND next_attempt_at <= now AND attempt <= 3`
     and executed only if exactly one row changed, so two workers (or a manual click) never run it twice;
  3. recovers operations stuck in `in_process` for more than 10 minutes (e.g. a worker crashed), claimed the
     same way. Stuck uploads become `error` (cannot be resumed).
- With `DELETE_GRACE_SECONDS=0` manual deletion runs synchronously in the request, as before; if it fails, the UI
  says so and the scheduler retries it. The default is a delayed deletion with Undo:

### Delayed manual deletion (Undo)

- `DELETE_GRACE_SECONDS` in `.env` (default **120**; `0` = delete immediately). No new columns: a click on the
  trash icon creates the `delete` / `manual` operation with status **`scheduled`** (id 4) and stores the run time
  `now + DELETE_GRACE_SECONDS` in the existing `next_attempt_at`. The file stays on disk and in `stored_files`.
- **Undo** (`POST /files/{uuid}/restore`) is one statement:
  `DELETE FROM file_operation_logs WHERE file_uuid = ? AND action = 'delete' AND status = scheduled AND next_attempt_at > now`.
  If it removed the row, the deletion is cancelled and `uniq_key` is free again (the file can be deleted later);
  otherwise the answer is **409** ("Deletion has already started; the file can no longer be restored."). Undo and
  the scheduler use opposite time conditions on the same row, so they cannot both win.
- `files:process` claims due scheduled operations and runs them through the same `FileDeletionService` with
  `reason = manual`. **The RabbitMQ message is published at the moment of the real deletion**, not at the click.
- **Why every 10 seconds:** with an every-minute schedule a 2-minute window would end up to 60 s late; at 10 s the
  deletion happens at most ~10 s after the window ends (measured: 3-4 s). The job is cheap when there is nothing
  to do (indexed queries), and `withoutOverlapping` keeps runs from piling up. `schedule:work` supports
  sub-minute tasks.
- The countdown ("Deleting in 2 min", "Deleting in 1 min", "Deleting in less than a minute") is computed in the
  browser from the run time, rounded to the nearest minute, and refreshed every 30 s; then "Deleting now..." until
  the page sees the deletion.

### Keeping open pages in sync

- `public/js/file-sync.js`, used by both pages:
  - **BroadcastChannel** (`file-storage-sync`) - instant events between tabs of the same browser: `uploaded`
    (an open `/files` page fetches the new row from `GET /files/{uuid}/row`, rendered by the same Blade partial as
    the page), `scheduled`, `restored`, `deleted`.
  - **Polling `GET /files/state`** - for everything else (other browsers, curl, the scheduler). The page sends the
    uuids it shows (max 100) and, on the first page of `/files`, `after_id`; the answer has the state of each uuid
    (`active`, `scheduled` + `delete_at`, `deleting`, `deleted` + `deleted_at`) and up to 20 newer files the page
    does not know, newest first. Only indexed lookups (`stored_files.uuid`, `stored_files.id`,
    `file_operation_logs.file_uuid`). Interval: 30 s while the tab is visible, 10 s while some row is scheduled or
    being deleted, none while the tab is hidden (`document.visibilityState`), and once right away when it becomes
    visible again.
- **Scope of the instant sync:** `BroadcastChannel` only connects tabs of the same browser profile on one device.
  Between different devices or browsers there is no instant push: changes arrive through the polling above, with a
  delay of up to 30 s (10 s while a deletion is pending). Real-time sync across devices would need server push
  (WebSocket or server-sent events, e.g. Laravel Reverb); it is not implemented, as it adds another service and goes
  beyond the task.
- After a real deletion the row stays grey without icons until the page is reloaded.

### Messages and consumer

- The message is published when a file is really deleted (for a manual deletion: after the Undo window).
- Queue `file_deleted_notifications`: durable; messages are persistent (`delivery_mode = 2`),
  `message_id` = operation id, JSON body with the file data, the reason and `notify_email` from `.env`.
- The publisher uses publisher confirms, so a broker-side failure becomes an exception and a retry.
- `notifications:consume` (prefetch 1): **ack after processing**; on any exception **nack without requeue**,
  and the queue dead-letters the message via `file_deleted_notifications.dlx` into
  `file_deleted_notifications.dead`.
- **Idempotent consumer:** processed `message_id`s are stored in `processed_notifications`; a redelivered message
  is acknowledged without "sending" again.
- **Delivery is at-least-once:** the message id is recorded after the email is "sent", so a crash in between can
  cause a repeat, never a loss. The same holds on the publishing side: if the process dies after publishing but
  before marking the operation `done`, the stuck-recovery path publishes again with the same `message_id`, and the
  consumer skips it.

## Tests

The tests run inside the `app` container against a separate MySQL database, `file_storage_testing`:

```bash
docker compose exec app php artisan test
# or, with full test names:
docker compose exec app vendor/bin/phpunit --testdox
```

- The database is created by `docker/mysql/init/01-testing-db.sql` when the MySQL volume is created for the first
  time. On an older volume create it once:
  `docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' < docker/mysql/init/01-testing-db.sql`
- `phpunit.xml` overrides the database with `<server>` entries. `<env force="true">` alone is **not** enough in
  the container: docker-compose puts `DB_DATABASE=file_storage` into `$_SERVER`, which Laravel reads first.
  `tests/TestCase.php` additionally refuses to refresh any database whose name does not end with `_testing`.
- Files use `Storage::fake`, the publisher is replaced through the `NotificationPublisher` interface, time is
  controlled with `Carbon::setTestNow` / `travel` (backoff is simulated, not waited for).

Coverage (61 tests, 300 assertions at the time of writing): uploads (PDF, DOCX, a DOCX with the entry layout of a
Word-saved file that `finfo` reports as `application/octet-stream`, fake PDF; text, PDF, PNG, XLSX and random
bytes renamed to .docx; ZIP without `word/document.xml` or without `[Content_Types].xml`; wrong extension,
> 10 MB, exactly 10 MB, no log rows for rejected files,
disk write failure → `error` with details); manual and automatic deletion (file, DB row, message with correct
`reason` and `message_id`, log `done`); publisher failure → `error`, `attempt`, `next_attempt_at`, retry → `done`;
4 failed runs → stays `error` + error log; second `claimForRetry` returns false; `uniq_key` prevents a second
operation; manual click does not bypass the backoff; stuck delete/upload recovery; idempotent delete; consumer
handler (valid, duplicate, broken JSON, no `message_id`, invalid fields); `/health` 200 and 503; download with
sanitized name, 404s; file list page; `uploaded_at` / `deleted_at` in the JSON responses; the file list renders
`<time datetime>` in UTC with a UTC fallback text and no server-side relative time; delayed deletion (scheduled
status and run time, nothing published yet, repeated click keeps the schedule, Undo before the run time, 409 at or
after it and after the scheduler took it, 409 without a schedule, scheduler runs it only after the run time with
`reason = manual` and publishes then, due scheduled before expired, a new schedule after Undo, `GRACE=0` deletes
at once, a scheduled file that expires meanwhile is deleted once); `/files/state` (all four states, new files
newest first with `last_id`, the limit of 20, input validation) and `/files/{uuid}/row` (same markup as the page,
scheduled row with countdown and Undo, 404 for a deleted file). `DeletionTest` runs with `DELETE_GRACE_SECONDS=0`
(immediate path). Two temporary mutations were caught by the new tests (expired before scheduled; Undo without
the time condition) and reverted.

The browser-side time formatting (`public/js/time.js`) has no automated test (there is no JS test setup); it was
checked by hand in Node with `TZ=Europe/Kyiv`, `UTC` and `America/New_York` (including summer time) and in Chrome.

## What was verified and how

Environment: macOS, Docker via Colima. All of the following was done by hand (curl, browser, RabbitMQ management
API, SQL queries) in addition to the automated tests.

Verified:

- Uploads via curl: valid PDF and DOCX → 201; text renamed to `.pdf`, ZIP renamed to `.docx`, PDF renamed to
  `.docx`, 11 MB PDF → 422 with a clear message; no rows in `file_operation_logs` for the rejected files.
- Uploads in Chrome: several files at once, progress, per-file success/error messages; the 11 MB file is
  rejected client-side before sending.
- A real DOCX saved by Word (about 50 KB, a personal file, not in the repository) was rejected by the first
  version with `detected: application/octet-stream`; found by the author while testing the UI by hand. After the
  fix it was uploaded via curl inside the container (201) and deleted right away.
- Upload page after the redesign, in Chrome (chrome-devtools): one file via the "Choose files" button (real file
  chooser); a mixed set (PDF, Word-layout DOCX, `.txt`, `.png`, 11 MB PDF) set on the hidden multiple input -
  `.txt`, `.png` and 11 MB listed with errors at once, PDF and DOCX uploaded automatically; drag and drop with
  synthetic `DragEvent`s (`dragenter` on an inner element highlights the whole card, leaving removes it; dropping
  a PDF uploads it, dropping a text file named `.pdf` shows the server's 422 message); download link from the row
  returns the file; delete from the row (cancel in `confirm` keeps it; after confirm the row turns grey with
  a deletion mark); re-uploading the same file after deleting it; a delete error shown in the row (forced by pointing
  one button at a URL that answers 405); delete with the trash icon on `/files`. Real OS drag and drop was not
  automated.
- Times in Chrome (time zone Europe/Kyiv), checked again after the last layout change: the same upload shows the
  same moment on both pages (`16:11:30` under the size and `Will be deleted at 2026.12.24 16:11:30` on `/`,
  `2026.12.23 16:11:30` and `2026.12.24 16:11:30` on `/files`), with `2026.12.23 14:11:30 UTC` style values in the
  `title`; dates on `/files` stay on one line (`white-space: nowrap`); the relative hint changed from
  "in 23 h 59 min" to "in 23 h 58 min" on the open tab without a reload. Upload page rows with a mixed set: green
  check for uploaded files, red cross with only the reason for rejected ones (client-side and the server's 422),
  grey row with a dash icon and the deletion time for a deleted file, red exclamation icon with the reason for a
  forced delete error; the event time is right-aligned under the size in every row.
- Narrow screens in Chrome (viewport emulation, because the window could not be resized below 500 px) at 375, 768
  and 1280 px with a short name and names of 85+ characters (with and without spaces, Cyrillic): no horizontal
  scrolling of the page or of the table at any of the three widths, names clamped to two lines with an ellipsis, the
  full name in `title`, dates on one line, the type badge visible next to long names from 768 px up, "PDF · 1 KB"
  under the name at 375 px, deletion at 375 px works. Found and fixed during this check: a deletion message with a
  long name without spaces widened the page to 735 px (now wraps), and on the Upload page such a name moved to a
  separate line from its status icon.
- Delayed deletion and sync in Chrome with `/files` and `/` open at the same time (`DELETE_GRACE_SECONDS=120`):
  two files uploaded on `/` appeared at the top of `/files` without a reload; trash on `/files` → both tabs grey
  with "Deleting in 2 min" and Undo (`title="Undo"`, `aria-label="Undo delete"`); trash on `/` → the same on
  `/files`; Undo on `/files` → trash back in both tabs and the operation row removed from the database; trash
  again → a new `scheduled` row (uniq_key free after Undo). The scheduler deleted the two scheduled files 4 s and
  3 s after their run times (operations 84 and 87, `done`, `reason = manual`), the consumer logged the emails at
  the same seconds, and both tabs showed the rows as deleted (grey, no icons) 8-9 s later; while rows were
  waiting, each tab polled `/files/state` about every 10 s (13-14 requests in ~150 s). A file uploaded with curl
  outside the browser appeared on the open `/files` tab after 15 s (polling, no BroadcastChannel event). A
  reloaded `/files` showed a scheduled row with its countdown. No console errors. Not checked in the browser:
  the 409 answer to a late Undo (covered by tests), polling pause in a hidden tab, other browsers.
  The earlier deletion checks in this list were made before the delayed deletion (with `confirm()` and immediate
  deletion).
- Messages on `/files` (checked before the date format changed from `YYYY-MM-DD` to `YYYY.MM.DD`; the message
  text itself uses only `HH:MM:SS`): three deletions in a row on `/files`: two success messages
  with file name and time, each removed about 5.6 s after it appeared (5 s + fade-out), and one forced error
  (405) that stayed until closed. With RabbitMQ stopped, the warning "report.pdf deleted at 15:41:53. The
  notification will be retried automatically." appeared and faded out; after RabbitMQ was started the scheduler
  finished the operation on attempt 2.
- Manual deletion via curl and in Chrome (row disappears, success alert, "No files yet." after the last one).
- Deletion with RabbitMQ stopped: file deleted, response 202, operation `error`, `attempt = 1`,
  `next_attempt_at` = +10 s; after RabbitMQ was started the scheduler retried it and it became `done` on attempt 2.
- A persistent message survived a RabbitMQ container restart.
- The consumer logged `notification.email_would_be_sent` for each message; a duplicate `message_id` was skipped;
  broken JSON and a message without `message_id` ended up in `file_deleted_notifications.dead` with
  `x-death reason: rejected`.
- Automatic deletion: a file created with `expires_at` in the past was deleted by the scheduler within a minute
  (`reason = expired`), and the consumer processed its notification.
- `/health` returns 503 while MySQL is stopped and 200 again after it starts.
- The consumer stops cleanly on SIGTERM (`docker compose stop consumer`).
- Clean run as a reviewer: see below.

Not verified:

- Waiting a real 24 hours (the expiry is tested by creating already expired files and by time travel in tests).
- Exhausting all 4 runs and stuck-operation recovery against the real stack (covered by automated tests only).
- The consumer's ack/nack wiring is covered by the manual dead-letter check above, not by automated tests.
- Behaviour under load, many parallel schedulers, or with multiple consumer replicas.
- Docker on Linux or Windows hosts; browsers other than Chrome.
- Two real devices at the same time: another client was only simulated (an upload made with `curl` appeared on an
  open `/files` tab through polling).

### Clean run as a reviewer

On 2026-12-23 (13:17-13:19 Kyiv time) the repository was cloned with `git clone` into a new folder (at the commit
"Add PHPUnit feature tests against MySQL testing database"; later commits changed only this README, `docs/` and the removal of a local, git-ignored compose
override), the main stack was stopped, and the clone was started with `docker compose -p fresh up -d --build`
**without any override file**. Results:

- All containers started; `app`, `mysql`, `rabbitmq` healthy after 38 s. Note: the PHP image layers were in the
  local Docker cache from earlier builds, so this was not a cold build (no download/compile time measured).
- The entrypoint ran `composer install`, created `.env`, generated `APP_KEY`, ran all 7 migrations; the MySQL
  init script created `file_storage_testing` on the new volume. `/health` → 200.
- In Chrome: the upload page loaded; `real.pdf` and `real.docx` uploaded together with success messages; both were
  listed on `/files`; the PDF was deleted with the Delete button (success alert, row removed, no console errors).
- RabbitMQ: queue `file_deleted_notifications` durable with 1 consumer, 1 message published and acked; the
  consumer logged `notification.email_would_be_sent` for `message_id` 3 (`reason` manual).
- Automatic deletion: the expired-file snippet from "Quick start" was run as written; the scheduler deleted the
  file at the next minute (`files:process`: `expired: 1`), operation 4 `delete`/`expired`/`done`, and the
  consumer logged the email for `message_id` 4.
- `docker compose exec app php artisan test` in the fresh stack: 36 passed (171 assertions).
- Files created by the containers in the bind-mounted project (`vendor/`, `.env`) were owned by the macOS user,
  not root.

Afterwards the temporary stack (with volumes) and the folder were removed.

The run above was done before the upload page redesign, the DOCX validation fix and the delayed deletion, so it
was repeated on the final functional commit ("Delay manual deletion with Undo; sync open tabs; run the scheduler
every 10 s"). This second run was done by me with the help of a separate Claude conversation, not by the Claude Code
session that built the project.

Second clean run, 2026-12-23, 16:50-17:00 Kyiv time: a fresh `git clone` of the repository, started next to the main
stack with other host ports (`APP_PORT=8100 DB_HOST_PORT=3317 RABBITMQ_HOST_PORT=5682 RABBITMQ_MGMT_PORT=15682
docker compose -p fresh up -d --build`), **no override file**:

- All services started, `app`, `mysql` and `rabbitmq` healthy; `/health` -> `{"status":"ok","database":"ok"}`.
- HTTP walk-through (curl with a CSRF token): upload of a PDF (201) -> the file is on `/files` -> delete -> `scheduled`
  with `delete_at` two minutes ahead -> `/files/state` reports `scheduled` -> Undo -> `active` -> a second Undo is
  refused with 409 -> delete again -> the scheduler deleted the file 2 s after its run time (`reason = manual`,
  operation `done`, `attempt = 1`) and the consumer logged the email.
- Expiry: the snippet from "Quick start" was run as written; the file was deleted within seconds (`reason = expired`)
  and its email was logged. Both queues were empty, the consumer was connected.
- `vendor/bin/phpunit` in the fresh stack: 61 passed (300 assertions).
- Chrome with `/` and `/files` open in two tabs: a file uploaded on `/` appeared on `/files` at once; the trash icon
  on `/` made the row grey with "Deleting in 2 min" and an Undo icon on both pages; Undo on `/files` restored the
  trash icon on both pages; a file uploaded with curl appeared on the open `/files` tab (polling).
- The temporary stack (with volumes), the clone and the test files were removed afterwards.

## Known caveats

- **`php artisan serve` needs `--no-reload` in Docker.** Without it, when `.env` exists, `serve` starts the PHP
  built-in server with only a short allow-list of environment variables, the child process re-reads `.env`, and the
  container's `DB_HOST=mysql` is lost (the app then connects to `127.0.0.1:3307`). The default `/up` endpoint did
  not notice this because it does not touch the database; that is why `/health` runs `SELECT 1`.
- **DOCX MIME type in the database:** `finfo` often reports DOCX as `application/zip` or
  `application/octet-stream`. After the structure is verified,
  the canonical `application/vnd.openxmlformats-officedocument.wordprocessingml.document` is stored, and used as
  `Content-Type` on download.
- **File ownership on Linux:** the PHP containers run as root, and the project directory is bind-mounted, so files
  created by `composer install` (`vendor/`, `.env`, logs) may be owned by root on a Linux host (not checked:
  tested on macOS only; there, with Colima/virtiofs, they were owned by the macOS user).
- **CDN assets:** Bootstrap, Bootstrap Icons and jQuery come from jsDelivr with SRI hashes on the CSS/JS files.
  The icon font that the Bootstrap Icons CSS loads is not covered by SRI (browsers do not support it for fonts).
- **`php artisan serve` is not a production setup** (no nginx/php-fpm, 4 workers via `PHP_CLI_SERVER_WORKERS`).
- **RabbitMQ on Colima:** while preparing the environment, a direct `docker run` of the RabbitMQ image without
  `user: rabbitmq` failed in Colima with a permissions error on `.erlang.cookie`. The standard
  `docker-compose.yml` without any override starts normally. The cause has not been determined.

## Limitations

- No authentication or authorization: anyone who can open the app can list, download and delete files.
- No real email: the consumer logs what would be sent.
- Instant tab sync works within one browser; other devices see changes through polling (up to 30 s), see "Keeping open
  pages in sync".
- A new AMQP connection is opened for every publish (simple and robust for this volume; a long-lived
  connection or a pool would be better under load).
- Uploaded files live in a Docker volume (`uploads`), not on the host.
- Times in the UI are shown in the browser's time zone (format `YYYY.MM.DD HH:MM:SS`, the same moment in UTC in the tooltip); without
  JavaScript the file list shows UTC. Server-side times (database, logs, JSON) are UTC.
- Tests write their log lines (with the `testing.` prefix) into the same `storage/logs/laravel.log`.
