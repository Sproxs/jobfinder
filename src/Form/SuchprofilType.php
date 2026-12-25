<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\RemoteModus;
use App\Service\Suchprofil\Listeneingabe;
use App\Service\Suchprofil\SuchprofilAngaben;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Listen werden als Text mit einem Eintrag pro Zeile eingegeben (siehe Listeneingabe).
 *
 * @extends AbstractType<SuchprofilAngaben>
 */
final class SuchprofilType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Name',
                'empty_data' => '',
            ])
            ->add('aktiv', CheckboxType::class, [
                'label' => 'Aktiv',
                'required' => false,
                'row_attr' => ['class' => 'ankreuzen'],
                'help' => 'Nur aktive Suchprofile werden beim Einsammeln und Sichten berücksichtigt.',
            ])
            ->add('inTagesmail', CheckboxType::class, [
                'label' => 'Treffer in die Tagesmail',
                'required' => false,
                'row_attr' => ['class' => 'ankreuzen'],
                'help' => 'Ohne Häkchen kommen Treffer, die nur dieses Suchprofil erfüllen, nicht in die Tagesmail. In der Trefferliste stehen sie trotzdem. Gilt für künftige Treffer: Schon geprüfte kommen nicht nach.',
            ])
            ->add('keywords', TextareaType::class, [
                'label' => 'Keywords',
                'help' => 'Ein Keyword pro Zeile. Trifft, wenn ein Wort in Titel oder Text damit beginnt, ohne Rücksicht auf Groß/klein. Mehrere Wörter gelten als Phrase. Synonyme gibt es nicht.',
                'attr' => ['rows' => 5],
            ])
            ->add('ausschlussKeywords', TextareaType::class, [
                'label' => 'Ausschluss-Keywords',
                'required' => false,
                'help' => 'Ein Keyword pro Zeile. Steht eines davon im Titel, fällt die Stelle heraus.',
                'attr' => ['rows' => 3],
            ])
            ->add('remoteModus', EnumType::class, [
                'class' => RemoteModus::class,
                'label' => 'Remote-Modus',
                'expanded' => true,
                'attr' => ['class' => 'auswahl'],
                'choice_label' => static fn (RemoteModus $modus): string => $modus->bezeichnung(),
            ])
            ->add('umkreisKm', IntegerType::class, [
                'label' => 'Umkreis in km',
                'required' => false,
                'invalid_message' => 'Gib den Umkreis als ganze Zahl an.',
                'help' => 'Um deinen Wohnort aus dem Kandidatenprofil. Bei „nur remote“ gibt es keinen Umkreis.',
                'attr' => ['min' => 1, 'inputmode' => 'numeric'],
            ])
            ->add('mindestgehalt', IntegerType::class, [
                'label' => 'Mindestgehalt in € (Jahresbrutto, Vollzeit)',
                'required' => false,
                'invalid_message' => 'Gib das Mindestgehalt als ganze Zahl in Euro an.',
                'help' => 'Schließt nur Stellen aus, deren Quelle ein niedrigeres Gehalt eindeutig angibt. Leer lassen für kein Minimum.',
                'attr' => ['min' => 0, 'step' => 1000, 'inputmode' => 'numeric'],
            ])
            ->add('vermittlerAusschliessen', CheckboxType::class, [
                'label' => 'Vermittlerstellen ausschließen',
                'required' => false,
                'row_attr' => ['class' => 'ankreuzen'],
                'help' => 'Stellen, die eine Zeitarbeitsfirma oder ein Personalvermittler im Auftrag ausschreibt.',
            ])
            ->add('ausgeschlosseneFirmen', TextareaType::class, [
                'label' => 'Ausgeschlossene Firmen',
                'required' => false,
                'help' => 'Eine Firma pro Zeile.',
                'attr' => ['rows' => 3],
            ])
            ->add('ausgeschlosseneBranchen', TextareaType::class, [
                'label' => 'Ausgeschlossene Branchen',
                'required' => false,
                'help' => 'Eine Branche pro Zeile. Ist die Branche einer Stelle unbekannt, wird sie durchgelassen.',
                'attr' => ['rows' => 3],
            ]);

        $liste = new CallbackTransformer(
            self::alsText(...),
            static fn (?string $eingabe): array => Listeneingabe::zerlegen($eingabe ?? ''),
        );
        foreach (['keywords', 'ausschlussKeywords', 'ausgeschlosseneFirmen', 'ausgeschlosseneBranchen'] as $feld) {
            $builder->get($feld)->addModelTransformer($liste);
        }
    }

    /**
     * @param list<string>|null $eintraege
     */
    private static function alsText(?array $eintraege): string
    {
        return Listeneingabe::zusammenfuegen($eintraege ?? []);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => SuchprofilAngaben::class,
        ]);
    }
}
