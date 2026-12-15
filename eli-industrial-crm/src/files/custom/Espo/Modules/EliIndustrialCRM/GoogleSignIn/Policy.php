<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\GoogleSignIn;

use Espo\Core\ApplicationState;
use Espo\Core\Utils\Config;

final class Policy
{
    public const LOOPBACK_PROVIDER = 'http://127.0.0.1:8409';

    public function __construct(private Config $config, private ApplicationState $application) {}

    public function state(): array
    {
        $site = parse_url((string) $this->config->get('siteUrl'));
        $fixtureDb = preg_match('/^eli_fixture(?:_|$)/i', (string) $this->config->get('database.dbname')) === 1;
        $cleanUrl = is_array($site) &&
            !isset($site['user']) && !isset($site['pass']) && !isset($site['query']) && !isset($site['fragment']);
        $testRequested = getenv('ELI_GOOGLE_LOCAL_TEST') === '1';
        $fixture = $testRequested && $cleanUrl && $fixtureDb && PHP_SAPI === 'cli-server' &&
            getenv('ELI_PRIVATE_FIXTURE') === '1' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' &&
            ($site['scheme'] ?? '') === 'http' && in_array($site['host'] ?? '', ['127.0.0.1', 'localhost'], true);
        $https = $cleanUrl && ($site['scheme'] ?? '') === 'https' && !empty($site['host']) &&
            !$fixtureDb && getenv('ELI_PRIVATE_FIXTURE') !== '1' && !$testRequested;

        $allowlistCount = count($this->accounts());
        $configured = $allowlistCount === 2 && $this->credential('ELI_GOOGLE_CLIENT_ID') !== null &&
            $this->credential('ELI_GOOGLE_CLIENT_SECRET') !== null;
        $reason = match (true) {
            $this->application->isPortal() => 'Google sign-in is available only on the main CRM.',
            !$https && !$fixture => 'Google sign-in requires an HTTPS CRM site. Use password recovery access below.',
            getenv('ELI_GOOGLE_SIGNIN_ENABLED') !== '1' => 'Google sign-in is disabled by the server.',
            !function_exists('curl_init') => 'Google sign-in is unavailable on this server.',
            !$configured => 'Google sign-in is not configured. Use password recovery access below.',
            default => null,
        };

        return ['available' => $reason === null, 'configured' => $configured,
            'allowlistCount' => $allowlistCount, 'reason' => $reason, 'fixture' => $fixture];
    }

    /** @return array<string, array{username: string, admin: bool}> */
    public function accounts(): array
    {
        $accounts = [];
        foreach (['JOSEPH' => true, 'ELI' => false] as $name => $admin) {
            $email = strtolower(trim((string) getenv("ELI_GOOGLE_{$name}_EMAIL")));
            $username = trim((string) getenv("ELI_GOOGLE_{$name}_USERNAME"));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $username === '') continue;
            if (isset($accounts[$email]) || in_array(strtolower($username),
                array_map('strtolower', array_column($accounts, 'username')), true)) return [];

            $accounts[$email] = ['username' => $username, 'admin' => $admin];
        }

        return $accounts;
    }

    public function credential(string $env): ?string
    {
        if ($this->application->isPortal()) return null;
        $value = trim((string) getenv($env));
        return $value !== '' && !preg_match('/\s/', $value) ? $value : null;
    }
}
