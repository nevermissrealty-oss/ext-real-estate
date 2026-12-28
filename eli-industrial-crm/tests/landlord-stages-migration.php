<?php

declare(strict_types=1);

if (getenv('ELI_PRIVATE_FIXTURE') !== '1') throw new RuntimeException('Requires an empty disposable loopback database.');
$db = new PDO('mysql:host=127.0.0.1;port=33579;dbname=eli_fixture_harkmigration', 'root', '');
if ($db->query('SHOW TABLES')->fetch()) throw new RuntimeException('Expected an empty migration fixture.');
$db->exec('CREATE TABLE opportunity (
    id VARCHAR(24) PRIMARY KEY, eli_pipeline VARCHAR(255), eli_stage VARCHAR(255),
    stage VARCHAR(255), deleted BOOLEAN DEFAULT FALSE
) ENGINE=InnoDB');
$landlord = 'Landlord & Seller Representation';
$tenant = 'Tenant & Buyer Representation';
$rows = [
    ['new', $landlord, 'New leads', 'New leads', 0, 'New lead'],
    ['unqualified', $landlord, 'Unqualified Leads', null, 0, 'New lead'],
    ['qualified', $landlord, 'Qualified Leads', 'Qualified Leads', 0, 'Qualified'],
    ['matching', $landlord, 'Property matching', 'legacy mismatch', 0, 'Marketing'],
    ['submitted', $landlord, 'Properties submitted', 'Properties submitted', 0, 'Marketing'],
    ['tour', $landlord, 'Property tour completed', 'Property tour completed', 0, 'Offers'],
    ['agreement', $landlord, 'Listing agreement', 'Listing agreement', 0, null],
    ['won', $landlord, 'Closed/Won', 'Closed Won', 0, null],
    ['lost', $landlord, 'Lost', 'Closed Lost', 0, null],
    ['tenant', $tenant, 'Property matching', 'Property matching', 0, null],
    ['deleted', $landlord, 'Property tour completed', 'Property tour completed', 1, null],
];
$insert = $db->prepare('INSERT INTO opportunity VALUES (?, ?, ?, ?, ?)');
foreach ($rows as $row) $insert->execute(array_slice($row, 0, 5));
$snapshot = static fn (): array => $db->query('SELECT id, eli_stage, stage FROM opportunity ORDER BY id')
    ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_NUM);
$run = static function (string $direction) use ($db): void {
    $result = $db->query(file_get_contents(__DIR__ . "/../tools/migrations/landlord-stages-$direction.sql"));
    $result->closeCursor();
};
$before = $snapshot();
$expected = $before;
foreach ($rows as [$id, , , , , $target]) if ($target !== null) $expected[$id] = [$target, $target];
$run('up');
if ($snapshot() !== $expected) throw new RuntimeException('Incorrect forward mapping.');
$run('up');
if ($snapshot() !== $expected) throw new RuntimeException('Forward migration is not idempotent.');
$run('down');
if ($snapshot() !== $before) throw new RuntimeException('Rollback failed to restore exact values.');
$run('down');
if ($snapshot() !== $before) throw new RuntimeException('Rollback is not idempotent.');
$run('up');
if ($snapshot() !== $expected) throw new RuntimeException('Migration could not reapply.');
$db->exec("UPDATE opportunity SET stage = 'Negotiation', eli_stage = 'Negotiation' WHERE id = 'submitted'");
$run('down');
$before['submitted'] = ['Negotiation', 'Negotiation'];
if ($snapshot() !== $before) throw new RuntimeException('Rollback overwrote a subsequent stage move.');
echo "PASS: landlord forward, repeat, rollback, reapply and post-migration edit preservation.\n";
