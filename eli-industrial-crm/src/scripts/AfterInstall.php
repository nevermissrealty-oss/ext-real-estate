<?php

class AfterInstall
{
    public function run($container): void
    {
        $config = $container->get('config');
        $writer = $container->get('injectableFactory')->create(\Espo\Core\Utils\Config\ConfigWriter::class);
        $tabs = $config->get('tabList', []);
        $writer->set('realEstateEmailSending', false);
        $front = ['EliWorkspace', 'EliAssistant', 'RealEstateProperty', 'RealEstateRequest'];
        $other = array_filter($tabs, static fn ($tab) => !in_array($tab, $front, true));
        $writer->set('tabList', array_merge($front, $other));
        $writer->save();
        $container->get('injectableFactory')
            ->create(\Espo\Modules\EliIndustrialCRM\Tools\Branding::class)
            ->apply();

        $manager = $container->get('entityManager');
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
