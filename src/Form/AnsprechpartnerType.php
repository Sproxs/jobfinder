<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Ansprechpartner an einem Treffer anlegen oder bearbeiten (#213, Konzept § 4.11). Die Regeln stehen in
 * AnsprechpartnerAngaben.
 *
 * @extends AbstractType<AnsprechpartnerAngaben>
 */
final class AnsprechpartnerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Name',
                'attr' => ['maxlength' => 200, 'autocomplete' => 'off'],
            ])
            ->add('rolle', TextType::class, [
                'label' => 'Rolle',
                'required' => false,
                'help' => 'Optional, z. B. Personalreferentin oder Teamleitung.',
                'attr' => ['maxlength' => 200, 'autocomplete' => 'off'],
            ])
            ->add('email', EmailType::class, [
                'label' => 'E-Mail',
                'required' => false,
                'attr' => ['maxlength' => 254, 'autocomplete' => 'off'],
            ])
            ->add('telefon', TelType::class, [
                'label' => 'Telefon',
                'required' => false,
                'attr' => ['maxlength' => 50, 'autocomplete' => 'off'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AnsprechpartnerAngaben::class]);
    }
}
