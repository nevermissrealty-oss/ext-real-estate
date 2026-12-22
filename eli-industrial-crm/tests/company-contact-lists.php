<?php

declare(strict_types=1);

$files = require dirname(__DIR__) . '/metadata.php';
$base = 'files/custom/Espo/Modules/EliIndustrialCRM/Resources/';
$layouts = [
    'Account' => ['name', 'eliRole', 'phoneNumber', 'emailAddress', 'billingAddressCity'],
    'Contact' => ['name', 'account', 'phoneNumber', 'emailAddress', 'eliRole'],
];
foreach ($layouts as $scope => $expected) {
    foreach (['list', 'listSmall'] as $layout) {
        $actual = array_column($files[$base . "layouts/$scope/$layout.json"], 'name');
        if ($actual !== $expected) throw new RuntimeException("Unexpected $scope $layout fields.");
    }
}
if ($files[$base . 'i18n/en_US/Account.json']['fields']['billingAddressCity'] !== 'Town' ||
    $files[$base . 'i18n/en_US/Account.json']['labels']['Create Account'] !== 'Create Company' ||
    $files[$base . 'i18n/en_US/Contact.json']['fields']['account'] !== 'Company') {
    throw new RuntimeException('Expected company, town and create labels.');
}
$companyPanels = $files[$base . 'layouts/Account/bottomPanelsDetail.json'];
if ($companyPanels['opportunities']['index'] >= $companyPanels['_tabBreak_1']['index'] ||
    $companyPanels['eliRequirements']['index'] >= $companyPanels['_tabBreak_1']['index'] ||
    $files[$base . 'metadata/app/layouts.json']['Account']['bottomPanelsDetail']['module'] !== 'EliIndustrialCRM') {
    throw new RuntimeException('Expected Opportunities and Requirements on the default Company tab.');
}
echo "Company and Contact list fields, order, labels and Company panels passed.\n";
