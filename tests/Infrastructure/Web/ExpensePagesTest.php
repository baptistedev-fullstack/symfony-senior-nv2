<?php

namespace App\Tests\Infrastructure\Web;

use App\Application\Query\ViewExpense;
use App\Domain\Category;
use App\Domain\Refusal\InvalidAmount;
use App\Infrastructure\ReadModel\ViewExpenseHandler;
use App\Infrastructure\RefusalMessages;
use App\Tests\Support\ExpenseActions;
use Doctrine\DBAL\Connection;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

final class ExpensePagesTest extends ExpenseWebTestCase
{
    use ExpenseActions;

    private const UNKNOWN_ID = '01943f2e-7c00-7000-8000-000000000001';
    private const REFUSED = 'Demande refusée : renvoyez le formulaire.';

    public function testHomeGoesToTheCurrentMonthInParis(): void
    {
        // Déjà le 1er juin à Paris.
        self::mockTime('2027-05-31 22:30:00 UTC');

        $this->client->request('GET', '/');

        self::assertResponseRedirects('/depenses/2027-06');
        $this->client->request('GET', '/depenses/ajouter');
        self::assertSelectorExists('input#expense_day[value="2027-06-01"]');
    }

    public function testAddThenCorrectThenRemove(): void
    {
        $this->add('1 234,5', '2027-03-12', 'logement', 'Loyer');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/depenses/2027-03');
        $this->client->followRedirect();
        self::assertStringContainsString('Dépenses de mars 2027', $this->page());
        self::assertStringContainsString('12 mars 2027', $this->page());
        self::assertStringContainsString('Logement', $this->page());
        self::assertStringContainsString('Loyer', $this->page());
        self::assertStringContainsString('1 234,50 €', $this->page());

        $this->client->clickLink('Corriger');
        self::assertSelectorExists('input#expense_amount[value="1234,50"]');
        self::assertSelectorExists('input#expense_day[value="2027-03-12"]');
        self::assertSelectorExists('select#expense_category option[value="logement"][selected]');
        self::assertSelectorExists('input[name="expense[version]"][value="1"]');
        $this->client->submitForm('Enregistrer la correction', self::fields('12.50', '2027-04-02', 'transport', 'Bus'));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/depenses/2027-04');
        $this->client->followRedirect();
        self::assertStringContainsString('12,50 €', $this->page());
        self::assertSame(2, self::expenses()[0]['version']);

        $this->client->clickLink('Supprimer');
        self::assertStringContainsString('Bus', $this->page());
        self::assertStringContainsString('12,50 €', $this->page());
        self::assertCount(1, self::expenses(), 'La confirmation ne supprime rien.');
        $this->client->submitForm('Supprimer définitivement');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/depenses/2027-04');
        $this->client->followRedirect();
        self::assertStringContainsString('Aucune dépense ce mois-ci.', $this->page());
        self::assertSame([], self::expenses());
    }

    public function testSendingTheSameFormTwiceKeepsOneExpense(): void
    {
        $this->client->request('GET', '/depenses/ajouter');
        $form = $this->client->getCrawler()->selectButton('Ajouter')->form(self::fields('12,50', '2027-03-12', 'courses', 'Pain'));

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseHeaderSame('Location', '/depenses/2027-03');
        self::assertCount(1, self::expenses());
    }

    public function testTheSameInputWithSpacesAroundTheLabelIsTheSameExpense(): void
    {
        $this->client->request('GET', '/depenses/ajouter');
        $form = $this->client->getCrawler()->selectButton('Ajouter')->form(self::fields('12,50', '2027-03-12', 'courses', '  Pain  '));
        $this->client->submit($form);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertCount(1, self::expenses());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function changedFields(): iterable
    {
        yield 'montant' => ['amount', '13,00'];
        yield 'date' => ['day', '2027-03-13'];
        yield 'catégorie' => ['category', 'loisirs'];
        yield 'libellé' => ['label', ' Brioche '];
    }

    /**
     * Un retour en arrière puis une autre saisie : le formulaire porte encore l'identifiant déjà enregistré.
     */
    #[DataProvider('changedFields')]
    public function testADifferentInputFromAUsedFormIsNeverLost(string $field, string $typed): void
    {
        $this->client->request('GET', '/depenses/ajouter');
        $form = $this->client->getCrawler()->selectButton('Ajouter')->form(self::fields('12,50', '2027-03-12', 'courses', 'Pain'));
        $usedId = $form->getPhpValues()['expense']['id'];
        $this->client->submit($form);
        $form['expense['.$field.']'] = $typed;

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, substr_count($this->page(), 'Ce formulaire a déjà servi'));
        $kept = $this->client->getCrawler()->selectButton('Ajouter')->form();
        self::assertSame($typed, $kept->getPhpValues()['expense'][$field]);
        self::assertNotSame($usedId, $kept->getPhpValues()['expense']['id']);
        self::assertSelectorExists('a[href="/depense/'.$usedId.'/corriger"]');
        self::assertCount(1, self::expenses());

        $this->client->submit($kept);

        self::assertResponseStatusCodeSame(303);
        self::assertCount(2, self::expenses());
    }

