<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Upload eines Lebenslaufs als PDF. Die Höchstgröße kommt aus LEBENSLAUF_PDF_MAX_GROESSE.
 *
 * @extends AbstractType<array{pdf: ?UploadedFile}>
 */
final class LebenslaufPdfType extends AbstractType
{
    public function __construct(
        #[Autowire(env: 'LEBENSLAUF_PDF_MAX_GROESSE')]
        private readonly string $maxGroesse,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $datei = new Assert\File(
            maxSize: $this->maxGroesse,
            mimeTypes: ['application/pdf'],
            maxSizeMessage: 'Die Datei ist zu groß ({{ size }} {{ suffix }}). Erlaubt sind höchstens {{ limit }} {{ suffix }}.',
            mimeTypesMessage: 'Bitte lade eine PDF-Datei hoch.',
            uploadIniSizeErrorMessage: 'Die Datei ist zu groß. Erlaubt sind höchstens {{ limit }} {{ suffix }}.',
            uploadErrorMessage: 'Die Datei konnte nicht hochgeladen werden. Versuch es noch einmal.',
        );

        $builder->add('pdf', FileType::class, [
            'label' => 'Lebenslauf als PDF',
            'required' => false,
            'help' => sprintf(
                'Nur PDF, höchstens %s. Der Text wird ausgelesen, die Datei nicht gespeichert. Du siehst den Text, bevor er deinen Lebenslauf ersetzt.',
                self::groesseLesbar($datei),
            ),
            'attr' => ['accept' => 'application/pdf,.pdf'],
            'constraints' => [
                new Assert\NotNull(message: 'Wähle eine PDF-Datei aus.'),
                $datei,
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'lebenslauf_pdf';
    }

    /**
     * Die Constraint hat maxSize schon in Bytes umgerechnet und merkt sich, ob binär (Ki/Mi) gemeint war.
     */
    private static function groesseLesbar(Assert\File $datei): string
    {
        $bytes = (int) $datei->maxSize;
        [$basis, $kilo, $mega] = true === $datei->binaryFormat ? [1024, 'KiB', 'MiB'] : [1000, 'kB', 'MB'];

        if ($bytes >= $basis * $basis) {
            return str_replace('.', ',', (string) round($bytes / ($basis * $basis), 1)).' '.$mega;
        }

        return str_replace('.', ',', (string) round($bytes / $basis, 1)).' '.$kilo;
    }
}
