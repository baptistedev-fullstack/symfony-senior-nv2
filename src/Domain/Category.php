<?php

namespace App\Domain;

enum Category: string
{
    case Groceries = 'courses';
    case Housing = 'logement';
    case Transport = 'transport';
    case Health = 'sante';
    case Leisure = 'loisirs';
    case Other = 'autres';

    public function label(): string
    {
        return match ($this) {
            self::Groceries => 'Courses',
            self::Housing => 'Logement',
            self::Transport => 'Transport',
            self::Health => 'Santé',
            self::Leisure => 'Loisirs',
            self::Other => 'Autres',
        };
    }
}
