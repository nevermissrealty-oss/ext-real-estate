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

    public function run(): void
    {
        $approver = $this->entities->getEntityById('User', $this->config->get('eliApproverId') ?? '');
        $team = $approver?->get('defaultTeamId');
        if (!$approver?->get('isActive') || !$team) {
            return;
        }

        $window = $this->window();
        foreach ($this->entities->getRDBRepository('EliLease')->where($window)->find() as $candidate) {
            $this->entities->getTransactionManager()->run(function () use ($candidate, $window, $approver, $team): void {
                $lease = $this->entities->getRDBRepository('EliLease')->forUpdate()
                    ->where(['id' => $candidate->getId()] + $window)->findOne();
                $recipient = $lease ? $this->recipient($lease) : null;
                if (!$lease || !$recipient) {
                    return;
                }

                $prior = SelectBuilder::create()->from('EliApprovalDraft')->withDeleted()
                    ->where(['leaseId' => $lease->getId()])->build();
                if ($this->entities->getRDBRepository('EliApprovalDraft')->clone($prior)->findOne()) {
                    return;
                }
                $property = $this->entities->getEntityById('RealEstateProperty', $lease->get('propertyId') ?? '');
                if (!$property) {
                    return;
                }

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
            });
        }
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

    private function recipient(Entity $lease): ?string
    {
        $email = trim((string) $lease->get('tenantContactEmail'));
        return filter_var($email, FILTER_VALIDATE_EMAIL) && str_ends_with(strtolower($email), '@example.invalid')
            ? $email : null;
    }

    private function window(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $target = $today->modify('first day of this month')->modify('+8 months');
        $day = min((int) $today->format('j'), (int) $target->format('t'));
        return ['endsOn>=' => $today->format('Y-m-d'), 'endsOn<=' => $target->format('Y-m-') . sprintf('%02d', $day)];
    }
}
