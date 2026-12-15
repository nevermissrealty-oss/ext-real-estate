<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\AccountAccess;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;
use Espo\ORM\EntityManager;

final class Gate
{
    public function __construct(private Config $config, private EntityManager $entities) {}

    public function issue(string $ip): array
    {
        return $this->locked(function () use ($ip): array {
            $this->record('challenge', $this->ipKey($ip), 24, 240);
            $value = time() . '.' . bin2hex(random_bytes(16));
            return ['challenge' => $value . '.' . $this->sign($value, $ip)];
        });
    }

    public function consume(string $ip, mixed $challenge, mixed $answer): void
    {
        if (!is_string($challenge) || !is_string($answer) ||
            !preg_match('/^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $challenge, $matches) ||
            !preg_match('/^\d{1,10}$/D', $answer) || abs(time() - (int) $matches[1]) >= 300 ||
            !hash_equals($this->sign($matches[1] . '.' . $matches[2], $ip), $matches[3]) ||
            !str_starts_with(hash('sha256', $challenge . ':' . $answer), '0000')) {
            throw new BadRequest('Could not verify the request check. Try again.');
        }

        $this->locked(function () use ($ip, $challenge): void {
            $repo = $this->entities->getRDBRepository('EliAccessAttempt');
            $digest = hash('sha256', $challenge);
            if ($repo->where(['name' => $digest])->count()) throw new BadRequest('This request check has already been used.');
            $this->record('submit', $this->ipKey($ip), 5, 50, $digest);
        });
    }

    public function limitVerification(string $ip): void
    {
        $this->locked(fn () => $this->record('verify', $this->ipKey($ip), 20, 240));
    }

    private function record(string $operation, string $ip, int $perIp, int $overall, ?string $digest = null): void
    {
        $repo = $this->entities->getRDBRepository('EliAccessAttempt');
        $ago = time() - 3600;
        foreach ($repo->where(['expiresAt<=' => time()])->limit(0, 250)->find() as $expired) {
            $repo->deleteFromDb($expired->getId());
        }
        $recent = ['operation' => $operation, 'registeredAt>' => $ago];
        if ($repo->where($recent + ['ipHash' => $ip])->count() >= $perIp || $repo->where($recent)->count() >= $overall) {
            throw new Forbidden('Too many attempts. Try again later.');
        }
        $row = $repo->getNew();
        $row->set(['name' => $digest ?? bin2hex(random_bytes(16)), 'ipHash' => $ip,
            'operation' => $operation, 'registeredAt' => time(), 'expiresAt' => time() + 3600]);
        $this->entities->saveEntity($row);
    }

    private function locked(callable $action): mixed
    {
        $pdo = $this->entities->getPDO();
        $lock = "CONCAT('eli-access-gate:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 2)")->fetchColumn() !== 1) {
            throw new Forbidden('The request check is busy. Try again.');
        }
        try {
            return $action();
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    private function ipKey(string $ip): string
    {
        return hash_hmac('sha256', 'access-ip:' . $ip, (string) $this->config->get('cryptKey'));
    }

    private function sign(string $value, string $ip): string
    {
        return hash_hmac('sha256', 'access-challenge:' . $value . ':' . $ip, (string) $this->config->get('cryptKey'));
    }
}
