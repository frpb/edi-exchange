<?php

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Benutzer anlegen bzw. bearbeiten (Benutzerverwaltung).
 * Beim Bearbeiten (Option "edit") ist der Benutzername fest und das Passwort optional.
 */
class UserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $edit = $options['edit'];

        if (!$edit) {
            $builder->add('username', TextType::class, [
                'label' => 'Benutzername',
                'attr' => ['autocomplete' => 'off', 'autofocus' => true, 'maxlength' => 100],
                'constraints' => [
                    new Assert\Regex(pattern: '/^[A-Za-z0-9._@-]+$/', message: 'Erlaubt sind Buchstaben, Ziffern sowie . _ @ -'),
                ],
            ]);
        }

        $builder
            ->add('admin', ChoiceType::class, [
                'label' => 'Berechtigung',
                'expanded' => true,
                'choices' => [
                    'Administrator – voller Funktionsumfang (Verbindungen anlegen/bearbeiten/löschen, Protokoll löschen, Benutzerverwaltung)' => true,
                    'Benutzer – Verbindungen und Protokoll ansehen, Verbindungen ein-/ausschalten' => false,
                ],
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'mapped' => false,
                'required' => !$edit,
                'invalid_message' => 'Die beiden Passwörter stimmen nicht überein.',
                'first_options' => [
                    'label' => $edit ? 'Neues Passwort (optional)' : 'Passwort',
                    'attr' => ['autocomplete' => 'new-password'],
                    'help' => $edit ? 'Leer lassen, um das Passwort nicht zu ändern.' : 'Mindestens 10 Zeichen. Der Benutzer kann es danach selbst ändern.',
                ],
                'second_options' => ['label' => $edit ? 'Neues Passwort wiederholen' : 'Passwort wiederholen', 'attr' => ['autocomplete' => 'new-password']],
                'constraints' => array_merge(
                    $edit ? [] : [new Assert\NotBlank(message: 'Bitte ein Passwort eingeben.')],
                    [new Assert\Length(min: 10, max: 4096, minMessage: 'Das Passwort muss mindestens {{ limit }} Zeichen lang sein.')],
                ),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'edit' => false]);
        $resolver->setAllowedTypes('edit', 'bool');
    }
}
