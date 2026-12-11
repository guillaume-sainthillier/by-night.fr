<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Manager\Security;

use App\Entity\User;
use App\Entity\WebauthnKey;
use App\Enum\TwoFactorEvent;
use App\Security\TwoFactor\HashedBackupCodeManager;
use App\Security\TwoFactor\TwoFactorNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Webauthn\CredentialRecord;

/**
 * The changes a member makes to their second factors: each is saved, then e-mailed to them (TwoFactorNotifier). The
 * recovery codes go with the last factor (User::dropBackupCodesWithoutSecondFactor()). Every method flushes.
 */
final readonly class TwoFactorManager
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TwoFactorNotifier $notifier,
        private HashedBackupCodeManager $backupCodeManager,
    ) {
    }

    /**
     * @param list<string> $codes the codes shown to the member, replacing the previous ones
     */
    public function saveRecoveryCodes(User $user, array $codes): void
    {
        $user->setBackupCodes($this->backupCodeManager->hash($codes));
        $this->save($user, TwoFactorEvent::BackupCodesRegenerated);
    }

    public function removeRecoveryCodes(User $user): void
    {
        $user->setBackupCodes(null);
        $this->save($user, TwoFactorEvent::BackupCodesRemoved);
    }

    /**
     * @param string $secret the secret of the authenticator app, once its first code was right
     */
    public function enableTotp(User $user, string $secret): void
    {
        $user->setGoogleAuthenticatorSecret($secret);
        $this->save($user, TwoFactorEvent::TotpEnabled);
    }

    public function disableTotp(User $user): void
    {
        $user->setGoogleAuthenticatorSecret(null);
        $this->save($user, TwoFactorEvent::TotpDisabled);
    }

    /**
     * @param CredentialRecord $record the passkey the browser created, once checked
     */
    public function addPasskey(User $user, CredentialRecord $record, string $name): void
    {
        WebauthnKey::register($record, $user, $name);
        $this->save($user, TwoFactorEvent::PasskeyAdded, ['name' => $name]);
    }

    /**
     * Its new name: no e-mail, the factor stays the same.
     */
    public function renamePasskey(WebauthnKey $key): void
    {
        $this->entityManager->flush();
    }

    public function removePasskey(User $user, WebauthnKey $key): void
    {
        $user->removeWebauthnKey($key);
        $this->save($user, TwoFactorEvent::PasskeyRemoved, ['name' => $key->getName()]);
    }

    /**
     * @param array<string, string> $details
     */
    private function save(User $user, TwoFactorEvent $event, array $details = []): void
    {
        $this->entityManager->flush();
        $this->notifier->notify($user, $event, $details);
    }
}
