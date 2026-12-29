# Changelog

## Unreleased: 1.0.0

First release, for Faultbox server API v1.

- **Exception reporting:** automatic, through Laravel's exception handler, and it respects `dontReport`.
- **Manual reporting:** `Faultbox::captureException()`, `captureMessage()`, `setContext()`, `setUser()` and `clearContext()`.
- **Queue failure monitoring** through queue events:
  - terminal, manual and (optional) intermediate attempt failures;
  - batch IDs;
  - per-job context that doesn't leak into the next job.
- **Delivery:**
  - In web requests, events are sent after the response.
  - Uses curl, or PHP streams if curl isn't available.
  - Gzip compression, short timeouts, and one retry on `429`/`503`.
  - Never throws.
- **Extra headers:** `FAULTBOX_HEADERS` (or `headers` in the config file) adds headers to every delivery, such as a Cloudflare Access service token. With your own `Authorization` header, the API key is sent as `X-Faultbox-Key`. `faultbox:test` names headers it can't use, and says when a proxy rather than Faultbox refused the request.
- **Privacy:** an allowlist of request headers, the user ID only, and redaction of sensitive keys in context, URLs and job metadata.
- **Laravel Octane support:** per-request state (context, user, correlation ID) is reset when each request starts, the request and user are read from that request's sandbox, and events are sent after the response. Context set in service providers is kept. No dependency on `laravel/octane`.
- **Never slows down the app:**
  - **Circuit breaker:** after a network failure, timeout or `5xx`, sending pauses for 60 s, so an outage costs one timeout per minute instead of one per event. The pause is shared across PHP-FPM processes through APCu or a temp file. A `429` pauses only for its `Retry-After`.
  - **No retry after a timeout.**
  - **Time budget:** at most 3 s of sending per request, job or command.
  - **Guarded hooks:** every Laravel hook, including building the client, runs inside a `try/catch`.
  - **Streams fallback:** without curl, connecting is capped at the connect timeout.
  - **`Client::stats()`** reports breaker state and dropped events.
- **Telemetry batches:** notifications, mail and commands go out together, one `POST /api/v1/telemetry` per flush (after the response, after each job, at shutdown), under the circuit breaker and time budget. Needs a Faultbox server with migrations `00008` and `00009`.
- **Queue job runs:** every attempt of every job a worker runs, successful ones included, with its outcome (`succeeded`, `released`, `failed`, `timed_out`), duration and queue wait. Wrapped notifications, mailables, listeners and broadcasts report their own class and kind. Buffered and sent every 60 s, every 500 runs and when the worker stops; never payloads or arguments. `FAULTBOX_JOB_RUNS_ENABLED=false` turns it off. Needs a Faultbox server with migration `00013`.
- **Queue sizes:** how many jobs are waiting, delayed and running in each queue, and how long the oldest has waited, so that Faultbox can tell when workers are behind or have stopped. Sent once a minute by the scheduled `faultbox:flush`, now also without Octane. Asks the default connection's queue, those in `queue.sizes.queues` and those the workers listen to. Only counts are sent. `FAULTBOX_QUEUE_SIZES_ENABLED=false` turns it off. Needs a Faultbox server with migration `00023`.
  - `FakeTransport::queueSizes()` for tests.
- **Running workers:** every `queue:work` and Horizon worker reports its queues, state, current job class, memory and why it stopped, so that Faultbox can list the workers and tell when a queue has none. Sent when a worker starts and stops, about once a minute in between, and before a job that may run for long. `FAULTBOX_QUEUE_WORKERS_ENABLED=false` turns it off. Needs a Faultbox server with migration `00024`.
  - `FakeTransport::queueWorkers()` for tests.
- **Scheduled tasks:** every run and skip of every task on the app's schedule, with its outcome, exit code, duration and error, and when it's due next, so the server can tell when a task didn't run. Background tasks are reported when they end. Only a command's name is sent, never its arguments. `schedule.ignore` leaves tasks out; `FAULTBOX_SCHEDULE_ENABLED=false` turns it off. Needs a Faultbox server with migration `00020`.
  - `FakeTransport::scheduledRuns()` and `scheduledTasks()` for tests; `stats()['dropped_scheduled_runs']`.
