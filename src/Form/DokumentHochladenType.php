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
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Hochladen eines Dokuments auf der Seite „Unterlagen“ (#211). Dateityp und Grenzen prüft die Dokumentenablage
 * am Inhalt; das Formular prüft, dass eine Datei da ist, PHP sie angenommen hat und sie höchstens 10 MB groß ist.
 *
 * Für jede zu große Datei, ob am Formular, an upload_max_filesize oder an post_max_size gescheitert, gibt es dieselbe
 * Meldung wie in der Dokumentenablage: mit der Grenze von 10 MB und dem belegten Platz (Option `belegt`, in Byte).
 *
 * @extends AbstractType<array{datei: ?UploadedFile, art: ?DokumentArt, titel: ?string, standard: bool}>
 */
final class DokumentHochladenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        \assert(\is_int($options['belegt']));

        $builder
            ->add('datei', FileType::class, self::dateiOptionen(
                $options['belegt'],
                \sprintf(
                    'PDF, JPG oder PNG, höchstens %s je Datei und %s für alle Unterlagen zusammen.',
                    Dateigroesse::lesbar(Dokumentenablage::MAX_DATEI),
                    Dateigroesse::lesbar(Dokumentenablage::MAX_KONTO),
                ),
                'application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png',
            ))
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

    /**
     * Optionen des Dateifelds, auch für das Anschreiben an einer Bewerbung (AnschreibenHochladenType, #217): Datei
     * nötig, höchstens 10 MB, bei jeder zu großen Datei dieselbe Meldung mit dem belegten Platz.
     *
     * @return array<string, mixed>
     */
    public static function dateiOptionen(int $belegt, string $hilfe, string $accept): array
    {
        $zuGross = Dokumentenablage::meldungZuGross($belegt);

        return [
            'label' => 'Datei',
            'required' => true,
            'help' => $hilfe,
            'attr' => ['accept' => $accept],
            'constraints' => [
                new Assert\NotNull(message: 'Wähle eine Datei aus.'),
                new Assert\File(
                    maxSize: Dokumentenablage::MAX_DATEI,
                    maxSizeMessage: $zuGross,
                    uploadIniSizeErrorMessage: $zuGross,
                    uploadFormSizeErrorMessage: $zuGross,
                    uploadErrorMessage: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.',
                ),
            ],
        ];
    }

    /**
     * Über post_max_size kommt gar kein Formularinhalt an; die Meldung hängt der Request-Handler ans Formular.
     */
    public static function belegtOptionen(OptionsResolver $resolver): void
    {
        $resolver->setDefault('belegt', 0);
        $resolver->setAllowedTypes('belegt', 'int');
        $resolver->setDefault('upload_max_size_message', static fn (Options $options): \Closure => static function () use ($options): string {
            $belegt = $options['belegt'];
            \assert(\is_int($belegt));

            return Dokumentenablage::meldungZuGross($belegt);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        self::belegtOptionen($resolver);
    }

    public function getBlockPrefix(): string
    {
        return 'dokument';
    }
}
