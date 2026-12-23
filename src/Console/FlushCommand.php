<?php

namespace Faultbox\Laravel\Console;

use Faultbox\Laravel\Client;
use Illuminate\Console\Command;

/**
 * php artisan faultbox:flush
 *
 * Reports on the app's Octane workers: stuck requests, busy workers, memory
 * and crashes. The package schedules it every minute when Octane is
 * installed, so the app only needs a running scheduler.
 */
class FlushCommand extends Command
{
    protected $signature = 'faultbox:flush';

    protected $description = 'Report the state of the Octane workers to Faultbox';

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

        return self::SUCCESS;
    }
}
