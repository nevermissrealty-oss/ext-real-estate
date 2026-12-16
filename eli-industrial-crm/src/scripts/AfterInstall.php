<?php

use Espo\ORM\Query\UpdateBuilder;
use Espo\Modules\EliIndustrialCRM\Tools\DealStage;

class AfterInstall
{
    public function run($container): void
    {
        $config = $container->get('config');
        $writer = $container->get('injectableFactory')->create(\Espo\Core\Utils\Config\ConfigWriter::class);
        $tabs = $config->get('tabList', []);
        $writer->set('realEstateEmailSending', false);
        // Live Dec 15 settings, kept in repo so redeploys do not drift:
        // Brevo system mail handles account-request verification and
        // forgot-password reset (scoped dry-run lift in code); timezone NY.
        $writer->set('passwordRecoveryDisabled', false);
        $writer->set('passwordRecoveryForAdminDisabled', false);
        $writer->set('passwordRecoveryForInternalUsersDisabled', false);
        $writer->set('passwordRecoveryNoExposure', true);
        $writer->set('timeZone', 'America/New_York');
        $front = ['EliWorkspace', 'EliAssistant', 'RealEstateProperty', 'RealEstateRequest'];
        $other = array_filter($tabs, static fn ($tab) => !in_array($tab, $front, true));
        $writer->set('tabList', array_merge($front, $other));
        $writer->save();
        $container->get('injectableFactory')
            ->create(\Espo\Modules\EliIndustrialCRM\Tools\Branding::class)
            ->apply();

        $manager = $container->get('entityManager');
        // Convert legacy property states once. An unverified active record stays off the market.
        $active = ['New', 'Assigned', 'In Process'];
        $mappings = [
            [['status' => $active, 'eliAvailability' => 'Available'], 'Available'],
            [['status' => 'Completed', 'eliOffering' => 'Lease'], 'Leased'],
            [['status' => 'Completed', 'eliOffering' => 'Sale'], 'Sold'],
            [['status' => [...$active, 'Completed', 'Canceled', 'Lost']], 'Off Market'],
        ];
        $manager->getTransactionManager()->run(function () use ($manager, $mappings): void {
            foreach ($mappings as [$where, $status]) {
                $query = UpdateBuilder::create()->in('RealEstateProperty')
                    ->where($where)->set(['status' => $status])->build();
                $manager->getQueryExecutor()->execute($query);
            }
        });

        // Preserve unresolved historical values for the Needs review list.
        foreach ($manager->getRDBRepository('Opportunity')->find() as $deal) {
            $old = [$deal->get('eliPipeline'), $deal->get('eliStage')];
            $mapped = DealStage::legacy(...$old);
            if (!$mapped || $mapped === $old) continue;
            [$pipeline, $stage] = $mapped;
            $query = UpdateBuilder::create()->in('Opportunity')
                ->where(['id' => $deal->getId(), 'eliPipeline' => $old[0], 'eliStage' => $old[1]])
                ->set(['eliPipeline' => $pipeline, 'eliStage' => $stage, 'stage' => DealStage::stock($stage)])->build();
            $manager->getQueryExecutor()->execute($query);
        }

        $scheduled = $manager->getRDBRepository('ScheduledJob');
        if (!$scheduled->where(['job' => 'EliLeaseExpiry'])->findOne()) {
            $job = $manager->getNewEntity('ScheduledJob');
            $job->set(['name' => 'Lease expiry drafts', 'job' => 'EliLeaseExpiry',
                'status' => 'Active', 'scheduling' => '0 8 * * *']);
            $manager->saveEntity($job);
        }

        $jobs = $manager->getRDBRepository('ScheduledJob')->where([
            'job' => ['SendPropertyMatches', 'PropertyMatchingUpdate'],
        ])->find();

        foreach ($jobs as $job) {
            $job->set('status', 'Inactive');
            $manager->saveEntity($job);
        }

        // Retain historical rows, but make pending stock deliveries non-runnable.
        $items = $manager->getRDBRepository('RealEstateSendMatchesQueueItem')
            ->where(['isProcessed' => false])->find();

        foreach ($items as $item) {
            $item->set('isProcessed', true);
            $manager->saveEntity($item);
        }
    }
}
