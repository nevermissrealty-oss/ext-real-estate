<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Acl;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\ORM\Entity;
use RuntimeException;

final class AssistInboxSearch
{
    public function __construct(private Records $records, private Acl $acl, private User $user,
        private Config $config, private ComposioClient $client, private Log $log) {}

    public static function requested(string $question): bool
    {
        return (bool) preg_match('/\b(?:inbox|gmail|outlook|e-?mails?|repl(?:y|ies|ied)|respond(?:ed)?|hear(?:d)? back)\b/iu', $question);
    }

    public function search(array $args, string $question): array
    {
        $reply = (bool) preg_match('/\b(?:repl(?:y|ies|ied)|respond(?:ed)?|response|hear(?:d)? back)\b/iu', $question);
        $name = trim($args['contact'] ?? '');
        $property = trim($args['property'] ?? '');
        if (!$this->literal($name, $question)) {
            return $this->clarify('Which CRM contact or company should I look for?');
        }
        $contacts = $this->contacts($name);
        if (count($contacts) !== 1) {
            return $this->clarify($contacts ? 'More than one CRM contact matches. Which person should I search for?' :
                'I couldn’t resolve an accessible CRM contact with that name. Who should I search for?', $contacts, 'Contact');
        }
        $sender = trim((string) $contacts[0]->get('emailAddress'));
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            return $this->clarify('That contact has no verified search address in the CRM. Which contact should I use?');
        }
        if ($reply || $property !== '' || preg_match('/\b(?:about|regarding|building|warehouse|property)\b/iu', $question)) {
            if (!$this->literal($property, $question)) return $this->clarify('Which building or address was the reply about?');
            $properties = $this->properties($property);
            if (count($properties) !== 1) {
                return $this->clarify($properties ? 'More than one building matches. Which street address should I use?' :
                    'I couldn’t resolve that building. What is its CRM name or street address?', $properties, 'RealEstateProperty');
            }
        }
        $phrases = [];
        foreach (isset($properties) ? [$properties[0]->get('addressStreet'), $properties[0]->get('name')] : [] as $phrase) {
            // Quotes and provider query operators are never passed from model output or raw CRM text.
            $clean = trim(preg_replace('/[^\p{L}\p{N}\s.-]/u', ' ', (string) $phrase));
            $clean = preg_replace('/\s+/u', ' ', $clean);
            if (mb_strlen($clean) >= 5 && mb_strlen($clean) <= 100) $phrases[] = $clean;
        }
        if (isset($properties) && !$phrases) return $this->clarify('That building needs a searchable CRM street address or name.');

