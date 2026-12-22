<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Hooks\RealEstateRequest;

use Espo\Core\Acl;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

final class ContactCompany
{
    public function __construct(private EntityManager $entities, private Acl $acl) {}

    public function afterSave(Entity $requirement, array $options): void
    {
        $contactId = $requirement->get('contactId');
        $companyId = $requirement->get('eliCompanyId');
        if (!$requirement->isNew() || !($options['api'] ?? false) || !$contactId || !$companyId ||
            !$this->acl->checkField('Contact', 'account', 'edit')) return;

        // An explicitly selected company can fill a blank primary company, never replace one.
        $this->entities->getTransactionManager()->run(function () use ($companyId, $contactId): void {
            $contact = $this->entities->getRDBRepository('Contact')->where(['id' => $contactId])->forUpdate()->findOne();
            $company = $this->entities->getEntityById('Account', $companyId);
            if (!$contact || $contact->get('accountId') || !$company ||
                !$this->acl->checkEntityEdit($contact) || !$this->acl->checkEntityRead($company)) return;
            $contact->set('accountId', $companyId);
            $this->entities->saveEntity($contact);
        });
    }
}
