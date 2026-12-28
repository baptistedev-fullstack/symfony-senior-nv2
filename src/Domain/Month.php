<?php

namespace App\Domain;

/**
 * Un mois du calendrier, écrit AAAA-MM.
 */
final readonly class Month
{
    /** AAAA-MM, à partir de l'année 1 : PostgreSQL refuserait « 0000 ». Sert aussi aux adresses. */
    public const PATTERN = '(?!0000)\d{4}-(0[1-9]|1[0-2])';

    private function __construct(public string $value)
    {
    }

    public static function fromString(string $month): self
    {
        if (1 !== preg_match('/^'.self::PATTERN.'$/D', $month)) {
            throw new \InvalidArgumentException('Un mois s’écrit AAAA-MM.');
        }

        return new self($month);
    }

    public static function containing(\DateTimeImmutable $day): self
    {
        return new self($day->format('Y-m'));
    }

    public function previous(): self
    {
        return self::containing($this->firstDay()->modify('-1 month'));
    }

    public function next(): self
    {
        return self::containing($this->firstDay()->modify('+1 month'));
    }

    public function firstDay(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->value.'-01', new \DateTimeZone('UTC'));
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
