<?php

namespace App\Tests\Infrastructure;

use App\Domain\Refusal\Refusal;
use App\Infrastructure\RefusalMessages;
use PHPUnit\Framework\TestCase;

final class RefusalMessagesTest extends TestCase
{
    /**
     * Un refus ajouté au métier ou aux cas d'usage sans message fait échouer ce test.
     */
    public function testEveryRefusalHasItsOwnMessage(): void
    {
        $messages = [];
        foreach (['Domain', 'Application'] as $layer) {
            $files = glob(\dirname(__DIR__, 2).'/src/'.$layer.'/Refusal/*.php') ?: [];
            self::assertNotEmpty($files, $layer);

            foreach ($files as $file) {
                $class = 'App\\'.$layer.'\\Refusal\\'.basename($file, '.php');
                self::assertTrue(class_exists($class), $class);
                $reflection = new \ReflectionClass($class);
                if ($reflection->isAbstract()) {
                    continue;
                }

                $refusal = $reflection->newInstance();
                self::assertInstanceOf(Refusal::class, $refusal);
                $messages[$class] = RefusalMessages::for($refusal);
            }
        }

        self::assertGreaterThanOrEqual(7, \count($messages));
        self::assertNotContains('', $messages);
        self::assertSame($messages, array_unique($messages));
    }

    public function testSomethingElseIsNotTurnedIntoAMessage(): void
    {
        $bug = new \RuntimeException('une vraie panne');

        $this->expectExceptionObject($bug);

        RefusalMessages::for($bug);
    }
}
