<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class RecordMail
{
    public const ACTION = 'crm-mail:record-draft';
    public const SCOPES = ['Contact', 'Opportunity', 'RealEstateProperty'];
    private const DRAFT = 'EliApprovalDraft';
    private const TEMPLATES = [
        ['name' => 'Property information', 'subject' => 'Property information', 'body' => "Hello,\n\nHere is the property information we discussed. Let me know if you would like to review it together.\n\nThank you,"],
        ['name' => 'Follow-up', 'subject' => 'Following up', 'body' => "Hello,\n\nI’m following up on our recent conversation. Please let me know if you have any questions or would like to discuss next steps.\n\nThank you,"],
    ];

    public function __construct(private User $user, private Records $records, private EntityManager $entities,
        private Approvals $approvals, private ComposioMailStub $stub, private Config $config,
        private EmailIntakeAllowlist $allowlist, private ComposioClient $composio) {}

    public function access(): void
    {
        if (!$this->user->isRegular() || !$this->user->isActive() || !$this->approvals->canApprove()) {
            throw new Forbidden('Only Eli can use record email.');
        }
    }

    public static function readRecord(Records $records, mixed $scope, mixed $id): Entity
    {
        if (!in_array($scope, self::SCOPES, true) || !is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) {
            throw new BadRequest('Choose a Contact, Opportunity, or Property.');
        }
        $records->requireFields($scope, ['name']);
        return $records->read($scope, $id);
    }

    public static function envelope(Entity $draft): array
    {
        return json_decode((string) $draft->get('connectorReference'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function page(mixed $scope, mixed $id): array
    {
        $record = self::readRecord($this->records, $scope, $id);
        $rows = [];
        foreach ($this->entities->getRDBRepository(self::DRAFT)->where([
            'connectorAction' => self::ACTION, 'connectorRecordType' => $scope,
            'connectorRecordId' => $id, 'assignedUserId' => $this->user->getId(),
        ])->order('connectorMailAt', 'DESC')->order('id', 'DESC')->limit(0, 50)->find() as $draft) {
            $envelope = self::envelope($draft);
            $rows[] = [
                'id' => $draft->getId(), 'mailbox' => $envelope['provider'], 'from' => $envelope['from'],
                'to' => $draft->get('recipient'), 'subject' => $draft->get('subject'), 'body' => $draft->get('body'),
                'status' => isset($envelope['sent']) ? 'Sent' : (isset($envelope['simulation']) ? 'Simulated delivery · no email sent' : $draft->get('status')),
                'at' => $envelope['simulation']['at'] ?? $draft->get('connectorMailAt'), 'thread' => $envelope['thread'],
                'replyTo' => $envelope['replyTo'], 'revision' => $draft->get('revision'),
                'canSimulate' => !isset($envelope['simulation']) && $draft->get('status') === 'Approved (dry run)' &&
                    $this->stub->available(),
                'canSend' => !isset($envelope['sent']) && !isset($envelope['simulation']) &&
                    $draft->get('status') === 'Approved (dry run)' && empty($envelope['attachments']),
                'sent' => $envelope['sent'] ?? null,
                'attachments' => self::fileNames($envelope),
            ];
        }
        $received = $this->received($record);
        $recipient = '';
        if ($scope === 'Contact') {
            try {
                $this->records->requireFields('Contact', ['emailAddress']);
                $value = (string) $record->get('emailAddress');
                if (filter_var($value, FILTER_VALIDATE_EMAIL)) $recipient = $value;
            } catch (Forbidden) {
                // A hidden contact address is never prefilled.
            }
        }
        return ['name' => $record->get('name'), 'scope' => $scope, 'id' => $id, 'recipient' => $recipient,
            'templates' => self::TEMPLATES, 'from' => $this->fromAddress(), 'timeline' => $rows, 'received' => $received,
            'senders' => $this->senderStatus(),
            'engine' => $this->stub->available() ? 'Fixture simulation · no send transport' :
                'Approval first, then explicit Send from the connected mailbox'];
    }

    private function received(Entity $record): array
    {
        $scope = $record->getEntityType();
        $id = $record->getId();
        $received = [];
        $key = (string) $this->config->get('cryptKey');
        $sourceScope = $scope;
        $sourceId = $id;
        if ($scope === 'Opportunity') {
            $sourceScope = 'RealEstateProperty';
            try {
                $this->records->requireFields('Opportunity', ['property']);
                $sourceId = $record->get('propertyId');
                if ($sourceId) self::readRecord($this->records, $sourceScope, $sourceId);
            } catch (Forbidden | NotFound) {
                $sourceId = null;
            }
        }
        if ($key !== '' && $sourceId) {
            $field = $sourceScope === 'Contact' ? 'approvedContactId' : 'approvedPropertyId';
            $senders = $this->allowlist->senders();
            $seen = [];
            foreach ($this->entities->getRDBRepository('EliIntakeItem')->where([
                'status' => 'Approved', $field => $sourceId,
            ])->order('decidedAt', 'DESC')->limit(0, 50)->find() as $item) {
                $source = $item->get('sourceId');
                if (!$source || isset($seen[$source])) continue;
                $message = $this->entities->getEntityById('EliIntakeMessage', $source);
                if (!$message || $message->get('inboxKey') !== 'outlook:' . EmailIntakeFetch::owner($this->user, $key) ||
                    !in_array($message->get('sender'), $senders, true)) continue;
                $seen[$source] = true;
                [, $body] = EmailIntakeExtraction::prepare($message->get('subject'), $message->get('body'));
                $received[] = ['subject' => $message->get('subject'), 'from' => $message->get('sender'),
                    'at' => $message->get('fetchedAt'), 'body' => mb_substr($body, 0, 8000),
                    'replyKey' => 'intake:' . $source, 'thread' => hash('sha256', $scope . ':' . $id . ':' . $source)];
            }
        }
        return $received;
    }

    public function stage(array $input): array
    {
        if (array_diff(array_keys($input), ['scope', 'id', 'provider', 'recipient', 'subject', 'body',
            'requestKey', 'replyTo', 'attachments'])) {
            throw new BadRequest('Only the approved composer fields may be submitted.');
        }
        $scope = $input['scope'] ?? null;
        $record = self::readRecord($this->records, $scope, $input['id'] ?? null);
        $provider = $input['provider'] ?? null;
        if (!in_array($provider, ['gmail', 'outlook'], true)) throw new BadRequest('Choose Gmail or Outlook.');
        $recipient = EmailIntakeAllowlist::address($input['recipient'] ?? null);
        $subject = $this->text($input['subject'] ?? null, 255);
        if (preg_match('/[\x00-\x1F\x7F]/', $subject)) throw new BadRequest('Enter a single-line subject.');
        $body = $this->text($input['body'] ?? null, 8000);
        $requestKey = $input['requestKey'] ?? null;
        if (!is_string($requestKey) || !preg_match('/^[a-zA-Z0-9-]{20,40}$/D', $requestKey)) {
            throw new BadRequest('Open a fresh Email composer.');
        }
        $key = hash('sha256', $this->user->getId() . ':' . $requestKey);
        $reply = $input['replyTo'] ?? '';
        $from = $this->fromAddress();
        $thread = $key;
        if (is_string($reply) && str_starts_with($reply, 'intake:')) {
            $match = array_values(array_filter($this->received($record), static fn (array $row) => $row['replyKey'] === $reply));
            if (!$match || $provider !== 'outlook' || $match[0]['from'] !== $recipient) {
                throw new BadRequest('An intake reply must use Outlook and the approved source sender.');
            }
            $thread = $match[0]['thread'];
        } elseif ($reply !== '') {
            $prior = $this->ownedDraft($reply);
            $priorEnvelope = self::envelope($prior);
            if ($prior->get('connectorRecordType') !== $scope || $prior->get('connectorRecordId') !== $record->getId() ||
                $prior->get('status') !== 'Approved (dry run)' || $prior->get('recipient') !== $recipient ||
                $priorEnvelope['provider'] !== $provider || $priorEnvelope['from'] !== $from) {
                throw new BadRequest('A reply must keep the approved thread’s record, recipient, and mailbox.');
            }
            $thread = $priorEnvelope['thread'];
        }
        $envelope = ['provider' => $provider, 'from' => $from, 'thread' => $thread, 'replyTo' => $reply,
            'attachments' => $this->files($input['attachments'] ?? [])];
        return $this->approvals->prepareRecordEmail($record, $recipient, $subject, $body, $envelope, $key);
    }

    private function owner(): string
    {
        $key = (string) $this->config->get('cryptKey');
        if ($key === '') throw new Forbidden('The server cannot verify connection ownership.');
        return hash_hmac('sha256', 'eli-composio:' . $this->user->getId(), $key);
    }

    public function senderStatus(): array
    {
        $out = [];
        foreach (ConnectorCatalog::SENDERS as $provider => [$variable]) {
            $id = trim((string) getenv($variable));
            $connected = false; $message = null;
            try {
                if ($id === '' || !$this->composio->configured()) $message = 'Sender not configured on server.';
                elseif (!ConnectorCatalog::verifiesSenderConfig($provider, $id, $this->composio->authConfig($id)))
                    $message = 'Sender authorization configuration could not be verified.';
                else $connected = in_array('ACTIVE', $this->composio->accounts($this->owner(), $provider, $id), true);
            } catch (\RuntimeException) { $message = 'Sender status temporarily unavailable.'; }
            $out[$provider] = ['connected' => $connected, 'message' => $message];
        }
        return $out;
    }

    public function connectSender(mixed $provider): array
    {
        if (!is_string($provider) || !isset(ConnectorCatalog::SENDERS[$provider]))
            throw new BadRequest('Choose Gmail or Outlook.');
        $id = trim((string) getenv(ConnectorCatalog::SENDERS[$provider][0]));
        if ($id === '' || !ConnectorCatalog::verifiesSenderConfig($provider, $id, $this->composio->authConfig($id)))
            throw new Forbidden('Sender authorization configuration could not be verified.');
        if ($this->composio->accounts($this->owner(), $provider, $id))
            return ['message' => 'A sender connection already exists or is awaiting authorization. Refresh first.'];
        $site = rtrim((string) $this->config->get('siteUrl'), '/');
        $url = $this->composio->connect($this->owner(), $id, $site . '/#EliConnectors/email');
        return $url ? ['authorizationUrl' => $url] : ['message' => 'Connected.'];
    }

    public function send(array $input): array
    {
        $id = $input['id'] ?? null;
        $draft = $this->ownedDraft($id);
        $envelope = self::envelope($draft);
        if (isset($envelope['sent'])) return ['sent' => true, 'receipt' => $envelope['sent']];
        if ($draft->get('status') !== 'Approved (dry run)' || $draft->get('revision') !== ($input['revision'] ?? null))
            throw new Conflict('Approve this exact draft revision before sending.');
        if (!empty($envelope['attachments']))
            throw new Conflict('Attachments are not enabled for live send yet. Remove them via a replacement draft.');
        $provider = $envelope['provider'];
        $configId = trim((string) getenv(ConnectorCatalog::SENDERS[$provider][0]));
        if (!ConnectorCatalog::verifiesSenderConfig($provider, $configId, $this->composio->authConfig($configId)))
            throw new Forbidden('Sender authorization configuration could not be verified.');
        $active = array_keys(array_filter($this->composio->accounts($this->owner(), $provider, $configId),
            static fn ($status) => $status === 'ACTIVE'));
        if (count($active) !== 1) throw new Conflict('Connect exactly one ' . ucfirst($provider) . ' sender mailbox first.');
        $receipt = $this->composio->sendEmail($provider, $this->owner(), $active[0],
            $draft->get('recipient'), $draft->get('subject'), $draft->get('body'));
        $receipt += ['at' => gmdate('Y-m-d H:i:s'), 'provider' => $provider];
        $this->entities->getTransactionManager()->run(function () use ($id, $envelope, $receipt): void {
            $locked = $this->ownedDraft($id, true);
            $current = self::envelope($locked);
            if (!isset($current['sent'])) {
                $current['sent'] = $receipt;
                $locked->set('connectorReference', json_encode($current, JSON_THROW_ON_ERROR));
                $this->entities->saveEntity($locked, ['silent' => true]);
            }
        });
        return ['sent' => true, 'receipt' => $receipt];
    }

    public function attachment(mixed $id, mixed $index): array
    {
        $draft = $this->ownedDraft($id);
        if (!is_string($index) || !preg_match('/^[01]$/D', $index)) throw new NotFound();
        $file = self::envelope($draft)['attachments'][(int) $index] ?? throw new NotFound();
        $blob = $this->entities->getRDBRepository('EliRecordMailBlob')->where([
            'draftId' => $draft->getId(), 'fileKey' => $draft->getId() . ':' . $index,
        ])->findOne() ?? throw new NotFound();
        $content = (string) $blob->get('content');
        if (!hash_equals($file['digest'], hash('sha256', $content))) throw new Conflict('The stored attachment changed.');
        return ['name' => $file['name'], 'mime' => $file['mime'], 'content' => $content];
    }

    public function simulate(array $input): array
    {
        if (!$this->stub->available()) throw new Forbidden('The mail transport is disconnected.');
        $id = $input['id'] ?? null;
        $this->ownedDraft($id);
        return $this->entities->getTransactionManager()->run(function () use ($id, $input): array {
            $draft = $this->ownedDraft($id, true);
            if ($draft->get('status') !== 'Approved (dry run)' || $draft->get('revision') !== ($input['revision'] ?? null)) {
                throw new Conflict('Approve this exact draft revision before simulating delivery.');
            }
            $envelope = self::envelope($draft);
            if (!isset($envelope['simulation'])) {
                $envelope['simulation'] = $this->stub->simulate($envelope, $draft->get('recipient'));
                $draft->set('connectorReference', json_encode($envelope, JSON_THROW_ON_ERROR));
                $this->entities->saveEntity($draft, ['silent' => true]);
            }
            return ['simulated' => true, 'receipt' => $envelope['simulation']];
        });
    }

    public static function fileNames(array $envelope): array
    {
        return array_column($envelope['attachments'], 'name');
    }

    private function ownedDraft(mixed $id, bool $lock = false): Entity
    {
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) throw new NotFound();
        $repo = $this->entities->getRDBRepository(self::DRAFT);
        $query = $lock ? $repo->forUpdate() : $repo;
        $draft = $query->where(['id' => $id, 'assignedUserId' => $this->user->getId(),
            'connectorAction' => self::ACTION])->findOne() ?? throw new NotFound();
        self::readRecord($this->records, $draft->get('connectorRecordType'), $draft->get('connectorRecordId'));
        return $draft;
    }

    private function fromAddress(): ?string
    {
        $sender = trim((string) getenv('ELI_CRM_MAIL_FROM'));
        return filter_var($sender, FILTER_VALIDATE_EMAIL) ? strtolower($sender) : null;
    }

    private function files(mixed $files): array
    {
        if (!is_array($files) || !array_is_list($files) || count($files) > 2) {
            throw new BadRequest('Attach at most two PDF or text files.');
        }
        $result = [];
        foreach ($files as $file) {
            $file = (array) $file;
            $name = $file['name'] ?? null;
            $encoded = $file['content'] ?? null;
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _.-]{0,94}\.(pdf|txt)$/iD', $name, $matches) ||
                !is_string($encoded) || strlen($encoded) > 699052) throw new BadRequest('Use PDF or text attachments up to 512 KiB each.');
            $bytes = base64_decode($encoded, true);
            $pdf = strtolower($matches[1]) === 'pdf';
            if (!$bytes || strlen($bytes) > 524288 || ($pdf ? !str_starts_with($bytes, '%PDF-') :
                !mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0"))) {
                throw new BadRequest('The attachment content does not match its file type or size limit.');
            }
            $result[] = ['name' => $name, 'mime' => $pdf ? 'application/pdf' : 'text/plain', 'content' => base64_encode($bytes)];
        }
        return $result;
    }

    private function text(mixed $text, int $limit): string
    {
        if (!is_string($text) || trim($text) === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $limit) {
            throw new BadRequest('Enter a subject and message within their length limits.');
        }
        return trim($text);
    }
}
