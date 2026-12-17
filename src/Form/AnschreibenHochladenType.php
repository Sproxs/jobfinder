<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\Backup\Dateigroesse;
use App\Service\Dokument\Dokumentenablage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Hochladen des fertigen Anschreibens als PDF an einer Bewerbung (#217, Konzept § 4.11). Gleiche Regeln wie auf der
 * Seite „Unterlagen“ (DokumentHochladenType); dass es ein PDF ist, prüft die Dokumentenablage am Inhalt.
 *
 * @extends AbstractType<array{datei: ?UploadedFile}>
 */
final class AnschreibenHochladenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        \assert(\is_int($options['belegt']));

        $builder->add('datei', FileType::class, DokumentHochladenType::dateiOptionen(
            $options['belegt'],
            \sprintf(
                'Als PDF, höchstens %s; zählt zu den %s für alle Unterlagen. Ein vorhandenes Anschreiben wird ersetzt.',
                Dateigroesse::lesbar(Dokumentenablage::MAX_DATEI),
                Dateigroesse::lesbar(Dokumentenablage::MAX_KONTO),
            ),
            'application/pdf,.pdf',
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        DokumentHochladenType::belegtOptionen($resolver);
    }

    public function getBlockPrefix(): string
    {
        return 'anschreiben_pdf';
    }
}
