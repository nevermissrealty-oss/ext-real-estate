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
use Throwable;

final class Approvals
{
    public function __construct(
        private Records $records,
        private EntityManager $entities,
        private User $user,
        private Config $config,
        private AssistMode $assistantMode,
        private Fixtures $fixtures,
    ) {}

    public function submit(array $input): array
    {
        $listing = $this->records->read('EliListing', $this->text($input, 'listingId', 36));
        $property = $this->records->read('RealEstateProperty', $listing->get('propertyId') ?? '');
        $this->records->requireFields('RealEstateProperty', ['name']);
        $submission = $this->text($input, 'submissionId', 80);
        if (!preg_match('/^[a-zA-Z0-9-]{16,80}$/D', $submission)) {
            throw new BadRequest('A stable submission ID is required.');
        }
        $chosenContact = null;
        if (!empty($input['contactId'])) {
            $chosenContact = $this->text($input, 'contactId', 36);
            $this->records->requireFields('Contact', ['emailAddress']);
            $record = $this->records->read('Contact', $chosenContact);
            $input['recipient'] = $record->get('emailAddress');
        }
        $recipient = strtolower($this->text($input, 'recipient', 254));
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !str_ends_with($recipient, '@example.invalid')) {
            throw new BadRequest('Use a synthetic address ending in @example.invalid.');
        }
        $message = $this->text($input, 'message', 4000);
        $requirement = $input['requirementId'] ?? '';
        if (!is_string($requirement) || strlen($requirement) > 36) {
            throw new BadRequest('Invalid requirement.');
        }
        $contact = null;
        if ($requirement !== '') {
            $request = $this->records->read('RealEstateRequest', $requirement);
            $contact = $request->get('contactId');
            if ($contact) {
                $this->records->read('Contact', $contact);
            }
        }
        $contact = $chosenContact ?? $contact;
        $key = "manual:$submission";
        $payload = [$listing->getId(), $recipient, $message, $requirement];
        if ($chosenContact !== null) {
            $payload[] = $chosenContact;
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $approver = $this->config->get('eliApproverId');
        $owner = $approver ? $this->entities->getEntityById('User', $approver) : null;
        $team = $this->records->team();
        if (!$owner || !$owner->get('isActive') || !in_array($team, $owner->getLinkMultipleIdList('teams'), true)) {
            throw new Forbidden('Configure an active Eli approver in the CRE team first.');
        }

        try {
            return $this->entities->getTransactionManager()->run(function () use (
                $key, $hash, $listing, $property, $recipient, $message, $requirement, $contact, $approver, $team
            ): array {
                $existing = $this->replay($key, $hash);
                if ($existing) {
                    return $existing;
                }
                $inquiry = $this->records->save('EliInquiry', [
                    'name' => 'FAKE Listing inquiry', 'submissionKey' => $key, 'payloadHash' => $hash,
                    'listingId' => $listing->getId(), 'propertyId' => $property->getId(),
                    'recipient' => $recipient, 'message' => $message,
                    'contactId' => $contact, 'requirementId' => $requirement ?: null,
                ]);
                $run = $this->records->save('EliWorkflowRun', [
                    'name' => 'Listing Inquiry', 'inquiryId' => $inquiry->getId(), 'flow' => 'ListingInquiry',
                ]);
                $draft = $this->records->save('EliApprovalDraft', [
                    'name' => 'FAKE Inquiry response', 'runId' => $run->getId(), 'inquiryId' => $inquiry->getId(),
                    'recipient' => $recipient, 'subject' => 'FAKE — ' . $property->get('name'),
                    'body' => "Thanks for your inquiry. I’ll review the industrial specifications and follow up with suitable options.",
                    'status' => 'Pending review', 'revision' => 1,
                ], $approver, $team);
                $revision = $this->audit($draft, 'Created', $team);
                if ($this->fixtures->contains('EliListing', $listing->getId()) &&
                    (!$requirement || $this->fixtures->contains('RealEstateRequest', $requirement))) {
                    foreach ([$inquiry, $run, $draft, $revision] as $record) {
                        $this->fixtures->register($record);
                    }
                }

                return ['inquiryId' => $inquiry->getId(), 'runId' => $run->getId(), 'draftId' => $draft->getId(), 'replayed' => false];
            });
        } catch (Throwable $error) {
            // A concurrent transaction may have committed the same unique submission.
            $existing = $this->replay($key, $hash);
            if ($existing) {
                return $existing;
            }
            throw $error;
        }
    }

