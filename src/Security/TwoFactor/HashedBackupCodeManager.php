<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\TwoFactor;

use App\Entity\User;
use App\Enum\TwoFactorEvent;
use Override;
use Scheb\TwoFactorBundle\Model\PersisterInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The recovery codes of a member, stored hashed (config/packages/scheb_2fa.yaml): each code is hashed normalised (upper
 * case, without spaces nor dashes), so that it is typed in any case, with or without its dash. The codes of the former
 * format (8 characters) are still accepted.
 *
 * The 2FA form checks every code as a recovery code first, the 6 digits of the authenticator app and the answer of a
 * passkey included: only a code written like a recovery code goes through the hashes. scheb checks a code, then removes
 * it: the hash found by the check is kept for its removal, so that each hash is verified once.
 */
final class HashedBackupCodeManager implements BackupCodeManagerInterface
{
    /** The hasher of the codes: config/packages/security.yaml */
    public const string HASHER = 'backup_code';

    /** @var array{int, string, string}|null The member (object id), the normalised code and the hash it matched */
    private ?array $lastMatch = null;

    public function __construct(
        private readonly PasswordHasherFactoryInterface $hasherFactory,
        private readonly PersisterInterface $persister,
        private readonly TwoFactorNotifier $notifier,
    ) {
    }

    /**
     * The hashes to store in place of the codes, in their order
     *
     * @param list<string> $codes
     *
     * @return list<string>
     */
    public function hash(array $codes): array
    {
        $hasher = $this->getHasher();

        return array_map(static fn (string $code): string => $hasher->hash(self::normalize($code)), $codes);
    }

    #[Override]
    public function isBackupCode(object $user, string $code): bool
    {
        return null !== $this->findHash($user, $code);
    }

    #[Override]
    public function invalidateBackupCode(object $user, string $code): void
    {
        $hash = $this->findHash($user, $code);
        if (!$user instanceof User || null === $hash) {
            return;
        }

        $user->removeBackupCode($hash);
        $this->lastMatch = null;
        $this->persister->persist($user);
        $this->notifier->notify($user, TwoFactorEvent::BackupCodeUsed, ['remaining' => $user->countBackupCodes()]);
    }

    /**
     * " abcde-fghjk ", "ABCDE FGHJK" and "ABCDEFGHJK" are the code ABCDE-FGHJK. No look-alike is mapped (O to 0, I to
     * 1): the former codes may hold those letters
     */
    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/u', '', $code));
    }

    private function findHash(object $user, string $code): ?string
    {
        $code = self::normalize($code);
        if (!$user instanceof User || 1 !== preg_match('/^(?:[A-Z0-9]{8}|[A-Z0-9]{10})$/', $code)) {
            return null;
        }

        if (null !== $this->lastMatch && [spl_object_id($user), $code] === [$this->lastMatch[0], $this->lastMatch[1]]
            && \in_array($this->lastMatch[2], $user->getBackupCodes() ?? [], true)) {
            return $this->lastMatch[2];
        }

        $hasher = $this->getHasher();
        foreach ($user->getBackupCodes() ?? [] as $hash) {
            if ($hasher->verify($hash, $code)) {
                $this->lastMatch = [spl_object_id($user), $code, $hash];

                return $hash;
            }
        }

        return null;
    }

    private function getHasher(): PasswordHasherInterface
    {
        return $this->hasherFactory->getPasswordHasher(self::HASHER);
    }
}
