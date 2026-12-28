<?php

namespace App\Tests\Infrastructure\Logging;

use App\Infrastructure\Logging\RedactDetails;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RedactDetailsTest extends TestCase
{
    public function testAnHttpExceptionKeepsItsClassItsCauseAndItsStack(): void
    {
        $cause = new \RuntimeException('refus DETAIL: Failing row contains (Cadeau, 432199)');
        $error = new HttpException(503, 'panne DETAIL: Cadeau', $cause);

        $context = (new RedactDetails())(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'DETAIL: Cadeau', ['exception' => $error]))->context;

        // Monolog écarte les 404 et 405 d'après la classe et le statut.
        self::assertInstanceOf(HttpExceptionInterface::class, $context['exception']);
        self::assertSame(503, $context['exception']->getStatusCode());
        self::assertSame('panne DETAIL: …', $context['exception']->getMessage());
        self::assertNull($context['exception']->getPrevious());
        self::assertSame('refus DETAIL: …', $context['exception_detail']['previous']['message']);
        self::assertNotEmpty($context['exception_detail']['previous']['trace']);
        self::assertNotEmpty($context['exception_detail']['trace']);
        self::assertStringNotContainsString('Cadeau', json_encode($context['exception_detail'], \JSON_THROW_ON_ERROR));
    }
}