        $days = preg_match('/\b(?:last|past)\s+([0-9]{1,3})\s+days?\b/i', $question, $match) ?
            max(1, min(90, (int) $match[1])) : 30;
        $since = time() - $days * 86400;
        $key = (string) $this->config->get('cryptKey');
        if (!$this->user->getId() || (!$this->user->isRegular() && !$this->user->isAdmin()) ||
            !$key || !$this->client->configured() || $this->client->fixture()) {
            return $this->unavailable();
        }
        $owner = hash_hmac('sha256', 'eli-composio:' . $this->user->getId(), $key);
        $preferred = preg_match('/\boutlook\b/i', $question) ? ['outlook'] :
            (preg_match('/\bgmail\b/i', $question) ? ['gmail'] : ['gmail', 'outlook']);
        $deadline = microtime(true) + 14;
        try {
            foreach ($preferred as $toolkit) {
                [$variable] = ConnectorCatalog::ITEMS[$toolkit];
                $id = $this->client->configId($toolkit, $variable);
                if ($id === '') continue;
                $accounts = array_keys(array_filter($this->client->accounts($owner, $toolkit, $id, $deadline),
                    static fn ($status): bool => $status === 'ACTIVE'));
                if (!$accounts) continue;
                if (count($accounts) !== 1) return $this->unavailable('More than one inbox is connected. Select a single read-only account.');
                if (!ConnectorCatalog::verifiesAuthConfig($toolkit, $id, $this->client->authConfig($id, $deadline))) {
                    return $this->unavailable('The connected inbox does not have a verified read-only authorization configuration.');
                }
                $page = $this->client->inbox($toolkit, $owner, $accounts[0], $sender, $since, $phrases, $deadline);
                $answer = $this->answer($page, $toolkit, $sender, $since, $days, $phrases, $reply);
                $this->log->info('Assist inbox search completed: ' . $toolkit . '/' . $answer['status']);
                return $answer;
            }
        } catch (RuntimeException) {
            $this->log->warning('Assist inbox search failed before returning verified evidence.');
            return $this->unavailable('The inbox search could not be verified. No conclusion was drawn.');
        }
        $this->log->info('Assist inbox search: no active read-only connector.');
        return $this->unavailable();
    }

    private function answer(array $page, string $toolkit, string $sender, int $since, int $days, array $phrases, bool $reply): array
    {
        $matches = $replies = [];
        $complete = $page['complete'];
        foreach ($page['rows'] as $row) {
            if (!is_array($row)) {
                $complete = false;
                continue;
            }
            if ($toolkit === 'gmail') {
                $headers = $this->headers($row['payload']['headers'] ?? $row['headers'] ?? []);
                $from = $headers['from'] ?? '';
                $subject = $headers['subject'] ?? '';
                $preview = is_string($row['snippet'] ?? null) ? $row['snippet'] : '';
                $thread = $row['threadId'] ?? null;
                $time = ctype_digit((string) ($row['internalDate'] ?? '')) ?
                    (int) floor((int) $row['internalDate'] / 1000) : strtotime($headers['date'] ?? '');
                if (!in_array('INBOX', (array) ($row['labelIds'] ?? []), true)) {
                    $complete = false;
                    continue;
                }
            } else {
                $headers = $this->headers($row['internetMessageHeaders'] ?? []);
                $from = $row['from']['emailAddress']['address'] ?? '';
                $subject = is_string($row['subject'] ?? null) ? $row['subject'] : '';
                $time = strtotime(is_string($row['receivedDateTime'] ?? null) ? $row['receivedDateTime'] : '');
                $preview = is_string($row['bodyPreview'] ?? null) ? $row['bodyPreview'] : '';
                $thread = $row['conversationId'] ?? null;
            }
            if (!is_string($from) || trim($from) === '' || !$time) {
                $complete = false;
                continue;
            }
            if (preg_match('/<([^<>]+)>\s*$/D', $from, $address)) $from = $address[1];
            if (strcasecmp(trim($from), $sender) !== 0 || $time < $since || $time > time() + 300) continue;
            if ($phrases && !array_filter($phrases, fn (string $phrase): bool => $this->literal($phrase, $subject . ' ' . $preview))) {
                $complete = false;
                continue;
            }
            $item = ['receivedAt' => gmdate('Y-m-d H:i:s', $time), 'sender' => $sender,
                'subject' => mb_substr(trim(preg_replace('/\s+/u', ' ', $subject)), 0, 250) ?: '(no subject)',
                'thread' => is_string($thread) ? $thread : ''];
            $matches[] = $item;
            if (preg_match('/<[^<>\s]+>/D', $headers['in-reply-to'] ?? '')) $replies[] = $item;
        }
        $chosen = $reply && $replies ? $replies : $matches;
        usort($chosen, static fn ($a, $b) => $b['receivedAt'] <=> $a['receivedAt']);
        $evidence = $seen = [];
        foreach ($chosen as $item) {
            if ($item['thread'] !== '' && isset($seen[$item['thread']])) continue;
            $seen[$item['thread']] = true;
            unset($item['thread']);
            $evidence[] = $item;
            if (count($evidence) === 5) break;
        }
        $status = match (true) {
            $reply && count($replies) > 0 => 'reply',
            $reply && count($matches) > 0 => 'unconfirmed',
            count($matches) > 0 => 'messages',
            $complete => 'none',
            default => 'incomplete',
        };
        $label = $toolkit === 'gmail' ? 'Gmail' : 'Outlook';
        $message = match ($status) {
            'reply' => "Yes. I found a reply from this sender in the $label Inbox.",
            'unconfirmed' => 'I found matching inbox messages, but their headers don’t confirm a reply.',
            'messages' => "I found matching messages in the $label Inbox.",
            'none' => 'No ' . ($reply ? 'response' : 'matching email') . " found in the $label Inbox in the last $days days.",
            'incomplete' => 'The inbox search was incomplete, so I can’t confirm whether there was a reply.',
        };
        return ['kind' => 'emailSearch', 'status' => $status, 'message' => $message,
            'messages' => $evidence];
    }

    private function contacts(string $query): array
    {
        if (!$this->acl->checkScope('Contact', 'read') || !$this->acl->checkField('Contact', 'name') ||
            !$this->acl->checkField('Contact', 'emailAddress')) return [];
        $companyIds = [];
        if ($this->acl->checkScope('Account', 'read') && $this->acl->checkField('Account', 'name') &&
            $this->acl->checkField('Contact', 'account')) {
            foreach ($this->records->visible('Account', []) as $company) {
                if ($this->literal($query, $company->get('name') ?? '')) $companyIds[] = $company->getId();
            }
        }
        $results = [];
        foreach ($this->records->visible('Contact') as $contact) {
            if ($this->literal($query, $contact->get('name') ?? '') ||
                in_array($contact->get('accountId'), $companyIds, true) ||
                strcasecmp($query, (string) $contact->get('emailAddress')) === 0) $results[] = $contact;
        }
        return $results;
    }

    private function properties(string $query): array
    {
        if (!$this->acl->checkScope('RealEstateProperty', 'read') ||
            !$this->acl->checkField('RealEstateProperty', 'name') ||
            !$this->acl->checkField('RealEstateProperty', 'address')) return [];
        $size = preg_match('/^([\d,]+)\s*(?:SF|sq\.? ft\.?|square feet)(?:\s+building)?$/iD', $query, $match) ?
            (int) str_replace(',', '', $match[1]) : null;
        $results = [];
        foreach ($this->records->visible('RealEstateProperty') as $property) {
            if ($size !== null) {
                foreach (['eliAvailableSf', 'eliBuildingSf'] as $field) {
                    if ($size > 0 && $this->acl->checkField('RealEstateProperty', $field) &&
                        (int) $property->get($field) === $size) {
                        $results[] = $property;
                        break;
                    }
                }
            } elseif ($this->literal($query, $property->get('name') ?? '') ||
                $this->literal($query, trim($property->get('addressStreet') . ' ' . $property->get('addressCity')))) {
                $results[] = $property;
            }
        }
        return $results;
    }

    private function literal(string $needle, string $haystack): bool
    {
        $words = static fn (string $value): string => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)));
        $needle = $words($needle);
        return $needle !== '' && str_contains(' ' . $words($haystack) . ' ', ' ' . $needle . ' ');
    }

    private function headers(mixed $headers): array
    {
        $result = [];
        foreach (is_array($headers) ? $headers : [] as $header) {
            if (is_string($header['name'] ?? null) && is_string($header['value'] ?? null)) {
                $result[strtolower($header['name'])] = $header['value'];
            }
        }
        return $result;
    }

    private function clarify(string $message, array $rows = [], string $scope = ''): array
    {
        return ['kind' => 'clarify', 'message' => $message, 'records' =>
            array_map(static fn (Entity $row): array => ['scope' => $scope, 'id' => $row->getId(), 'name' => $row->get('name'),
                'facts' => $scope === 'RealEstateProperty' ? ['Street' => $row->get('addressStreet'), 'Town' => $row->get('addressCity')] : []],
                array_slice($rows, 0, 8))];
    }

    private function unavailable(string $message = 'No verified read-only inbox is connected.'): array
    {
        return ['kind' => 'emailSearch', 'status' => 'unavailable', 'message' => $message, 'messages' => []];
    }
}
