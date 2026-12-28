<?php

namespace App\Tests\Infrastructure\Web;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

abstract class ExpenseWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    /** Ce qu'un navigateur envoie depuis le site lui-même, avec le jeton CSRF sans état. */
    protected const SAME_SITE = ['HTTP_ORIGIN' => 'http://localhost'];

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        // 14 h 32 à Paris.
        self::mockTime('2027-05-10 12:32:07 UTC');
        $this->client = self::createClient();
    }

    /**
     * Comme une personne : ouvre la page, remplit, envoie.
     */
    protected function add(string $amount = '12,50', string $day = '2027-03-12', string $category = 'courses', string $label = 'Pain'): void
    {
        $this->client->request('GET', '/depenses/ajouter');
        $this->client->submitForm('Ajouter', self::fields($amount, $day, $category, $label));
    }

    /**
     * @return array<string, string>
     */
    protected static function fields(string $amount, string $day, string $category, string $label): array
    {
        return [
            'expense[amount]' => $amount,
            'expense[day]' => $day,
            'expense[category]' => $category,
            'expense[label]' => $label,
        ];
    }

    /**
     * Le texte de la page, les espaces insécables des montants remplacés.
     */
    protected function page(): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $this->client->getCrawler()->filter('main')->text());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function expenses(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT id, day, category, cents, label, version FROM expense ORDER BY id');
    }
}
