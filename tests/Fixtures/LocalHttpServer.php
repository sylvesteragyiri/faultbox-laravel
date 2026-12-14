<?php

namespace Faultbox\Laravel\Tests\Fixtures;

/**
 * PHP's built-in web server on a free local port, for tests that need real
 * sockets: timeouts, refused connections and redirects. See http-server.php
 * for the routes. It answers one request at a time.
 */
final class LocalHttpServer
{
    /** @var resource */
    private $process;

    public readonly string $url;

    public readonly string $host;

    public function __construct()
    {
        $this->host = '127.0.0.1:' . self::freePort();
        $this->url = 'http://' . $this->host;
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $process = proc_open([PHP_BINARY, '-S', $this->host, __DIR__ . '/http-server.php'], [1 => $null, 2 => $null], $pipes);
        if ($process === false) {
            throw new \RuntimeException('The local HTTP server did not start.');
        }
        $this->process = $process;
        for ($deadline = microtime(true) + 10; microtime(true) < $deadline; usleep(20_000)) {
            if ($socket = @stream_socket_client('tcp://' . $this->host, timeout: 1)) {
                fclose($socket);

                return;
            }
        }
        $this->stop();

        throw new \RuntimeException('The local HTTP server did not answer.');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    /** A local address nothing listens on. */
    public static function closedHost(): string
    {
        return '127.0.0.1:' . self::freePort();
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
