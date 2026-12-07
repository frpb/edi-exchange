<?php

namespace App\Form;

use App\Entity\EdiDirectory;
use App\Enum\Direction;
use App\Enum\RemoteAfterDownload;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class EdiDirectoryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('direction', EnumType::class, [
                'class' => Direction::class,
                'choice_label' => fn (Direction $d) => $d->label(),
                'label' => 'Richtung',
            ])
            ->add('remotePath', TextType::class, [
                'label' => 'Remote-Verzeichnis (relativ zum Remote-Root)',
                'required' => false,
                'empty_data' => '',
                'attr' => ['placeholder' => 'out'],
            ])
            ->add('localPath', TextType::class, [
                'label' => 'Lokales Verzeichnis (relativ zum Root)',
                'attr' => ['placeholder' => 'in'],
            ])
            ->add('filePattern', TextType::class, [
                'label' => 'Dateimuster',
                'required' => false,
                'empty_data' => '*',
                'attr' => ['placeholder' => '*'],
            ])
            ->add('remoteAfterDownload', EnumType::class, [
                'class' => RemoteAfterDownload::class,
                'choice_label' => fn (RemoteAfterDownload $r) => $r->label(),
                'label' => 'Nach Download (nur eingehend)',
            ])
            ->add('uploadWithTempName', CheckboxType::class, [
                'label' => 'Als .part hochladen und danach umbenennen (nur ausgehend)',
                'required' => false,
            ])
            ->add('priority', IntegerType::class, [
                'label' => 'Priorität',
                'empty_data' => '10',
                'attr' => ['min' => 0, 'max' => 9999],
                'help' => 'Kleinere Zahl wird zuerst übertragen.',
            ])
            ->add('overwriteExisting', CheckboxType::class, [
                'label' => 'Dateien überschreiben',
                'required' => false,
                'help' => 'Liegt eine gleichnamige Datei bereits im Zielverzeichnis, wird sie ersetzt. Aus: Die Datei wird übersprungen und bleibt an der Quelle liegen.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => EdiDirectory::class]);
    }
}
