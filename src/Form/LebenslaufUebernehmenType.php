<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Bestätigung nach dem PDF-Upload: Der ausgelesene Text lässt sich vor dem Übernehmen noch bearbeiten.
 *
 * @extends AbstractType<array{lebenslauf: ?string}>
 */
final class LebenslaufUebernehmenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('lebenslauf', TextareaType::class, [
            'label' => 'Ausgelesener Text',
            'required' => false,
            'help' => 'Prüf den Text und korrigier ihn bei Bedarf. Später kannst du ihn im Kandidatenprofil weiter bearbeiten.',
            'attr' => ['rows' => 20],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'lebenslauf_uebernehmen';
    }
}
