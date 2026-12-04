<?php

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use App\Entity\User;
use Doctrine\ORM\Tools\SchemaTool;

trait DatabaseTrait
{
    protected static function resetDatabase(EntityManagerInterface $em): void
    {
        $tool = new SchemaTool($em);
        $meta = $em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);
    }

    protected static function createUser(EntityManagerInterface $em, string $username = 'admin', string $password = 'admin-passwort'): User
    {
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $user = new User($username);
        $user->setPassword($hasher->hashPassword($user, $password));
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
