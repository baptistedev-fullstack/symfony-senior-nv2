<?php

namespace App\Infrastructure;

use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Application\Refusal\ExpenseNotFound;
use App\Domain\Refusal\DayInFuture;
use App\Domain\Refusal\DayTooOld;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\InvalidLabel;

/**
 * Le métier dit quel refus ; les entrées disent comment l'expliquer.
 */
final class RefusalMessages
{
    public static function for(\Throwable $refusal): string
    {
        return match ($refusal::class) {
            DayInFuture::class => 'La date ne peut pas être dans le futur.',
            DayTooOld::class => 'La date ne peut pas remonter à plus de dix ans.',
            ExpenseChangedMeanwhile::class => 'Cette dépense a été modifiée entre-temps, par exemple dans un autre onglet ou par un double clic. Voyez la version actuelle avant de recommencer.',
            InvalidAmount::class => "Le montant doit aller de 0,01\u{00A0}€ à 100\u{202F}000\u{00A0}€, avec deux décimales au plus.",
            InvalidLabel::class => 'Le libellé doit compter de 1 à 120 caractères, sur une ligne et sans caractère invisible.',
            ExpenseAlreadyRecorded::class => 'Ce formulaire a déjà servi à enregistrer une dépense. Votre saisie n’est pas enregistrée : vérifiez-la, puis envoyez-la de nouveau pour l’ajouter.',
            ExpenseNotFound::class => 'Cette dépense n’existe pas ou a déjà été supprimée.',
            // Ce n'est pas un refus : une panne ne doit pas devenir un message rassurant.
            default => throw $refusal,
        };
    }
}
