<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Config;
use Espo\Entities\User;

final class AssistMode
{
    public const LITE = 'gemini-3.1-flash-lite';
    public const HYDROGEN = 'gemini-4-hydrogen';

    public function __construct(private Config $config, private User $user) {}

    public function state(): array
    {
        $database = (string) $this->config->get('database.dbname');
        $fixtureDatabase = preg_match('/^eli_fixture(?:_|$)/iD', $database) === 1;
        $fixture = $fixtureDatabase && getenv('ELI_PRIVATE_FIXTURE') === '1' &&
            PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
        $provider = getenv('ELI_AI_PROVIDER') ?: ($fixture ? 'gemini' : '');
        $configuredModel = getenv('ELI_AI_MODEL') ?: self::LITE;
        $stub = getenv('ELI_AI_STUB') === '1';
        $enabled = getenv('ELI_AI_ENABLED') === '1';
        $site = (string) $this->config->get('siteUrl');
        $production = $database !== '' && !$fixtureDatabase && getenv('ELI_PRIVATE_FIXTURE') !== '1' && !$stub &&
            filter_var($site, FILTER_VALIDATE_URL) && parse_url($site, PHP_URL_SCHEME) === 'https' &&
            !parse_url($site, PHP_URL_USER) && !parse_url($site, PHP_URL_PASS);
        $authenticated = (bool) $this->user->getId() && ($this->user->isRegular() || $this->user->isAdmin());
        $reason = match (true) {
            !$authenticated => 'Authentication required',
            !$enabled => 'Disabled by server configuration',
            $stub && !$fixture => 'Synthetic adapter requires a loopback fixture',
            !$fixture && !$production => 'Private HTTPS site and production database required',
            $provider !== 'gemini' => 'Unsupported or missing provider',
            !preg_match('/^gemini-[a-zA-Z0-9._-]{1,72}$/D', $configuredModel) => 'Invalid model',
            !$stub && !trim((string) getenv('GEMINI_API_KEY')) => 'Server key missing',
            default => null,
        };
        return [
            'enabled' => $enabled, 'available' => $reason === null, 'reason' => $reason,
            'provider' => $provider === 'gemini' ? 'gemini' : 'Unsupported or unset',
            'model' => $reason === 'Invalid model' ? 'Invalid' : self::LITE,
            'diagnosticModel' => self::HYDROGEN,
            'fixture' => $fixture, 'stub' => $stub && $fixture,
            'production' => $authenticated && (bool) $production,
            'dataTier' => getenv('ELI_AI_DATA_TIER') === 'paid' ? 'paid' : 'free',
        ];
    }

    public function recipient(string $email, bool $confirmedDraft = false): bool
    {
        $state = $this->state();
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new BadRequest('Enter a valid recipient email.');
        $synthetic = str_ends_with(strtolower($email), '@example.invalid');
        if (!$synthetic && (!$confirmedDraft || !$state['production'])) {
            throw new BadRequest('Use a synthetic address ending in @example.invalid.');
        }
        return !$synthetic;
    }

    public static function timeout(string $model = self::LITE): int
    {
        return $model === self::HYDROGEN ? 45 : self::boundedInt('ELI_AI_TIMEOUT_SECONDS', 9, 2, 25);
    }

    public static function retries(): int
    {
        return 0;
    }

    private static function boundedInt(string $name, int $default, int $min, int $max): int
    {
        $value = filter_var(getenv($name), FILTER_VALIDATE_INT);
        return $value === false ? $default : max($min, min($max, $value));
    }
}
