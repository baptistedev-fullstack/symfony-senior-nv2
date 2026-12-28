<?php

namespace App\Tests\Infrastructure\Web;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Derrière un proxy déclaré, c'est toujours l'en-tête Host qui compte. Une page piégée peut poser X-Forwarded-Host, et
 * joindre le port publié sans passer par le proxy : Docker lui donne alors la même adresse que lui.
 */
final class DeclaredProxyTest extends ExpenseWebTestCase
{
    private const HTTPS = ['HTTP_X_FORWARDED_PROTO' => 'https'];

    protected function setUp(): void
    {
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = '127.0.0.1';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SYMFONY_TRUSTED_PROXIES']);
        parent::tearDown();
        // Symfony garde ce réglage d'un noyau à l'autre.
        Request::setTrustedProxies([], 0);
    }

    public function testAForeignHostCannotHideBehindXForwardedHost(): void
    {
        $server = self::HTTPS + ['HTTP_HOST' => 'pirate.example', 'HTTP_X_FORWARDED_HOST' => 'localhost'];

        $this->send($server + ['HTTP_ORIGIN' => 'https://pirate.example', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame([400, []], [$this->client->getResponse()->getStatusCode(), self::expenses()]);

        $this->client->request('GET', '/depenses/2027-03', server: $server);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAForeignXForwardedHostIsIgnored(): void
    {
        // La barre finale en trop : Symfony redirige vers une adresse complète, avec l'hôte qu'il croit être le sien.
        $this->client->request('GET', '/depenses/2027-03/', server: self::HTTPS + ['HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_HOST' => 'pirate.example']);

        self::assertResponseRedirects('https://localhost/depenses/2027-03');
    }

    public function testAFormSentInHttpsIsAccepted(): void
    {
        $this->send(self::HTTPS + ['HTTP_HOST' => 'localhost', 'HTTP_ORIGIN' => 'https://localhost']);

        self::assertResponseStatusCodeSame(303);
        self::assertCount(1, self::expenses());
    }

    /**
     * @param array<string, string> $server
     */
    private function send(array $server): void
    {
        $expense = ['amount' => '12,50', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', 'id' => Uuid::v7()->toString(), '_token' => 'csrf-token'];

        $this->client->request('POST', '/depenses/ajouter', ['expense' => $expense], server: $server);
    }
}
