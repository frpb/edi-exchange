<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/** Bestätigung der MFA-Einrichtung mit dem ersten Code aus der Authenticator-App. */
class MfaCodeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('code', TextType::class, [
            'label' => '6-stelliger Code aus der App',
            'attr' => [
                'autocomplete' => 'one-time-code',
                'inputmode' => 'numeric',
                'pattern' => '[0-9 ]*',
                'maxlength' => 7,
                'class' => 'mfa-code-input',
                'autofocus' => true,
            ],
            'constraints' => [
                new Assert\NotBlank(message: 'Bitte den Code aus der App eingeben.'),
            ],
        ]);
    }
}
