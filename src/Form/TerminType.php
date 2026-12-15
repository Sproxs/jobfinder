<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\TerminArt;
use App\Service\Termin\TerminAngaben;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Termin an einem Treffer anlegen oder bearbeiten (#212, Konzept § 4.11). Die Regeln stehen in TerminAngaben.
 *
 * @extends AbstractType<TerminAngaben>
 */
final class TerminType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('art', EnumType::class, [
                'label' => 'Art',
                'class' => TerminArt::class,
                'choice_label' => static fn (TerminArt $art): string => $art->bezeichnung(),
            ])
            ->add('datum', DateType::class, [
                'label' => 'Datum',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'invalid_message' => 'Gib ein gültiges Datum an.',
            ])
            ->add('uhrzeit', TimeType::class, [
                'label' => 'Uhrzeit',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Leer: ganztägig.',
                'invalid_message' => 'Gib eine gültige Uhrzeit an.',
            ])
            ->add('dauerMinuten', IntegerType::class, [
                'label' => 'Dauer in Minuten',
                'required' => false,
                'help' => 'Optional, nur mit Uhrzeit.',
                'attr' => ['min' => 1, 'max' => TerminAngaben::MAX_DAUER_MINUTEN],
                'invalid_message' => 'Gib die Dauer als ganze Zahl von Minuten an.',
            ])
            ->add('ort', TextType::class, [
                'label' => 'Ort oder Link',
                'required' => false,
                'attr' => ['maxlength' => 500],
            ])
            ->add('notiz', TextareaType::class, [
                'label' => 'Notiz',
                'required' => false,
                'attr' => ['rows' => 3],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => TerminAngaben::class]);
    }
}
