<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Api;

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Modules\EliIndustrialCRM\Tools\Approvals;
use Espo\Modules\EliIndustrialCRM\Tools\Assistant;
use Espo\Modules\EliIndustrialCRM\Tools\Fixtures;
use Espo\Modules\EliIndustrialCRM\Tools\Inventory;
use Espo\Modules\EliIndustrialCRM\Tools\Matching;
use Espo\Modules\EliIndustrialCRM\Tools\CreateContext;
use Espo\Modules\EliIndustrialCRM\Tools\BusselAi;
use Espo\Modules\EliIndustrialCRM\Classes\Select\Task\PrimaryFilters\MyDue;
use Espo\Modules\EliIndustrialCRM\Tools\LeaseExpiry;
use Espo\Modules\EliIndustrialCRM\Tools\LeasePreview;
use Espo\Modules\EliIndustrialCRM\Tools\MigrationImport;
use Espo\Modules\EliIndustrialCRM\Tools\Records;
use Espo\Modules\EliIndustrialCRM\Tools\ReportPdf;
use Espo\Modules\EliIndustrialCRM\Tools\PropertySheet;
use Espo\Modules\EliIndustrialCRM\Tools\Reports;
use Espo\Modules\EliIndustrialCRM\Tools\Showings;
use Espo\Modules\EliIndustrialCRM\Tools\QuickLog;
use Espo\Modules\EliIndustrialCRM\Tools\NaturalQuickLog;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingProperties;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingAccess;
use Espo\Modules\EliIndustrialCRM\Tools\MeetingFieldNotes;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeTray;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakeAllowlist;
use Espo\Modules\EliIndustrialCRM\Tools\EmailIntakePreview;

