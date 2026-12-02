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
use Webauthn\Bundle\Repository\CanSaveCredentialRecord;
use Webauthn\Bundle\Repository\PublicKeyCredentialSourceRepositoryInterface;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The passkeys of the login without password, web-auth's credential_repository (config/packages/webauthn.yaml): found by
 * their credential id before anyone is logged in, where jbtronics only looks among the current member's
 */
final readonly class PasskeyCredentialRepository implements PublicKeyCredentialSourceRepositoryInterface, CanSaveCredentialRecord
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return WebauthnKey[]
     */
    #[Override]
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        return $this->entityManager
            ->createQueryBuilder()
            ->select('k')
            ->from(WebauthnKey::class, 'k')
            ->where('k.userHandle = :userHandle')
            ->setParameter('userHandle', $publicKeyCredentialUserEntity->id)
            ->getQuery()
            ->getResult();
    }

    #[Override]
    public function findOneByCredentialId(string $publicKeyCredentialId): ?WebauthnKey
    {
        // The column is web-auth's base64 type, which a DQL parameter does not go through
        return $this->entityManager
            ->createQueryBuilder()
            ->select('k')
            ->from(WebauthnKey::class, 'k')
            ->where('k.publicKeyCredentialId = :credentialId')
            ->setParameter('credentialId', base64_encode($publicKeyCredentialId))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The check of the assertion updated the managed passkey (signature counter, backup state)
     */
    #[Override]
    public function saveCredentialRecord(CredentialRecord $credentialRecord): void
    {
        $this->entityManager->flush();
    }
}
