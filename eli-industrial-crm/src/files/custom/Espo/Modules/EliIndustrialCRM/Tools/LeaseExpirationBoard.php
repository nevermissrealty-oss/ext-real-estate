<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class LeaseExpirationBoard
{
    public function __construct(
        private Records $records, private Acl $acl, private EntityManager $entities,
        private LeaseExpiry $expiry, private User $user, private Config $config, private OperationsAccess $access, private AlertAcknowledgements $acknowledgements,
    ) {}

    public function canRun(): bool
    {
        return (bool) $this->config->get('eliApproverId') &&
            ($this->user->isAdmin() || $this->user->getId() === $this->config->get('eliApproverId'));
    }

    public function run(): array
    {
        if (!$this->canRun()) throw new Forbidden();
        $rows = $this->list()['rows'];
        return $this->expiry->run(array_values(array_filter(array_column($rows, 'leaseId'))));
    }

    public function list(): array
    {
        $this->access->requireAccess();
        if (!$this->acl->checkScope('RealEstateProperty', 'read') || !$this->acl->checkScope('EliLease', 'read')) {
            throw new Forbidden();
        }
        $this->records->requireFields('RealEstateProperty', ['name', 'status']);
        $this->records->requireFields('EliLease', ['property']);
        $properties = [];
        foreach ($this->records->visible('RealEstateProperty') as $property) {
            if ($property->get('status') === 'Leased') $properties[$property->getId()] = $property;
        }
        $leases = $drafts = $rows = [];
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        foreach ($this->records->visible('EliLease') as $lease) {
            $id = $lease->get('propertyId');
            if (isset($properties[$id])) $leases[$id][] = $lease;
        }
        if ($this->canRun()) {
            foreach ($this->entities->getRDBRepository('EliApprovalDraft')->where(['leaseId!=' => null])->find() as $draft) {
                if ($this->user->isAdmin() || $draft->get('assignedUserId') === $this->user->getId()) {
                    $drafts[$draft->get('leaseId')] = $draft;
                }
            }
        }
        foreach ($properties as $id => $property) {
            foreach ($leases[$id] ?? [null] as $lease) {
                $ends = $this->value($lease, 'endsOn');
                $email = $this->value($lease, 'tenantContactEmail');
                $months = $ends ? $today->diff(new DateTimeImmutable($ends, new DateTimeZone('UTC'))) : null;
                $address = $this->acl->checkField('RealEstateProperty', 'address') ?
                    implode(', ', array_filter([$property->get('addressStreet'), $property->get('addressCity'), $property->get('addressState')])) : '';
                $bucket = match (true) {
                    !$ends => 'missingDate',
                    $ends < $today->format('Y-m-d') => 'expired',
                    $ends <= LeaseExpiry::monthsFrom($today, 8) => 'within8',
                    $ends <= LeaseExpiry::monthsFrom($today, 12) => 'within12',
                    default => 'over12',
                };
                $draft = $drafts[$lease?->getId() ?? ''] ?? null;
                $noRecipient = !$email || !$lease || !$this->expiry->recipient($lease);
                $rows[] = [
                    'propertyId' => $id, 'property' => $property->get('name'), 'address' => $address,
                    'propertySf' => $this->value($property, 'eliAvailableSf'),
                    'leaseId' => $lease?->getId(), 'tenant' => $this->value($lease, 'tenantLegalName'),
                    'contact' => $this->value($lease, 'tenantContactName'), 'email' => $email, 'endsOn' => $ends,
                    'leasedSf' => $this->value($lease, 'leasedSf'),
                    'remaining' => $months ? ($months->invert ? 'Expired' : sprintf('%d months, %d days', $months->y * 12 + $months->m, $months->d)) : null,
                    'buckets' => $noRecipient ? [$bucket, 'missingEmail'] : [$bucket],
                    'draftId' => $draft?->getId(),
                    'draftStatus' => match ($draft?->get('status')) {
                        'Approved (dry run)' => 'Approved', 'Pending review' => 'Draft in Approval Queue',
                        'Rejected' => 'Rejected', default => $noRecipient ? 'No recipient' : 'No draft yet',
                    },
                ];
            }
        }
        usort($rows, static fn ($a, $b) => ($a['endsOn'] ?: '9999') <=> ($b['endsOn'] ?: '9999') ?: strcasecmp($a['property'], $b['property']));
        $counts = array_fill_keys(['within8', 'within12', 'over12', 'expired', 'missingDate', 'missingEmail'], 0);
        foreach ($rows as $row) foreach ($row['buckets'] as $bucket) ++$counts[$bucket];
        $alerts = $this->alertRows($rows);
        $acknowledged = array_column($this->acknowledgements->annotate($alerts, 'lease', 'leaseId', 'endsOn'), null, 'leaseId');
        foreach ($rows as &$row) {
            $alert = $acknowledged[$row['leaseId'] ?? ''] ?? null;
            $row['canAcknowledge'] = $alert !== null;
            $row['acknowledgement'] = $alert['acknowledgement'] ?? null;
        }
        unset($row);
        return ['rows' => $rows, 'counts' => $counts, 'canRun' => $this->canRun()];
    }

    public function acknowledge(mixed $id): array
    {
        return $this->acknowledgements->acknowledge($this->alertRows($this->list()['rows']),
            'lease', 'leaseId', 'endsOn', $id);
    }

    private function alertRows(array $rows): array
    {
        return array_values(array_filter($rows, static fn ($row) =>
            $row['leaseId'] && in_array('within8', $row['buckets'], true)));
    }

    private function value(?Entity $row, string $field): mixed
    {
        return $row && $this->acl->checkField($row->getEntityType(), $field) ? $row->get($field) : null;
    }
}
