<?php

namespace App\Tests\Support;

/**
 * Trois vrais serveurs « php -S » sur 127.0.0.1, un par source, démarrés et arrêtés par le test.
 * Les adresses sont passées aux sources par leurs variables d'environnement (…_BASE_URI).
 */
final class FakeSourceServers
{
    private const array ENV = [
        'open-meteo' => 'OPEN_METEO_BASE_URI',
        'met-norway' => 'METNO_BASE_URI',
        'wttr' => 'WTTR_BASE_URI',
    ];

    /** @var list<resource> */
    private array $processes = [];

    /** @var array<string, string|false|null> */
    private array $previousEnv = [];

    /** @var list<string> */
    private array $counters = [];

    /**
     * @param array{open-meteo: string, met-norway: string, wttr: string} $modes le comportement de chaque source
     */
    public function start(array $modes): void
    {
        foreach (self::ENV as $source => $variable) {
            $port = self::freePort();
            $counter = tempnam(sys_get_temp_dir(), 'fake-source-');
            $this->counters[] = $counter;
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fake-source-router.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['PHP_CLI_SERVER_WORKERS' => '4', 'FAKE_SOURCE' => $source, 'FAKE_MODE' => $modes[$source], 'FAKE_COUNTER' => $counter, 'PATH' => (string) getenv('PATH')],
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Le serveur local ne démarre pas.');
            }
            $this->processes[] = $process;
            self::waitUntilListening($port);

            $this->previousEnv[$variable] = $_SERVER[$variable] ?? null;
            $_SERVER[$variable] = $_ENV[$variable] = 'http://127.0.0.1:'.$port;
            putenv($variable.'=http://127.0.0.1:'.$port);
        }
    }

    public function stop(): void
    {
        foreach ($this->processes as $process) {
            // « php -S » avec des workers : on termine le processus et ses enfants.
            $status = proc_get_status($process);
            if ($status['running']) {
                exec('pkill -TERM -P '.(int) $status['pid'].' 2>/dev/null');
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }
        $this->processes = [];

        foreach ($this->previousEnv as $variable => $value) {
            if (null === $value) {
                unset($_SERVER[$variable], $_ENV[$variable]);
                putenv($variable);
            } else {
                $_SERVER[$variable] = $_ENV[$variable] = $value;
                putenv($variable.'='.$value);
            }
        }
        $this->previousEnv = [];

        foreach ($this->counters as $counter) {
            @unlink($counter);
        }
        $this->counters = [];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (false === $socket) {
            throw new \RuntimeException('Aucun port libre : '.$error);
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private static function waitUntilListening(int $port): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if (false !== $connection) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }

        throw new \RuntimeException('Le serveur local n\'écoute pas sur le port '.$port);
    }
}
