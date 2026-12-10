<?php

declare(strict_types=1);

namespace App\Form;

use App\Service\StelleHinzufuegen\Vorausfuellantwort;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Formular „Stelle hinzufügen“ (Konzept § 4.3 „Manuell“): Firma und Titel sind Pflicht, Orte stehen je einer pro
 * Zeile, der Link zur Anzeige ist optional und nur mit http oder https erlaubt.
 *
 * @extends AbstractType<array{firma: ?string, titel: ?string, orte: ?string, beschreibung: ?string, url: ?string}>
 */
final class StelleHinzufuegenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firma', TextType::class, [
                'label' => 'Firma',
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte gib die Firma an.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('titel', TextType::class, [
                'label' => 'Titel',
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte gib den Titel an.'),
                    new Assert\Length(max: 255),
                ],
            ])
            ->add('orte', TextareaType::class, [
                'label' => 'Orte',
                'required' => false,
                'help' => \sprintf('Ein Ort pro Zeile, z. B. „82377 Penzberg“ oder „München“, höchstens %d.', Vorausfuellantwort::MAX_ORTE),
                'attr' => ['rows' => 3],
                'constraints' => [new Assert\Callback(self::ortePruefen(...))],
            ])
            ->add('beschreibung', TextareaType::class, [
                'label' => 'Beschreibung',
                'required' => false,
                'help' => 'Der Text der Anzeige. Markdown wird in der Detailansicht formatiert.',
                'attr' => ['rows' => 16],
                'constraints' => [new Assert\Length(max: Vorausfuellen::MAX_TEXT)],
            ])
            ->add('url', UrlType::class, [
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

    /**
     * Die Orte aus dem Textfeld: je einer pro Zeile, leere Zeilen und doppelte fallen weg.
     *
     * @return list<string>
     */
    public static function orte(?string $text): array
    {
        $orte = [];
        foreach (preg_split('/\R/u', $text ?? '') ?: [] as $zeile) {
            $ort = trim((string) preg_replace('/\s+/u', ' ', $zeile));
            if ('' !== $ort) {
                $orte[mb_strtolower($ort)] ??= $ort;
            }
        }

        return array_values($orte);
    }

    public static function ortePruefen(mixed $wert, ExecutionContextInterface $kontext): void
    {
        $orte = self::orte(\is_string($wert) ? $wert : null);
        if (\count($orte) > Vorausfuellantwort::MAX_ORTE) {
            $kontext->buildViolation(\sprintf('Höchstens %d Orte.', Vorausfuellantwort::MAX_ORTE))->addViolation();
        }
        foreach ($orte as $ort) {
            if (mb_strlen($ort) > 255) {
                $kontext->buildViolation('Ein Ort darf höchstens 255 Zeichen lang sein.')->addViolation();

                return;
            }
        }
    }
}
