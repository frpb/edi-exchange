<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints as Assert;

/** Sicherheitsabfrage des aktuellen Passworts vor kritischen Änderungen (z. B. MFA abschalten). */
class ConfirmPasswordType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('currentPassword', PasswordType::class, [
            'label' => 'Aktuelles Passwort',
            'attr' => ['autocomplete' => 'current-password'],
            'constraints' => [
                new Assert\NotBlank(message: 'Bitte das aktuelle Passwort eingeben.'),
                new UserPassword(message: 'Das Passwort ist falsch.'),
            ],
        ]);
    }
}
