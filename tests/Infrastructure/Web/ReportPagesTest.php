<?php

namespace App\Tests\Infrastructure\Web;

use App\Domain\Category;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use PHPUnit\Framework\Attributes\DataProvider;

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

    /**
     * @return iterable<string, array{string, string}> le mois de la saisie tardive, et ce qu'il rend provisoire
     */
    public static function lateSides(): iterable
    {
        yield 'le mois lui-même' => ['2027-03-11', 'Total 10,00 €'];
        yield 'le mois précédent' => ['2027-02-11', 'Total 10,00 €'];
    }

    #[DataProvider('lateSides')]
    public function testALateReportNeverSaysItIsUpToDate(string $lateDay, string $total): void
    {
        self::record('2027-02-10', 700);
        self::record('2027-03-10', 1000);
        self::drain();
        self::record($lateDay, 500);

        $this->client->request('GET', '/rapports/2027-03');

        $page = $this->page();
        self::assertStringContainsString($total, $page);
        self::assertStringContainsString('calculé à 14:32:07', $page);
        self::assertStringNotContainsString('à jour', $page);
        // L'avis se lit avant les chiffres qu'il rend provisoires.
        self::assertLessThan(strpos($page, 'Catégorie'), strpos($page, self::LATE));
    }

    /**
     * Le jour est celui de Paris : à ces heures, celui d'UTC dirait le contraire.
     *
     * @return iterable<string, array{string, string, string}> l'instant du calcul, celui de la lecture, le texte attendu
     */
    public static function days(): iterable
    {
        yield 'la veille à Paris, le même jour en UTC' => ['2027-05-10 12:32:07', '2027-05-10 22:30:00', 'à jour le 10 mai 2027 à 14:32:07'];
        yield 'le même jour à Paris, la veille en UTC' => ['2027-05-10 22:30:00', '2027-05-11 08:00:00', 'à jour à 00:30:00'];
    }

    #[DataProvider('days')]
    public function testAComputationFromAnotherDayCarriesItsDate(string $computed, string $read, string $expected): void
    {
        self::mockTime($computed.' UTC');
        self::record('2027-03-10', 1000);
        self::drain();
        self::mockTime($read.' UTC');

        $this->client->request('GET', '/rapports/2027-03');

        self::assertStringContainsString($expected, $this->page());

        // En retard, la date reste.
        self::record('2027-03-11', 500);
        $this->client->request('GET', '/rapports/2027-03');
        self::assertStringContainsString(str_replace('à jour', 'calculé', $expected), $this->page());
    }

    public function testAMonthBeginningWithAVowelIsElided(): void
    {
        foreach (['04' => 'd’avril', '08' => 'd’août', '10' => 'd’octobre', '03' => 'de mars'] as $month => $of) {
            $this->client->request('GET', '/depenses/2027-'.$month);
            self::assertStringContainsString('Dépenses '.$of.' 2027', $this->page());
            self::assertPageTitleSame('Dépenses '.$of.' 2027');
            self::assertStringContainsString('Rapport '.$of.' 2027', $this->page());
            $this->client->request('GET', '/rapports/2027-'.$month);
            self::assertStringContainsString('Dépenses '.$of.' 2027', $this->page());
            self::assertPageTitleSame('Rapport '.$of.' 2027');
        }

        $id = self::record('2027-04-12', 1000);
        foreach (['corriger', 'supprimer'] as $action) {
            $this->client->request('GET', '/depense/'.$id.'/'.$action);
            self::assertStringContainsString('Retour aux dépenses d’avril 2027', $this->page());
        }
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
