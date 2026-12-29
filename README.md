# Faultbox for Laravel

Reports exceptions and failed queue jobs from Laravel 12 and 13 to a self-hosted [Faultbox](https://github.com/sylvesteragyiri/faultbox) server.

- **Automatic reporting:** everything Laravel reports, through `report()`, uncaught exceptions or the exception handler, is sent. Your `dontReport` rules still apply.
- **Queue failures:** captured on every driver (database, Redis, SQS, sync) through Laravel's queue events. The package tells three cases apart:
  - a job that used up its retries,
  - a job that called `$this->fail()`,
  - an attempt that will be retried.
- **Never slows down a request:** in web requests it only sends after the response has gone to the browser, and totals about once a minute. A circuit breaker and strict time limits mean a Faultbox outage costs at most one short timeout per minute. See [Safety](#safety-it-never-slows-down-or-breaks-your-app).
- **Private by default:**
  - Only an allowlist of request headers is sent, and only the user's ID.
  - Values under keys like `password`, `token` and `secret` are redacted everywhere.
  - Serialized job commands are never sent.

## Install

Run these commands from your Laravel application's directory. Until the package is published on Packagist, add its Git repository to your application's Composer configuration, then require the `main` branch:

```bash
composer config repositories.faultbox vcs https://github.com/sylvesteragyiri/faultbox-laravel
composer require faultbox/laravel:dev-main
```

After it is published on Packagist, install it with `composer require faultbox/laravel`.

Add your Faultbox server and the project's API key to `.env`. The key is shown once, when you create the project in the dashboard.

```env
FAULTBOX_DSN=https://errors.example.com
FAULTBOX_API_KEY=fbx_...
FAULTBOX_RELEASE=1.4.2          # optional: git tag or commit
# FAULTBOX_ENVIRONMENT=production  (defaults to APP_ENV)
```

Check the setup:

```bash
php artisan faultbox:test
```

Reporting stays off until both `FAULTBOX_DSN` and `FAULTBOX_API_KEY` are set, so local machines and CI stay quiet unless you configure them.

## Laravel notifications

Every notification your app sends is reported automatically, per channel: mail, database, broadcast, Slack, SMS and custom channels. Faultbox shows them under **App notifications**, with failures and their reasons.

- **Failures are caught either way:** a channel that throws (the mail channel does when SMTP fails) counts as failed, with the exception as the reason. So does one that fires `NotificationFailed`.
- **Cancelled sends don't count:** a send stopped by a `NotificationSending` listener isn't counted.
- **Private:** only class names are sent: the notification, the channel and the notifiable's type. Never recipients, addresses or message content.
- **Cheap:** notifications are batched and sent with the other events after the response, or after each queue job, in one request per flush. The circuit breaker and time budget apply.

Turn it off with `FAULTBOX_NOTIFICATIONS_ENABLED=false`.

## Mail

Mail your app sends directly, with Mailables (`Mail::to()->send()`, `queue()`) or `Mail::raw`, is shown under **Mail**: sent and failed counts per Mailable and mailer, and recent failures with their reasons.

- **No double counting:** mail sent by a notification's mail channel is left out here; it's counted under App notifications.
- **Failures:** a transport that throws (SMTP answering 550, an API mailer timing out) counts as failed, with the exception as the reason. A send stopped by a `MessageSending` listener isn't counted.
- **Private:** only the Mailable's class, the mailer's name and the number of recipients are sent. Never addresses, subjects or content.

Turn it off with `FAULTBOX_MAIL_ENABLED=false`.

## Artisan commands

Every artisan command run is shown under **Commands**: its exit code, how long it took and, when it threw, the exception. Each command the scheduler starts is a run of its own, and whether it ran on time is under [Scheduled tasks](#scheduled-tasks). Only the command's name is sent, never its arguments or options.

Long-running and noisy commands are ignored: `queue:work`, `queue:listen`, `schedule:run`, `schedule:work`, `horizon`, `octane:*`, `reverb:*`, `pulse:*`, `serve`, `tinker`, `list` and a few more. Change the list in `config/faultbox.php` (`commands.ignore`; `*` is a wildcard). A command called with `$this->call()` inside another is part of the outer run: Laravel fires no events for it.

Turn it off with `FAULTBOX_COMMANDS_ENABLED=false`.

## Scheduled tasks

Every run of every task on your schedule is shown under **Scheduled tasks**: commands, jobs, closures and shell commands, with how each run ended and how long it took. Tasks that didn't run when they were due are marked late, so you notice a scheduler that stopped.

- **Skips are counted apart from runs:** a condition (`when()`, `between()`), a paused scheduler, or `withoutOverlapping` while the last run was still going. With `onOneServer`, the servers that didn't get the task report nothing, unless the task has conditions too: Laravel doesn't say which of the two stopped it.
- **Jobs appear twice, on purpose:** `Schedule::job()` only dispatches. Scheduled tasks shows that it was dispatched on time, and Jobs how it ran.
- **Background tasks** (`runInBackground`) are reported when they end, by Laravel's `schedule:finish`.
- **Describe your closures:** they're shown by their `description()`, or else by file and line.
- **When it's sent:** when `schedule:run` ends, and right away for tasks that run every 5 minutes or less often. The schedule itself is sent when it changes and every hour.
- **Private:** a command's name is sent, never its arguments. Laravel's own exception for a failed scheduled command quotes the whole command line, so its message is cut down to the name as well.

Leave tasks out with `schedule.ignore` in `config/faultbox.php`, by name; `*` is a wildcard. Turn it off with `FAULTBOX_SCHEDULE_ENABLED=false`.

## Cache

Cache hits, misses, writes, deletes and failed writes are shown under **Cache**, per store and key pattern, with the hit rate of each. That makes it easy to spot a key that's almost always missed, or a store whose writes fail.

- **Key patterns, not keys:** keys are reduced in your app before anything is sent. Numbers, UUIDs, emails, and long tokens or hashes that contain a digit become `*`, so `users:42:profile` is counted as `users:*:profile`. Values are never sent.
- **Once a minute, not once a request:** operations are counted in memory, and the totals of every PHP process on the server are pooled in one small file in the temp directory. Whichever process finds the pool more than a minute old sends it, after its response. So a busy server sends about one small batch a minute, however many requests read the cache (sessions included). If the temp directory isn't writable, the totals are dropped, and `stats()['dropped_cache']` counts them.
- **Laravel's bookkeeping is ignored:** `illuminate:*` (read by every queue worker loop), `framework/schedule*` and a few more. Change the list in `config/faultbox.php` (`cache.ignore`; matched against the raw key, `*` is a wildcard).

Turn it off with `FAULTBOX_CACHE_ENABLED=false`.

## Outgoing requests

Calls your app makes to other services with Laravel's HTTP client (`Http::get()`, pools and async calls included) are counted per host: how many, how many failed or timed out, and how long they took, plus a few samples of the slow and failed ones. They're on Faultbox's **Outgoing** page, and an alert channel can tell you when a host fails too often or gets slow.

- **Not every call is seen.** Only Laravel's HTTP client fires events. Calls made with Guzzle directly, and SDKs with their own HTTP client (Stripe's, by default), aren't counted. With Guzzle 8, neither is a host that stops halfway through its answer.
- **Each attempt is a call:** `Http::retry(3)` that fails three times counts three. A redirect counts once, under the host that answered.
- **Private:** only the method, host, a path pattern, the status, the duration and, for the samples, the file and line in your app are sent. Never query strings, credentials in the URL, headers, bodies or error messages. In paths, segments with a digit (except versions such as `v1`), emails and long tokens become `*`: `/v1/customers/cus_9s6` is sent as `/v1/customers/*`. A short name made only of letters, as in `/users/jane`, looks like any other word and is sent as it is.
- **Once a minute:** totals are pooled like the cache's, so there's never a request per call. While calls are failing they're sent sooner, at most every 10 seconds.
- **Many hosts?** If each customer has a host of their own, count them as one with `outgoing.group` in `config/faultbox.php`, for example `['*.myshopify.com']`. `outgoing.ignore` leaves hosts out.

Turn it off with `FAULTBOX_OUTGOING_ENABLED=false`.

## Requests

Every request your app answers is counted per route: how many, how they ended (1xx to 3xx, 4xx, 5xx) and how long they took. A few are also kept as examples: failed ones (5xx), those over a second, and 1% of the rest. They're on Faultbox's **Requests** page.

- **Private:** only the method, the route pattern, the status, the duration and the correlation ID are sent, and for examples what is listed below: `/bookings/{id}`, never `/bookings/42`. Never URLs, parameter values, query strings, headers, bodies or users.
- **Per route, not per URL:** requests that match no route are counted together as `(not found)`, so bots probing random paths don't fill the list. So are requests turned away before routing, such as those in maintenance mode.
- **Duration** runs from the start of the request until its response is ready. A streamed response isn't timed to its end.
- **About once a minute:** each request adds a line to a file in the temp directory, after its response has gone out. Whichever request finds that a minute has passed sends the totals. Octane workers add their lines every 10 seconds. A quiet app sends its last totals with its next request.
- **Where the time went:** each example also says how many queries and calls to other services it made, how long they took, and the slowest five of each with the file and line in your app that made them. Its controller and method are sent too. The rest is your app's own code. Failed, retried and slow job runs (over `FAULTBOX_JOB_RUNS_SLOW_MS`) get the same.
  - Queries are sent without their values, and calls as method, host and path pattern, as described under [Outgoing requests](#outgoing-requests) and [Database queries](#database-queries).
  - It costs about 0.03 ms for a request with 50 queries, plus 0.025 ms for each line it looks up: one per call, and one for up to 20 queries that took 5 ms or more.
  - Turn it off with `FAULTBOX_BREAKDOWN_ENABLED=false`.
- **Not counted:** `OPTIONS` requests, Laravel's health check (`/up`) and whatever matches `requests.ignore` in `config/faultbox.php`, by URI or route name: `['/up', 'horizon/*', 'telescope*']`.

Turn it off with `FAULTBOX_REQUESTS_ENABLED=false`.

## Database queries

The queries of each request, job and command are counted per statement: how many, how long they took and on which connection. They're on Faultbox's **Queries** page, with how many each route, job and command runs.

- **Private:** every value is replaced with `?` in your app: ``select * from `users` where `email` = ?``. Bindings are never read. What isn't recognizably SQL, such as MongoDB commands, is counted as `(other)`.
- **Slow queries:** a few of those over 100 ms are kept as examples, with the file and line in your app that ran them.
- **N+1:** so are `select`s that one request, job or command ran 10 times or more. Reading a table in chunks doesn't count.
- **Cheap:** queries are only counted in memory while your code runs. The totals of all processes are pooled in a file in the temp directory and sent about once a minute, after a response or a job.
- **Not counted:** queries outside a request, job or command (a worker looking for jobs, a scheduled closure), those of routes and commands ignored by `requests.ignore` and `commands.ignore`, and statements matching `queries.ignore`, by default Telescope's and Pulse's tables.

Turn it off with `FAULTBOX_QUERIES_ENABLED=false`.

## Manual reporting and context

```php
use Faultbox\Laravel\Facades\Faultbox;

Faultbox::captureException($e, ['order_id' => $order->id]);
Faultbox::captureMessage('Payment reconciliation failed', 'error');

// Sent with every later event in this request or job.
Faultbox::setContext([
    'payment_reference' => 'REF-123',
    'operation' => 'payment-reconciliation',
]);
Faultbox::setUser(['id' => (string) $user->id]); // overrides the automatic auth()->id()
```

## Queue failures

You don't need to add anything to your jobs.

| What happened | Reported as | When |
|---|---|---|
| The job threw on its last attempt | `terminal` | Always |
| The job called `$this->fail()` | `manual` | Always |
| The job threw and will be retried | `attempt` | Only with `FAULTBOX_QUEUE_REPORT_ATTEMPTS=true` |

The worker also passes job exceptions to the exception handler. Faultbox skips those, so a failing job shows up once, in **Queue Failures**, rather than again as an ordinary exception on every attempt. To get them as ordinary exceptions too, set `FAULTBOX_QUEUE_REPORT_JOB_EXCEPTIONS=true`.

Context set inside a job is cleared when the job ends. Context you set at boot, for example in a service provider, is kept.

## Job runs

Every attempt of every job your workers run, successful ones included, is shown under **Jobs**: runs, success rate, p95 duration and queue wait per job class and queue, plus a list of recent runs you can filter by job, queue, kind and outcome. Failed runs link to their failed job and issue.

- **Each attempt is one run**, with its outcome: `succeeded`, `released` (it threw or called `$this->release()`, and will run again), `failed` (it won't run again) or `timed_out`.
- **Laravel's wrappers report what they wrap:** a queued notification, mailable, listener or broadcast shows up under its own class, with its kind. Closures are all `Closure`.
- **Queue wait:** the package stamps each job's payload with its dispatch time, and the worker reports how long the first attempt waited (a delayed job's wait includes its delay). Jobs dispatched by an app without the package have no wait.
- **Cheap:** runs are buffered in memory and sent with the telemetry batch every 60 seconds (`FAULTBOX_JOB_RUNS_INTERVAL`), every 500 runs, and when the worker stops. Never one request per job. The circuit breaker and time budget apply.
- **Private:** only the job's class, queue, connection, IDs and timings are sent, and for some runs [where the time went](#requests); never the payload, constructor arguments, models or tags. A custom `displayName()` that isn't a class name is replaced with the job's class.
- Jobs on the `sync` queue aren't counted: they run inside the request that dispatched them. A job still running when the worker is killed isn't reported.

A busy queue costs disk on the Faultbox server, not memory: about 100 MB per job a second at its default 48-hour retention for successful runs. Set `FAULTBOX_JOB_RUNS_ENABLED=false` to turn it off.

## Queue sizes

Job runs only show jobs that a worker picked up. If your workers stop or fall behind, Faultbox's **Jobs** page also shows how many jobs are waiting in each queue and how long the oldest has waited, and an alert channel can tell you when that's too long.

- **It needs Laravel's scheduler.** A stopped worker can't report on itself, so the scheduled `faultbox:flush` asks every queue once a minute. The package schedules that command when jobs can wait on your default connection, or when you list queues.
- **Which queues:** the default connection's own queue, those you list, and those your workers listened to in the last week. Workers note theirs in a cache store, at most once an hour. When the scheduler runs in another container, that must be a store both can reach (`redis`, `database`); otherwise list the queues: `FAULTBOX_QUEUE_SIZES_QUEUES=default,webhooks,redis-long:long`. At most 50 are asked.
- **The oldest wait counts from when a job was ready to run,** so a delay isn't part of it. A Redis job that was released without a delay counts from the first report that found it waiting.
- **Any driver:** Redis and database queues tell everything. SQS and Beanstalkd don't tell how long jobs have waited; SQS is asked three times per queue and minute. Before Laravel 12.19, drivers other than Redis only tell how many jobs they hold in all, delayed and running ones included.
- **Private:** only the connection, the queue name, counts and a duration are sent. To date the oldest job, the first few payloads of a Redis queue are read in your app; nothing from them is sent.

Turn it off with `FAULTBOX_QUEUE_SIZES_ENABLED=false`.

## Running workers

Each queue worker also reports about itself: its queues, whether it's idle or busy and with which job, its memory, and why it stopped. Faultbox lists the running workers on the **Jobs** page, and an alert channel can tell you when a queue has had no worker for a while.

- **For `queue:work` and Horizon, with any driver,** through Laravel's worker events. No scheduler or shared cache needed. `queue:listen` and `queue:work --once` don't fire them.
- **Cheap:** one small request when a worker starts and stops, and about once a minute in between. A worker can't report while it runs a job, so a job whose timeout is over 90 seconds is announced first. When such jobs turn out quick, that's at most one request every 5 seconds.
- **Timeouts need `pcntl`,** as they do in Laravel. Without the extension, a job counts as having none.
- **Why a worker stopped** comes from Laravel 13. On Laravel 12, only a memory limit, a timed-out job and `--stop-when-empty` can be told.
- **Private:** only the host name, process ID, connection, queue names, counters and the job's class are sent.

Turn it off with `FAULTBOX_QUEUE_WORKERS_ENABLED=false`.

## Configuration

To publish the config file:

```bash
php artisan vendor:publish --tag=faultbox-config
```

| Variable | Default | |
|---|---|---|
| `FAULTBOX_ENABLED` | `true` | Master switch. |
| `FAULTBOX_DSN` / `FAULTBOX_API_KEY` | — | Both are needed to turn reporting on. |
| `FAULTBOX_ENVIRONMENT` | `APP_ENV` | If the project lists environments, only those are accepted. |
| `FAULTBOX_RELEASE` | — | |
| `FAULTBOX_HEADERS` | — | Extra headers for every delivery. See [Extra headers](#extra-headers). |
| `FAULTBOX_TIMEOUT` / `FAULTBOX_CONNECT_TIMEOUT` | `2.0` / `1.0` s | Per delivery. |
| `FAULTBOX_RETRIES` | `1` | Retries on `429`, `503` or fast network errors (never after a timeout). Each retry waits at most 1 s. |
| `FAULTBOX_FLUSH_BUDGET` | `3.0` s | The most time one request, job or command spends sending. |
| `FAULTBOX_BREAKER_COOLDOWN` | `60` s | How long sending pauses after Faultbox fails. `0` turns the breaker off. |
| `FAULTBOX_BREAKER_STORE` | `auto` | Where the pause is shared: `auto`, `apcu`, `file` or `memory`. |
| `FAULTBOX_SEND_USER_ID` | `true` | Sends `auth()->id()` only. |
| `FAULTBOX_QUEUE_ENABLED` | `true` | |
| `FAULTBOX_NOTIFICATIONS_ENABLED` | `true` | Report Laravel notifications. |
| `FAULTBOX_MAIL_ENABLED` | `true` | Report mail sent directly (Mailables, `Mail::raw`). |
| `FAULTBOX_CACHE_ENABLED` | `true` | Report cache totals per store and key pattern, about once a minute. Ignored keys: `cache.ignore` in the config file. |
| `FAULTBOX_OUTGOING_ENABLED` | `true` | Report calls made with Laravel's HTTP client, as totals per host. Ignored and grouped hosts: `outgoing.ignore` and `outgoing.group` in the config file. |
| `FAULTBOX_OUTGOING_SLOW_MS` | `1000` ms | Outgoing calls at least this slow are also kept as samples. |
| `FAULTBOX_REQUESTS_ENABLED` | `true` | Report the requests your app answers, as totals per route, about once a minute. Ignored routes: `requests.ignore` in the config file. |
| `FAULTBOX_REQUESTS_SLOW_MS` | `1000` ms | Requests at least this slow are also kept as examples. |
| `FAULTBOX_REQUESTS_SAMPLE_RATE` | `0.01` | Share of the other requests kept as examples, 0 to 1. |
| `FAULTBOX_QUERIES_ENABLED` | `true` | Report database queries, as totals per statement without values, about once a minute. Ignored statements: `queries.ignore` in the config file. |
| `FAULTBOX_QUERIES_SLOW_MS` | `100` ms | Queries at least this slow are also kept as examples. |
| `FAULTBOX_QUERIES_REPEATED_AFTER` | `10` | How often one request, job or command must run a `select` for it to count as repeated (a possible N+1). |
| `FAULTBOX_BREAKDOWN_ENABLED` | `true` | Say what example requests and slow or failed job runs spent their time on. Needs `FAULTBOX_QUERIES_ENABLED` or `FAULTBOX_OUTGOING_ENABLED`. |
| `FAULTBOX_COMMANDS_ENABLED` | `true` | Report artisan command runs. Ignored commands: `commands.ignore` in the config file. |
| `FAULTBOX_QUEUE_REPORT_ATTEMPTS` | `false` | |
| `FAULTBOX_QUEUE_REPORT_JOB_EXCEPTIONS` | `false` | |
| `FAULTBOX_JOB_RUNS_ENABLED` | `true` | Report every queue job attempt, successful ones included (needs `FAULTBOX_QUEUE_ENABLED`). |
| `FAULTBOX_JOB_RUNS_INTERVAL` | `60` s | How often buffered job runs are sent; also every 500 runs and when the worker stops. |
| `FAULTBOX_JOB_RUNS_SLOW_MS` | `1000` ms | Successful job runs at least this slow say what they spent their time on. |
| `FAULTBOX_QUEUE_SIZES_ENABLED` | `true` | Report how many jobs wait in each queue (needs `FAULTBOX_QUEUE_ENABLED` and the scheduler). |
| `FAULTBOX_QUEUE_SIZES_QUEUES` | none | Queues to ask besides the ones found: `queue` or `connection:queue`, separated by commas. |
| `FAULTBOX_QUEUE_SIZES_STORE` | default store | Cache store the workers and the scheduler share. |
| `FAULTBOX_QUEUE_WORKERS_ENABLED` | `true` | Report which queue workers are running (needs `FAULTBOX_QUEUE_ENABLED`). |
| `FAULTBOX_OCTANE_ENABLED` | `true` | Report the health of Octane workers on FrankenPHP. Needs the scheduler. |
| `FAULTBOX_OCTANE_STORE` | none | Cache store the workers and the scheduler share, for several hosts or containers. Without it, files in the temp directory. |
| `FAULTBOX_OCTANE_PATH` | temp directory | Directory for those files. |
| `FAULTBOX_OCTANE_STUCK_AFTER` | `30` s | A request running longer is stuck. Per route: `octane.thresholds` in the config file. |

The config file also sets:
- `request_headers`, the header allowlist;
- `sanitize_pattern`, which decides the redacted keys;
- `ignore_exceptions`, the classes never to send;
- `max_events_per_request`, which defaults to 50.

### Extra headers

If something in front of your Faultbox server asks for its own credentials, send them with `FAULTBOX_HEADERS`. For a Cloudflare Access service token:

```env
FAULTBOX_HEADERS="CF-Access-Client-Id: abc.access, CF-Access-Client-Secret: xyz"
```

Keep the quotes, and separate headers with commas. If a value itself contains a comma followed by something like `name:`, use an array in the config file instead:

```php
'headers' => [
    'CF-Access-Client-Id' => env('CF_ACCESS_CLIENT_ID'),
    'CF-Access-Client-Secret' => env('CF_ACCESS_CLIENT_SECRET'),
],
```

- **Your own `Authorization` header** (basic auth, for example) replaces the package's, and the API key goes in `X-Faultbox-Key` instead. If the proxy passes your `Authorization` header on, the Faultbox server must be recent enough to read the key from there.
- **Not changeable:** `Content-Type`, `Content-Encoding`, `Content-Length`, `Transfer-Encoding`, `Connection`, `Expect` and `X-Faultbox-Key`.
- **Mistakes never break your app:** a header that can't be used is left out, and `php artisan faultbox:test` says which one and why, without showing its value.
- Use an `https` address, so that the credentials are encrypted on the way.

## Testing your application

```php
$fake = Faultbox::fake();

$this->post('/checkout')->assertStatus(500);

$fake->assertExceptionSent(PaymentFailed::class);
$fake->assertSent(fn (array $event) => $event['context']['order_id'] === 42);
$this->assertCount(1, $fake->queueFailures());
// $fake->assertNothingSent();
```

## Safety: it never slows down or breaks your app

An error tracker must never become the outage. These are the package's guarantees, and the tests that check them.

### No traffic unless there's something to report

The package makes an HTTP call only when it has something to report: an exception, a message, a failed job, or a notification, email or artisan command run. The busy signals (cache use, outgoing calls, database queries and the requests themselves) are pooled across processes and sent about once a minute per server. In between, a request that throws nothing and sends nothing makes **no network call**. Nothing is ever sent per request, per query or per cache operation, so a misconfigured DSN can't slow down healthy traffic, and every send happens after the response.

### Your users never wait for it

In web requests, including Octane, events are buffered and sent **after the response has been sent**. Console commands and queue workers send straight away, within the limits below.

### Package errors never reach your code

Every hook into Laravel runs inside a `try/catch`, and so does building the client:
- the exception handler;
- queue events;
- Octane events;
- request termination and shutdown.

A bug in the package, a broken config value or a strange response from Faultbox is dropped silently (`ResilienceTest::test_a_broken_client_never_breaks_exception_handling`).

### Strict limits on every send

| Limit | Default | Setting |
|---|---|---|
| Connect timeout | 1 s | `FAULTBOX_CONNECT_TIMEOUT` |
| Whole request | 2 s | `FAULTBOX_TIMEOUT` |
| Retries | 1, only on `429`, `503` or a *fast* network error; never after a timeout | `FAULTBOX_RETRIES` |
| Time spent sending per request, job or command | 3 s, then the rest is dropped | `FAULTBOX_FLUSH_BUDGET` |
| Events per request | 50 | `max_events_per_request` |
| Redirects | never followed | — |

### Circuit breaker: an outage costs one timeout, not one per event

When Faultbox doesn't answer (a network failure, a timeout or a `5xx`), the package **stops sending for 60 seconds**. Events during the pause are dropped and counted, and no network call is attempted. After the pause, the next event is a trial: success resumes sending, failure pauses again. A rate limit (`429`) pauses only for as long as Faultbox asks. Client errors such as a revoked key (`401`) don't pause sending, because Faultbox is up and answers instantly.

What an outage costs your app, per worker:

| Faultbox is | Without the breaker | With the breaker |
|---|---|---|
| Stopped (connection refused) | ~0.2 s per event | one ~0.2 s hit, then nothing for 60 s |
| Unreachable (packets dropped) | ~2 s per event | one ~1 s hit (connect timeout) per 60 s |
| Hanging (accepts, never answers) | ~4 s per event | one ~2 s hit (no retry after a timeout) per 60 s |

Tested against real sockets:
- 50 events with nothing listening finish in under 1.5 s;
- 20 events against a server that never answers cost a single timeout.

The pause is shared between processes where possible, so short-lived PHP-FPM workers also learn that Faultbox is down:

| `FAULTBOX_BREAKER_STORE` | Shared by |
|---|---|
| `auto` (default) | APCu if enabled (a PHP-FPM pool), otherwise a small file in the system temp directory (every process on the machine or container) |
| `apcu` | The PHP-FPM pool; per process if APCu is off |
| `file` | Every process on the machine or container |
| `memory` | This process only: fine for Octane and queue workers, which are long-lived |

The store is always local (memory, APCu or a temp file), never Redis or a database. A broken store must not slow the app down either.

`FAULTBOX_BREAKER_COOLDOWN` sets the pause in seconds (default `60`); `0` turns the breaker off.

`php artisan faultbox:test` ignores a pause, so you can check the setup while Faultbox is recovering. A successful test resumes sending.

### Turning it off

- `FAULTBOX_ENABLED=false` turns everything off.
- Removing `FAULTBOX_DSN` or `FAULTBOX_API_KEY` does the same: the package then never opens a connection.

### Checking delivery health

```php
app(\Faultbox\Laravel\Client::class)->stats();
// ['breaker_open' => false, 'paused_until' => null, 'dropped_by_breaker' => 0, 'dropped_by_budget' => 0]
```

Install the `curl` extension. Without it, the package falls back to PHP streams, which is slower but still capped at the connect timeout.

## Laravel Octane

Octane is supported with no configuration. One Octane worker serves many requests with the same objects, so the package listens to Octane's `RequestReceived` and `RequestTerminated` events:

- **Fresh state per request:** context, user and correlation ID are reset at the start of every request, so nothing from one request reaches another's events. Context set at boot, for example in a service provider, is kept.
- **The right request and user:** both are read from the current request's sandbox, not from the worker's base container.
- **Sent after the response:** events are buffered during the request and delivered on `RequestTerminated`.

After installing or upgrading, reload the workers with `php artisan octane:reload`.

### Runtime health (FrankenPHP)

On FrankenPHP, the package also reports what takes an Octane app down without an exception: stuck requests, streams that hold a worker after the browser has left, all workers being busy, memory leaks and crashed workers. They appear on Faultbox's **Octane** page, and an alert channel can report them. RoadRunner and Swoole aren't supported yet.

**It needs Laravel's scheduler.** A stuck worker can't report on itself, so each worker writes down what it is doing, and `faultbox:flush` sends one report a minute. The package schedules that command; you only need `schedule:run` or `schedule:work` to be running, on every host.

**Workers and scheduler in different containers, or several hosts:** they must see the same records. Name a shared cache store, such as `FAULTBOX_OCTANE_STORE=redis`; one host then reports for all. Without it, the records are files in the temp directory.

**If that cache is emptied,** for example by `php artisan optimize:clear` or a Redis restart, the list of workers repairs itself, idle workers included. Each worker also keeps a copy of its record in the temp directory of its own machine, and once a minute a worker that serves a request puts back what is missing. With at least one request every 30 seconds, such as a health check, that takes about 2 minutes. Without `/proc` (macOS, Windows), a worker only puts back its own record, so an idle one returns with its next request.

**When a request counts as stuck:** after 30 seconds. Change it per route name or URI in `config/faultbox.php`; `0` is for routes that run long by design:

```php
'octane' => [
    'stuck_after' => 30,
    'thresholds' => ['reports.*' => 120, 'api/events' => 0],
],
```

**Event streams that end by themselves:** PHP only notices that a browser has gone when it writes to it, so a stream that waits in silence keeps its worker for good. `Faultbox::stream()` sends heartbeats, stops when the browser has left, and ends after its lifetime; `EventSource` then reconnects.

```php
return Faultbox::stream(fn () => $feed->next(), lifetime: 120);
```

The callback returns the next message (a string, or an array sent as JSON), `null` when there is none yet, or `false` to end the stream.

Only route patterns, methods, durations, memory, host names and user IDs are sent, never URLs, query strings or parameter values. A request writes its worker's record 3 to 5 times. In our test on Windows one write to a file took about 0.3 ms, so expect around 1 ms per request there. With `FAULTBOX_OCTANE_STORE`, each of those is one write to the cache and one to a local file, and once a minute each worker in use also reads the list of workers from the cache. Turn it off with `FAULTBOX_OCTANE_ENABLED=false`.

## How events are sent

| Where the code runs | When events are sent |
|---|---|
| Web request | Buffered, then sent after the response (`terminating`). |
| Octane request | Buffered, then sent on Octane's `RequestTerminated`. |
| Console command or queue worker | Sent immediately, and flushed after each job. |
| Fatal error | Flushed by a shutdown handler. |

Bodies over 1 KB are gzip-compressed. Every event has a UUIDv7 `event_id`, and a retry reuses the same ID, so the server stores it only once.

The wire format is documented in the server repository under [`docs/api`](https://github.com/sylvesteragyiri/faultbox/tree/main/docs/api).

## Development

```bash
composer install
vendor/bin/phpunit --testsuite Unit,Feature

# Redis driver test
REDIS_HOST=127.0.0.1 vendor/bin/phpunit --filter redis

# Contract test against a running server
FAULTBOX_E2E_DSN=http://localhost:8080 FAULTBOX_E2E_KEY=fbx_... vendor/bin/phpunit --testsuite E2E
```

## License

Apache-2.0
