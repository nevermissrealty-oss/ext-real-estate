<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Modules\EliIndustrialCRM\Tools\ComposioClient;
use RuntimeException;

final class Connectors implements Action
{
    private const CONNECTORS = [
        'gmail' => ['COMPOSIO_GMAIL_AUTH_CONFIG', 'https://www.googleapis.com/auth/gmail.readonly'],
        'googlesheets' => ['COMPOSIO_SHEETS_AUTH_CONFIG', 'https://www.googleapis.com/auth/spreadsheets.readonly'],
        'googlecalendar' => ['COMPOSIO_CALENDAR_AUTH_CONFIG', 'https://www.googleapis.com/auth/calendar.readonly'],
    ];

    public function __construct(private User $user, private Config $config, private ComposioClient $client) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isRegular() && !$this->user->isAdmin()) {
            throw new Forbidden();
        }
        $get = strtoupper($request->getMethod()) === 'GET';
        $input = (array) $request->getParsedBody();
        $toolkit = $input['connector'] ?? null;
        $operation = $input['operation'] ?? null;
        if (!$get && (!is_string($toolkit) || !isset(self::CONNECTORS[$toolkit]) ||
            !in_array($operation, ['connect', 'disconnect'], true))) {
            throw new BadRequest('Choose a supported connector and action.');
        }

        $site = rtrim((string) $this->config->get('siteUrl'), '/');
        $identityKey = (string) $this->config->get('cryptKey');
        $problem = match (true) {
            !$this->client->configured() => 'Composio API key is missing from the server. Ask your CRM administrator to configure it.',
            !filter_var($site, FILTER_VALIDATE_URL) || parse_url($site, PHP_URL_SCHEME) !== 'https' =>
                'Connections require an HTTPS CRM address.',
            $identityKey === '' => 'The server cannot verify connection ownership.',
            default => null,
        };
        $owner = hash_hmac('sha256', 'eli-composio:' . $this->user->getId(), $identityKey);

        if ($get) {
            $result = [];
            foreach (self::CONNECTORS as $key => [$variable]) {
                $id = trim((string) getenv($variable));
                $message = $problem ?? ($id === '' ? 'Ask your CRM administrator to configure this connector.' : null);
                $accounts = [];
                try {
                    if ($message === null) {
                        $accounts = $this->client->accounts($owner, $key, $id);
                    }
                } catch (RuntimeException) {
                    $message = 'Connector status is temporarily unavailable.';
                }
                $result[$key] = [
                    'connected' => in_array('ACTIVE', $accounts, true),
                    'pending' => count($accounts) > 0 && !in_array('ACTIVE', $accounts, true),
                    'message' => $message,
                ];
            }
            return $this->response($result);
        }

        [$variable, $scope] = self::CONNECTORS[$toolkit];
        $id = trim((string) getenv($variable));
        if ($problem || $id === '') {
            return $this->response(['message' => $problem ?? 'Ask your CRM administrator to configure this connector.']);
        }
        try {
            // Resolve accounts on the server for the signed-in user. No client-supplied account IDs are accepted.
            $accounts = $this->client->accounts($owner, $toolkit, $id);
            if ($operation === 'disconnect') {
                foreach (array_keys($accounts) as $account) {
                    $this->client->revoke($account);
                }
                return $this->response(['message' => 'Disconnected.']);
            }
            if ($accounts) {
                return $this->response(['message' => 'A connection already exists or is awaiting authorization. Refresh or disconnect it first.']);
            }
            $config = $this->client->authConfig($id);
            $scopes = $config['credentials']['scopes'] ?? null;
            $scopes = is_string($scopes) ? preg_split('/[\s,]+/', trim($scopes)) : $scopes;
            if (($config['id'] ?? null) !== $id || ($config['toolkit']['slug'] ?? null) !== $toolkit ||
                ($config['type'] ?? null) !== 'custom' || ($config['is_composio_managed'] ?? null) !== false ||
                ($config['auth_scheme'] ?? null) !== 'OAUTH2' || ($config['status'] ?? null) !== 'ENABLED' ||
                $scopes !== [$scope]) {
                return $this->response(['message' => 'A verified read-only Google authorization configuration is required.']);
            }
            return $this->response(['authorizationUrl' => $this->client->connect($owner, $id, $site . '/#EliConnectors')]);
        } catch (RuntimeException) {
            return $this->response(['message' => 'The connector service could not complete the request. Try refreshing.']);
        }
    }

    private function response(array $data): Response
    {
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
