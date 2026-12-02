<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use App\Entity\WebauthnKey;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The owner of a passkey, web-auth's user_repository (config/packages/webauthn.yaml): the member of the passkey carrying
 * the handle the authenticator answered. Through the passkey, not the member's current handle, so that one registered
 * under the former handle (the id) still logs its member in. Its name is the identifier the firewall's user provider
 * loads: the e-mail, which a member a network logged in without one does not have
 */
final readonly class PasskeyUserEntityRepository implements PublicKeyCredentialUserEntityRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The login asks for no username: every request goes without one
     */
    #[Override]
    public function findOneByUsername(string $username): ?PublicKeyCredentialUserEntity
    {
        return null;
    }

    #[Override]
    public function findOneByUserHandle(string $userHandle): ?PublicKeyCredentialUserEntity
    {
        /** @var WebauthnKey|null $key */
        $key = $this->entityManager
            ->createQueryBuilder()
            ->select('k')
            ->from(WebauthnKey::class, 'k')
            ->where('k.userHandle = :userHandle')
            ->setParameter('userHandle', $userHandle)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        $user = $key?->getUser();
        if (null === $user || \in_array($user->getEmail(), [null, ''], true)) {
            return null;
        }

        $userEntity = $user->getWebAuthnUser();

        return PublicKeyCredentialUserEntity::create($userEntity->name, $userHandle, $userEntity->displayName, $userEntity->icon);
    }
}
