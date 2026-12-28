<?php

namespace App\Infrastructure\Web;

use App\Application\Query\ViewReport;
use App\Application\Query\ViewYear;
use App\Domain\Category;
use App\Domain\Month;
use App\Infrastructure\Formats;
use App\Infrastructure\Messaging\Queries;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\Routing\Attribute\Route;

#[Cache(noStore: true)]
final class ReportController extends AbstractController
{
    public function __construct(private readonly Queries $queries)
    {
    }

    #[Route('/rapports/{month}', name: 'app_report', requirements: ['month' => Formats::MONTH], methods: ['GET'])]
    public function month(string $month): Response
    {
        $month = Month::fromString($month);

        return $this->render('report.html.twig', [
            'report' => $this->queries->ask(new ViewReport($month)),
            'neighbours' => Neighbours::of($month),
            'categories' => Category::cases(),
        ]);
    }

    #[Route('/annees/{year}', name: 'app_year', requirements: ['year' => Formats::YEAR], methods: ['GET'])]
    public function year(int $year): Response
    {
        return $this->render('year.html.twig', ['report' => $this->queries->ask(new ViewYear($year))]);
    }
}