    public function queue(): array
    {
        $filters = $this->user->isAdmin() ? [] : ['assignedUserId' => $this->user->getId()];
        $records = $this->entities->getRDBRepository('EliApprovalDraft')
            ->where($filters)->order('status', 'DESC')->find();
        $result = [];
        foreach ($records as $draft) {
            if ($draft->get('connectorAction')) {
                if ($draft->get('assignedUserId') === $this->user->getId() && $this->canApprove()) {
                    if ($draft->get('connectorAction') === RecordMail::ACTION) {
                        try {
                            RecordMail::readRecord($this->records, $draft->get('connectorRecordType'), $draft->get('connectorRecordId'));
                        } catch (Forbidden | NotFound) {
                            continue;
                        }
                    }
                    $result[] = $this->connectorDraft($draft);
                }
                continue;
            }
            if ($draft->get('leaseId')) {
                try {
                    $property = $this->leaseProperty($draft->get('leaseId'));
                } catch (NotFound) {
                    continue;
                }
                $result[] = $this->present($draft) + [
                    'property' => $property->get('name'),
                    'sourceLabel' => 'Lease expiry',
                    'inquiry' => 'Eight-month lease follow-up.',
                ];
                continue;
            }
            if ($draft->get('requirementId')) {
                try {
                    $source = $this->shortlistSource($draft->get('requirementId'));
                    $this->checkShortlistProperties($draft->get('shortlistPropertyIds') ?? []);
                } catch (NotFound) {
                    continue;
                }
                $result[] = $this->present($draft) + [
                    'property' => $source->get('name'), 'inquiry' => 'Requirement shortlist prepared for review.',
                ];
                continue;
            }
            $inquiry = $this->entities->getEntityById('EliInquiry', $draft->get('inquiryId'));
            if (!$inquiry) {
                continue;
            }
            try {
                $property = $this->records->read('RealEstateProperty', $inquiry->get('propertyId'));
                $this->records->requireFields('RealEstateProperty', ['name']);
                $this->records->read('EliListing', $inquiry->get('listingId'));
            } catch (NotFound) {
                continue;
            }
            $result[] = $this->present($draft) + ['property' => $property->get('name'), 'inquiry' => $inquiry->get('message')];
        }

        if (!$this->canApprove() && !$this->user->isAdmin()) {
            $result = [];
            foreach ($this->entities->getRDBRepository('EliInquiry')->where(['assignedUserId' => $this->user->getId()])->find() as $inquiry) {
                try {
                    $this->records->read('EliListing', $inquiry->get('listingId'));
                    $property = $this->records->read('RealEstateProperty', $inquiry->get('propertyId'));
                    $this->records->requireFields('RealEstateProperty', ['name']);
                } catch (NotFound) {
                    continue;
                }
                $draft = $this->entities->getRDBRepository('EliApprovalDraft')->where(['inquiryId' => $inquiry->getId()])->findOne();
                if ($draft) {
                    $result[] = $this->present($draft) + ['property' => $property->get('name'), 'inquiry' => $inquiry->get('message')];
                }
            }
        }

        foreach ($this->entities->getRDBRepository('EliApprovalDraft')->where([
            'connectorRequesterId' => $this->user->getId(), 'assignedUserId!=' => $this->user->getId(),
        ])->find() as $draft) {
            $result[] = $this->connectorDraft($draft);
        }
        return $result;
    }

    private function connectorDraft(Entity $draft): array
    {
        if ($draft->get('connectorAction') === RecordMail::ACTION) {
            $mail = RecordMail::envelope($draft);
            return $this->present($draft) + [
                'property' => 'Record email', 'sourceLabel' => strtoupper($mail['provider']) . ' draft',
                'inquiry' => 'From: ' . ($mail['from'] ?? 'Eli mailbox pending configuration'),
                'recordMail' => ['scope' => $draft->get('connectorRecordType'), 'id' => $draft->get('connectorRecordId'),
                    'attachments' => RecordMail::fileNames($mail), 'simulated' => isset($mail['simulation'])],
            ];
        }
        return $this->present($draft) + [
            'property' => $draft->get('name'), 'sourceLabel' => 'Connector draft',
            'inquiry' => 'Proposed action for review only.',
        ];
    }

