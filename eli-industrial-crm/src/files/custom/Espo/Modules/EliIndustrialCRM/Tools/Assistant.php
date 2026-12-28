<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Throwable;

final class Assistant
{
    public function __construct(
        private Matching $matching,
        private Records $records,
        private Acl $acl,
        private Approvals $approvals,
        private Fixtures $fixtures,
        private EntityManager $entities,
        private User $user,
        private Config $config,
        private AssistMode $mode,
        private AssistDrafter $drafter,
    ) {}

    public function ask(array $input): array
    {
        $kind = $input['kind'] ?? null;
        if ($kind === 'search') {
            return $this->search($this->text($input, 'query', 300));
        }
        if ($kind === 'tasks') {
            $this->records->requireFields('Task', ['name', 'status', 'dateEnd', 'dateEndDate', 'assignedUser']);
            $tasks = [];
            foreach ($this->records->visible('Task') as $task) {
                if ($task->get('assignedUserId') !== $this->user->getId() ||
                    in_array($task->get('status'), ['Completed', 'Canceled', 'Deferred'], true)) {
                    continue;
                }
                $tasks[] = ['id' => $task->getId(), 'name' => $task->get('name'),
                    'due' => $task->get('dateEndDate') ?? $task->get('dateEnd')];
            }
            usort($tasks, static fn ($a, $b) => ($a['due'] ?? '9999') <=> ($b['due'] ?? '9999'));
            return ['kind' => $kind, 'total' => count($tasks), 'tasks' => $tasks, 'assignee' => $this->user->get('name')];
        }
        if (!in_array($kind, ['matches', 'explain'], true)) {
            throw new BadRequest('Choose matches, an explanation, or your open tasks.');
        }
        $result = $this->matching->find($this->id($input, 'requirementId'));
        if ($kind === 'explain') {
            $id = $this->id($input, 'propertyId');
            $result = array_map(static fn ($items) => array_values(array_filter($items, static fn ($item) => $item['id'] === $id)),
                array_intersect_key($result, ['matches' => true, 'rejected' => true])) + ['missingCriteria' => $result['missingCriteria']];
        }
        $row = $result['matches'][0] ?? $result['rejected'][0] ?? null;
        $verdict = null;
        if ($kind === 'explain') {
            $verdict = match (true) {
                (bool) $result['missingCriteria'] => 'Cannot compare: ' . implode(' ', $result['missingCriteria']),
                !$row => 'No readable matcher evidence is available for this property.',
                $row['eligible'] => 'Passes: ' . $row['name'] . ' meets the recorded requirements.',
                (bool) $row['failed'] => 'Fails: ' . implode(' ', $row['failed']),
                default => 'Cannot pass: ' . implode(' ', $row['missing']),
            };
        }
        return ['kind' => $kind, 'verdict' => $verdict, 'total' => count($result['matches']),
            'locationNote' => $result['locationNote'] ?? null,
            'matches' => $result['matches'],
            'rejected' => $result['rejected'], 'missingCriteria' => $result['missingCriteria']];
    }