final class Workspace implements Action
{
    public function __construct(
        private \Espo\Modules\EliIndustrialCRM\Tools\CalendarMeetings $calendarMeetings,
        private User $user,
        private EntityManager $entities,
        private Acl $acl,
        private Records $records,
        private Approvals $approvals,
        private Matching $matching,
        private CreateContext $createContext,
        private Fixtures $fixtures,
        private Reports $reports,
        private Showings $showings,
        private MigrationImport $migration,
        private Assistant $assistant,
        private BusselAi $busselAi,
        private ReportPdf $pdf,
        private PropertySheet $propertySheet,
        private LeaseExpiry $leaseExpiry,
        private LeasePreview $leasePreview,
        private Inventory $inventory,
        private QuickLog $quickLog,
        private NaturalQuickLog $naturalQuickLog,
        private MeetingProperties $meetingProperties,
        private MeetingAccess $meetingAccess,
        private MeetingFieldNotes $meetingFieldNotes,
        private EmailIntakeTray $intake,
        private EmailIntakeAllowlist $intakeAllowlist,
        private EmailIntakePreview $intakePreview,
        private \Espo\Modules\EliIndustrialCRM\Tools\OperationsAccess $operationsAccess,
        private \Espo\Modules\EliIndustrialCRM\Tools\AlertAcknowledgements $acknowledgements,
        private \Espo\Core\Select\Helpers\UserTimeZoneProvider $timeZone,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isRegular() && !$this->user->isAdmin()) {
            throw new Forbidden();
        }
        $operation = $request->getRouteParam('operation');
        if (in_array($operation, ['intake-settings', 'intake-allowlist', 'intake-test-parse'], true) && !$this->intake->allowed()) {
            throw new Forbidden();
        }
        $id = $request->getQueryParam('id') ?? '';
        if (in_array($operation, ['report', 'report-pdf', 'report-packet', 'today', 'acknowledge-task'], true)) {
            $this->operationsAccess->requireAccess();
        }
        if (in_array($operation, ['lease-missing-recipients', 'lease-preview'], true) &&
            !$this->acl->checkAdmin() && !$this->approvals->canApprove()) {
            throw new Forbidden();
        }
        if (strtoupper($request->getMethod()) === 'GET') {
            $data = match ($operation) {
                'assistant-ai-status' => $this->busselAi->status(),
                'assistant-shortlist' => $this->assistant->savedShortlist($id),
                'summary' => $this->summary(),
                'quick-log-recent' => ['activity' => $this->naturalQuickLog->recent()],
                'quick-log-language-status' => $this->naturalQuickLog->available(),
                'quick-log-search' => $this->quickLog->search(
                    $request->getQueryParam('kind') ?? '', $request->getQueryParam('q') ?? '',
                ),
                'calendar-meetings' => $this->calendarMeetings->list($request->getQueryParam('from'), $request->getQueryParam('to'),
                    $request->getQueryParam('typeIndex') === '1'),
                'inventory' => $this->inventory->list(),
                'import-batches' => $this->migration->batches(),
                'choices' => $this->choices($request->getQueryParam('scope')),
                'matches' => $this->matching->find($id),
                'property-matches' => $this->matching->findRequirements($id),
                'convert-defaults' => $this->matching->conversionDefaults($id, $request->getQueryParam('propertyId') ?? ''),
                'create-defaults' => $this->createContext->defaults($request->getQueryParam('target') ?? '',
                    $request->getQueryParam('source') ?? '', $id),
                'match-counts' => $this->matching->counts(),
                'company-counts' => $this->companyCounts(),
                'showings' => $this->showings->list(),
                'record-showings' => $this->showings->forRecord($request->getQueryParam('scope') ?? '', $id),
                'contact-properties' => $this->showings->contactProperties($id),
                'connected-properties' => $this->showings->connectedProperties($request->getQueryParam('scope') ?? '', $id),
                'property-people' => $this->showings->propertyPeople($id),
                'queue' => $this->approvals->queue(),
                'meeting-properties' => $this->meetingProperties->overview($id, $request->getQueryParam('q')),
                'property-meetings' => $this->meetingProperties->propertyMeetings($id),
                'meeting-field-access' => ['allowed' => $this->meetingAccess->allowed()],
                'meeting-field' => $this->meetingFieldNotes->overview($id),
                'intake-count' => ['pending' => $this->intake->count() ?? throw new Forbidden()],
                'intake-tray' => $this->intake->list((int) $request->getQueryParam('offset')),
                'intake-source' => $this->intake->source($id),
                'intake-settings' => $this->intakeAllowlist->settings(),
                'lease-missing-recipients' => $this->leaseExpiry->missingRecipients(),
                'report' => $this->reports->run($request->getQueryParam('kind') ?? '', $id),
                'report-pdf' => $this->reportPdf($request, $id),
                'today' => $this->today($request->getQueryParam('day'), $request->getQueryParam('start'), $request->getQueryParam('end')),
                default => throw new BadRequest('Unknown workspace view.'),
            };
        } else {
            $input = (array) $request->getParsedBody();
            $data = match ($operation) {
                'quick-log-language-preview' => $this->naturalQuickLog->preview($input),
                'quick-log-language-context' => $this->naturalQuickLog->context($input),
                'quick-log-language-save' => $this->naturalQuickLog->save($input),
                'quick-log-language-edit' => $this->naturalQuickLog->edit($input),
                'quick-log-language-undo' => $this->naturalQuickLog->undo($input),
                'quick-log-save' => $this->naturalQuickLog->saveManual($input),
                'quick-log-contact' => $this->quickLog->createContact($input),
                'quick-log-property' => $this->quickLog->createProperty($input),
                'inquiry' => $this->approvals->submit($input),
                'showing' => $this->showings->create($input),
                'decision' => $this->approvals->decide($input),
                'convert' => $this->matching->convert($this->id($input, 'requirementId'), $this->id($input, 'propertyId'),
                    $input['name'] ?? null, $input['party'] ?? null),
                'seed' => $this->fixtures->seed(),
                'cleanup' => $this->cleanup($input),
                'lease-preview' => $this->leasePreview->preview($input['csv'] ?? null),
                'import-preview' => $this->migration->preview($input),
                'import-apply' => $this->migration->apply($input),
                'import-undo' => $this->migration->undo($input),
                'assistant-ask' => $this->assistant->ask($input),
                'assistant-ai' => $this->busselAi->reply($input),
                'assistant-preview' => $this->assistant->preview($input),
                'assistant-apply' => $this->assistant->apply($input),
                'acknowledge-task' => $this->acknowledgeTask($input['id'] ?? null),
                'report-packet' => $this->reportPacket($input),
                'meeting-properties' => $this->meetingProperties->change($input),
                'meeting-field' => $this->meetingFieldNotes->update($input),
                'intake-update' => $this->intake->update($this->id($input, 'id'), $input['action'] ?? null, $input),
                'intake-allowlist' => $this->intakeAllowlist->change($this->user, $input['action'] ?? null, $input['address'] ?? null),
                'intake-test-parse' => $this->intakePreview->preview($this->user, $input['mailbox'] ?? null, $input['address'] ?? null),
                default => throw new BadRequest('Unknown workspace action.'),
            };
        }
        $response = ResponseComposer::json($data);
        $response->setHeader('Cache-Control', 'no-store');
        return $response;
    }

    private function summary(): array
    {
        return [
            'assistantProduction' => $this->busselAi->production(), 'dryRun' => true, 'sms' => false, 'approver' => $this->approvals->canApprove(),
            'assistantAiAvailable' => $this->busselAi->available(),
            'canViewOperations' => $this->operationsAccess->allowed(),
            'canManageIntake' => $this->intake->allowed(),
            'approverName' => $this->approvals->approverName(),
            'fixtureCount' => $this->acl->checkAdmin() ? $this->fixtures->count() : null,
            'fixtureControls' => getenv('ELI_PRIVATE_FIXTURE') === '1' && $this->acl->checkAdmin(),
        ];
    }

    private function choices(?string $scope): array
    {
        if (!in_array($scope, ['RealEstateRequest', 'RealEstateProperty', 'EliListing', 'Contact', 'Account', 'Opportunity', 'EliLease'], true)) {
            throw new BadRequest('Unknown record picker.');
        }
        $this->records->requireFields($scope, ['name']);
        $canReadAddress = $scope === 'RealEstateProperty' && $this->acl->checkField($scope, 'address');
        $canReadCompany = $scope === 'Contact' && $this->acl->checkField('Contact', 'account') &&
            $this->acl->checkScope('Account', 'read') && $this->acl->checkField('Account', 'name');
        $attributes = $canReadAddress ? ['addressStreet', 'addressCity'] : ($canReadCompany ? ['accountId'] :
            ($scope === 'RealEstateRequest' ? ['eliTransaction', 'eliTowns', 'eliMinSf', 'eliMaxSf'] : []));
        $list = $companies = [];
        if ($canReadCompany) {
            foreach ($this->records->visible('Account', []) as $company) {
                $companies[$company->getId()] = $company->get('name');
            }
        }
        foreach ($this->records->visible($scope, $attributes) as $entity) {
            $row = ['id' => $entity->getId(), 'name' => $entity->get('name')];
            if ($canReadAddress) {
                $row['address'] = trim(implode(', ', array_filter([$entity->get('addressStreet'), $entity->get('addressCity')])));
            }
            if ($scope === 'RealEstateRequest') {
                $context = [];
                foreach (['eliTransaction', 'eliTowns'] as $field) {
                    if ($this->acl->checkField($scope, $field) && $entity->get($field)) $context[] = $entity->get($field);
                }
                if ($this->acl->checkField($scope, 'eliMinSf') && $this->acl->checkField($scope, 'eliMaxSf')) {
                    $min = $entity->get('eliMinSf');
                    $max = $entity->get('eliMaxSf');
                    if ($min && $max) $context[] = number_format((float) $min) . '–' . number_format((float) $max) . ' SF';
                    elseif ($min) $context[] = 'Min ' . number_format((float) $min) . ' SF';
                    elseif ($max) $context[] = 'Max ' . number_format((float) $max) . ' SF';
                }
                $row['context'] = implode(' · ', $context);
            }
            if ($canReadCompany && isset($companies[$entity->get('accountId')])) {
                $row['company'] = $companies[$entity->get('accountId')];
            }
            $list[] = $row;
        }
        usort($list, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $list;
    }

    private function cleanup(array $input): array
    {
        $count = $input['count'] ?? null;
        if (!is_int($count) || ($input['confirmation'] ?? null) !== "DELETE $count FAKE RECORDS") {
            throw new BadRequest('Type the confirmation phrase shown with the fixture count.');
        }
        return $this->fixtures->delete($count);
    }

    private function companyCounts(): array
    {
        if (!$this->acl->checkScope('Account', 'read')) {
            throw new Forbidden();
        }
        $counts = [];
        foreach ($this->records->visible('Account', []) as $account) {
            $counts[$account->getId()] = ['eliPropertyCount' => null, 'eliPrimaryContactCount' => null];
        }
        foreach (['RealEstateProperty' => 'eliPropertyCount', 'Contact' => 'eliPrimaryContactCount'] as $scope => $field) {
            if (!$this->acl->checkScope($scope, 'read') || !$this->acl->checkField($scope, 'account')) {
                continue;
            }
            foreach ($counts as &$row) {
                $row[$field] = 0;
            }
            unset($row);
            foreach ($this->records->visible($scope, ['accountId']) as $record) {
                $accountId = $record->get('accountId');
                if (isset($counts[$accountId])) {
                    ++$counts[$accountId][$field];
                }
            }
        }
        return $counts;
    }

    private function today(?string $day, ?string $start, ?string $end): array
    {
        if (!preg_match('/^\d{4}-\d\d-\d\d$/D', $day ?? '') ||
            !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $start ?? '') ||
            !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $end ?? '')) {
            throw new BadRequest('The dashboard needs a valid date.');
        }
        $from = (new DateTimeImmutable($start))->format('Y-m-d H:i:s');
        $until = (new DateTimeImmutable($end))->format('Y-m-d H:i:s');
        $result = ['tasks' => [], 'teamTasks' => [], 'showings' => [], 'drafts' => [], 'matches' => []];
        $result = array_replace($result, $this->taskAlerts($day, $from, $until));
        if ($this->acl->checkScope('Meeting', 'read')) {
            $this->records->requireFields('Meeting', ['name', 'dateStart', 'dateEnd', 'status', 'eliShowing']);
            foreach ($this->records->visible('Meeting') as $meeting) {
                if ($meeting->get('eliShowing') && $meeting->get('status') !== 'Not Held' &&
                    $meeting->get('dateStart') < $until && $meeting->get('dateEnd') > $from) {
                    $result['showings'][] = ['id' => $meeting->getId(), 'name' => $meeting->get('name'), 'start' => $meeting->get('dateStart')];
                }
            }
        }
        foreach ($this->approvals->queue() as $draft) {
            if ($draft['status'] === 'Pending review') {
                $result['drafts'][] = ['id' => $draft['id'], 'name' => $draft['subject']];
            }
        }
        if ($this->acl->checkScope('RealEstateRequest', 'read') && $this->acl->checkScope('RealEstateProperty', 'read')) {
            $this->records->requireFields('RealEstateRequest', ['name', 'createdAt']);
            $result['matches'] = $this->matching->todayCounts($from, $until);
        }
        return $result;
    }

    private function taskAlerts(string $day, string $from, string $until): array
    {
        $result = ['tasks' => [], 'teamTasks' => []];
        if ($this->acl->checkScope('Task', 'read')) {
            $this->records->requireFields('Task', ['name', 'status', 'dateEnd', 'dateEndDate', 'assignedUser']);
            $teamIds = $this->acl->checkAdmin() ? $this->user->getLinkMultipleIdList('teams') : [];
            foreach ($this->records->visible('Task') as $task) {
                $due = $task->get('dateEndDate') ?: $task->get('dateEnd');
                if (!$due || in_array($task->get('status'), MyDue::CLOSED_STATUSES, true)) {
                    continue;
                }
                $dateOnly = strlen($due) === 10;
                $overdue = $due < ($dateOnly ? $day : $from);
                $row = ['id' => $task->getId(), 'name' => $task->get('name'), 'due' => $due, 'overdue' => $overdue,
                    'editable' => $this->acl->checkEntityEdit($task)];
                if ($task->get('assignedUserId') === $this->user->getId()) {
                    if ($dateOnly ? $due <= $day : $due < $until) $result['tasks'][] = $row;
                } elseif ($overdue && $teamIds) {
                    $assignee = $task->get('assignedUserId');
                    $user = $assignee ? $this->entities->getEntityById('User', $assignee) : null;
                    $assigneeOnTeam = $user && array_intersect($teamIds, $user->getTeamIdList());
                    if (!$assigneeOnTeam && !$this->entities->getRDBRepository('Task')->getRelation($task, 'teams')
                        ->where(['id' => $teamIds])->findOne()) {
                        continue;
                    }
                    $result['teamTasks'][] = $row + ['assignee' => $user?->get('name')];
                }
            }
            foreach (['tasks', 'teamTasks'] as $group) {
                usort($result[$group], static fn ($a, $b) => strcmp($a['due'], $b['due']));
            }
        }
        foreach ($result as $group => $rows) {
            $result[$group] = $this->acknowledgements->annotate($rows, 'task', 'id', 'due');
        }
        return $result;
    }

    private function acknowledgeTask(mixed $id): array
    {
        $start = new DateTimeImmutable('today', new \DateTimeZone($this->timeZone->get()));
        $utc = new \DateTimeZone('UTC');
        $groups = $this->taskAlerts($start->format('Y-m-d'), $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'));
        return $this->acknowledgements->acknowledge([...$groups['tasks'], ...$groups['teamTasks']], 'task', 'id', 'due', $id);
    }

    private function id(array $data, string $field): string
    {
        if (!is_string($data[$field] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $data[$field])) {
            throw new BadRequest("A valid $field is required.");
        }
        return $data[$field];
    }

    private function reportPdf(Request $request, string $id): array
    {
        $kind = $request->getQueryParam('kind') ?? '';
        if ($kind === 'property') {
            return ['pdf' => base64_encode($this->pdf->sheets([$this->propertySheet->data($id)]))];
        }
        $report = $this->reports->run($kind, $id);
        if (!empty($report['hasMissing']) && $request->getQueryParam('confirmMissing') !== '1') {
            throw new BadRequest('Some specifications are not entered. Confirm before downloading this report.');
        }
        return ['pdf' => base64_encode($this->pdf->render($report))];
    }

    private function reportPacket(array $input): array
    {
        $requirementId = $this->id($input, 'requirementId');
        $ids = $input['propertyIds'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > 10 ||
            count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
            throw new BadRequest('Select between one and ten different matched properties.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $id)) {
                throw new BadRequest('Select valid properties.');
            }
        }
        $result = $this->matching->find($requirementId);
        $eligible = array_column($result['matches'], 'id');
        if ($result['missingCriteria'] || array_diff($ids, $eligible)) {
            throw new BadRequest('The selection no longer matches this requirement. Run the matcher again.');
        }
        $this->records->requireFields('RealEstateRequest', ['name']);
        $requirement = $this->records->read('RealEstateRequest', $requirementId);
        $sheets = array_map($this->propertySheet->data(...), $ids);
        return ['pdf' => base64_encode($this->pdf->sheets($sheets, (string) $requirement->get('name')))];
    }
}
