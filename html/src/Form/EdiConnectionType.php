<?php

namespace App\Form;

use App\Entity\EdiConnection;
use App\Enum\AuthType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class EdiConnectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = $options['is_edit'];
        $keepHint = $isEdit ? 'Leer lassen, um den gespeicherten Wert beizubehalten.' : null;

        $builder
            ->add('name', TextType::class, ['label' => 'Name'])
            ->add('active', CheckboxType::class, ['label' => 'Aktiv (wird automatisch abgerufen)', 'required' => false])
            ->add('debugLog', CheckboxType::class, [
                'label' => 'Debug-Protokoll',
                'required' => false,
                'help' => 'Auch Läufe ohne Dateiübertragung im Protokoll eintragen („Verbunden“). Erzeugt viele Einträge – nur zur Fehlersuche einschalten.',
            ])
            ->add('host', TextType::class, ['label' => 'Host', 'attr' => ['placeholder' => 'sftp.partner.de']])
            ->add('port', IntegerType::class, ['label' => 'Port'])
            ->add('username', TextType::class, ['label' => 'Benutzer'])
            ->add('authType', EnumType::class, [
                'class' => AuthType::class,
                'choice_label' => fn (AuthType $a) => $a->label(),
                'label' => 'Anmeldung per',
                'expanded' => true,
            ])
            ->add('plainPassword', PasswordType::class, [
                'label' => 'Passwort',
                'mapped' => false,
                'required' => false,
                'help' => $keepHint,
                'attr' => ['autocomplete' => 'new-password'],
            ])
            ->add('privateKey', TextareaType::class, [
                'label' => 'Private Key (OpenSSH/PEM/PuTTY)',
                'mapped' => false,
                'required' => false,
                'help' => $keepHint,
                'attr' => ['rows' => 6, 'class' => 'font-monospace', 'placeholder' => '-----BEGIN OPENSSH PRIVATE KEY-----'],
            ])
            ->add('privateKeyPassphrase', PasswordType::class, [
                'label' => 'Passphrase des Keys (optional)',
                'mapped' => false,
                'required' => false,
                'help' => $keepHint,
                'attr' => ['autocomplete' => 'new-password'],
            ])
            ->add('hostKeyFingerprint', TextType::class, [
                'label' => 'Host-Key-Fingerprint',
                'required' => false,
                'help' => 'Format SHA256:… – leer lassen, dann wird der Key beim ersten Verbindungsaufbau übernommen.',
            ])
            ->add('rootDirectory', TextType::class, [
                'label' => 'Lokales Root-Verzeichnis',
                'help' => 'Ordnername unterhalb des EDI-Datenverzeichnisses, z. B. "partner-mueller".',
            ])
            ->add('remoteRootDirectory', TextType::class, [
                'label' => 'Remote-Root-Verzeichnis',
                'empty_data' => '/',
                'attr' => ['placeholder' => '/home/partner/edi'],
                'help' => 'Verzeichnis auf dem SFTP-Server, unter dem alle ein- und ausgehenden Verzeichnisse liegen. Ohne führenden "/" relativ zum Login-Verzeichnis.',
            ])
            ->add('intervalMinutes', IntegerType::class, ['label' => 'Intervall (Minuten)'])
            ->add('timeoutSeconds', IntegerType::class, ['label' => 'Timeout (Sekunden)'])
            ->add('directories', CollectionType::class, [
                'entry_type' => EdiDirectoryType::class,
                'entry_options' => ['label' => false],
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'label' => false,
                'prototype' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EdiConnection::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
