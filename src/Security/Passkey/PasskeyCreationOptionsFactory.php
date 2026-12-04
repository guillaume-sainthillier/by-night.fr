<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use App\Entity\User;
use Cose\Algorithms;
use Jbtronics\TFAWebauthn\Services\Helpers\WebAuthnRequestStorage;
use Jbtronics\TFAWebauthn\Services\WebauthnProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;

/**
 * The options of a new passkey, in place of jbtronics' generateRegistrationRequestAsJSON(): a discoverable passkey
 * (resident key required), which logs in without the e-mail; user verification preferred (a passkey without it still
 * serves as the second factor); no attestation; ES256 and RS256; the member's passkeys excluded, with their transports.
 * Stored where jbtronics' checkRegistrationResponse() reads them
 */
final readonly class PasskeyCreationOptionsFactory
{
    private const int TIMEOUT = 60000;

    public function __construct(
        #[Autowire(service: 'jbtronics_webauthn_tfa.webauthn_provider')]
        private WebauthnProvider $webauthnProvider,
        #[Autowire(service: 'jbtronics_webauthn_tfa.webauthn_request_storage')]
        private WebAuthnRequestStorage $requestStorage,
    ) {
    }

    public function createOptions(User $user): PublicKeyCredentialCreationOptions
    {
        $excludeCredentials = [];
        foreach ($user->getWebauthnKeys() as $key) {
            $excludeCredentials[] = $key->getPublicKeyCredentialDescriptor();
        }

        $options = PublicKeyCredentialCreationOptions::create(
            rp: $this->webauthnProvider->getPublicKeyCredentialRpEntity(),
            user: $user->getWebAuthnUser(),
            challenge: random_bytes(32),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::create('public-key', Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $excludeCredentials,
            timeout: self::TIMEOUT,
        );
        $this->requestStorage->setActiveRegistrationRequest($options);

        return $options;
    }

    /**
     * The options as the JSON of the form's data-webauthn-options
     */
    public function createJson(User $user): string
    {
        return $this->webauthnProvider->getWebauthnSerializer()->serialize($this->createOptions($user), 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => \JSON_THROW_ON_ERROR,
        ]);
    }
}
