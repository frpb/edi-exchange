<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Security\MfaSetup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Benutzerverwaltung (nur Administratoren, siehe access_control in security.yaml):
 * Benutzer anlegen, Berechtigung und Passwort ändern, MFA zurücksetzen, löschen.
 */
#[Route('/users')]
class UserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'user_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('user/index.html.twig', [
            'users' => $this->users->findBy([], ['username' => 'ASC']),
        ]);
    }

    #[Route('/new', name: 'user_new', methods: ['GET', 'POST'])]
    public function new(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $user = new User('', []);
        $form = $this->createForm(UserType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->setPassword($hasher->hashPassword($user, $form->get('plainPassword')->getData()));
            $this->em->persist($user);
            $this->em->flush();
            $this->addFlash('success', sprintf('Benutzer „%s“ wurde angelegt.', $user->getUsername()));

            return $this->redirectToRoute('user_index');
        }

        return $this->render('user/new.html.twig', ['form' => $form]);
    }

    #[Route('/{id}/edit', name: 'user_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, User $user, #[CurrentUser] User $me, UserPasswordHasherInterface $hasher): Response
    {
        // Eigenes Konto: Passwort nur mit Eingabe des aktuellen Passworts, die eigene Berechtigung
        // lässt sich nicht ändern (damit sich niemand versehentlich selbst die Admin-Rechte entzieht).
        if ($user->getId() === $me->getId()) {
            return $this->redirectToRoute('account_password');
        }

        $form = $this->createForm(UserType::class, $user, ['edit' => true]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $password = (string) $form->get('plainPassword')->getData();
            if ('' !== $password) {
                $user->setPassword($hasher->hashPassword($user, $password));
            }
            $this->em->flush();
            $this->addFlash('success', sprintf('Benutzer „%s“ gespeichert.', $user->getUsername()));

            return $this->redirectToRoute('user_index');
        }

        return $this->render('user/edit.html.twig', ['form' => $form, 'user' => $user]);
    }

    #[Route('/{id}/mfa-reset', name: 'user_mfa_reset', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function mfaReset(Request $request, User $user, MfaSetup $mfa): Response
    {
        if (!$this->isCsrfTokenValid('mfa-reset'.$user->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte erneut versuchen.');

            return $this->redirectToRoute('user_index');
        }
        $mfa->disable($user);
        $this->addFlash('warning', sprintf('Zwei-Faktor-Anmeldung für „%s“ wurde zurückgesetzt.', $user->getUsername()));

        return $this->redirectToRoute('user_index');
    }

    #[Route('/{id}/delete', name: 'user_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, User $user, #[CurrentUser] User $me): Response
    {
        if (!$this->isCsrfTokenValid('delete-user'.$user->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('danger', 'Die Sitzung ist abgelaufen. Bitte erneut versuchen.');
        } elseif ($user->getId() === $me->getId()) {
            $this->addFlash('danger', 'Du kannst dich nicht selbst löschen.');
        } else {
            $name = $user->getUsername();
            $this->em->remove($user);
            $this->em->flush();
            $this->addFlash('success', sprintf('Benutzer „%s“ wurde gelöscht.', $name));
        }

        return $this->redirectToRoute('user_index');
    }
}
