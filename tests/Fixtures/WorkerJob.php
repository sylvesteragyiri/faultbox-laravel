<?php

namespace Faultbox\Laravel\Tests\Fixtures;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;

/** A job as a worker hands it to its listeners, without a queue behind it. */
final class WorkerJob extends Job implements JobContract
{
    public function __construct(private readonly string $class, private readonly ?int $limit = null)
    {
        $this->container = Container::getInstance();
        $this->connectionName = 'redis';
        $this->queue = 'default';
    }

    public function getJobId()
    {
        return '1';
    }

    public function getRawBody()
    {
        return json_encode([
            'uuid' => '0b5a7c1e-6f0f-4c55-9a53-0a6f1c1d2e3f', 'displayName' => $this->class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'timeout' => $this->limit, 'data' => ['commandName' => $this->class, 'command' => 'O:1:"x":1:{s:8:"apiToken";s:6:"s3cret";}'],
        ]);
    }

    public function attempts()
    {
        return 1;
    }
}
