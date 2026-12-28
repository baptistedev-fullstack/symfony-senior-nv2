<?php

namespace App\Infrastructure\Web;

use App\Application\Command\CorrectExpense;
use App\Application\Command\RecordExpense;
use App\Application\Command\RemoveExpense;
use App\Application\Query\ExpenseLine;
use App\Application\Query\ListExpenses;
use App\Application\Query\ViewExpense;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Application\Refusal\ExpenseNotFound;
use App\Domain\LocalTime;
use App\Domain\Month;
use App\Domain\Refusal\DayInFuture;
use App\Domain\Refusal\DayTooOld;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\InvalidLabel;
use App\Domain\Refusal\Refusal;
use App\Infrastructure\Messaging\Queries;
use App\Infrastructure\RefusalMessages;
use App\Infrastructure\Web\Form\ExpenseInput;
use App\Infrastructure\Web\Form\ExpenseType;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

#[Cache(noStore: true)]
final class ExpenseController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly Queries $queries,
        private readonly FormFactoryInterface $forms,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): Response
    {
        return $this->redirectToRoute('app_expenses', ['month' => Month::containing(LocalTime::today($this->clock->now()))->value]);
    }

    #[Route('/depenses/{month}', name: 'app_expenses', requirements: ['month' => Month::PATTERN], methods: ['GET'])]
    public function list(string $month): Response
    {
        $month = Month::fromString($month);

        return $this->render('expenses.html.twig', [
            'month' => $month,
            'neighbours' => Neighbours::of($month),
            'expenses' => $this->queries->ask(new ListExpenses($month)),
        ]);
    }

    #[Route('/depenses/ajouter', name: 'app_expense_new', methods: ['GET', 'POST'])]
    public function add(Request $request): Response
    {
        $input = new ExpenseInput();
        $input->id = Uuid::v7()->toString();
        $input->day = LocalTime::today($this->clock->now());
        $form = $this->forms->createNamed('expense', ExpenseType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Les contraintes du formulaire le garantissent. L'identifiant et le jour, préremplis, restent connus.
            \assert(null !== $input->cents && null !== $input->category && null !== $input->label);
            try {
                $this->commandBus->dispatch(new RecordExpense($input->id, $input->cents, $input->day, $input->category, $input->label));

                return $this->backTo($input->day);
            } catch (ExpenseAlreadyRecorded $used) {
                $recorded = $this->queries->ask(new ViewExpense($input->id));

                // La même saisie : c'est le même envoi, arrivé deux fois. Sinon, elle serait perdue en silence.
                return null !== $recorded && self::isSameExpense($recorded, $input)
                    ? $this->backTo($input->day)
                    : $this->usedFormPage($input, $used, $recorded);
            } catch (Refusal $refusal) {
                self::explain($form, $refusal);
            }
        }

        // render() répond 422 quand le formulaire a une erreur.
        return $this->formPage($form, Month::containing(LocalTime::today($this->clock->now())));
    }

    #[Route('/depense/{id}/corriger', name: 'app_expense_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function correct(Request $request, string $id): Response
    {
        $expense = $this->find($id);
        $input = ExpenseInput::from($expense);
        $form = $this->forms->createNamed('expense', ExpenseType::class, $input, ['correction' => true]);
        $form->handleRequest($request);

        $current = null;
        $status = null;
        if ($form->isSubmitted() && $form->isValid()) {
            \assert(null !== $input->version && null !== $input->cents && null !== $input->day && null !== $input->category && null !== $input->label);
            try {
                $this->commandBus->dispatch(new CorrectExpense($id, (int) $input->version, $input->cents, $input->day, $input->category, $input->label));

                return $this->backTo($input->day);
            } catch (ExpenseNotFound $notFound) {
                throw $this->createNotFoundException(previous: $notFound);
            } catch (ExpenseChangedMeanwhile $changed) {
                $form->addError(new FormError(RefusalMessages::for($changed)));
                $current = $this->generateUrl('app_expense_edit', ['id' => $id]);
                $status = Response::HTTP_CONFLICT;
            } catch (Refusal $refusal) {
                self::explain($form, $refusal);
            }
        }

        return $this->formPage($form, Month::containing($expense->day), $current, 'Voir la version actuelle', $status);
    }

    /**
     * La confirmation ne demande que la version : un formulaire HTML simple suffit.
     */
    #[Route('/depense/{id}/supprimer', name: 'app_expense_remove', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function remove(Request $request, string $id): Response
    {
        $expense = $this->find($id);
        if (!$request->isMethod('POST')) {
            return $this->removalPage($expense);
        }

        // Lus sans getString() : un champ envoyé en tableau est refusé comme un champ absent.
        $token = $request->request->all()['_token'] ?? null;
        if (!$this->isCsrfTokenValid('submit', \is_string($token) ? $token : null)) {
            return $this->removalPage($expense, ExpenseType::REFUSED_TOKEN);
        }
        $version = $request->request->all()['version'] ?? null;
        if (!\is_string($version) || 1 !== preg_match(ExpenseType::VERSION, $version)) {
            return $this->removalPage($expense, ExpenseType::STALE_PAGE);
        }

        try {
            $this->commandBus->dispatch(new RemoveExpense($id, (int) $version));
        } catch (ExpenseNotFound $notFound) {
            throw $this->createNotFoundException(previous: $notFound);
        } catch (ExpenseChangedMeanwhile $changed) {
            // Relue : la page montre ce qui est enregistré, sans bouton pour le supprimer sans l'avoir vu.
            return $this->removalPage($this->find($id), RefusalMessages::for($changed), Response::HTTP_CONFLICT);
        }

        return $this->backTo($expense->day);
    }

    private function find(string $id): ExpenseLine
    {
        return $this->queries->ask(new ViewExpense($id)) ?? throw $this->createNotFoundException();
    }

    private function backTo(\DateTimeImmutable $day): Response
    {
        return $this->redirectToRoute('app_expenses', ['month' => Month::containing($day)->value], Response::HTTP_SEE_OTHER);
    }

    /**
     * La saisie telle que le métier l'aurait enregistrée : il retire les espaces autour du libellé.
     */
    private static function isSameExpense(ExpenseLine $recorded, ExpenseInput $input): bool
    {
        return $recorded->cents === $input->cents
            && $recorded->day == $input->day
            && $recorded->category === $input->category
            && $recorded->label === mb_trim((string) $input->label);
    }

    /**
     * La saisie est gardée sous un nouvel identifiant : un second envoi l'enregistre comme une autre dépense.
     */
    private function usedFormPage(ExpenseInput $input, ExpenseAlreadyRecorded $used, ?ExpenseLine $recorded): Response
    {
        \assert(null !== $input->day);
        $retry = clone $input;
        $retry->id = Uuid::v7()->toString();
        $form = $this->forms->createNamed('expense', ExpenseType::class, $retry);
        $form->addError(new FormError(RefusalMessages::for($used)));

        return $this->formPage(
            $form,
            Month::containing($recorded->day ?? $input->day),
            // Supprimée entre-temps, elle n'a plus de page.
            null === $recorded ? null : $this->generateUrl('app_expense_edit', ['id' => $recorded->id]),
            'Voir la dépense enregistrée',
            Response::HTTP_CONFLICT,
        );
    }

    /**
     * @param Month                       $month  celui du lien de retour
     * @param string|null                 $link   vers ce qui est enregistré, quand l'envoi est en conflit avec
     * @param int|null                    $status sans lui, render() répond 422 si le formulaire a une erreur
     * @param FormInterface<ExpenseInput> $form
     */
    private function formPage(FormInterface $form, Month $month, ?string $link = null, string $linkText = '', ?int $status = null): Response
    {
        return $this->render(
            'expense_form.html.twig',
            ['form' => $form, 'month' => $month, 'link' => $link, 'linkText' => $linkText],
            null === $status ? null : new Response(status: $status),
        );
    }

    private function removalPage(ExpenseLine $expense, ?string $error = null, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): Response
    {
        return $this->render('expense_remove.html.twig', [
            'expense' => $expense,
            'month' => Month::containing($expense->day),
            'error' => $error,
            'changed' => Response::HTTP_CONFLICT === $status,
        ], new Response(status: null === $error ? Response::HTTP_OK : $status));
    }

    /**
     * Au plus près du champ à corriger, pour que le message lui soit relié.
     *
     * @param FormInterface<ExpenseInput> $form
     */
    private static function explain(FormInterface $form, Refusal $refusal): void
    {
        $field = match ($refusal::class) {
            InvalidAmount::class => $form->get('amount'),
            InvalidLabel::class => $form->get('label'),
            DayInFuture::class, DayTooOld::class => $form->get('day'),
            default => $form,
        };
        $field->addError(new FormError(RefusalMessages::for($refusal)));
    }
}
