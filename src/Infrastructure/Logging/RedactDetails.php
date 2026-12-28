<?php

namespace App\Infrastructure\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Libellés et montants ne vont dans aucun journal. PostgreSQL, lui, recopie dans ses erreurs la ligne refusée.
 */
#[AsMonologProcessor]
final readonly class RedactDetails
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = [];
        foreach ($record->context as $key => $value) {
            if ($value instanceof HttpExceptionInterface) {
                // Monolog reconnaît les 404 et 405 à la classe de l'exception : un double sans données la garde.
                // La cause et la pile vont à côté.
                $context[$key] = new HttpException($value->getStatusCode(), self::redact($value->getMessage()));
                $key .= '_detail';
            }
            $context[$key] = self::clean($value);
        }

        return $record->with(message: self::redact($record->message), context: $context);
    }

    private static function clean(mixed $value): mixed
    {
        return match (true) {
            \is_string($value) => self::redact($value),
            \is_array($value) => array_map(self::clean(...), $value),
            $value instanceof \Throwable => [
                'class' => $value::class,
                'message' => self::redact($value->getMessage()),
                'file' => $value->getFile().':'.$value->getLine(),
                // Sans les arguments : ils portent le libellé et le montant.
                'trace' => array_map(
                    static fn (array $frame): array => array_intersect_key($frame, ['file' => 0, 'line' => 0, 'class' => 0, 'function' => 0]),
                    $value->getTrace(),
                ),
                'previous' => self::clean($value->getPrevious()),
            ],
            default => $value,
        };
    }

    private static function redact(string $text): string
    {
        return (string) preg_replace('/DETAIL:.*/s', 'DETAIL: …', $text);
    }
}