- **Fixed:** the exception Laravel reports for a failed scheduled command quotes its command line; its arguments are no longer sent.
- **Octane runtime health on FrankenPHP:** stuck requests while they still run, streams whose browser has left, busy workers, memory per worker, and crashes with their cause and request. Sent once a minute by the new, scheduled `faultbox:flush` command. `Faultbox::stream()` returns an event stream with heartbeats, disconnect checks and a lifetime. `FAULTBOX_OCTANE_ENABLED=false` turns it off. Needs a Faultbox server with migration `00018`.
  - **Fixed:** with `FAULTBOX_OCTANE_STORE`, idle workers stayed missing from the Octane page after the cache was emptied (`optimize:clear`, a Redis restart) or when a worker couldn't be listed at start. The list now repairs itself within about 2 minutes while the app gets requests. For this, workers keep a copy of their record in the temp directory. Bringing back idle workers needs `/proc` (Linux).
- **Where the time went:** each example request, and some failed, retried and slow job runs, say how many queries and outgoing calls they made, how long those took, and the slowest five of each with the file and line in the app. Calls made at the same time count once. Example requests also name their controller, and slow and failed calls their file and line. In a queue worker, slow queries and calls carry the job run's ID. `FAULTBOX_JOB_RUNS_SLOW_MS` sets when a job run is slow; `FAULTBOX_BREAKDOWN_ENABLED=false` turns it off. Needs a Faultbox server with migration `00025`; older ones ignore it.
- **Outgoing requests:** calls made with Laravel's HTTP client, totalled per host and 5-minute period by outcome (`ok`, `client_error`, `rate_limited`, `server_error`, `timed_out`, `connection_failed`) and duration, with a few samples of slow and failed calls. Pooled across processes and sent once a minute, or within about 10 seconds while calls are failing. Only the method, host, a path pattern and the status are sent. `FAULTBOX_OUTGOING_ENABLED=false` turns it off. Needs a Faultbox server with migration `00014`.
- **Requests:** every request the app answers, totalled per method and route pattern (count, 1xx to 3xx, 4xx, 5xx, duration) and per minute for the whole app, with a few failed, slow and randomly picked requests as examples. Pooled across processes in an append-only temp file and sent about once a minute, after the response. Only route patterns are sent, never URLs or parameter values. `FAULTBOX_REQUESTS_ENABLED=false` turns it off. Needs a Faultbox server with migration `00019`.
  - `FakeTransport::requests()`, `requestMinutes()` and `requestSamples()` for tests; `stats()['dropped_requests']`.
- **Database queries:** the queries of every request, job and command, totalled per statement and connection with their duration, and how many each route, job and command ran. A few slow queries (over 100 ms) and ones repeated 10 times or more in one run (a possible N+1) are kept as examples, with the file and line that ran them. Values are replaced with `?` in the app and bindings are never read. Pooled across processes and sent about once a minute. `queries.ignore` leaves statements out; `FAULTBOX_QUERIES_ENABLED=false` turns it off. Needs a Faultbox server with migration `00021`.
  - `FakeTransport::queries()`, `queryMinutes()`, `querySources()` and `querySamples()` for tests; `stats()['dropped_queries']`.
- **Laravel notification monitoring:** every notification per channel, sent or failed.
  - Thrown channel failures are attributed to their exception.
  - Cancelled sends aren't counted.
  - Only class names are sent.
  - `FakeTransport::notifications()` and `notificationBatches()` for tests.
- **Mail monitoring:** Mailables and `Mail::raw`, sent or failed, per Mailable and mailer. Notification mail is skipped. Only the class, mailer and recipient count are sent. `FAULTBOX_MAIL_ENABLED`.
- **Artisan command monitoring:** name, exit code, duration and the exception a command threw. Arguments are never sent. Workers and noisy built-ins are ignored (`commands.ignore`). `FAULTBOX_COMMANDS_ENABLED`.
  - `FakeTransport::telemetryBatches()`, `mails()` and `commands()` for tests.
- **Cache monitoring:** hits, misses, writes, deletes and failed writes per store and key pattern. Keys are reduced to patterns in the app (IDs, UUIDs, emails and hashes become `*`); values are never sent. Totals are pooled across processes in a temp file and sent at most once a minute. Laravel's own keys are ignored (`cache.ignore`). `FAULTBOX_CACHE_ENABLED`.
  - `FakeTransport::cache()` for tests; `stats()['dropped_cache']`.
- **`php artisan faultbox:test`** to check the setup. It tests even while sending is paused.
- **`Faultbox::fake()`** for application tests.
