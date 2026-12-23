<?php

// Minimal stand-ins for Laravel Octane's request events, with the same
// public properties, so the Octane integration can be tested without
// installing laravel/octane. Skipped when the real classes exist.

namespace Laravel\Octane\Events;

use Illuminate\Http\Request;

if (! class_exists(RequestReceived::class)) {
    class RequestReceived
    {
        public function __construct(public $app, public $sandbox, public Request $request, public $context = null)
        {
        }
    }
}

if (! class_exists(RequestTerminated::class)) {
    class RequestTerminated
    {
        public function __construct(public $app, public $sandbox, public Request $request, public $response = null)
        {
        }
    }
}

if (! class_exists(RequestHandled::class)) {
    class RequestHandled
    {
        public function __construct(public $sandbox, public Request $request, public $response)
        {
        }
    }
}

if (! class_exists(WorkerStarting::class)) {
    class WorkerStarting
    {
        public function __construct(public $app)
        {
        }
    }
}

if (! class_exists(WorkerStopping::class)) {
    class WorkerStopping
    {
        public function __construct(public $app)
        {
        }
    }
}

if (! class_exists(WorkerErrorOccurred::class)) {
    class WorkerErrorOccurred
    {
        public function __construct(public \Throwable $exception, public $sandbox)
        {
        }
    }
}
