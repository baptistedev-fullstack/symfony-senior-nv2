<?php

namespace App\Tests\Infrastructure\Web;

use App\Infrastructure\Web\HostPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * Un site malveillant peut faire pointer son nom vers 127.0.0.1 : son Origin est alors identique à l'hôte demandé,
 * et la protection CSRF ne voit rien. Seul le contrôle de l'hôte l'arrête.
 */
final class TrustedHostsTest extends ExpenseWebTestCase
{
    #[TestWith(['pirate.example'])]
    #[TestWith(['pirate.example:8080'])]
    #[TestWith(['localhost.pirate.example'])]
    #[TestWith(['127.0.0.1.pirate.example'])]
    public function testAnotherHostNeitherReadsNorWrites(string $host): void
    {
        $this->client->request('GET', '/depenses/2027-03', server: ['HTTP_HOST' => $host]);
        self::assertResponseStatusCodeSame(400);

        $expense = ['amount' => '12,50', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', 'id' => Uuid::v7()->toString(), '_token' => 'csrf-token'];
        $this->client->request('POST', '/depenses/ajouter', ['expense' => $expense], server: ['HTTP_HOST' => $host, 'HTTP_ORIGIN' => 'http://'.$host]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame([], self::expenses());
    }

    #[TestWith(['localhost'])]
    #[TestWith(['localhost:8000'])]
    #[TestWith(['127.0.0.1:8000'])]
    public function testTheLocalHostsAreAccepted(string $host): void
    {
        $this->client->request('GET', '/depenses/2027-03', server: ['HTTP_HOST' => $host]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'un nom' => ['https://depenses.example', '^depenses\.example$'];
        yield 'majuscules, port et chemin' => ['https://Depenses.Example:8443/ici', '^depenses\.example$'];
        yield 'IPv6' => ['http://[::1]:8080', '^\[\:\:1\]$'];
    }

    #[DataProvider('addresses')]
    public function testThePatternIsAnchoredAndEscaped(string $address, string $pattern): void
    {
        self::assertSame($pattern, new HostPattern()->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => $address));
    }

    /**
     * Un motif vide accepterait tous les hôtes.
     */
    public function testAnAddressWithoutAHostStopsTheApplication(): void
    {
        $this->expectException(RuntimeException::class);

        new HostPattern()->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => 'http://');
    }
}
