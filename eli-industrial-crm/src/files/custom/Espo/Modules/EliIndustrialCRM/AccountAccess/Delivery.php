<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\AccountAccess;

use Espo\Core\Mail\EmailSender;
use Espo\Core\Utils\Config;
use Espo\Entities\Email;
use Espo\Modules\EliIndustrialCRM\Tools\DryRunTransportFactory;
use Espo\ORM\EntityManager;
use RuntimeException;

final class Delivery
{
    public function __construct(private Config $config, private EntityManager $entities, private EmailSender $sender) {}

    public function fixture(): bool
    {
        return getenv('ELI_PRIVATE_FIXTURE') === '1' && PHP_SAPI === 'cli-server' &&
            ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' &&
            preg_match('/^eli_fixture(?:_|$)/D', (string) $this->config->get('database.dbname')) === 1 &&
            in_array(parse_url((string) $this->config->get('siteUrl'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true);
    }

    public function available(): bool
    {
        if (getenv('ELI_ACCESS_REQUESTS_ENABLED') !== '1' || !$this->config->get('cryptKey')) return false;
        if ($this->fixture()) return $this->capturePath() !== null;
        $url = (string) $this->config->get('siteUrl');
        return getenv('ELI_PRIVATE_FIXTURE') !== '1' &&
            !preg_match('/^eli_fixture(?:_|$)/iD', (string) $this->config->get('database.dbname')) &&
            filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https' &&
            !parse_url($url, PHP_URL_USER) && !parse_url($url, PHP_URL_PASS) &&
            parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    public function verify(string $recipient, #[\SensitiveParameter] string $token): void
    {
        $link = rtrim((string) $this->config->get('siteUrl'), '/') . '/#verify-account/' . $token;
        if ($this->fixture()) {
            $path = $this->capturePath();
            if (!$path || !str_ends_with($recipient, '@example.invalid')) {
                throw new RuntimeException('Synthetic capture is unavailable.');
            }
            // The operator creates this file with owner-only permissions outside the web root.
            if (file_put_contents($path, json_encode(['recipient' => $recipient, 'link' => $link], JSON_THROW_ON_ERROR) .
                "\n", FILE_APPEND | LOCK_EX) === false) throw new RuntimeException('Synthetic capture failed.');
            return;
        }
        /** @var Email $email */
        $email = $this->entities->getNewEntity(Email::ENTITY_TYPE);
        $email->set(['to' => $recipient, 'name' => 'Verify your CRM access request',
            'body' => "Verify your email within 30 minutes:\n$link\n\nAn administrator still needs to approve access.",
            'isHtml' => false]);
        // Existing Phase 1 transport policy remains in force. This message is never saved as an Email record.
        DryRunTransportFactory::$systemMailAllowed = true;
        try { $this->sender->send($email); } finally { DryRunTransportFactory::$systemMailAllowed = false; }
    }

    private function capturePath(): ?string
    {
        $path = (string) getenv('ELI_ACCESS_FIXTURE_CAPTURE');
        if (!str_starts_with($path, '/') || is_link($path) || !is_file($path) ||
            !is_writable($path) || (fileperms($path) & 077) !== 0) return null;
        return $path;
    }
}
