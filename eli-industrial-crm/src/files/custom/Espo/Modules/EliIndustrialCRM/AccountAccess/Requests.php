<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\AccountAccess;

use Espo\Core\Authentication\Oidc\UserProvider\UserRepository;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Modules\EliIndustrialCRM\Jobs\DeliverAccountVerification;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\PasswordHash;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Tools\UserSecurity\Password\Checker;
use Throwable;

final class Requests
{
    private const TYPE = 'EliAccessRequest';
    private const VERIFY_TTL = 1800;
    private const REVIEW_TTL = 604800;

    public function __construct(private EntityManager $entities, private Config $config, private UserRepository $users,
        private LinkMultipleSaver $links, private PasswordHash $passwordHash, private Checker $passwordChecker,
        private Delivery $delivery, private Log $log, private User $user, private JobSchedulerFactory $jobs) {}

    public function available(): bool
    {
        return $this->delivery->available() && $this->reviewer() !== null;
    }

    public function submit(#[\SensitiveParameter] array $input): void
    {
        $name = $this->field($input, 'fullName', 100);
        $email = strtolower($this->field($input, 'email', 254));
        $company = $this->field($input, 'company', 150);
        $note = $this->field($input, 'note', 1000, false);
        $username = strtolower($this->field($input, 'username', 50, false) ?: $email);
        $password = $input['password'] ?? null;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) ||
            ($this->delivery->fixture() && !str_ends_with($email, '@example.invalid'))) {
            throw new BadRequest('Enter a valid email address.');
        }
        $pattern = (string) $this->config->get('userNameRegularExpression');
        if (strlen($username) > 50 || !preg_match('/^[a-z0-9][a-z0-9.@_-]*$/D', $username) || !$pattern ||
            preg_replace("/{$pattern}/", '_', $username) !== $username) {
            throw new BadRequest('Choose a username of up to 50 letters, numbers, or . @ _ - characters.');
        }
        if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 ||
            str_contains($password, "\0") || !$this->passwordChecker->checkStrength($password)) {
            throw new BadRequest('Use a password of 12 to 72 bytes that meets the CRM password policy.');
        }
        // Comparable hashing work on both new and duplicate submissions.
        $hash = $this->passwordHash->hash($password);
        unset($password, $input['password']);
        $fixture = $this->delivery->fixture();
        $requestId = $this->locked(function () use ($name, $email, $company, $username, $note, $hash, $fixture): ?string {
            $this->expire();
            $repo = $this->entities->getRDBRepository(self::TYPE);
            $duplicate = $repo->where(['status' => ['Verification pending', 'Approval pending'], 'OR' => [
                ['emailAddress' => $email], ['requestedUsername' => $username],
            ]])->count();
            if ($duplicate || $this->existingUser($email, $username)) return null;
            $record = $repo->getNew();
            $record->set(['name' => $name, 'emailAddress' => $email, 'requestedUsername' => $username,
                'companyRole' => $company, 'requestNote' => $note, 'pendingPasswordHash' => $hash,
                'status' => 'Verification pending',
                'requestedAt' => time(), 'expiresAt' => time() + self::VERIFY_TTL]);
            $this->entities->saveEntity($record);
            if (!$fixture) {
                $this->jobs->create()->setClassName(DeliverAccountVerification::class)
                    ->setData(['id' => $record->getId()])->schedule();
            }
            return $record->getId();
        });
        if ($fixture && $requestId) $this->deliver($requestId);
    }

    public function deliver(string $id): void
    {
        if (!$this->available()) return;
        $token = bin2hex(random_bytes(32));
        $recipient = $this->locked(function () use ($id, $token): ?string {
            $row = $this->entities->getRDBRepository(self::TYPE)->forUpdate()->where([
                'id' => $id, 'status' => 'Verification pending', 'expiresAt>' => time(), 'verificationDigest' => null,
            ])->findOne();
            if (!$row) return null;
            $row->set('verificationDigest', hash('sha256', $token));
            $this->entities->saveEntity($row);
            return $row->get('emailAddress');
        });
        if ($recipient === null) return;
        try {
            $this->delivery->verify($recipient, $token);
        } catch (Throwable) {
            $this->locked(function () use ($id): void {
                $row = $this->entities->getRDBRepository(self::TYPE)->where(['id' => $id])->findOne();
                if ($row?->get('status') === 'Verification pending') $this->close($row, 'Delivery failed');
            });
            $this->log->warning('Eli CRM account verification delivery unavailable.');
        }
    }

    public function verify(#[\SensitiveParameter] mixed $token): void
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new BadRequest('This verification link is invalid, expired, or already used.');
        }
        $this->locked(function () use ($token): void {
            $reviewer = $this->reviewer();
            $row = $this->entities->getRDBRepository(self::TYPE)->forUpdate()->where([
                'verificationDigest' => hash('sha256', $token), 'status' => 'Verification pending',
                'expiresAt>' => time(),
            ])->findOne();
            if (!$row || !$reviewer) throw new BadRequest('This verification link is invalid, expired, or already used.');
            $row->set(['status' => 'Approval pending', 'verificationDigest' => null,
                'verifiedAt' => time(), 'expiresAt' => time() + self::REVIEW_TTL]);
            $this->entities->saveEntity($row);

            $notification = $this->entities->getRDBRepositoryByClass(Notification::class)->getNew();
            $notification->setType(Notification::TYPE_SYSTEM)->setUserId($reviewer->getId())
                ->setMessage('A verified access request is ready. Review it under [Account requests](#EliAccountRequests).');
            $this->entities->saveEntity($notification);
        });
    }

    public function queue(): array
    {
        $this->locked(fn () => $this->expire());
        $rows = [];
        foreach ($this->entities->getRDBRepository(self::TYPE)->order('requestedAt', 'DESC')->limit(0, 100)->find() as $row) {
            $fields = ['name', 'emailAddress', 'requestedUsername', 'companyRole', 'requestNote', 'status',
                'requestedAt', 'verifiedAt', 'reviewedAt', 'expiresAt', 'reviewedById', 'approvedUserId', 'chosenRoleId', 'chosenTeamId'];
            $item = ['id' => $row->getId()];
            foreach ($fields as $field) $item[$field] = $row->get($field);
            if ($item['status'] === 'Approval pending') $item['proof'] = $this->proof($row);
            $rows[] = $item;
        }
        return ['requests' => $rows, 'roles' => $this->choices('Role'), 'teams' => $this->choices('Team')];
    }

    public function decide(array $input): void
    {
        $id = $this->field($input, 'id', 36);
        $decision = $this->field($input, 'decision', 10);
        if (!in_array($decision, ['approve', 'reject'], true)) throw new BadRequest('Choose approve or reject.');
        $this->locked(function () use ($id, $input, $decision): void {
            $row = $this->entities->getRDBRepository(self::TYPE)->forUpdate()->where(['id' => $id])->findOne();
            if (!$row || $row->get('status') !== 'Approval pending' || $row->get('expiresAt') <= time() ||
                !hash_equals($this->proof($row), $this->field($input, 'proof', 64))) {
                throw new Conflict('This review is unavailable or expired. Refresh account requests.');
            }

            if ($decision === 'approve') {
                $role = $this->entities->getEntityById('Role', $this->field($input, 'roleId', 36));
                $team = $this->entities->getEntityById('Team', $this->field($input, 'teamId', 36));
                if (!$role || !$team) throw new BadRequest('Choose a valid role and team.');
                if ($this->existingUser($row->get('emailAddress'), $row->get('requestedUsername'))) {
                    throw new Conflict('An existing user now overlaps this request. Review it in Administration.');
                }
                $parts = preg_split('/\s+/', $row->get('name'), 2);
                $account = $this->users->getNew();
                $account->set(['firstName' => count($parts) === 2 ? $parts[0] : null, 'lastName' => end($parts),
                    'userName' => $row->get('requestedUsername'), 'emailAddress' => $row->get('emailAddress'),
                    'type' => User::TYPE_REGULAR, 'isActive' => true, 'password' => $row->get('pendingPasswordHash'),
                    'defaultTeamId' => $team->getId(), 'teamsIds' => [$team->getId()]]);
                $this->users->save($account);
                $account->set('rolesIds', [$role->getId()]);
                $this->links->process($account, 'roles', Params::create());
                $row->set(['approvedUserId' => $account->getId(), 'chosenRoleId' => $role->getId(), 'chosenTeamId' => $team->getId()]);
            }
            $row->set(['reviewedById' => $this->user->getId(), 'reviewedAt' => time()]);
            $this->close($row, $decision === 'approve' ? 'Approved' : 'Rejected');
        });
    }

    private function reviewer(): ?User
    {
        $name = trim((string) getenv('ELI_ACCESS_REVIEWER_USERNAME'));
        if ($name === '') return null;
        $user = $this->users->findByUsername($name);
        return $user && !$user->isSystem() && $user->isActive() && $user->isEffectiveAdmin() ? $user : null;
    }

    private function existingUser(string $email, string $username): bool
    {
        if ($this->users->findByUsername($username)) return true;
        $repo = $this->entities->getRepository('EmailAddress');
        $address = $repo->getByAddress($email);
        return $address && (bool) $repo->getEntityListByAddressId($address->getId(), entityType: 'User');
    }

    private function choices(string $scope): array
    {
        $list = [];
        foreach ($this->entities->getRDBRepository($scope)->order('name')->find() as $row) {
            $list[] = ['id' => $row->getId(), 'name' => $row->get('name')];
        }
        return $list;
    }

    private function proof(Entity $row): string
    {
        return hash_hmac('sha256', 'account-review:' . $this->user->getId() . ':' . $row->getId() . ':' .
            $row->get('expiresAt'), (string) $this->config->get('cryptKey'));
    }

    private function expire(): void
    {
        foreach ($this->entities->getRDBRepository(self::TYPE)->forUpdate()->where([
            'status' => ['Verification pending', 'Approval pending'], 'expiresAt<=' => time(),
        ])->limit(0, 250)->find() as $row) $this->close($row, 'Expired');
    }

    private function close(Entity $row, string $status): void
    {
        $row->set(['status' => $status, 'pendingPasswordHash' => null, 'verificationDigest' => null]);
        $this->entities->saveEntity($row);
    }

    private function locked(callable $action): mixed
    {
        $pdo = $this->entities->getPDO();
        $lock = "CONCAT('eli-access-requests:', DATABASE())";
        if ((int) $pdo->query("SELECT GET_LOCK($lock, 3)")->fetchColumn() !== 1) {
            throw new Conflict('Account requests are busy. Try again.');
        }
        try {
            return $this->entities->getTransactionManager()->run($action);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK($lock)");
        }
    }

    private function field(array $input, string $name, int $limit, bool $required = true): string
    {
        $value = $input[$name] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit || ($required && trim($value) === '')) {
            throw new BadRequest('Check the required fields and try again.');
        }
        return trim($value);
    }
}
