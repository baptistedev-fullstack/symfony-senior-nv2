<?php

namespace App\Tests\Infrastructure\Web;

use App\Domain\Category;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;

final class ReportPagesTest extends ExpenseWebTestCase
{
    use DrainsQueue;
    use ExpenseActions;

    private const LATE = '⟳ Une saisie récente n’est pas encore comptée. Rechargez la page.';

    public function testTheListShowsTheExpenseBeforeTheReportCountsIt(): void
    {
        $this->add('12,50');

        $this->client->request('GET', '/depenses/2027-03');
        self::assertStringContainsString('12,50 €', $this->page());
        $this->client->request('GET', '/rapports/2027-03');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Rapport en préparation.', $this->page());
        // Pas de zéro à la place de ce qui n'est pas encore compté.
        self::assertStringNotContainsString('€', $this->page());

        self::drain();
        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString('Mars 2027', $this->page());
        self::assertStringContainsString('à jour à 14:32:07', $this->page());
        self::assertStringContainsString('Total 12,50 €', $this->page());
        self::assertStringNotContainsString(self::LATE, $this->page());
    }

    public function testTheChangeCarriesItsSign(): void
    {
        self::record('2027-02-10', 37430);
        self::record('2027-02-10', 9800, Category::Transport);
        self::record('2027-02-10', 500, Category::Health);
        self::record('2027-03-10', 41250);
        self::record('2027-03-10', 8600, Category::Transport);
        self::record('2027-03-10', 500, Category::Health);
        self::drain();

        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString('par rapport à février', $this->page());
        self::assertStringContainsString('Courses 412,50 € +38,20 €', $this->page());
        self::assertStringContainsString('Transport 86,00 € -12,00 €', $this->page());
        self::assertStringContainsString('Santé 5,00 € ±0,00 €', $this->page());
        self::assertStringContainsString('Total 503,50 € +26,20 €', $this->page());
        self::assertStringNotContainsString('Logement', $this->page(), 'Rien ce mois-ci ni le précédent.');
    }

    public function testNothingToCompareIsNotShownAsZero(): void
    {
        self::record('2027-03-10', 1000);
        self::drain();

        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString('Courses 10,00 €', $this->page());
        self::assertStringNotContainsString('par rapport à', $this->page());
        self::assertStringNotContainsString('±', $this->page());
        self::assertStringNotContainsString('0,00 €', str_replace('10,00 €', '', $this->page()));
    }

    public function testALateMonthIsAnnounced(): void
    {
        self::record('2027-03-10', 1000);
        self::drain();
        self::record('2027-03-11', 500);

        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString('Total 10,00 €', $this->page());
        self::assertStringContainsString(self::LATE, $this->page());
        // Le mois suivant compare avec mars : son écart est provisoire.
        $this->client->request('GET', '/rapports/2027-04');
        self::assertSelectorTextSame('.late', self::LATE);
    }

    public function testAMonthWithoutExpenseIsAtZero(): void
    {
        $this->client->request('GET', '/rapports/2027-03');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucune dépense ce mois-ci.', $this->page());
        self::assertStringContainsString('Total 0,00 €', $this->page());
        self::assertStringNotContainsString('à jour à', $this->page());

        // Vidé, il garde son écart avec le mois précédent.
        $id = self::record('2027-03-10', 1000);
        self::record('2027-02-10', 700);
        self::remove($id, 1);
        self::drain();
        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString('Aucune dépense ce mois-ci.', $this->page());
        self::assertStringContainsString('Courses 0,00 € -7,00 €', $this->page());
    }

    public function testTheYearShowsTwelveMonths(): void
    {
        self::record('2027-01-10', 1000);
        self::record('2027-02-10', 700);
        self::drain();
        self::record('2027-02-11', 50);
        self::record('2027-03-10', 900);

        $this->client->request('GET', '/annees/2027');

        self::assertSelectorCount(12, 'tbody tr');
        self::assertStringContainsString('Janvier 10,00 €', $this->page());
        self::assertStringContainsString('Février 7,00 € ⟳ pas à jour', $this->page());
        self::assertStringContainsString('Mars en préparation', $this->page());
        self::assertStringContainsString('Avril 0,00 €', $this->page());
        self::assertStringContainsString(self::LATE, $this->page());

        $this->client->clickLink('Janvier');
        self::assertRouteSame('app_report');
        $this->client->clickLink('Année 2027');
        self::assertRouteSame('app_year');
    }
}
