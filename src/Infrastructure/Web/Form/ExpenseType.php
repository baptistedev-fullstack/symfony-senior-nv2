<?php

namespace App\Infrastructure\Web\Form;

use App\Domain\Category;
use App\Domain\Refusal\InvalidAmount;
use App\Infrastructure\Formats;
use App\Infrastructure\RefusalMessages;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Uuid;

/**
 * La saisie d'une dépense. Le formulaire vérifie la forme ; les règles sont dans le métier.
 *
 * @extends AbstractType<ExpenseInput>
 */
final class ExpenseType extends AbstractType
{
    /** Ce qu'on dit d'un champ caché abîmé : seule une page périmée ou modifiée à la main en envoie un. */
    public const STALE_PAGE = 'La page est périmée : rechargez-la, puis recommencez.';

    /** La page garde la saisie : la recharger la perdrait. */
    public const REFUSED_TOKEN = 'Demande refusée : renvoyez le formulaire.';

    /** Une version tient dans un entier de la base. */
    public const VERSION = '/^[1-9]\d{0,8}$/D';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('amount', TextType::class, [
                'label' => 'Montant en euros',
                'help' => 'Par exemple 12,50.',
                'property_path' => 'cents',
                // Aussi le refus du métier : sept chiffres dépassent le maximum, comme zéro est sous le minimum.
                'invalid_message' => RefusalMessages::for(new InvalidAmount()),
                'constraints' => [new NotNull(message: 'Indiquez le montant.')],
                'attr' => ['inputmode' => 'decimal', 'autocomplete' => 'off'],
            ])
            ->add('day', DateType::class, [
                'label' => 'Date',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                // Un jour sans heure, gardé à minuit UTC.
                'model_timezone' => 'UTC',
                'view_timezone' => 'UTC',
                'invalid_message' => 'Date invalide.',
                'constraints' => [new NotNull(message: 'Indiquez la date.')],
                // Rien n'est retiré de la saisie : la date est exacte, ou refusée.
                'trim' => false,
            ])
            ->add('category', EnumType::class, [
                'label' => 'Catégorie',
                'class' => Category::class,
                'choice_label' => static fn (Category $category): string => $category->label(),
                'placeholder' => 'Choisir',
                'invalid_message' => 'Choisissez une catégorie dans la liste.',
                'constraints' => [new NotNull(message: 'Choisissez une catégorie.')],
            ])
            ->add('label', TextType::class, [
                'label' => 'Libellé',
                // Le métier retire lui-même les espaces. Ici, Symfony retirerait aussi des caractères qu'il refuse.
                'trim' => false,
                'constraints' => [new NotBlank(message: 'Indiquez le libellé.')],
                'attr' => ['maxlength' => 120],
            ]);

        // DateType ignore ce qui suit une date lisible. Le dernier transformateur ajouté lit la saisie en premier.
        $builder->get('day')->addViewTransformer(new CallbackTransformer(
            static fn (mixed $value): mixed => $value,
            static function (mixed $typed): mixed {
                if (\is_string($typed) && '' !== $typed && null === Formats::parseDate($typed)) {
                    throw new TransformationFailedException('Date attendue au format AAAA-MM-JJ.');
                }

                return $typed;
            },
        ));
        $builder->get('amount')->addModelTransformer(new AmountTransformer());

        $hidden = ['invalid_message' => self::STALE_PAGE];
        if ($options['correction']) {
            $builder->add('version', HiddenType::class, $hidden + [
                'constraints' => [new NotBlank(message: self::STALE_PAGE), new Regex(self::VERSION, message: self::STALE_PAGE)],
            ]);
        } else {
            $builder->add('id', HiddenType::class, $hidden + [
                'constraints' => [new NotBlank(message: self::STALE_PAGE), new Uuid(message: self::STALE_PAGE, versions: [Uuid::V7_MONOTONIC])],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ExpenseInput::class, 'correction' => false, 'csrf_message' => self::REFUSED_TOKEN]);
        $resolver->setAllowedTypes('correction', 'bool');
    }
}
