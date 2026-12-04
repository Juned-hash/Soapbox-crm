<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace Espo\Tools\OAuth;

use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Log;
use Espo\Entities\OAuthAccount;
use Espo\ORM\EntityManager;
use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;

class ConnectionService
{
    public function __construct(
        private EntityManager $entityManager,
        private GenericProviderFactory $genericProviderFactory,
        private TokenSetter $tokenSetter,
        private ConfigDataProvider $configDataProvider,
        private Log $log,
    ) {}

    /**
     * @throws Forbidden
     * @throws Error
     */
    public function connect(OAuthAccount $account, string $code): void
    {
        $provider = $account->getProvider();

        if (!$provider->isActive()) {
            throw new Forbidden("Provider is not active.");
        }

        $logMessage = sprintf(
            "OAuth: Exchanging authorization code for tokens. Account: %s (%s), Provider: %s, Endpoint: %s, ClientId: %s, RedirectUri: %s",
            $account->getId(),
            $account->get('name'),
            $provider->getId(),
            $provider->getTokenEndpoint(),
            $provider->getClientId(),
            $this->configDataProvider->getRedirectUri()
        );
        $this->log->warning($logMessage);

        $genericProvider = $this->genericProviderFactory->create($provider);

        try {
            $tokens = $genericProvider->getAccessToken('authorization_code', ['code' => $code]);
        } catch (GuzzleException $e) {
            $this->log->error("OAuth: Token request network error", [
                'accountId' => $account->getId(),
                'providerId' => $provider->getId(),
                'message' => $e->getMessage(),
            ]);

            throw new Error("Token request error: " . $e->getMessage(), 500, $e);
        } catch (IdentityProviderException $e) {
            $responseBody = $e->getResponseBody();
            $errorMsg = sprintf(
                "OAuth: Token request identity provider error. Account: %s, Provider: %s, Error: %s, Description: %s, CorrelationId: %s, Timestamp: %s",
                $account->getId(),
                $provider->getId(),
                is_array($responseBody) ? ($responseBody['error'] ?? 'none') : 'none',
                is_array($responseBody) ? ($responseBody['error_description'] ?? 'none') : 'none',
                is_array($responseBody) ? ($responseBody['correlation_id'] ?? 'none') : 'none',
                is_array($responseBody) ? ($responseBody['timestamp'] ?? 'none') : 'none'
            );
            $this->log->error($errorMsg);

            throw new Error("Token request response error: " . $e->getMessage(), 500, $e);
        }

        $this->tokenSetter->set($account, $tokens);

        $this->entityManager->saveEntity($account);

        $successMsg = sprintf(
            "OAuth: Token exchange successful. Account: %s (%s), Provider: %s, HasAccessToken: %s, HasRefreshToken: %s, ExpiresAt: %s",
            $account->getId(),
            $account->get('name'),
            $provider->getId(),
            !empty($tokens->getToken()) ? 'yes' : 'no',
            !empty($tokens->getRefreshToken()) ? 'yes' : 'no',
            $account->getExpiresAt()?->getString() ?? 'none'
        );
        $this->log->warning($successMsg);
    }

    public function disconnect(OAuthAccount $account): void
    {
        $this->log->warning("OAuth: Disconnecting account", [
            'accountId' => $account->getId(),
            'accountName' => $account->get('name'),
        ]);

        $account->setAccessToken(null);
        $account->setRefreshToken(null);
        $account->setExpiresAt(null);

        $this->entityManager->saveEntity($account);
    }
}
