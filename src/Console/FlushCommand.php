<?php

namespace Faultbox\Laravel\Console;

use Faultbox\Laravel\Client;
use Illuminate\Console\Command;

/**
 * php artisan faultbox:flush
 *
 * Reports what no single request or job can: the app's Octane workers (stuck
 * requests, busy workers, memory and crashes) and how many jobs wait in its
 * queues. The package schedules it every minute, so the app only needs a
 * running scheduler.
 */
class FlushCommand extends Command
{
    protected $signature = 'faultbox:flush';

    protected $description = 'Report the state of the Octane workers and the queues to Faultbox';

    public function handle(Client $client): int
    {
        // Never a failure: a scheduler that alerts on failed tasks must not
        // go off because Faultbox is down.
        $workers = $client->reportOctane();
        $this->components->info(match (true) {
            $workers === null => 'Octane monitoring is off.',
            $workers === 0 => 'No Octane workers have started yet.',
            default => "Reported $workers Octane " . ($workers === 1 ? 'worker.' : 'workers.'),
        });
        $queues = $client->reportQueueSizes();
        $this->components->info(match (true) {
            $queues === null => 'Queue sizes are off.',
            $queues === 0 => 'No queue could be asked for its size.',
            default => "Reported $queues " . ($queues === 1 ? 'queue.' : 'queues.'),
        });

        return self::SUCCESS;
    }
}