    private function search(string $query): array
    {
        $scopes = [
            'RealEstateProperty' => ['Property', ['name', 'addressCity', 'addressStreet', 'addressState']],
            'RealEstateRequest' => ['Requirement', ['name', 'eliTowns']],
            'Contact' => ['Contact', ['name', 'firstName', 'lastName']],
            'Account' => ['Company', ['name']],
            'Opportunity' => ['Opportunity', ['name']],
            'EliListing' => ['Listing', ['name']],
            'Task' => ['Task', ['name']],
        ];
        $query = mb_strtolower($query);
        $qualifiers = [
            'properties' => 'RealEstateProperty', 'property' => 'RealEstateProperty', 'warehouses' => 'RealEstateProperty',
            'requirements' => 'RealEstateRequest', 'requirement' => 'RealEstateRequest', 'contacts' => 'Contact',
            'contact' => 'Contact', 'companies' => 'Account', 'company' => 'Account', 'opportunities' => 'Opportunity',
            'opportunity' => 'Opportunity', 'listings' => 'EliListing', 'listing' => 'EliListing',
        ];
        $words = preg_split('/[^\p{L}\p{N}]+/u', $query, flags: PREG_SPLIT_NO_EMPTY);
        $scope = null;
        $terms = [];
        foreach ($words as $word) {
            if (isset($qualifiers[$word])) {
                $scope ??= $qualifiers[$word];
            } elseif (!in_array($word, ['show', 'find', 'search', 'for', 'in', 'at', 'a', 'me', 'my', 'all', 'the', 'please', 'list'], true)) {
                $terms[] = $word;
            }
        }
        if (!$terms && !$scope) {
            return ['total' => 0, 'records' => []];
        }
        $hits = [];
        foreach ($scopes as $type => [$label, $attributes]) {
            if (($scope && $scope !== $type) || !$this->acl->checkScope($type, 'read') ||
                !$this->acl->checkField($type, 'name')) {
                continue;
            }
            $fields = array_filter($attributes, fn ($field) => $this->acl->checkField(
                $type, str_starts_with($field, 'address') ? 'address' : $field
            ));
            foreach ($this->records->visible($type) as $record) {
                $name = $record->get('name');
                $haystack = mb_strtolower(implode(' ', array_map(
                    static fn ($field) => (string) $record->get($field), $fields
                )));
                foreach ($terms as $term) {
                    if (!str_contains($haystack, $term)) {
                        continue 2;
                    }
                }
                $hits[] = ['id' => $record->getId(), 'name' => $name, 'scope' => $type, 'label' => $label,
                    'rank' => str_contains(mb_strtolower((string) $name), $query) ? 0 : 1];
            }
        }
        usort($hits, static fn ($a, $b) => ($a['rank'] <=> $b['rank']) ?: strnatcasecmp((string) $a['name'], (string) $b['name']));
        return ['total' => count($hits), 'records' => array_slice($hits, 0, 20)];
    }

    public function preview(array $input): array
    {
        $proposal = $this->proposal($input);
        if (in_array($proposal['kind'], ['bundle', 'shortlist', 'email'], true) &&
            ($input['generateDraft'] ?? false) === true && !isset($input['draftSubject'], $input['draftBody'])) {
            $instruction = $this->text($input, 'instruction', 300);
            $generated = $this->drafter->draft($proposal, $instruction);
            if ($generated) {
                $input['draftSubject'] = $generated['title'];
                $input['draftBody'] = $generated['body'];
                $proposal = $this->proposal($input);
            }
            $draftSource = $generated ? 'Gemini-assisted wording' : 'CRM template · AI wording unavailable';
        }
        $proposal['expires'] = time() + 600;
        $id = $this->id($input, 'requestId');
        return $proposal + ['draftSource' => $draftSource ?? null, 'token' => $this->token($proposal, $id),
            'confirmation' => $this->token(['confirmation' => true, 'expires' => $proposal['expires']], $id)];
    }

