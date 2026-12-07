<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\ChangePasswordType;
use App\Form\ConfirmPasswordType;
use App\Form\MfaCodeType;
use App\Security\MfaSetup;
use Symfony\Component\Form\FormError;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class AccountController extends AbstractController
{
    #[Route('/account/password', name: 'account_password', methods: ['GET', 'POST'])]
    public function changePassword(
        Request $request,
        #[CurrentUser] User $user,
        UserPasswordHasherInterface $hasher,
        EntityManagerInterface $em,
    ): Response {
        $form = $this->createForm(ChangePasswordType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->setPassword($hasher->hashPassword($user, $form->get('newPassword')->getData()));
            $em->flush();
            $this->addFlash('success', 'Dein Passwort wurde geändert.');

            return $this->redirectToRoute('account_password');
        }

        return $this->render('account/password.html.twig', ['form' => $form, 'user' => $user]);
    }

    private const SESSION_PENDING_SECRET = 'mfa_setup_secret';
    private const SESSION_NEW_BACKUP_CODES = 'mfa_new_backup_codes';

    /** Zwei-Faktor-Anmeldung: Status, Einrichtung, Backup-Codes, Abschalten */
    #[Route('/account/mfa', name: 'account_mfa', methods: ['GET', 'POST'])]
    public function mfa(Request $request, #[CurrentUser] User $user, MfaSetup $mfa): Response
    {
        $session = $request->getSession();

        if ($user->isMfaEnabled()) {
            $session->remove(self::SESSION_PENDING_SECRET);

            $regenerateForm = $this->container->get('form.factory')->createNamed('mfa_regenerate', ConfirmPasswordType::class);
            $disableForm = $this->container->get('form.factory')->createNamed('mfa_disable', ConfirmPasswordType::class);
            $regenerateForm->handleRequest($request);
            $disableForm->handleRequest($request);

            if ($regenerateForm->isSubmitted() && $regenerateForm->isValid()) {
                $session->set(self::SESSION_NEW_BACKUP_CODES, $mfa->regenerateBackupCodes($user));

                return $this->redirectToRoute('account_mfa_backup_codes');
            }
            if ($disableForm->isSubmitted() && $disableForm->isValid()) {
                $mfa->disable($user);
                $this->addFlash('warning', 'Die Zwei-Faktor-Anmeldung wurde ausgeschaltet.');

                return $this->redirectToRoute('account_mfa');
            }

            return $this->render('account/mfa.html.twig', [
                'user' => $user,
                'regenerateForm' => $regenerateForm,
                'disableForm' => $disableForm,
            ]);
        }

        // --- Einrichtung: Geheimnis bleibt bis zur Bestätigung nur in der Session ---
        $secret = $session->get(self::SESSION_PENDING_SECRET);
        if (!\is_string($secret) || '' === $secret || $request->query->getBoolean('neu')) {
            $secret = $mfa->generateSecret();
            $session->set(self::SESSION_PENDING_SECRET, $secret);
        }

        $form = $this->createForm(MfaCodeType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($mfa->checkCode($user, $secret, (string) $form->get('code')->getData())) {
                $session->remove(self::SESSION_PENDING_SECRET);
                $session->set(self::SESSION_NEW_BACKUP_CODES, $mfa->enable($user, $secret));
                $this->addFlash('success', 'Die Zwei-Faktor-Anmeldung ist jetzt aktiv.');

                return $this->redirectToRoute('account_mfa_backup_codes');
            }
            $form->get('code')->addError(new FormError('Der Code stimmt nicht. Bitte den aktuellen Code aus der App eingeben (Uhrzeit des Handys prüfen).'));
        }

        $uri = $mfa->getProvisioningUri($user, $secret);

        return $this->render('account/mfa_setup.html.twig', [
            'user' => $user,
            'form' => $form,
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qrCode' => $mfa->getQrCodeSvg($uri),
        ]);
    }

    /** Zeigt neu erzeugte Backup-Codes genau einmal an. */
    #[Route('/account/mfa/backup-codes', name: 'account_mfa_backup_codes', methods: ['GET'])]
    public function backupCodes(Request $request, #[CurrentUser] User $user): Response
    {
        $codes = $request->getSession()->remove(self::SESSION_NEW_BACKUP_CODES);
        if (!\is_array($codes) || [] === $codes) {
            return $this->redirectToRoute('account_mfa');
        }

        $response = $this->render('account/mfa_backup_codes.html.twig', ['user' => $user, 'codes' => $codes]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
