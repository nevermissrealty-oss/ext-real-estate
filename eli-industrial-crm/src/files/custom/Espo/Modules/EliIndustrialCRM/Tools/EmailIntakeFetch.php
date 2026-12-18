<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Utils\Config;
use Espo\Entities\User;
use RuntimeException;

final class EmailIntakeFetch
{
    public function __construct(private ComposioClient $client, private Config $config, private EmailIntakeStore $store) {}

    public function poll(User $approver, string $now): ?int
    {
        $senders = self::allowedSenders();
        if (!$senders || !$this->client->configured() || $this->client->fixture()) return null;
        foreach ($senders as $sender) {
            if (strlen($sender) > 254 || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('The intake sender allowlist must contain exact email addresses.');
            }
        }
        [$variable, $scopes] = ConnectorCatalog::ITEMS['outlook'];
        $id = $this->client->configId('outlook', $variable);
        $key = (string) $this->config->get('cryptKey');
        if (!$id || !$key || !$approver->getId()) return null;
        $owner = self::owner($approver, $key);
        $accounts = array_keys(array_filter($this->client->accounts($owner, 'outlook', $id),
            static fn (string $status): bool => $status === 'ACTIVE'));
        if (count($accounts) !== 1 || !$this->client->verifiedReadConfig($id, 'outlook', $scopes)) return null;

        $inbox = 'outlook:' . $owner;
        $cursor = null;
        $copied = 0;
        $since = gmdate('Y-m-d\TH:i:s\Z', strtotime($now . ' UTC') - 14 * 86400);
        for ($page = 0; $page < 10; $page++) {
            $batch = $this->client->outlookInboxPage($owner, $accounts[0], $senders, $since, $cursor);
            foreach ($batch['rows'] as $row) {
                $sender = strtolower(trim((string) ($row['from']['emailAddress']['address'] ?? '')));
                if (!in_array($sender, $senders, true)) continue;
                $providerId = $row['id'] ?? null;
                $messageId = ($row['internetMessageId'] ?? '') ?: $providerId;
                $body = $row['body']['content'] ?? null;
                $subject = $row['subject'] ?? '';
                if (!is_string($providerId) || $providerId === '' || !is_string($messageId) ||
                    !is_string($body) || strlen($body) > 1_000_000 || !is_string($subject)) {
                    throw new RuntimeException('An allowlisted inbox message could not be copied in full.');
                }
                if ($this->store->find($inbox, $messageId)) continue;
                $attachments = ($row['hasAttachments'] ?? false) === true ?
                    $this->client->outlookAttachmentMetadata($owner, $accounts[0], $providerId) : [];
                $this->store->capture($inbox, ['id' => $messageId, 'sender' => $sender,
                    'subject' => mb_substr($subject, 0, 255), 'body' => $body, 'attachments' => $attachments], $now);
                $copied++;
            }
            if ($batch['cursor'] === null) return $copied;
            if ($cursor === $batch['cursor']) break;
            $cursor = $batch['cursor'];
        }
        throw new RuntimeException('Inbox intake exceeded its bounded polling window.');
    }

    public static function owner(User $approver, string $key): string
    {
        return hash_hmac('sha256', 'eli-composio:' . $approver->getId(), $key);
    }

    public static function allowedSenders(): array
    {
        return array_values(array_unique(array_filter(
            preg_split('/[\s,]+/', strtolower((string) getenv('ELI_INTAKE_COSTAR_SENDERS'))) ?: []
        )));
    }
}