    public function prepareConnector(string $connector, array $input): array
    {
        $action = $input['action'] ?? '';
        $label = is_string($action) ? (ConnectorCatalog::DRAFTS[$connector][$action] ?? null) : null;
        if (!$label) {
            throw new BadRequest('Choose a supported connector draft.');
        }
        $approver = $this->config->get('eliApproverId');
        $user = $approver ? $this->entities->getEntityById('User', $approver) : null;
        $team = $this->records->team();
        if (!$user || !$user->get('isActive') || !in_array($team, $user->getLinkMultipleIdList('teams'), true)) {
            throw new Forbidden('An active CRE team approver is required.');
        }
        $body = $this->text($input, 'body', 6000);
        $reference = [];
        if ($action === 'file-reference') {
            $link = $this->text($input, 'reference', 1000);
            if (!preg_match('~^https://(?:drive|docs)\.google\.com/[^\s]+$~D', $link)) {
                throw new BadRequest('Enter a Google Drive or Docs reference URL.');
            }
            $scope = $input['recordType'] ?? '';
            if (!in_array($scope, ['RealEstateProperty', 'EliLease', 'Opportunity'], true)) {
                throw new BadRequest('Choose a Property, Lease or Opportunity.');
            }
            $record = $this->records->read($scope, $this->text($input, 'recordId', 36));
            $this->records->requireFields($scope, ['name']);
            $reference = ['connectorRecordType' => $scope, 'connectorRecordId' => $record->getId(),
                'connectorReference' => $link];
            $body = "Record: " . $record->get('name') . "\nReference: $link\n\n$body";
        }
        return $this->entities->getTransactionManager()->run(function () use ($connector, $action, $label, $input, $body, $approver, $team, $reference): array {
            $draft = $this->records->save('EliApprovalDraft', [
                'name' => $label, 'connectorAction' => "$connector:$action",
                'connectorRequesterId' => $this->user->getId(), 'subject' => $this->text($input, 'subject', 255),
                'body' => $body, 'status' => 'Pending review', 'revision' => 1,
            ] + $reference, $approver, $team, ['silent' => true]);
            if ($team === $this->config->get('eliFixtureTeamId')) {
                $this->fixtures->register($draft);
            }
            $this->audit($draft, 'Created', $team);
            return $this->present($draft);
        });
    }

    public function prepareRecordEmail(Entity $record, string $recipient, string $subject, string $body,
        array $envelope, string $key): array
    {
        $this->assertApprover();
        $attachments = $envelope['attachments'];
        $envelope['attachments'] = array_map(static fn (array $file): array => [
            'name' => $file['name'], 'mime' => $file['mime'], 'digest' => hash('sha256', $file['content']),
        ], $attachments);
        $owner = $this->user->getId();
        $team = $this->records->team();
        return $this->entities->getTransactionManager()->run(function () use ($record, $recipient, $subject, $body,
            $envelope, $key, $owner, $team, $attachments): array {
            $this->entities->getRDBRepository('User')->forUpdate()->where(['id' => $owner])->findOne();
            $repo = $this->entities->getRDBRepository('EliApprovalDraft');
            $prior = $repo->where(['connectorMailKey' => $key, 'assignedUserId' => $owner,
                'connectorAction' => RecordMail::ACTION])->findOne();
            if ($prior) {
                if ($prior->get('connectorRecordType') !== $record->getEntityType() ||
                    $prior->get('connectorRecordId') !== $record->getId() || $prior->get('recipient') !== $recipient ||
                    $prior->get('subject') !== $subject || $prior->get('body') !== $body ||
                    RecordMail::envelope($prior) !== $envelope) {
                    throw new Conflict('This composer already saved a different draft. Open a fresh composer.');
                }
                return $this->present($prior);
            }
            $draft = $this->records->save('EliApprovalDraft', [
                'name' => 'Record email', 'connectorAction' => RecordMail::ACTION, 'connectorMailKey' => $key,
                'connectorMailAt' => gmdate('Y-m-d H:i:s'),
                'connectorRecordType' => $record->getEntityType(), 'connectorRecordId' => $record->getId(),
                'connectorReference' => json_encode($envelope, JSON_THROW_ON_ERROR),
                'recipient' => $recipient, 'subject' => $subject, 'body' => $body,
                'status' => 'Pending review', 'revision' => 1,
            ], $owner, $team, ['silent' => true]);
            foreach ($attachments as $index => $file) {
                $blob = $this->records->save('EliRecordMailBlob', [
                    'name' => $file['name'], 'draftId' => $draft->getId(), 'fileKey' => $draft->getId() . ':' . $index,
                    'content' => $file['content'],
                ], $owner, $team, ['silent' => true]);
                if ($team === $this->config->get('eliFixtureTeamId')) $this->fixtures->register($blob);
            }
            if ($team === $this->config->get('eliFixtureTeamId')) $this->fixtures->register($draft);
            $this->audit($draft, 'Created', $team);
            return $this->present($draft);
        });
    }

