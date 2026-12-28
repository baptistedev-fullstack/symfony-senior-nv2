<?php

namespace App\Tests\Support\Race;

use App\Application\Command\Command;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Pilote un processus dispatch-commands.php : une commande envoyée, une réponse lue.
 */
final class Person
{
    private readonly Process $process;
    private readonly InputStream $commands;
    private string $output = '';

    /**
     * @param string $name celui de sa connexion, tel que PostgreSQL le montre
     */
    public function __construct(public readonly string $name, string $lockTimeout)
    {
        $this->commands = new InputStream();
        $this->process = new Process(
            [\PHP_BINARY, __DIR__.'/dispatch-commands.php'],
            env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name, 'PGOPTIONS' => '-c lock_timeout='.$lockTimeout],
            input: $this->commands,
            timeout: 60,
        );
        $this->process->start();
    }

    public function send(Command $command): void
    {
        $this->commands->write(base64_encode(serialize($command))."\n");
    }

    public function answer(): string
    {
        $deadline = microtime(true) + 30;
        do {
            $running = $this->process->isRunning();
            $this->output .= $this->process->getIncrementalOutput();
            if (str_contains($this->output, "\n")) {
                [$answer, $this->output] = explode("\n", $this->output, 2);

                return $answer;
            }
            usleep(1_000);
        } while ($running && microtime(true) < $deadline);

        throw new \RuntimeException('Aucune réponse. '.$this->errors());
    }

    /**
     * À appeler en attendant : c'est aussi ce qui fait partir la commande vers le processus.
     */
    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function errors(): string
    {
        return $this->process->getErrorOutput();
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