    /**
     * La dépense supprimée entre le refus et sa relecture : un handler qui ne la trouve plus prend la place du vrai.
     */
    public function testAUsedFormWhoseExpenseIsGoneKeepsTheInputWithoutALink(): void
    {
        $id = self::record('2027-03-12', 1250);
        self::getContainer()->set(ViewExpenseHandler::class, new class {
            public function __invoke(ViewExpense $query): null
            {
                return null;
            }
        });
        $expense = ['amount' => '12,50', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Achat', 'id' => $id, '_token' => 'csrf-token'];

        $this->client->request('POST', '/depenses/ajouter', ['expense' => $expense], server: self::SAME_SITE);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Ce formulaire a déjà servi', $this->page());
        self::assertSelectorExists('input#expense_label[value="Achat"]');
        self::assertSelectorNotExists('a[href*="/depense/"]');
    }

    public function testACorrectionFromAnOldTabIs409(): void
    {
        $id = self::record('2027-03-12', 1250);
        $this->client->request('GET', '/depense/'.$id.'/corriger');
        $form = $this->client->getCrawler()->selectButton('Enregistrer la correction')->form(self::fields('99,00', '2027-03-14', 'loisirs', 'Ma saisie'));
        self::correct($id, 1, '2027-03-13', 700);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, substr_count($this->page(), 'modifiée entre-temps'), 'Dit une seule fois.');
        self::assertSelectorExists('input#expense_amount[value="99,00"]');
        self::assertSelectorExists('input#expense_label[value="Ma saisie"]');
        self::assertSelectorExists('select#expense_category option[value="loisirs"][selected]');
        self::assertSame(700, self::expenses()[0]['cents']);
        // Le retour mène au mois de la dépense, pas au mois courant.
        self::assertSelectorExists('a[href="/depenses/2027-03"]');

        $this->client->clickLink('Voir la version actuelle');
        self::assertSelectorExists('input#expense_amount[value="7,00"]');
        self::assertSelectorExists('input[name="expense[version]"][value="2"]');
    }

    /**
     * Un double clic : la correction est enregistrée, et le navigateur montre d'ordinaire la seconde réponse.
     */
    public function testTheSameCorrectionSentTwiceIsRecordedOnceThen409(): void
    {
        $id = self::record('2027-03-12', 1250);
        $this->client->request('GET', '/depense/'.$id.'/corriger');
        $form = $this->client->getCrawler()->selectButton('Enregistrer la correction')->form(['expense[amount]' => '20,00']);

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Cette dépense a été modifiée entre-temps, par exemple dans un autre onglet ou par un double clic. Voyez la version actuelle avant de recommencer.', $this->page());
        self::assertSelectorExists('a[href="/depense/'.$id.'/corriger"]');
        self::assertSame(2000, self::expenses()[0]['cents']);
        self::assertSame(2, self::expenses()[0]['version'], 'Une seule modification.');
    }

    public function testARemovalFromAnOldTabIs409(): void
    {
        $id = self::record('2027-03-12', 1250);
        $this->client->request('GET', '/depense/'.$id.'/supprimer');
        $form = $this->client->getCrawler()->selectButton('Supprimer définitivement')->form();
        self::correct($id, 1, '2027-03-13', 700);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('modifiée entre-temps', $this->page());
        self::assertSelectorNotExists('button');
        self::assertCount(1, self::expenses());
        $this->client->clickLink('Voir la version actuelle');
        self::assertStringContainsString('7,00 €', $this->page());
        self::assertSelectorExists('input[name="version"][value="2"]');
    }

    public function testRemovingAnExpenseAlreadyRemovedIs404(): void
    {
        $id = self::record('2027-03-12', 1250);
        $this->client->request('GET', '/depense/'.$id.'/supprimer');
        $form = $this->client->getCrawler()->selectButton('Supprimer définitivement')->form();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(404);
    }

