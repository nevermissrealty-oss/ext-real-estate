<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;

final class ComposioMailStub
{
    public function __construct(private Config $config) {}

    public function available(): bool
    {
        return PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' &&
            getenv('ELI_PRIVATE_FIXTURE') === '1' && getenv('ELI_CRM_MAIL_SIMULATE') === '1' &&
            preg_match('/^eli_fixture_[a-z0-9]+$/D', (string) $this->config->get('database.dbname')) === 1;
    }

    public function simulate(array $envelope, string $recipient): array
    {
        if (!$this->available()) throw new Forbidden('The mail transport is disconnected.');
        foreach ([$recipient, $envelope['from'] ?? ''] as $address) {
            if (!is_string($address) || !str_ends_with(strtolower($address), '@example.invalid')) {
                throw new Forbidden('Simulation only accepts synthetic mailbox addresses.');
            }
        }
        return ['at' => gmdate('Y-m-d H:i:s'), 'reference' => 'simulation-' . bin2hex(random_bytes(12))];
    }
}
