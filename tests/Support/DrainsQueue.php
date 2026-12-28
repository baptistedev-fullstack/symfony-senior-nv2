<?php

namespace App\Tests\Support;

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
}
