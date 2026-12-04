<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Enum;

/**
 * A change of a member's second factors, which they hear of by e-mail and the security log records
 * (App\Security\TwoFactor\TwoFactorNotifier)
 */
enum TwoFactorEvent: string
{
    case TotpEnabled = 'totp_enabled';
    case TotpDisabled = 'totp_disabled';
    case PasskeyAdded = 'passkey_added';
    case PasskeyRemoved = 'passkey_removed';
    case BackupCodesRegenerated = 'backup_codes_regenerated';
    case BackupCodesRemoved = 'backup_codes_removed';
    case BackupCodeUsed = 'backup_code_used';
    case Reset = 'reset';

    public function subject(): string
    {
        return match ($this) {
            self::TotpEnabled => "Application d'authentification activée",
            self::TotpDisabled => "Application d'authentification désactivée",
            self::PasskeyAdded => "Nouvelle clé d'accès",
            self::PasskeyRemoved => "Clé d'accès supprimée",
            self::BackupCodesRegenerated => 'Nouveaux codes de secours',
            self::BackupCodesRemoved => 'Codes de secours supprimés',
            self::BackupCodeUsed => 'Code de secours utilisé',
            self::Reset => 'La double authentification de votre compte est désactivée',
        };
    }

    /**
     * The icon of the e-mail: assets/images/email/icon-<name>.png
     */
    public function icon(): string
    {
        return match ($this) {
            self::TotpEnabled, self::PasskeyAdded, self::BackupCodesRegenerated => 'check',
            self::BackupCodeUsed => 'key',
            default => 'info',
        };
    }
}
