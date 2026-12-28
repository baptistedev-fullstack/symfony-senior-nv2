<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Pour un KernelTestCase : traite les messages en attente avec la vraie commande du worker, dans le processus du test.
 */
trait DrainsQueue
{
    private static function drain(): void
    {
        $worker = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('messenger:consume'));

        self::assertSame(0, $worker->execute(['receivers' => ['async'], '--stop-when-empty' => true]), $worker->getDisplay());
    }

    /** Avance l'heure des nouvelles tentatives, au lieu de l'attendre. */
    private static function drainRetries(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01' WHERE queue_name = 'default'");
        self::drain();
    }
}
