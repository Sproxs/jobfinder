<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\DokumentArt;
use App\Service\Backup\Dateigroesse;
use App\Service\Dokument\Dokumentenablage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Hochladen eines Dokuments auf der Seite „Unterlagen“ (#211). Dateityp und Grenzen prüft die Dokumentenablage
 * am Inhalt; das Formular prüft nur, dass eine Datei da ist und PHP sie angenommen hat.
 *
 * @extends AbstractType<array{datei: ?UploadedFile, art: ?DokumentArt, titel: ?string, standard: bool}>
 */
final class DokumentHochladenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('datei', FileType::class, [
                'label' => 'Datei',
                'required' => true,
                'help' => \sprintf(
                    'PDF, JPG oder PNG, höchstens %s je Datei und %s für alle Unterlagen zusammen.',
                    Dateigroesse::lesbar(Dokumentenablage::MAX_DATEI),
                    Dateigroesse::lesbar(Dokumentenablage::MAX_KONTO),
                ),
                'attr' => ['accept' => 'application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png'],
                'constraints' => [
                    new Assert\NotNull(message: 'Wähle eine Datei aus.'),
                    new Assert\File(
                        uploadIniSizeErrorMessage: 'Die Datei ist zu groß. Erlaubt sind höchstens {{ limit }} {{ suffix }}.',
                        uploadErrorMessage: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.',
                    ),
                ],
            ])
            ->add('art', EnumType::class, [
                'label' => 'Art',
                'class' => DokumentArt::class,
                'expanded' => true,
                'attr' => ['class' => 'auswahl'],
                'choices' => DokumentArt::fuerUnterlagen(),
                'choice_label' => static fn (DokumentArt $art): string => $art->bezeichnung(),
                'constraints' => [new Assert\NotNull(message: 'Wähle eine Art aus.')],
            ])
            ->add('titel', TextType::class, [
                'label' => 'Titel',
                'required' => false,
                'help' => 'Leer bleibt der Dateiname ohne Endung.',
                'constraints' => [new Assert\Length(max: 200, maxMessage: 'Der Titel darf höchstens {{ limit }} Zeichen lang sein.')],
            ])
            ->add('standard', CheckboxType::class, [
                'label' => 'Standard für die Mappe',
                'required' => false,
                'row_attr' => ['class' => 'ankreuzen'],
                'help' => 'Ist in jeder Bewerbungsmappe vorausgewählt.',
            ]);
    }

    public function getBlockPrefix(): string
    {
        return 'dokument';
    }
}
