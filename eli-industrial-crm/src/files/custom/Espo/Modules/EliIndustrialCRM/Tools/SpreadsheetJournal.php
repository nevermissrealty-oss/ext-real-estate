<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Closure;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Utils\Crypt;
use Espo\ORM\EntityManager;
use PDO;

final class SpreadsheetJournal
{
    private const TABLES = [
        'Account' => 'account', 'Contact' => 'contact', 'Lead' => 'lead', 'RealEstateProperty' => 'real_estate_property',
        'RealEstateRequest' => 'real_estate_request', 'EliListing' => 'eli_listing',
        'Opportunity' => 'opportunity', 'Task' => 'task', 'EliNote' => 'eli_note',
    ];

    public function __construct(private EntityManager $entities, private Crypt $crypt) {}

    public function atomic(Closure $run): array
    {
        $pdo = $this->entities->getPDO();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') throw new Conflict('Spreadsheet imports require MariaDB or MySQL.');
        $lock = "CONCAT('eli-spreadsheet:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
            throw new Conflict('An import is already running. Wait for it to finish and try again.');
        }
        try {
            return $this->entities->getTransactionManager()->run($run);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    public function row(string $scope, string $id, bool $lock): ?array
    {
        $table = self::TABLES[$scope];
        $sql = $this->entities->getPDO()->prepare("SELECT * FROM `$table` WHERE id = ? AND deleted = 0" . ($lock ? ' FOR UPDATE' : ''));
        $sql->execute([$id]);
        return $sql->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function fingerprint(?array $row): string
    {
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public function seal(array $snapshot): string
    {
        return $this->crypt->encrypt(json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function restore(string $scope, string $id, string $sealed, array $current): void
    {
        $before = json_decode($this->crypt->decrypt($sealed), true, 32, JSON_THROW_ON_ERROR);
        if (($before['id'] ?? '') !== $id || array_keys($before) !== array_keys($current)) {
            throw new Conflict('The record format has changed since this import. Contact the CRM administrator.');
        }
        $changes = [];
        foreach ($before as $field => $value) {
            if ($current[$field] !== $value) $changes[$field] = $value;
        }
        unset($changes['id']);
        if (!$changes) return;
        $sets = [];
        foreach (array_keys($changes) as $field) {
            if (!preg_match('/^[a-z0-9_]+$/D', $field)) throw new Conflict('Unable to restore this record safely.');
            $sets[] = "`$field` = ?";
        }
        $table = self::TABLES[$scope];
        $sql = $this->entities->getPDO()->prepare("UPDATE `$table` SET " . implode(', ', $sets) . ' WHERE id = ? AND deleted = 0');
        $sql->execute([...array_values($changes), $id]);
    }
}
