<?php

declare(strict_types=1);

namespace App\Form;

use App\Security\PasswortRegeln;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array{email: string, passwort: string}>
 */
final class RegistrierungType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'E-Mail',
                'attr' => ['autocomplete' => 'email'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte eine E-Mail-Adresse angeben.'),
                    new Assert\Email(message: 'Das ist keine gültige E-Mail-Adresse.'),
                    new Assert\Length(max: 180),
                ],
            ])
            ->add('passwort', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Die Passwörter stimmen nicht überein.',
                'first_options' => [
                    'label' => 'Passwort',
                    'help' => \sprintf('Mindestens %d Zeichen.', PasswortRegeln::MINDESTLAENGE),
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'second_options' => [
                    'label' => 'Passwort wiederholen',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'constraints' => PasswortRegeln::constraints(),
            ]);
    }
}
