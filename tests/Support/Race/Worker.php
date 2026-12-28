<?php

namespace App\Tests\Support\Race;

use Symfony\Component\Process\Process;

/**
 * Un vrai worker, dans son propre processus. Il traite un seul message, puis s'arrête.
 */
final readonly class Worker
{
    private Process $process;

    public function __construct(public string $name)
    {
        $this->process = new Process(
            [\PHP_BINARY, \dirname(__DIR__, 3).'/bin/console', 'messenger:consume', 'async', '--limit=1', '--time-limit=30', '-vv'],
            env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name],
            timeout: 60,
        );
        $this->process->start();
    }

    public function finish(): bool
    {
        return 0 === $this->process->wait();
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function errors(): string
    {
        return $this->process->getOutput().$this->process->getErrorOutput();
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
