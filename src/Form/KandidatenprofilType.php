<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array{lebenslauf: ?string, prioritaeten: ?string, musteranschreiben: ?string, wohnort: ?string}>
 */
final class KandidatenprofilType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('lebenslauf', TextareaType::class, [
                'label' => 'Lebenslauf',
                'required' => false,
                'help' => 'Als Text, z. B. aus deinem CV kopiert, oder unten als PDF hochladen. Er ist der Maßstab für jede Bewertung. Bitte lass hier und in den Prioritäten Angaben zu Gesundheit, Behinderung, Religion, politischer Meinung, Gewerkschaftszugehörigkeit oder sexueller Orientierung weg: Die App braucht sie nicht, und bei einer Bewertung gingen sie an Anthropic.',
                'attr' => ['rows' => 16],
                'disabled' => $options['inhalt_gesperrt'],
            ])
            ->add('prioritaeten', TextareaType::class, [
                'label' => 'Prioritäten',
                'required' => false,
                'help' => 'Was dir bei einer Stelle wichtig ist und was nicht, in deinen Worten.',
                'attr' => ['rows' => 6],
                'disabled' => $options['inhalt_gesperrt'],
            ])
            ->add('musteranschreiben', TextareaType::class, [
                'label' => 'Musteranschreiben',
                'required' => false,
                'help' => 'Optional: ein Anschreiben, wie du es schreiben würdest. Es dient als Stilvorlage, wenn du in einem Treffer ein Anschreiben entwerfen lässt, und geht dafür mit an Anthropic; für die Bewertung zählt es nicht.',
                'attr' => ['rows' => 10],
                'disabled' => $options['inhalt_gesperrt'],
            ])
            ->add('wohnort', TextType::class, [
                'label' => 'Wohnort',
                'required' => false,
                'help' => 'Ort oder PLZ in Deutschland. Von hier aus wird die Entfernung zu Stellen berechnet.',
                'attr' => ['autocomplete' => 'address-level2'],
                'constraints' => [new Assert\Length(max: 255)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // true: Lebenslauf und Prioritäten sind gesperrt (KandidatenprofilSperre); abgeschickte Werte dafür
        // werden ignoriert
        $resolver->setDefault('inhalt_gesperrt', false);
        $resolver->setAllowedTypes('inhalt_gesperrt', 'bool');
    }
}
