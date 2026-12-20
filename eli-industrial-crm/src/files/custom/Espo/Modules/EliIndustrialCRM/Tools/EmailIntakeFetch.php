<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use RuntimeException;

final class EmailIntakeFetch
{
    public function __construct(private ComposioClient $client, private Config $config, private EmailIntakeStore $store,
        private Log $log) {}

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
        $copied = 0;
        $time = strtotime($now . ' UTC');
        sort($senders);
        $key = hash('sha256', implode("\0", [$inbox, $id, $accounts[0], ...$senders]));
        $checkpoint = $this->store->checkpoint($key);
        $resuming = $checkpoint->get('cursor') && $checkpoint->get('windowStartedAt') > gmdate('Y-m-d H:i:s', $time - 86400);
        $cursor = $resuming ? $checkpoint->get('cursor') : null;
        $since = $resuming ? $checkpoint->get('windowSince') : gmdate('Y-m-d\TH:i:s\Z', $time - 14 * 86400);
        $started = $resuming ? $checkpoint->get('windowStartedAt') : $now;
        $seen = [];
        for ($page = 0; $page < 10; $page++) {
            try {
                $batch = $this->client->outlookInboxPage($owner, $accounts[0], $senders, $since, $cursor);
            } catch (RuntimeException $error) {
                if (!$cursor) throw $error;
                $this->log->warning('Email intake could not continue the inbox scan; captured messages remain available to parse.');
                // If the first page of a resumed scan fails, discard the stale continuation.
                $this->store->saveCheckpoint($checkpoint, $page === 0 ? null : $cursor, $since, $started);
                return $copied;
            }
            if ($cursor !== null) $seen[$cursor] = true;
            foreach ($batch['rows'] as $row) {
                $copied += (int) $this->copy($row, $inbox, $owner, $accounts[0], $senders, $now);
            }
            $cursor = $batch['cursor'];
            if ($cursor === null) break;
            if (isset($seen[$cursor]) || strlen($cursor) > 60000) {
                $this->log->warning('Email intake discarded an invalid inbox continuation.');
                $cursor = null;
                break;
            }
        }
        $this->store->saveCheckpoint($checkpoint, $cursor, $since, $started);
        return $copied;
    }

    private function copy(mixed $row, string $inbox, string $owner, string $account, array $senders, string $now): bool
    {
        $from = $row['from']['emailAddress']['address'] ?? null;
        $sender = is_string($from) ? strtolower(trim($from)) : '';
        if (!in_array($sender, $senders, true)) return false;
        $providerId = $row['id'] ?? null;
        $messageId = ($row['internetMessageId'] ?? '') ?: $providerId;
        $body = $row['body']['content'] ?? null;
        $subject = $row['subject'] ?? '';
        if (!is_string($providerId) || $providerId === '' || strlen($providerId) > 2048 ||
            !is_string($messageId) || $messageId === '' || strlen($messageId) > 2048 ||
            !is_string($body) || !is_string($subject) || !mb_check_encoding([$messageId, $body, $subject], 'UTF-8')) {
            $this->log->warning('Email intake skipped a malformed allowlisted message.');
            return false;
        }
        if ($this->store->find($inbox, $messageId)) return false;
        $rawTooLarge = strlen($body) > 1_000_000;
        $reason = $rawTooLarge ? 'Raw body exceeds capture limit' : null;
        try {
            $attachments = ($row['hasAttachments'] ?? false) === true && $reason === null ?
                $this->client->outlookAttachmentMetadata($owner, $account, $providerId) : [];
        } catch (RuntimeException) {
            $this->log->warning('Email intake skipped a message with unavailable attachment metadata.');
            return false;
        }
        if (!$rawTooLarge && strlen($body) > EmailIntakeExtraction::MAX_BODY_BYTES) {
            [, $plain] = EmailIntakeExtraction::prepare($subject, $body);
            if (strlen($plain) > EmailIntakeExtraction::MAX_BODY_BYTES) {
                $reason = 'Clean body exceeds 20,000 bytes';
            }
        }
        $this->store->capture($inbox, ['id' => $messageId, 'sender' => $sender, 'subject' => mb_substr($subject, 0, 255),
            'body' => $rawTooLarge ? '' : $body, 'attachments' => $attachments, 'parseSkipReason' => $reason], $now);
        return true;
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