    public function testCorrectingARemovedExpenseIs404(): void
    {
        $id = self::record('2027-03-12', 1250);
        $this->client->request('GET', '/depense/'.$id.'/corriger');
        $form = $this->client->getCrawler()->selectButton('Enregistrer la correction')->form();
        self::remove($id, 1);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string}> le champ changé, et le message attendu à côté de lui
     */
    public static function refusedFields(): iterable
    {
        $amount = RefusalMessages::for(new InvalidAmount());
        yield 'zéro' => ['amount', '0', $amount];
        yield 'plus de 100 000 €' => ['amount', '100000,01', $amount];
        yield 'un million' => ['amount', '1000000', $amount];
        yield 'négatif' => ['amount', '-3', $amount];
        yield 'illisible' => ['amount', '1,234.50', $amount];
        yield 'trois décimales' => ['amount', '12,345', $amount];
        yield 'montant avec un octet nul' => ['amount', "12\x003", $amount];
        yield 'montant en UTF-8 invalide' => ['amount', "12\xFF", $amount];
        yield 'montant absent' => ['amount', '', 'Indiquez le montant.'];
        yield 'demain' => ['day', '2027-05-11', 'La date ne peut pas être dans le futur.'];
        yield 'plus de dix ans' => ['day', '2017-05-09', 'plus de dix ans'];
        yield 'année zéro' => ['day', '0000-01-01', 'Date invalide.'];
        yield '30 février' => ['day', '2027-02-30', 'Date invalide.'];
        yield 'année à cinq chiffres' => ['day', '10000-01-01', 'Date invalide.'];
        yield 'date avec un octet nul' => ['day', "2027-03-12\x00", 'Date invalide.'];
        yield 'date en UTF-8 invalide' => ['day', "\xFF", 'Date invalide.'];
        yield 'date absente' => ['day', '', 'Indiquez la date.'];
        yield 'libellé absent' => ['label', '', 'Indiquez le libellé.'];
        yield 'libellé blanc' => ['label', '   ', 'Le libellé doit compter de 1 à 120 caractères'];
        yield 'libellé trop long' => ['label', str_repeat('a', 121), 'Le libellé doit compter de 1 à 120 caractères'];
        yield 'libellé avec un octet nul' => ['label', "Pa\x00in", 'Le libellé doit compter de 1 à 120 caractères'];
        yield 'libellé en UTF-8 invalide' => ['label', "Pain \xFF", 'Le libellé doit compter de 1 à 120 caractères'];
        yield 'libellé à sens inversé' => ['label', "\u{202E}Pain", 'Le libellé doit compter de 1 à 120 caractères'];
    }

