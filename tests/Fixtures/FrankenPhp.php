<?php

// The function that tells the package it runs in a FrankenPHP worker.

if (! function_exists('frankenphp_handle_request')) {
    function frankenphp_handle_request(callable $callback): bool
    {
        throw new LogicException('Not running in FrankenPHP.');
    }
}
