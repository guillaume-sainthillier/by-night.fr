<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Manager\Security;

use App\Factory\UserFactory;
use App\Factory\WebauthnKeyFactory;
use App\Manager\Security\TwoFactorManager;
use App\Tests\AppKernelTestCase;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function Zenstruck\Foundry\Persistence\refresh;

#[RequiresPhpExtension('mjml')]
final class TwoFactorManagerTest extends AppKernelTestCase
{
    public function testEachChangeIsSavedAndEmailedToTheMember(): void
    {
        $member = UserFactory::createOne();

        $this->manager()->saveRecoveryCodes($member, ['AAAAA-BBBBB', 'CCCCC-DDDDD']);
        $this->manager()->enableTotp($member, TOTP::generate()->getSecret());

        refresh($member);
        self::assertCount(2, $member->getBackupCodes() ?? []);
        self::assertTrue($member->isGoogleAuthenticatorEnabled());
        self::assertEmailCount(2);
    }

    public function testTheRecoveryCodesGoWithTheLastFactor(): void
    {
        $member = UserFactory::new()->withBackupCodes('AAAAA-BBBBB')->create(['googleAuthenticatorSecret' => TOTP::generate()->getSecret()]);
        $key = WebauthnKeyFactory::createOne(['user' => $member, 'name' => 'iPhone']);
        refresh($member);

        $this->manager()->disableTotp($member);
        self::assertTrue($member->isBackupCodeEnabled());

        $this->manager()->removePasskey($member, $key);
        refresh($member);
        self::assertNull($member->getBackupCodes());
        self::assertEmailCount(2);
    }

    private function manager(): TwoFactorManager
    {
        return self::getContainer()->get(TwoFactorManager::class);
    }
}