    #[DataProvider('refusedFields')]
    public function testARefusedFieldIsExplainedNextToIt(string $field, string $typed, string $message): void
    {
        $values = ['amount' => '12,50', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', 'id' => Uuid::v7()->toString(), '_token' => 'csrf-token'];
        $values[$field] = $typed;

        $this->client->request('POST', '/depenses/ajouter', ['expense' => $values], server: self::SAME_SITE);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#expense_'.$field.'[aria-describedby*="expense_'.$field.'_error1"]');
        self::assertSelectorTextContains('#expense_'.$field.'_error1', $message);
        self::assertSame([], self::expenses());
    }

    public function testARefusalKeepsWhatWasTyped(): void
    {
        $this->add('12,345', '2027-05-11', 'sante', '  Pharmacie ');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input#expense_amount[value="12,345"]');
        self::assertSelectorExists('input#expense_day[value="2027-05-11"]');
        self::assertSelectorExists('select#expense_category option[value="sante"][selected]');
        self::assertSelectorExists('input#expense_label[value="  Pharmacie "]');

        // Un refus du métier, une fois la saisie lisible.
        $this->client->submitForm('Ajouter', ['expense[amount]' => '12']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input#expense_day[value="2027-05-11"]');
        self::assertSelectorExists('input#expense_label[value="  Pharmacie "]');
    }

    /**
     * Ce qu'aucun navigateur n'envoie : l'adresse ou la saisie modifiée à la main.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function tamperedForms(): iterable
    {
        $good = ['amount' => '12,50', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', 'id' => '01943f2e-7c00-7000-8000-000000000001', '_token' => 'csrf-token'];

        yield 'catégorie inconnue' => [['expense' => ['category' => 'vacances'] + $good]];
        yield 'catégorie avec un octet nul' => [['expense' => ['category' => "courses\x00"] + $good]];
        yield 'identifiant non UUID' => [['expense' => ['id' => 'abc'] + $good]];
        yield 'identifiant avec un octet nul' => [['expense' => ['id' => "01943f2e\x00"] + $good]];
        yield 'identifiant en UTF-8 invalide' => [['expense' => ['id' => "\xFF"] + $good]];
        yield 'UUID d’une autre version' => [['expense' => ['id' => '01943f2e-7c00-4000-8000-000000000001'] + $good]];
        foreach (array_keys($good) as $field) {
            yield $field.' en tableau' => [['expense' => [$field => ['x']] + $good]];
            yield $field.' absent' => [['expense' => array_diff_key($good, [$field => 0])]];
        }
        yield 'champ en trop' => [['expense' => ['autre' => 'x'] + $good]];
        yield 'formulaire en texte' => [['expense' => 'x']];
        yield 'jeton en UTF-8 invalide' => [['expense' => ['_token' => "\xFF"] + $good]];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('tamperedForms')]
    public function testATamperedFormIs422AndRecordsNothing(array $data): void
    {
        $this->client->request('POST', '/depenses/ajouter', $data, server: self::SAME_SITE);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::expenses());
    }

    /**
     * @return iterable<string, array{string|list<string>|null}>
     */
    public static function badVersions(): iterable
    {
        yield 'absente' => [null];
        yield 'vide' => [''];
        yield 'pas un nombre' => ['abc'];
        yield 'négative' => ['-1'];
        yield 'trop grande' => ['99999999999999999999'];
        yield 'en tableau' => [['1']];
        yield 'octet nul' => ["1\x002"];
        yield 'UTF-8 invalide' => ["\xFF"];
    }

    /**
     * @param string|list<string>|null $version
     */
    #[DataProvider('badVersions')]
    public function testABadVersionChangesNothing(string|array|null $version): void
    {
        $id = self::record('2027-03-12', 1250);
        $sent = null === $version ? [] : ['version' => $version];
        $correction = ['amount' => '99', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', '_token' => 'csrf-token'];

        $this->client->request('POST', '/depense/'.$id.'/corriger', ['expense' => $correction + $sent], server: self::SAME_SITE);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('La page est périmée', $this->page());

        $this->client->request('POST', '/depense/'.$id.'/supprimer', ['_token' => 'csrf-token'] + $sent, server: self::SAME_SITE);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('La page est périmée', $this->page());

        self::assertSame([1250, 1], [self::expenses()[0]['cents'], self::expenses()[0]['version']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badAddresses(): iterable
    {
        foreach (['depenses', 'rapports'] as $page) {
            yield $page.', mois 13' => ['/'.$page.'/2027-13'];
            yield $page.', des lettres' => ['/'.$page.'/abc'];
            yield $page.', année zéro' => ['/'.$page.'/0000-01'];
            yield $page.', année à cinq chiffres' => ['/'.$page.'/10000-01'];
            yield $page.', octet nul' => ['/'.$page.'/2027-03%00'];
            yield $page.', UTF-8 invalide' => ['/'.$page.'/%FF'];
            yield $page.', saut de ligne' => ['/'.$page.'/2027-03%0A'];
        }
        yield 'année 0' => ['/annees/0'];
        yield 'année 10000' => ['/annees/10000'];
        yield 'année en lettres' => ['/annees/abc'];
        yield 'année avec un octet nul' => ['/annees/2027%00'];
        foreach (['corriger', 'supprimer'] as $action) {
            yield $action.', pas un UUID' => ['/depense/pas-un-uuid/'.$action];
            yield $action.', octet nul' => ['/depense/%00/'.$action];
            yield $action.', UTF-8 invalide' => ['/depense/%FF/'.$action];
            yield $action.', dépense inconnue' => ['/depense/'.self::UNKNOWN_ID.'/'.$action];
        }
    }

    #[DataProvider('badAddresses')]
    public function testABadAddressIs404(string $url): void
    {
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        if (str_starts_with($url, '/depense/')) {
            $this->client->request('POST', $url, ['_token' => 'csrf-token', 'version' => '1'], server: self::SAME_SITE);
            self::assertResponseStatusCodeSame(404);
        }
    }

    /**
     * Les liens vers le mois ou l'année d'à côté s'arrêtent aux bords du calendrier.
     *
     * @return iterable<string, array{string, int}> l'adresse et le nombre de liens attendus vers des voisins
     */
    public static function edgesOfTheCalendar(): iterable
    {
        foreach (['depenses', 'rapports'] as $page) {
            yield $page.', premier mois' => ['/'.$page.'/0001-01', 1];
            yield $page.', dernier mois' => ['/'.$page.'/9999-12', 1];
            yield $page.', un mois ordinaire' => ['/'.$page.'/2027-03', 2];
        }
        yield 'première année' => ['/annees/1', 1];
        yield 'dernière année' => ['/annees/9999', 1];
        yield 'une année ordinaire' => ['/annees/2027', 2];
    }

    #[DataProvider('edgesOfTheCalendar')]
    public function testTheNeighboursStopAtTheEdgesOfTheCalendar(string $url, int $links): void
    {
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount($links, 'nav.neighbours a');
    }

    public function testTheNeighbouringMonthsAndTheReportAreLinked(): void
    {
        $this->client->request('GET', '/depenses/2027-01');

        $this->client->clickLink('décembre 2026');
        self::assertStringContainsString('Dépenses de décembre 2026', $this->page());
        $this->client->clickLink('janvier 2027');
        $this->client->clickLink('Rapport de janvier 2027');
        self::assertRouteSame('app_report');
        $this->client->clickLink('Dépenses de janvier 2027');
        self::assertRouteSame('app_expenses');
    }

    public function testAPostFromAnotherSiteIsRefused(): void
    {
        $id = self::record('2027-03-12', 1250);
        // Les deux en-têtes, comme un navigateur : sans le second, le client de test enverrait l'adresse de ce site.
        $foreign = ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_REFERER' => 'https://evil.example/page'];
        $expense = ['amount' => '99', 'day' => '2027-03-12', 'category' => 'courses', 'label' => 'Pain', '_token' => 'csrf-token'];

        $this->client->request('POST', '/depenses/ajouter', ['expense' => $expense + ['id' => Uuid::v7()->toString()]], server: $foreign);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::REFUSED, $this->page());
        $this->client->request('POST', '/depense/'.$id.'/corriger', ['expense' => $expense + ['version' => '1']], server: $foreign);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::REFUSED, $this->page());
        $this->client->request('POST', '/depense/'.$id.'/supprimer', ['_token' => 'csrf-token', 'version' => '1'], server: $foreign);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::REFUSED, $this->page());

        self::assertCount(1, self::expenses());
        self::assertSame(1250, self::expenses()[0]['cents']);
    }

    public function testPagesOpenNoSessionAndAreNotKept(): void
    {
        $id = self::record('2027-03-12', 1250, Category::Health, 'Pharmacie');

        foreach (['/depenses/2027-03', '/depenses/ajouter', '/depense/'.$id.'/corriger', '/depense/'.$id.'/supprimer', '/rapports/2027-03', '/annees/2027'] as $url) {
            $this->client->request('GET', $url);

            self::assertResponseIsSuccessful();
            self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'), $url);
            self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), 'Ni session ni cookie.');
            self::assertSelectorExists('html[lang="fr"]');
            self::assertSelectorExists('meta[name="robots"][content="noindex"]');
            self::assertSelectorNotExists('script');
            self::assertSelectorNotExists('[href^="http"], [src^="http"]');
        }
    }

    /**
     * La base refuse l'écriture avec un message qui recopie toute la ligne : le montant et le libellé.
     */
    public function testNeitherLabelNorAmountIsLogged(): void
    {
        // Des saisies ordinaires d'abord, acceptée puis refusée.
        $this->add('4321,99', label: 'Cadeau pour Zoé');
        $this->assertNothingPersonalIn($this->log());
        $this->add('4321,999', label: 'Cadeau pour Zoé');
        self::assertResponseStatusCodeSame(422);
        $this->assertNothingPersonalIn($this->log());

        self::getContainer()->get(Connection::class)->executeStatement('ALTER TABLE expense ADD CONSTRAINT broken CHECK (cents < 0) NOT VALID');
        $this->add('4321,99', label: 'Cadeau pour Zoé');

        self::assertResponseStatusCodeSame(500);
        $log = $this->log();
        self::assertStringContainsString('broken', $log, 'Le journal a bien reçu l’erreur.');
        self::assertStringContainsString('"function":', $log, 'La pile d’appels aide à déboguer.');
        $this->assertNothingPersonalIn($log);
    }

    private function log(): string
    {
        $records = self::getContainer()->get(TestHandler::class)->getRecords();
        self::assertNotEmpty($records);

        // Sans l'heure réelle : ses microsecondes pourraient ressembler au montant cherché.
        $epoch = new \DateTimeImmutable('@0');

        return implode('', array_map(
            static fn (LogRecord $record): string => new JsonFormatter()->format($record->with(datetime: $epoch)),
            $records,
        ));
    }

    private function assertNothingPersonalIn(string $log): void
    {
        foreach (['Cadeau', 'Zoé', '4321,99', '432199'] as $personal) {
            self::assertStringNotContainsString($personal, $log);
        }
    }
}
