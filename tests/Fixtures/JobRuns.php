<?php

// Jobs, wrappers and listeners for the job-run monitoring tests.

namespace Faultbox\Laravel\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\InteractsWithQueue;

class ReleasingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        $this->release();
    }
}

/** Fires JobTimedOut itself, as the worker's alarm handler would. */
class TimingOutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        event(new JobTimedOut($this->job->getConnectionName(), $this->job, 1));
    }
}

/** The worker stops while this job runs, as with SIGTERM or a memory limit. */
class InterruptedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        event(new WorkerStopping(1));
    }
}

/** A displayName that isn't a class name must never be sent. */
class NamedJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function displayName(): string
    {
        return 'Ship order to jane@example.com';
    }

    public function handle(): void
    {
    }
}

class QueuedInvoicePaid extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->connection = 'database';
    }

    public function via(object $notifiable): array
    {
        return [RecordingChannel::class];
    }
}

class QueuedReceipt extends Mailable implements ShouldQueue
{
    public function __construct()
    {
        $this->connection = 'database';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Receipt');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Thanks.</p>');
    }
}

class OrderPlaced
{
}

class SendOrderConfirmation implements ShouldQueue
{
    public string $connection = 'database';

    public function handle(OrderPlaced $event): void
    {
    }
}
