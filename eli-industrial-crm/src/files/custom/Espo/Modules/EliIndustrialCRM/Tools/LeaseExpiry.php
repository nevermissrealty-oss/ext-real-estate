<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder;

final class LeaseExpiry
{
    public function __construct(
        private EntityManager $entities,
        private Config $config,
        private Records $records,
        private Fixtures $fixtures,
    ) {}

    public function run(?array $leaseIds = null): array
    {
        $counts = ['created' => 0, 'existing' => 0, 'noRecipient' => 0, 'configured' => false];
        $approver = $this->entities->getEntityById('User', $this->config->get('eliApproverId') ?? '');
        $team = $approver?->get('defaultTeamId');
        if (!$approver?->get('isActive') || !$team) {
            return $counts;
        }
        $counts['configured'] = true;
        if ($leaseIds === []) return $counts;

        $window = $this->window();
        $query = $leaseIds === null ? $window : $window + ['id' => $leaseIds];
        foreach ($this->entities->getRDBRepository('EliLease')->where($query)->find() as $candidate) {
            $outcome = $this->entities->getTransactionManager()->run(function () use ($candidate, $window, $approver, $team): ?string {
                $lease = $this->entities->getRDBRepository('EliLease')->forUpdate()
                    ->where(['id' => $candidate->getId()] + $window)->findOne();
                if (!$lease) return null;
                $property = $this->entities->getRDBRepository('RealEstateProperty')->forUpdate()
                    ->where(['id' => $lease->get('propertyId'), 'status' => 'Leased'])->findOne();
                if (!$property) return null;
                $recipient = $this->recipient($lease);
                if (!$recipient) return 'noRecipient';

                $prior = SelectBuilder::create()->from('EliApprovalDraft')->withDeleted()
                    ->where(['leaseId' => $lease->getId()])->build();
                if ($this->entities->getRDBRepository('EliApprovalDraft')->clone($prior)->findOne()) return 'existing';

                $greeting = trim((string) $lease->get('tenantContactName'));
                $greeting = $greeting !== '' ? "Hi $greeting," : 'Hello,';
                $expiry = $lease->get('endsOn');
                $draft = $this->entities->getNewEntity('EliApprovalDraft');
                $draft->set([
                    'name' => 'Lease expiry follow-up',
                    'leaseId' => $lease->getId(),
                    'recipient' => $recipient,
                    'subject' => 'Planning ahead for your lease expiry',
                    'body' => "$greeting\n\nYour lease is due to expire on $expiry. Would you like to start looking for space? Let us know what would work for your team.",
                    'status' => 'Pending review',
                    'revision' => 1,
                    'assignedUserId' => $approver->getId(),
                    'teamsIds' => [$team],
                ]);
                $this->entities->saveEntity($draft);
                if ($this->fixtures->contains('EliLease', $lease->getId())) {
                    $this->fixtures->register($draft);
                }
                return 'created';
            });
            if ($outcome) ++$counts[$outcome];
        }
        return $counts;
    }

    public function missingRecipients(): array
    {
        $this->records->requireFields('EliLease', ['tenantLegalName', 'tenantContactEmail', 'endsOn', 'property']);
        $this->records->requireFields('RealEstateProperty', ['name']);
        $window = $this->window();
        $rows = [];
        foreach ($this->records->visible('EliLease') as $lease) {
            $expiry = $lease->get('endsOn');
            if (!$expiry || $expiry < $window['endsOn>='] || $expiry > $window['endsOn<='] || $this->recipient($lease)) {
                continue;
            }
            try {
                $property = $this->records->read('RealEstateProperty', $lease->get('propertyId') ?? '');
            } catch (NotFound) {
                continue;
            }
            if ($property->get('status') !== 'Leased') continue;
            $rows[] = [
                'id' => $lease->getId(),
                'property' => $property->get('name'),
                'tenant' => $lease->get('tenantLegalName'),
                'expiry' => $expiry,
            ];
        }
        usort($rows, static fn ($a, $b) => $a['expiry'] <=> $b['expiry']);
        return $rows;
    }

    public function recipient(Entity $lease): ?string
    {
        $email = trim((string) $lease->get('tenantContactEmail'));
        return filter_var($email, FILTER_VALIDATE_EMAIL) && str_ends_with(strtolower($email), '@example.invalid')
            ? $email : null;
    }

    private function window(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        return ['endsOn>=' => $today->format('Y-m-d'), 'endsOn<=' => self::monthsFrom($today, 8)];
    }

    public static function monthsFrom(DateTimeImmutable $today, int $months): string
    {
        $target = $today->modify('first day of this month')->modify("+$months months");
        $day = min((int) $today->format('j'), (int) $target->format('t'));
        return $target->format('Y-m-') . sprintf('%02d', $day);
    }
}
