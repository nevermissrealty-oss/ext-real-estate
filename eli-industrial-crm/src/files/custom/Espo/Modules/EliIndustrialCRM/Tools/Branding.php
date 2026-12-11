<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Attachment;
use Espo\ORM\EntityManager;
use RuntimeException;

final class Branding
{
    private const PATH = 'client/custom/modules/eli-industrial-crm/res/bussel-realty.png';

    public function __construct(
        private EntityManager $entities,
        private Config $config,
        private ConfigWriter $writer,
    ) {}

    public function apply(): void
    {
        $image = file_get_contents(self::PATH);
        if ($image === false) {
            throw new RuntimeException('The bundled Bussel Realty logo is missing.');
        }

        $id = $this->config->get('eliBusselLogoId');
        $logo = $id ? $this->entities->getEntityById('Attachment', $id) : null;
        if (!$logo) {
            /** @var Attachment $logo */
            $logo = $this->entities->getNewEntity('Attachment');
            $logo->set([
                'name' => 'Bussel Realty.png',
                'type' => 'image/png',
                'relatedType' => 'Settings',
            ]);
            $logo->setTargetField('companyLogo');
            $logo->setContents($image);
            $this->entities->saveEntity($logo);
        }

        $this->writer->set('eliBusselLogoId', $logo->getId());
        $this->writer->set('companyLogoId', $logo->getId());
        $this->writer->set('companyLogoName', $logo->getName());
        $this->writer->set('applicationName', 'Bussel Realty CRM');
        $this->writer->set('dateFormat', 'MM/DD/YYYY');
        $this->writer->set('timeFormat', 'hh:mm a');
        $front = ['EliQuickLog', 'EliWorkspace', 'EliAssistant', 'EliAssistActionPage', 'RealEstateProperty', 'RealEstateRequest',
            'Opportunity', 'EliShowings', 'Task', 'EliReports'];
        $nested = [...$front, 'EliListing', 'EliLease'];
        $other = array_values(array_filter($this->config->get('tabList', []), static fn ($tab) => !in_array($tab, $nested, true)));
        $this->writer->set('tabList', [...$front, ...$other]);
        $search = $this->config->get('globalSearchEntityList', []);
        $this->writer->set('globalSearchEntityList', array_values(array_unique([
            'RealEstateProperty', 'RealEstateRequest', 'Opportunity', 'Account', 'Contact', ...$search,
        ])));
        $this->writer->set('dashboardLayout', [['name' => 'Today', 'layout' => [
            ['id' => 'eli-today', 'name' => 'EliToday', 'x' => 0, 'y' => 0, 'width' => 4, 'height' => 6],
        ]]]);
        $this->writer->save();
    }
}