    public function approverName(): ?string
    {
        $id = $this->config->get('eliApproverId');
        return $id ? $this->entities->getEntityById('User', $id)?->get('name') : null;
    }

    public function decide(array $input): array
    {
        $this->assertApprover();
        $id = $this->text($input, 'id', 36);
        $action = $input['decision'] ?? null;
        if (!in_array($action, ['Edit', 'Approve', 'Reject'], true) || !is_int($input['revision'] ?? null)) {
            throw new BadRequest('A valid decision and revision are required.');
        }
        $team = $this->records->team();

        return $this->entities->getTransactionManager()->run(function () use ($id, $action, $input, $team): array {
            $draft = $this->entities->getRDBRepository('EliApprovalDraft')->forUpdate()
                ->where(['id' => $id, 'assignedUserId' => $this->user->getId()])->findOne();
            if (!$draft) {
                throw new NotFound();
            }
            if ($draft->get('connectorAction') === RecordMail::ACTION) {
                RecordMail::readRecord($this->records, $draft->get('connectorRecordType'), $draft->get('connectorRecordId'));
                if (isset(RecordMail::envelope($draft)['simulation'])) {
                    throw new Conflict('This draft is locked after simulated delivery.');
                }
                if ($action === 'Edit' && preg_match('/[\x00-\x1F\x7F]/', $this->text($input, 'subject', 255))) {
                    throw new BadRequest('Enter a single-line subject.');
                }
            } elseif ($draft->get('leaseId')) {
                $this->leaseProperty($draft->get('leaseId'));
            } elseif ($draft->get('requirementId')) {
                $this->shortlistSource($draft->get('requirementId'));
                $this->checkShortlistProperties($draft->get('shortlistPropertyIds') ?? []);
            } elseif (!$draft->get('connectorAction')) {
                $inquiry = $this->entities->getEntityById('EliInquiry', $draft->get('inquiryId'));
                if (!$inquiry) {
                    throw new NotFound();
                }
                $this->records->read('RealEstateProperty', $inquiry->get('propertyId'));
                $this->records->read('EliListing', $inquiry->get('listingId'));
            }
            if ($draft->get('revision') !== $input['revision']) {
                throw new Conflict('This draft changed. Reload before making a decision.');
            }
            if ($action === 'Edit') {
                $draft->set([
                    'subject' => $this->text($input, 'subject', 255), 'body' => $this->text($input, 'body', 8000),
                    'status' => 'Pending review', 'revision' => $draft->get('revision') + 1,
                    'decisionById' => null, 'decidedAt' => null,
                ]);
            } else {
                if ($draft->get('status') !== 'Pending review') {
                    throw new Conflict('This revision has already been decided.');
                }
                $draft->set([
                    'status' => $action === 'Approve' ? 'Approved (dry run)' : 'Rejected',
                    'decisionById' => $this->user->getId(), 'decidedAt' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            $this->entities->saveEntity($draft);
            $this->audit($draft, $action, $team);

            return $this->present($draft);
        });
    }

    public function canApprove(): bool
    {
        return $this->user->getId() === $this->config->get('eliApproverId');
    }

    public function prepareShortlist(string $requirement, string $recipient, string $subject, string $body,
        array $propertyIds, bool $confirmedAssistant = false): Entity
    {
        $this->assertApprover();
        $source = $this->shortlistSource($requirement);
        $this->assistantMode->recipient($recipient, $confirmedAssistant);
        $team = $this->records->team();
        $draft = $this->records->save('EliApprovalDraft', [
            'name' => $subject, 'requirementId' => $source->getId(),
            'shortlistPropertyIds' => $propertyIds,
            'recipient' => $recipient, 'subject' => $subject, 'body' => $body,
            'status' => 'Pending review', 'revision' => 1,
        ]);
        $revision = $this->audit($draft, 'Created', $team);
        if ($this->fixtures->contains('RealEstateRequest', $requirement)) {
            $this->fixtures->register($draft);
            $this->fixtures->register($revision);
        }
        return $draft;
    }

    private function leaseProperty(string $id): Entity
    {
        $lease = $this->records->read('EliLease', $id);
        $this->records->requireFields('RealEstateProperty', ['name']);
        return $this->records->read('RealEstateProperty', $lease->get('propertyId') ?? '');
    }

    private function shortlistSource(string $id): Entity
    {
        $this->records->requireFields('RealEstateRequest', ['name']);
        return $this->records->read('RealEstateRequest', $id);
    }

    private function checkShortlistProperties(array $ids): void
    {
        $this->records->requireFields('RealEstateProperty', ['address', ...array_keys(Matcher::SPECS),
            ...array_diff(Matcher::PROPERTY_FIELDS, ['addressCity'])]);
        foreach ($ids as $id) {
            $this->records->read('RealEstateProperty', $id);
        }
    }

    private function replay(string $key, string $hash): ?array
    {
        $inquiry = $this->entities->getRDBRepository('EliInquiry')->where(['submissionKey' => $key])->findOne();
        if (!$inquiry) {
            return null;
        }
        if ($inquiry->get('assignedUserId') !== $this->user->getId()) {
            throw new NotFound();
        }
        if (!hash_equals($inquiry->get('payloadHash'), $hash)) {
            throw new Conflict('This submission ID was already used for different content.');
        }
        $run = $this->entities->getRDBRepository('EliWorkflowRun')->where(['inquiryId' => $inquiry->getId()])->findOne();
        $draft = $run ? $this->entities->getRDBRepository('EliApprovalDraft')->where(['runId' => $run->getId()])->findOne() : null;
        if (!$draft) {
            throw new Conflict('The prior workflow is incomplete.');
        }

        return ['inquiryId' => $inquiry->getId(), 'runId' => $run->getId(), 'draftId' => $draft->getId(), 'replayed' => true];
    }

    private function assertApprover(): void
    {
        if (!$this->canApprove()) {
            throw new Forbidden('Only the configured Eli approver can access drafts.');
        }
    }

    private function audit(Entity $draft, string $event, string $team): Entity
    {
        $revision = $draft->get('revision');
        $record = $this->records->save('EliDraftRevision', [
            'name' => $event, 'draftId' => $draft->getId(), 'runKey' => $draft->getId() . ":$revision:$event",
            'revision' => $revision, 'subject' => $draft->get('subject'), 'body' => $draft->get('body'),
            'event' => $event, 'actorId' => $this->user->getId(), 'eventAt' => gmdate('Y-m-d H:i:s'),
        ], $draft->get('assignedUserId'), $team);
        if ($this->fixtures->contains('EliApprovalDraft', $draft->getId())) {
            $this->fixtures->register($record);
        }
        return $record;
    }

    private function present(Entity $draft): array
    {
        return array_intersect_key((array) $draft->getValueMap(), array_flip([
            'id', 'recipient', 'subject', 'body', 'status', 'revision', 'decisionById', 'decidedAt',
        ]));
    }

    private function text(array $input, string $field, int $limit): string
    {
        $value = $input[$field] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $limit) {
            throw new BadRequest("Enter a valid $field.");
        }
        return trim($value);
    }
}
