<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ELI_PRIVATE_FIXTURE') !== '1' || $argc !== 2) {
    throw new RuntimeException('Usage: ELI_PRIVATE_FIXTURE=1 php install-fixture.php /path/to/disposable-espo');
}

chdir($argv[1]);
require 'bootstrap.php';
require 'install/core/Installer.php';

$installer = new Installer();
if ($installer->isInstalled()) {
    throw new RuntimeException('Refusing to reinstall an existing instance.');
}

$password = getenv('ELI_FIXTURE_PASSWORD');
if (!$password || strlen($password) < 16) {
    throw new RuntimeException('Set a random ELI_FIXTURE_PASSWORD of at least 16 characters.');
}
$name = getenv('ELI_FIXTURE_DATABASE') ?: 'eli_fixture';
if (!preg_match('/^eli_fixture(?:_[a-z0-9]+)?$/D', $name)) {
    throw new RuntimeException('Use a dedicated eli_fixture database.');
}

$database = [
    'platform' => 'Mysql',
    'host' => '127.0.0.1',
    'port' => 33579,
    'dbname' => $name,
    'user' => 'root',
    'password' => '',
];
$pdo = new PDO("mysql:host=127.0.0.1;port=33579;dbname=$name", 'root', '');
if ($pdo->query('SHOW TABLES')->fetch()) {
    throw new RuntimeException('Refusing to use a non-empty database.');
}

$port = filter_var(getenv('ELI_FIXTURE_PORT') ?: '8315', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1024, 'max_range' => 65535],
]);
if (!$port) {
    throw new RuntimeException('Invalid private fixture HTTP port.');
}
$installer->saveData(['database' => $database, 'siteUrl' => "http://127.0.0.1:$port"]);
$app = new \Espo\Core\Application();
try {
    $app->getContainer()->getByClass(\Espo\Core\DataManager::class)->rebuild();
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error . PHP_EOL);
    exit(1);
}
$installer = new Installer();
$installer->createUser('admin', $password);
$installer->setSuccess();
