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

namespace Espo\Classes\FieldProcessing\OAuthAccount;

use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Utils\Log;
use Espo\Entities\OAuthAccount;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Tools\OAuth\ConfigDataProvider;

/**
 * @implements Loader<OAuthAccount>
 */
class DataLoader implements Loader
{
    public function __construct(
        private ConfigDataProvider $configDataProvider,
        private EntityManager $entityManager,
        private Log $log,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (!$entity->get('providerId')) {
            return;
        }

        /** @var OAuthAccount $entity */
        $provider = $entity->getProvider();
        if (!$provider) {
            return;
        }

        // 1. Resolve and normalize scopes
        $scopeList = [];
        foreach ($provider->getScopes() as $scopeItem) {
            $parts = preg_split('/[\s,]+/', trim($scopeItem), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($parts as $part) {
                if ($part && !in_array($part, $scopeList, true)) {
                    $scopeList[] = $part;
                }
            }
        }

        $endpoint = $provider->getAuthorizationEndpoint();
        $isMicrosoft = str_contains($endpoint, 'login.microsoftonline.com');

        // Ensure offline_access is present for Microsoft Entra to obtain refresh tokens
        if ($isMicrosoft && !in_array('offline_access', $scopeList, true)) {
            $scopeList[] = 'offline_access';
        }

        $scope = implode(' ', $scopeList);

        // 2. Resolve login_hint
        $loginHint = $entity->get('loginHint');
        if (empty($loginHint) && $entity->get('userId')) {
            $user = $entity->getUser();
            if ($user) {
                $email = $user->getEmailAddress();
                if ($email) {
                    $loginHint = $email;
                } elseif (filter_var($user->getUserName(), FILTER_VALIDATE_EMAIL)) {
                    $loginHint = $user->getUserName();
                }
            }
        }

        // Check if an EmailAccount or InboundEmail references this OAuthAccount
        if (empty($loginHint)) {
            $emailAccount = $this->entityManager->getRDBRepository('EmailAccount')
                ->where(['oAuthAccountId' => $entity->getId()])
                ->findOne();
            if ($emailAccount && $emailAccount->get('emailAddress')) {
                $loginHint = $emailAccount->get('emailAddress');
            }
        }
        if (empty($loginHint)) {
            $inboundEmail = $this->entityManager->getRDBRepository('InboundEmail')
                ->where(['oAuthAccountId' => $entity->getId()])
                ->findOne();
            if ($inboundEmail && $inboundEmail->get('emailAddress')) {
                $loginHint = $inboundEmail->get('emailAddress');
            }
        }

        // 3. Resolve prompt and additional authorization params
        $prompt = $provider->getAuthorizationPrompt();
        $authParams = (array) ($provider->getAuthorizationParams() ?? []);

        if ($isMicrosoft) {
            if (!empty($loginHint)) {
                // Microsoft forbids combining prompt=select_account with login_hint.
                // When login_hint is provided, avoid prompt=select_account and avoid silent prompt=none.
                if ($prompt === 'select_account' || $prompt === 'none' || empty($prompt)) {
                    $prompt = null;
                }
                $authParams['login_hint'] = $loginHint;
            } else {
                // When login_hint is missing, avoid silent prompt=none to prevent AADSTS16000.
                if ($prompt === 'none' || empty($prompt)) {
                    $prompt = 'select_account';
                }
            }
        } else {
            if (!empty($loginHint) && !isset($authParams['login_hint'])) {
                $authParams['login_hint'] = $loginHint;
            }
            if ($prompt === 'none') {
                $prompt = null;
            }
        }

        // 4. Generate cryptographically secure state token for CSRF validation
        $state = bin2hex(random_bytes(16));

        $data = [
            'endpoint' => $endpoint,
            'clientId' => $provider->getClientId(),
            'redirectUri' => $this->configDataProvider->getRedirectUri(),
            'scope' => $scope,
            'prompt' => $prompt,
            'params' => !empty($authParams) ? (object) $authParams : null,
            'state' => $state,
            'loginHint' => $loginHint,
        ];

        $entity->set('data', $data);

        // 5. Diagnostic Logging (Redacted)
        $tenantId = null;
        if (preg_match('#login\.microsoftonline\.com/([^/]+)/#i', $endpoint, $m)) {
            $tenantId = $m[1];
        }

        $logMessage = sprintf(
            "OAuth: Authorization request prepared. Account: %s (%s), Provider: %s, Endpoint: %s, Tenant: %s, ClientId: %s, RedirectUri: %s, Scopes: [%s], Prompt: %s, HasLoginHint: %s",
            $entity->getId(),
            $entity->get('name'),
            $provider->getId(),
            $endpoint,
            $tenantId ?? 'none',
            $provider->getClientId(),
            $data['redirectUri'],
            $scope,
            $prompt ?? '(omitted)',
            !empty($loginHint) ? 'yes' : 'no'
        );

        $this->log->warning($logMessage);
    }
}
