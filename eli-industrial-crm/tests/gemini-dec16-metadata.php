<?php

declare(strict_types=1);

$files = require dirname(__DIR__) . '/metadata.php';
$base = 'files/custom/Espo/Modules/EliIndustrialCRM/Resources/';
$read = static fn (string $path): array => $files[$base . $path . '.json'];
$test = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$test($read('i18n/en_US/Account')['labels']['Create Account'] === 'Create Company', 'Company create label');
$test($read('i18n/en_US/RealEstateRequest')['labels']['Create RealEstateRequest'] === 'Create Requirement', 'Requirement create label');
foreach (['Contact', 'RealEstateProperty', 'Opportunity', 'Meeting'] as $scope) {
    $test($read("i18n/en_US/$scope")['fields']['account'] === 'Company', "$scope company label");
    $test($read("i18n/en_US/$scope")['links']['account'] === 'Company', "$scope company link");
}
foreach (['Account' => 'emailAddress', 'RealEstateRequest' => 'eliTowns'] as $scope => $field) {
    $test(in_array($field, array_column($read("layouts/$scope/listSmall"), 'name'), true), "$scope mobile list");
    $test($read('metadata/app/layouts')[$scope]['listSmall']['module'] === 'EliIndustrialCRM', "$scope mobile layout source");
}
foreach (['detail', 'detailSmall'] as $layout) {
    $panels = $read("layouts/Opportunity/$layout");
    foreach ($panels as $panel) {
        foreach ($panel['rows'] as $row) {
            foreach ($row as $cell) {
                $test(!in_array($cell['name'] ?? null, ['assignedUser', 'teams'], true), "Opportunity $layout duplicates assignment");
            }
        }
    }
}
echo "PASS: terminology, mobile lists and Opportunity assignment layouts.\n";