    public function apply(array $input): array
    {
        $mode = $this->mode->state();
        if (!$mode['fixture'] && !$mode['production']) {
            throw new Forbidden('Assistant actions require a private HTTPS CRM or loopback fixture.');
        }
        $id = $this->id($input, 'requestId');
        $expires = $input['expires'] ?? null;
        $token = $input['token'] ?? null;
        if (!is_int($expires) || $expires < time() || $expires > time() + 600 || !is_string($token)) {
            throw new Conflict('Preview the action again before approving.');
        }
        if (!hash_equals($this->token(['confirmation' => true, 'expires' => $expires], $id),
            (string) ($input['confirmation'] ?? '')) && ($mode['production'] ||
                in_array($input['kind'] ?? '', ['bundle', 'note', 'email'], true))) {
            throw new Conflict('Confirm the current preview before creating anything.');
        }
        $key = hash('sha256', $this->user->getId() . ':' . $id);
        $legacyKey = hash('sha256', $this->user->getId() . ':' . $id . ':' . $token);
        $replay = $this->previous($key) ?? $this->previous($legacyKey);
        if ($replay) {
            return $replay;
        }
        try {
            return $this->entities->getTransactionManager()->run(function () use ($input, $id, $expires, $token, $key): array {
                $proposal = $this->proposal($input) + ['expires' => $expires];
                if (!hash_equals($this->token($proposal, $id), $token)) {
                    throw new Conflict('The proposed action or source records changed. Preview again.');
                }
                $prior = $this->previous($key);
                if ($prior) {
                    return $prior;
                }
                $source = $proposal['source'];
                $targets = [];
                if ($proposal['kind'] === 'note') {
                    $target = $this->records->save('EliNote', ['name' => $proposal['title'], 'propertyId' => $source,
                        'body' => $proposal['body']], options: ['silent' => true]);
                    $parent = 'RealEstateProperty';
                } elseif ($proposal['kind'] === 'task') {
                    $target = $this->records->save('Task', [
                        'name' => $proposal['title'], 'parentType' => 'RealEstateProperty', 'parentId' => $source,
                        'dateEndDate' => $proposal['due'], 'status' => 'Not Started',
                    ], options: ['silent' => true]);
                    $parent = 'RealEstateProperty';
                } else {
                    $target = $this->approvals->prepareShortlist(
                        $source, $proposal['recipient'], $proposal['title'], $proposal['body'], $proposal['propertyIds'], confirmedAssistant: true
                    );
                    $parent = 'RealEstateRequest';
                    if ($proposal['kind'] === 'bundle') {
                        $shortlist = $this->records->save('EliAssistShortlist', [
                            'name' => $proposal['title'], 'requirementId' => $source, 'propertyIds' => $proposal['propertyIds'],
                        ], options: ['silent' => true]);
                        $task = $this->records->save('Task', [
                            'name' => $proposal['taskTitle'], 'parentType' => 'RealEstateRequest', 'parentId' => $source,
                            'dateEndDate' => $proposal['due'], 'status' => 'Not Started',
                        ], options: ['silent' => true]);
                        $targets = [$shortlist->getId(), $task->getId()];
                        if ($this->fixtures->contains($parent, $source)) {
                            $this->fixtures->register($shortlist);
                            $this->fixtures->register($task);
                        }
                    }
                }
                $journal = $this->records->save('EliAssistantAction', [
                    'name' => 'Approved assistant action', 'actionKey' => $key,
                    'targetId' => $target->getId(), 'targetType' => $target->getEntityType(), 'targets' => $targets,
                ]);
                if ($this->fixtures->contains($parent, $source)) {
                    if (in_array($proposal['kind'], ['task', 'note'], true)) {
                        $this->fixtures->register($target);
                    }
                    $this->fixtures->register($journal);
                }
                return ['id' => $target->getId(), 'type' => $target->getEntityType(), 'replayed' => false, 'targets' => $targets];
            });
        } catch (Throwable $error) {
            if ($prior = $this->previous($key)) {
                return $prior;
            }
            throw $error;
        }
    }

    private function proposal(array $input): array
    {
        $kind = $input['kind'] ?? null;
        if ($kind === 'note') {
            if (!$this->acl->checkScope('EliNote', 'create')) throw new Forbidden();
            $this->records->requireFields('RealEstateProperty', ['name']);
            $source = $this->id($input, 'propertyId');
            $property = $this->records->read('RealEstateProperty', $source);
            return ['kind' => $kind, 'source' => $source, 'sourceName' => $property->get('name'),
                'title' => $this->text($input, 'title', 150), 'body' => $this->text($input, 'body', 4000)];
        }
        if ($kind === 'task') {
            if (!$this->acl->checkScope('Task', 'create')) {
                throw new Forbidden();
            }
            $source = $this->id($input, 'propertyId');
            $this->records->read('RealEstateProperty', $source);
            $due = $this->due($input);
            return ['kind' => $kind, 'source' => $source, 'title' => $this->text($input, 'title', 150), 'due' => $due];
        }
        if (!in_array($kind, ['shortlist', 'bundle', 'email'], true) || !$this->approvals->canApprove()) {
            throw new Forbidden('Only the configured approver can prepare outbound shortlist drafts.');
        }
        $source = $this->id($input, 'requirementId');
        $recipient = $this->text($input, 'recipient', 254);
        $this->mode->recipient($recipient, confirmedDraft: true);
        $record = $this->records->read('RealEstateRequest', $source);
        $this->records->requireFields('RealEstateRequest', ['name']);
        $name = (string) $record->get('name');
        $details = ['sourceName' => $name];
        if ($kind === 'email') {
            return $this->draftText(['kind' => $kind, 'source' => $source,
                'recipient' => $recipient, 'propertyIds' => [],
                'title' => ($input['title'] ?? '') === '' ? 'Industrial property follow-up — ' . mb_substr($name, 0, 100)
                    : $this->text($input, 'title', 150),
                'body' => ($input['body'] ?? '') === '' ? 'Please let me know if you would like to discuss next steps.'
                    : $this->text($input, 'body', 4000)] + $details, $input);
        }
        if ($kind === 'bundle') {
            if (!$this->acl->checkScope('Task', 'create')) throw new Forbidden();
            $details += ['due' => $this->due($input), 'taskTitle' => 'Follow up — ' . mb_substr($name, 0, 130)];
        }
        $results = $this->matching->find($source);
        $shortlist = array_slice($results['matches'], 0, 3);
        if (!$shortlist) {
            throw new BadRequest('There are no eligible properties to shortlist.');
        }
        $lines = array_map(static fn ($match) => $match['name'] . ' — ' . implode(' ', $match['passed']), $shortlist);
        $fixture = $this->mode->state()['fixture'];
        $facts = array_map(static fn ($match) => ['name' => mb_substr($match['name'], 0, 160),
            'town' => $match['town'], 'clear height' => $match['clearHeight']], $shortlist);
        return $this->draftText(['kind' => $kind, 'source' => $source, 'recipient' => $recipient,
            'draftFacts' => $facts, 'propertyIds' => array_column($shortlist, 'id'),
            'title' => $fixture ? 'FAKE — Industrial property shortlist' : 'Industrial property shortlist — ' . mb_substr($name, 0, 100),
            'body' => "Here are the properties that meet your recorded requirements:\n\n" . implode("\n\n", $lines)] + $details, $input);
    }

