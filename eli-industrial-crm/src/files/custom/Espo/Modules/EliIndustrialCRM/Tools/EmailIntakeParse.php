<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Throwable;

final class EmailIntakeParse
{
    public function __construct(private EntityManager $entities, private Config $config,
        private AssistProvider $provider, private EmailIntakeStore $store, private Log $log,
        private EmailIntakeAllowlist $allowlist) {}

    public function run(User $approver, string $now): void
    {
        $state = (new AssistMode($this->config, $approver))->state();
        if (!$state['production'] || !$state['available'] || $state['dataTier'] !== 'paid') return;
        $senders = $this->allowlist->senders();
        if (!$senders) return;
        $usage = new AssistUsage($this->entities, $approver, $this->config);
        $time = strtotime($now . ' UTC');
        $messages = $this->entities->getRDBRepository('EliIntakeMessage')->where([
            'inboxKey' => 'outlook:' . EmailIntakeFetch::owner($approver, (string) $this->config->get('cryptKey')),
            'sender' => $senders, 'parsedAt' => null, 'fetchedAt>' => gmdate('Y-m-d H:i:s', $time - 14 * 86400),
            'OR' => [['parseAttemptAt' => null], ['parseAttemptAt<=' => gmdate('Y-m-d H:i:s', $time - 3600)]],
        ])->order('fetchedAt')->order('id')->limit(0, 3)->find();
        foreach ($messages as $message) {
            [$subject, $body] = EmailIntakeExtraction::prepare($message->get('subject'), $message->get('body'));
            if ($body === '' || strlen($body) > EmailIntakeExtraction::MAX_BODY_BYTES) {
                $message->set(['parsedAt' => $now,
                    'parseSkipReason' => $body === '' ? 'No text after cleanup' : 'Clean body exceeds 20,000 bytes']);
                $this->entities->saveEntity($message);
                continue;
            }
            $row = $usage->reserve($state['provider'], AssistMode::HYDROGEN);
            if (!$row) return;
            $start = hrtime(true);
            $result = [];
            $success = false;
            try {
                $message->set('parseAttemptAt', $now);
                $this->entities->saveEntity($message);
                $result = $this->provider->choose(AssistMode::HYDROGEN, EmailIntakeExtraction::PROMPT,
                    json_encode(['subject' => $subject, 'body' => $body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    EmailIntakeExtraction::tools());
                $items = EmailIntakeExtraction::validate($result, $body);
                $this->store->stage($message, $items, $now);
                $success = true;
            } catch (Throwable) {
                $this->log->warning('Email intake could not parse a copied message; it remains unstaged.');
            } finally {
                $usage->finish($row, $result, (int) ((hrtime(true) - $start) / 1_000_000), $success);
            }
        }
    }
}
