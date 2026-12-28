<?php

namespace App\Infrastructure\Web\Form;

use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * Des euros tapés aux centimes, par découpage du texte : un nombre flottant arrondirait.
 *
 * @implements DataTransformerInterface<int, string>
 */
final class AmountTransformer implements DataTransformerInterface
{
    public function transform(mixed $value): string
    {
        return null === $value ? '' : \sprintf('%d,%02d', intdiv($value, 100), $value % 100);
    }

    public function reverseTransform(mixed $value): ?int
    {
        // Les espaces séparent les milliers : ordinaires, insécables ou fines.
        $typed = str_replace([' ', "\u{00A0}", "\u{202F}"], '', (string) $value);
        if ('' === $typed) {
            return null;
        }
        // Six chiffres au plus devant la virgule : l'entier ne déborde jamais.
        if (1 !== preg_match('/^(\d{1,6})(?:[.,](\d{1,2}))?$/D', $typed, $parts)) {
            throw new TransformationFailedException('Montant illisible.');
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }
}
