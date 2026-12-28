<?php

// Une personne, dans son propre processus. Annonce sa connexion PostgreSQL, puis, pour chaque commande reçue,
// écrit « accepté » ou la classe de l'erreur.

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__, 2).'/bootstrap.php';

Clock::set(new MockClock('2027-05-10 12:00'));
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

echo $container->get(Connection::class)->fetchOne('SELECT pg_backend_pid()'), "\n";

while (false !== $line = fgets(\STDIN)) {
    try {
        $container->get('command.bus')->dispatch(unserialize(base64_decode($line)));
        echo "accepté\n";
    } catch (Throwable $error) {
        fwrite(\STDERR, $error->getMessage()."\n");
        echo $error::class, "\n";
    }
}
