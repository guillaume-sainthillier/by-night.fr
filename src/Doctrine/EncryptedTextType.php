<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDbalType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\TextType;
use LogicException;
use Override;

/**
 * A secret stored encrypted (the TOTP secret of the authenticator app): "v1:" then, in base64, the nonce and the sodium
 * secretbox of the value under ENCRYPTION_KEY, which the Kernel hands over at boot. The prefix names the key's version,
 * for a rotation to come; a value without a known prefix is refused, never read as plain text.
 */
#[AsDbalType(self::NAME)]
final class EncryptedTextType extends TextType
{
    public const string NAME = 'encrypted_text';

    public const string PREFIX = 'v1:';

    private static ?string $base64Key = null;

    /**
     * The key in base64 (32 random bytes): ENCRYPTION_KEY, set by the Kernel at boot. Read on first use only, so that a
     * kernel booted without it (the cache warmup of the image build) still starts
     */
    public static function setKey(?string $base64Key): void
    {
        self::$base64Key = $base64Key;
    }

    #[Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . sodium_bin2base64($nonce . sodium_crypto_secretbox((string) $value, $nonce, self::getKey()), \SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    #[Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!\is_string($value) || !str_starts_with($value, self::PREFIX)) {
            throw ValueNotConvertible::new($value, self::NAME, 'The value is not encrypted with a known key version.');
        }

        $box = sodium_base642bin(substr($value, \strlen(self::PREFIX)), \SODIUM_BASE64_VARIANT_ORIGINAL);
        $plain = sodium_crypto_secretbox_open(substr($box, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($box, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::getKey());
        if (false === $plain) {
            throw ValueNotConvertible::new($value, self::NAME, 'The value does not open with ENCRYPTION_KEY.');
        }

        return $plain;
    }

    private static function getKey(): string
    {
        $key = null === self::$base64Key || '' === self::$base64Key ? '' : sodium_base642bin(self::$base64Key, \SODIUM_BASE64_VARIANT_ORIGINAL);
        if (\SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($key)) {
            throw new LogicException('ENCRYPTION_KEY must hold 32 random bytes in base64.');
        }

        return $key;
    }
}
