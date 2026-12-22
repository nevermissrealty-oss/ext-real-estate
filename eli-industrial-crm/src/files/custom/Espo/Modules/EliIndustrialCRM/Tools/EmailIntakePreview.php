<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use RuntimeException;

final class EmailIntakePreview
{
    private const LABELS = [
        'address' => 'address|street address|property address',
        'city' => 'city|town',
        'state' => 'state',
        'postalCode' => 'zip|zip code|postal code',
        'sf' => 'available sf|available space|square feet|size|sf',
        'docks' => 'docks|loading docks|dock doors',
        'ceiling' => 'clear height|ceiling height|ceiling',
        'rent' => 'asking rent|rent|lease rate',
        'landlordContact' => 'landlord contact|landlord',
        'brokerContact' => 'broker contact|listing broker|broker',
        'listingId' => 'listing id|listing number',
    ];

    public function __construct(private ComposioClient $client, private Config $config) {}

    public function preview(User $user, mixed $toolkit, mixed $sender): array
    {
        if (!in_array($toolkit, ['outlook', 'gmail'], true)) throw new BadRequest('Choose your Outlook or Gmail Inbox.');
        $sender = EmailIntakeAllowlist::address($sender);
        $label = $toolkit === 'outlook' ? 'Outlook' : 'Gmail';
        $unavailable = ['message' => "You do not have one verified read-only $label account connected to this CRM user."];
        $key = (string) $this->config->get('cryptKey');
        $id = $this->client->configId($toolkit, ConnectorCatalog::ITEMS[$toolkit][0]);
        if (!$id || !$key || !$user->getId() || !$this->client->configured() || $this->client->fixture()) {
            return $unavailable;
        }
        $deadline = microtime(true) + 14;
        $owner = EmailIntakeFetch::owner($user, $key);
        try {
            $accounts = array_keys(array_filter($this->client->accounts($owner, $toolkit, $id, $deadline),
                static fn (string $status): bool => $status === 'ACTIVE'));
            if (count($accounts) !== 1 ||
                !ConnectorCatalog::verifiesAuthConfig($toolkit, $id, $this->client->authConfig($id, $deadline))) {
                return $unavailable;
            }
            $sample = $this->client->intakeSample($toolkit, $owner, $accounts[0], $sender, $deadline);
        } catch (RuntimeException) {
            return ['message' => "The sample could not be verified in your $label Inbox. Nothing was saved."];
        }
        if (!$sample) return ['message' => "No email from $sender was found in your $label Inbox."];

        // Preserve literal From addresses in plain text when the shared cleanup strips HTML.
        $raw = preg_replace('/<([a-z0-9._%+\\-]+@[a-z0-9.\\-]+)>/i', '&lt;$1&gt;', $sample['body']);
        [$subject, $body] = EmailIntakeExtraction::prepare($sample['subject'], $raw);
        unset($sample['body']);
        $sample['subject'] = $subject;
        [$forwarded, $original] = $this->forwardedSender($subject, $body, $sender);
        $items = strlen($body) <= EmailIntakeExtraction::MAX_BODY_BYTES ? $this->parse($body) : [];
        return ['sample' => $sample, 'forwarded' => $forwarded, 'originalSender' => $original, 'items' => $items,
            'message' => $items ? 'Local preview only. Nothing was saved.' :
                'No clearly labeled listing fields were found in the bounded message body. Nothing was saved.'];
    }

    private function forwardedSender(string $subject, string $body, string $envelope): array
    {
        $marker = '/^\\s*(?:[- ]*(?:Forwarded message|Original Message)[- ]*|Begin forwarded message:)\\s*$/im';
        $authorizedBlock = preg_split($marker, $body, 2);
        $forwarded = count($authorizedBlock) === 2 || preg_match('/^\\s*(?:(?:re)\\s*:\\s*)*(?:fw|fwd|forwarded)\\s*:/i', $subject);
        if (!$forwarded) return [false, null];

        // Only report a candidate from a recognizable forwarded header, never the envelope or Reply-To.
        $header = count($authorizedBlock) === 2 ? trim($authorizedBlock[1]) : trim($body);
        if (!preg_match('/^From:[ \\t]+(?:[^\\r\\n<>]*<([^<>\\r\\n]+)>|([^\\s<>]+))[ \\t]*\\r?\\n(?:[ \\t]*\\r?\\n)?(?:Date|Sent):/i',
            $header, $matches)) return [true, null];
        try {
            $address = EmailIntakeAllowlist::address($matches[1] ?: $matches[2]);
            return [true, $address !== $envelope ? $address : null];
        } catch (BadRequest) {
            return [true, null];
        }
    }

    private function parse(string $body): array
    {
        // The no-spend preview reads labeled text only. Conflicting repeats cannot become one listing.
        $fields = [];
        foreach (self::LABELS as $field => $labels) {
            preg_match_all('/^[ \\t]*(?:' . $labels . ')[ \\t]*:[ \\t]*([^\\r\\n]+)$/im', $body, $matches);
            $values = array_unique(array_filter(array_map('trim', $matches[1]), static fn (string $value) => $value !== ''));
            if (count($values) > 1) return [];
            $value = reset($values);
            $fields[$field] = $value !== false && mb_strlen($value) <= 255 ? $value : null;
        }
        if (count(array_keys($fields, null, true)) === count($fields)) return [];
        $missing = array_keys($fields, null, true);
        return [['fields' => (object) $fields, 'ambiguities' => array_map(static fn (string $field) => "$field unverified", $missing),
            'confidence' => !$fields['address'] || !$fields['sf'] ? 'Low' : ($missing ? 'Review' : 'Supported')]];
    }
}
