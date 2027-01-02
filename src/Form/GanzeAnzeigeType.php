<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\StelleHinzufuegen\Vorausfuellen;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Bestätigen der ganzen Anzeige an einem Treffer (#376): Titel und Text sind Pflicht, mit denselben Grenzen wie bei
 * „Stelle hinzufügen“; der Link zur Anzeige ist optional und nur mit http oder https erlaubt. Firma und Orte fragt das
 * Formular nicht ab: Sie bleiben, wie die Anzeige aus der Mail sie nennt.
 *
 * @extends AbstractType<array{titel: ?string, beschreibung: ?string, link: ?string}>
 */
final class GanzeAnzeigeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('titel', TextType::class, [
                'label' => 'Titel',
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte gib den Titel an.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('beschreibung', TextareaType::class, [
                'label' => 'Text der Anzeige',
                'help' => 'Markdown wird in der Detailansicht formatiert.',
                'attr' => ['rows' => 16],
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte füge den Text der Anzeige ein.'),
                    new Assert\Length(max: Vorausfuellen::MAX_TEXT),
                ],
            ])
            ->add('link', UrlType::class, [
                'label' => 'Link zur Anzeige',
                'required' => false,
                'default_protocol' => null,
                'help' => 'Optional, mit http:// oder https://.',
                'constraints' => [
                    new Assert\Url(message: 'Bitte gib einen vollständigen Link mit http:// oder https:// an.', protocols: ['http', 'https'], requireTld: true),
                    new Assert\Length(max: 2000),
                ],
            ]);
    }
}
