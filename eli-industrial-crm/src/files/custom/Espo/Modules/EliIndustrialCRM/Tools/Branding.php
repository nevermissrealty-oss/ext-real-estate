<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\Attachment;
use Espo\Entities\User;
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
        $this->writer->set('authAnotherUserDisabled', true);
        $this->ensureApproverNavigation();
        $this->writer->set('dateFormat', 'MM/DD/YYYY');
        $this->writer->set('timeFormat', 'hh:mm a');
        $front = ['EliQuickLog', 'EliWorkspace', 'EliAssistant', 'RealEstateProperty', 'RealEstateRequest',
            'Opportunity', 'EliShowings', 'Task', 'EliReports'];
        $nested = [...$front, 'EliAssistActionPage', 'EliListing', 'EliLease'];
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

    private function ensureApproverNavigation(): void
    {
        $eli = $this->entities->getEntityById('User', (string) $this->config->get('eliApproverId'));
        $previous = (string) $this->config->get('eliApproverNavigationUserId');
        $roleId = (string) $this->config->get('eliApproverNavigationRoleId');
        $users = $this->entities->getRDBRepository('User');
        $role = $roleId !== '' ? $this->entities->getEntityById('Role', $roleId) : null;
        $enabled = $eli instanceof User && $eli->isRegular() && $eli->isActive();
        if ($role && $previous !== '' && (!$enabled || $previous !== $eli->getId())) {
            $old = $users->getById($previous);
            if ($old) $users->getRelation($old, 'roles')->unrelate($role);
            $this->writer->set('eliApproverNavigationUserId', null);
        }
        if (!$enabled) return;

        // Lead and Call are opt-in scopes. Leave the rest of Eli's role and permissions alone.
        $read = (object) ['read' => 'team', 'create' => 'no', 'edit' => 'no', 'delete' => 'no', 'stream' => 'no'];
        $role ??= $this->entities->getNewEntity('Role');
        $role->set(['name' => 'Eli CRM: approver Lead and Call navigation', 'data' => (object) ['Lead' => $read, 'Call' => $read]]);
        $this->entities->saveEntity($role);
        $roles = $users->getRelation($eli, 'roles');
        if (!$roles->isRelated($role)) $roles->relate($role);
        $this->writer->set('eliApproverNavigationRoleId', $role->getId());
        $this->writer->set('eliApproverNavigationUserId', $eli->getId());
    }
}