    private function draftText(array $proposal, array $input): array
    {
        if (!array_key_exists('draftSubject', $input) && !array_key_exists('draftBody', $input)) return $proposal;
        $title = $this->text($input, 'draftSubject', 150);
        $body = $this->text($input, 'draftBody', 4000);
        if (preg_match('/[\x00-\x1f<>]/', $title) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f<>]/', $body)) {
            throw new BadRequest('Use plain text for the draft subject and body.');
        }
        return array_replace($proposal, ['title' => $title, 'body' => $body]);
    }

    public function savedShortlist(string $id): array
    {
        $id = $this->id(['id' => $id], 'id');
        $row = $this->entities->getRDBRepository('EliAssistShortlist')->where([
            'id' => $id, 'assignedUserId' => $this->user->getId(),
        ])->findOne();
        if (!$row) throw new Forbidden('This shortlist is unavailable.');
        $requirement = $this->records->read('RealEstateRequest', $row->get('requirementId'));
        $this->records->requireFields('RealEstateRequest', ['name']);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $properties = [];
        foreach ($row->get('propertyIds') ?? [] as $propertyId) {
            $property = $this->records->read('RealEstateProperty', $propertyId);
            $properties[] = ['id' => $propertyId, 'name' => $property->get('name'), 'scope' => 'RealEstateProperty'];
        }
        return ['kind' => 'records', 'source' => ['id' => $requirement->getId(),
            'name' => $requirement->get('name'), 'scope' => 'RealEstateRequest'], 'records' => $properties];
    }

    private function due(array $input): string
    {
        $due = $this->text($input, 'due', 10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $parts) ||
            !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new BadRequest('Enter a valid follow-up date.');
        }
        return $due;
    }

    private function previous(string $key): ?array
    {
        $row = $this->entities->getRDBRepository('EliAssistantAction')->where([
            'actionKey' => $key, 'assignedUserId' => $this->user->getId(),
        ])->findOne();
        return $row ? ['id' => $row->get('targetId'), 'type' => $row->get('targetType'), 'replayed' => true, 'targets' => $row->get('targets') ?? []] : null;
    }

    private function token(array $proposal, string $id): string
    {
        return hash_hmac('sha256', json_encode([$this->user->getId(), $id, $proposal], JSON_THROW_ON_ERROR), $this->config->get('cryptKey'));
    }

    private function id(array $input, string $field): string
    {
        $value = $this->text($input, $field, 64);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $value)) {
            throw new BadRequest("Invalid $field.");
        }
        return $value;
    }

    private function text(array $input, string $field, int $length): string
    {
        $value = $input[$field] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $length) {
            throw new BadRequest("Enter a valid $field.");
        }
        return trim($value);
    }
}
