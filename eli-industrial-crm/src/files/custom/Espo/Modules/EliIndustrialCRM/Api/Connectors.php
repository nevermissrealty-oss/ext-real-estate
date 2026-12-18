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
use Espo\Modules\EliIndustrialCRM\Tools\ConnectorCatalog;
use Espo\Modules\EliIndustrialCRM\Tools\ConnectorPreview;
use Espo\Modules\EliIndustrialCRM\Tools\Approvals;

final class Connectors implements Action
{
    public function __construct(
        private User $user,
        private Config $config,
        private ComposioClient $client,
        private ConnectorPreview $preview,
        private Approvals $approvals,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isRegular() && !$this->user->isAdmin()) {
            throw new Forbidden();
        }
        $get = strtoupper($request->getMethod()) === 'GET';
        $input = (array) $request->getParsedBody();
        $toolkit = $input['connector'] ?? null;
        $operation = $input['operation'] ?? null;
        if (!$get && $operation === 'preview') {
            return $this->response($this->preview->preview($input));
        }
        if (!$get && (!is_string($toolkit) || !isset(ConnectorCatalog::ITEMS[$toolkit]) ||
            !in_array($operation, ['connect', 'disconnect', 'read', 'draft'], true))) {
            throw new BadRequest('Choose a supported connector and action.');
        }

        if (!$get && $operation === 'draft') {
            return $this->response($this->approvals->prepareConnector($toolkit, $input));
        }

        $site = rtrim((string) $this->config->get('siteUrl'), '/');
        $identityKey = (string) $this->config->get('cryptKey');
        $problem = match (true) {
            !$this->client->configured() => 'Composio API key is missing from the server. Ask your CRM administrator to configure it.',
            !$this->client->fixture() && (!filter_var($site, FILTER_VALIDATE_URL) || parse_url($site, PHP_URL_SCHEME) !== 'https') =>
                'Connections require an HTTPS CRM address.',
            $identityKey === '' => 'The server cannot verify connection ownership.',
            default => null,
        };
        $owner = hash_hmac('sha256', 'eli-composio:' . $this->user->getId(), $identityKey);

        if ($get) {
            $result = [];
            foreach (ConnectorCatalog::ITEMS as $key => [$variable, $scopes, $label, $description]) {
                $id = $this->client->configId($key, $variable);
                $message = $this->problem($problem, $id, $scopes);
                $accounts = [];
                try {
                    if ($message === null) {
                        $accounts = $this->client->accounts($owner, $key, $id);
                    }
                } catch (RuntimeException) {
                    $message = 'Connector status is temporarily unavailable.';
                }
                $result[$key] = [
                    'label' => $label, 'description' => $description,
                    'reads' => ConnectorCatalog::reads($key), 'drafts' => ConnectorCatalog::DRAFTS[$key] ?? [],
                    'connected' => in_array('ACTIVE', $accounts, true),
                    'pending' => count($accounts) > 0 && !in_array('ACTIVE', $accounts, true),
                    'message' => $message,
                ];
            }
            return $this->response($result);
        }

        [$variable, $allowedScopes] = ConnectorCatalog::ITEMS[$toolkit];
        $id = $this->client->configId($toolkit, $variable);
        $problem = $this->problem($problem, $id, $allowedScopes);
        if ($problem) {
            return $this->response(['message' => $problem]);
        }
        try {
            // Resolve accounts on the server for the signed-in user. No client-supplied account IDs are accepted.
            $accounts = $this->client->accounts($owner, $toolkit, $id);
            if ($operation === 'disconnect') {
                foreach ($accounts as $account => $status) {
                    $this->client->disconnect($account, $status);
                }
                return $this->response(['message' => 'Disconnected.']);
            }
            if ($operation === 'connect' && $accounts) {
                return $this->response(['message' => 'A connection already exists or is awaiting authorization. Refresh or disconnect it first.']);
            }
            if (!$this->client->fixture()) {
                $config = $this->client->authConfig($id);
                $scopes = $config['credentials']['scopes'] ?? null;
                $scopes = is_string($scopes) ? preg_split('/[\s,]+/', trim($scopes)) : $scopes;
                if (is_array($scopes)) sort($scopes);
                sort($allowedScopes);
                if (($config['id'] ?? null) !== $id || ($config['toolkit']['slug'] ?? null) !== $toolkit ||
                    ($config['type'] ?? null) !== 'custom' || ($config['is_composio_managed'] ?? null) !== false ||
                    ($config['auth_scheme'] ?? null) !== 'OAUTH2' || ($config['status'] ?? null) !== 'ENABLED' ||
                    $scopes !== $allowedScopes) {
                    return $this->response(['message' => 'A verified read-only authorization configuration is required.']);
                }
            }
            if ($operation === 'read') {
                $kind = $input['kind'] ?? '';
                if (!is_string($kind) || !isset(ConnectorCatalog::READS[$toolkit][$kind])) {
                    throw new BadRequest('Choose a supported read view.');
                }
                $active = array_keys(array_filter($accounts, static fn ($status) => $status === 'ACTIVE'));
                if (count($active) !== 1) {
                    return $this->response(['message' => 'Connect one account to open this read view.']);
                }
                return $this->response(['rows' => $this->client->read($toolkit, $kind, $owner, $active[0])]);
            }
            $url = $this->client->connect($owner, $id, $site . '/#EliConnectors');
            return $this->response($url ? ['authorizationUrl' => $url] : ['message' => 'Connected to the synthetic account.']);
        } catch (RuntimeException $error) {
            if ($operation === 'disconnect') {
                return $this->response(['message' => $error->getMessage()]);
            }
            return $this->response(['message' => 'The connector service could not complete the request. Try refreshing.']);
        }
    }

    private function problem(?string $problem, string $id, array $scopes): ?string
    {
        return $problem ?? match (true) {
            !$scopes && !$this->client->fixture() => 'Live authorization is unavailable with read-only permissions.',
            $id === '' => 'Ask your CRM administrator to configure this connector.',
            default => null,
        };
    }

    private function response(array $data): Response
    {
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }
}
