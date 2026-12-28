<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class ConnectorCatalog
{
    private const GOOGLE = 'https://www.googleapis.com/auth/';
    private const GOOGLE_IDENTITY = ['openid', 'email', 'profile', self::GOOGLE . 'userinfo.email', self::GOOGLE . 'userinfo.profile'];

    public const ITEMS = [
        'gmail' => ['COMPOSIO_GMAIL_AUTH_CONFIG', ['https://www.googleapis.com/auth/gmail.readonly'],
            'Gmail', 'Read mail with a read-only Google connection.'],
        'googlesheets' => ['COMPOSIO_SHEETS_AUTH_CONFIG', ['https://www.googleapis.com/auth/spreadsheets.readonly'],
            'Google Sheets', 'Read spreadsheets with read-only Google authorization.'],
        'googlecalendar' => ['COMPOSIO_CALENDAR_AUTH_CONFIG', ['https://www.googleapis.com/auth/calendar.readonly'],
            'Google Calendar', 'Read calendars with read-only Google authorization.'],
        'microsoft_excel' => ['', [], 'Excel (OneDrive / SharePoint)',
            'Preview a lease or property range from an XLSX export. Proposed workbook updates go to Approval Queue.'],
        'outlook' => ['COMPOSIO_OUTLOOK_AUTH_CONFIG', ['Mail.Read', 'Calendars.Read'],
            'Outlook mail and calendar', 'Read inquiries, alerts, showings and follow-ups. Proposed replies and calendar changes stay in Approval Queue.'],
        'googledrive' => ['COMPOSIO_DRIVE_AUTH_CONFIG', [self::GOOGLE . 'drive.readonly'],
            'Google Drive / Docs', 'Find flyers, leases and reports. Queue a reference to a CRM record without uploading a file.'],
        'quickbooks' => ['COMPOSIO_QUICKBOOKS_AUTH_CONFIG', [], 'QuickBooks',
            'Accounting access is unavailable: Intuit’s accounting scope also grants write access.'],
        'linkedin' => ['COMPOSIO_LINKEDIN_AUTH_CONFIG', ['openid', 'profile'], 'LinkedIn',
            'Read the connected account’s own profile.'],
        'mailchimp' => ['', [], 'Mailchimp',
            'Review audience and campaign summaries. Proposed campaigns stay in Approval Queue.'],
        'docusign' => ['', [], 'DocuSign',
            'Review envelope status. Proposed signature requests stay in Approval Queue.'],
    ];

    // Dedicated sender configs, separate from read-only configs. Exact scopes only.
    public const SENDERS = [
        'gmail' => ['COMPOSIO_GMAIL_SEND_AUTH_CONFIG',
            ['https://www.googleapis.com/auth/gmail.send', 'https://www.googleapis.com/auth/userinfo.email'],
            'GMAIL_SEND_EMAIL'],
        'outlook' => ['COMPOSIO_OUTLOOK_SEND_AUTH_CONFIG',
            ['Mail.Send', 'User.Read', 'offline_access'], 'OUTLOOK_SEND_EMAIL'],
    ];

    public static function verifiesSenderConfig(string $key, string $id, array $config): bool
    {
        if (!isset(self::SENDERS[$key]) || $id === '' || ($config['id'] ?? null) !== $id ||
            ($config['toolkit']['slug'] ?? null) !== $key || ($config['auth_scheme'] ?? null) !== 'OAUTH2' ||
            ($config['status'] ?? null) !== 'ENABLED') return false;
        $required = self::SENDERS[$key][1]; sort($required, SORT_STRING);
        return self::scopeList($config['credentials']['scopes'] ?? null) === $required;
    }

    // Exact deployed bundles are pinned separately. This list limits which scopes a pin can authorize.
    private const MANAGED_READ_SCOPES = [
        'outlook' => ['Mail.Read', 'Calendars.Read', 'MailboxSettings.Read', 'User.Read', 'openid', 'profile', 'email', 'offline_access'],
        'googlesheets' => [self::GOOGLE . 'spreadsheets.readonly', self::GOOGLE . 'drive.readonly',
            self::GOOGLE . 'drive.metadata.readonly', ...self::GOOGLE_IDENTITY],
        'googlecalendar' => [self::GOOGLE . 'calendar.readonly', self::GOOGLE . 'calendar.events.readonly',
            self::GOOGLE . 'calendar.calendarlist.readonly', ...self::GOOGLE_IDENTITY],
        'googledrive' => [self::GOOGLE . 'drive.metadata.readonly', self::GOOGLE . 'drive.readonly', ...self::GOOGLE_IDENTITY],
        'linkedin' => ['openid', 'profile', 'email'],
    ];

    // A null action is fixture-only. There is no generic execution endpoint.
    public const READS = [
        'microsoft_excel' => ['ranges' => ['Read sample range', null, ['Worksheet', 'Range', 'Rows']]],
        'outlook' => [
            'mail' => ['Read inquiries and alerts', 'OUTLOOK_LIST_MESSAGES', ['subject', 'receivedDateTime', 'importance', 'bodyPreview']],
            'calendar' => ['Read showings and follow-ups', 'OUTLOOK_LIST_EVENTS', ['subject', 'start', 'end']],
        ],
        'googledrive' => ['files' => ['List files', 'GOOGLEDRIVE_LIST_FILES', ['name', 'mimeType', 'webViewLink']]],
        'linkedin' => ['linkedin-profile' => ['Read my profile', 'LINKEDIN_GET_MY_INFO', ['name', 'given_name', 'family_name']]],
        'mailchimp' => [
            'audiences' => ['Read audiences', null, ['Audience', 'Members']],
            'campaigns' => ['Read campaigns', null, ['Campaign', 'Status']],
        ],
        'docusign' => ['envelopes' => ['Read envelope status', null, ['Envelope', 'Status']]],
    ];

    public const DRAFTS = [
        'microsoft_excel' => ['workbook-update' => 'Propose workbook update'],
        'outlook' => ['mail-draft' => 'Propose email reply', 'calendar-draft' => 'Propose calendar change'],
        'googledrive' => ['file-reference' => 'Propose file reference'],
        'mailchimp' => ['campaign-draft' => 'Propose campaign'],
        'docusign' => ['signature-request' => 'Propose signature request'],
    ];

    public static function reads(string $key): array
    {
        return array_map(static fn (array $item) => $item[0], self::READS[$key] ?? []);
    }

    public static function verifiesAuthConfig(string $key, string $id, array $config): bool
    {
        if ($id === '' || ($config['id'] ?? null) !== $id || ($config['toolkit']['slug'] ?? null) !== $key ||
            ($config['auth_scheme'] ?? null) !== 'OAUTH2' || ($config['status'] ?? null) !== 'ENABLED') {
            return false;
        }
        [$variable, $required] = self::ITEMS[$key];
        $actual = self::scopeList($config['credentials']['scopes'] ?? null);
        if (!$actual) return false;
        if ($key === 'gmail') {
            return ($config['type'] ?? null) === 'custom' && ($config['is_composio_managed'] ?? null) === false &&
                $actual === $required;
        }

        $readScopes = self::MANAGED_READ_SCOPES[$key] ?? [];
        $pin = self::scopeList(getenv($variable . '_READ_SCOPES'));
        return ($config['is_composio_managed'] ?? null) === true &&
            in_array($config['type'] ?? null, ['default', 'custom'], true) &&
            $pin === $actual && !array_diff($actual, $readScopes) && !array_diff($required, $actual);
    }

    private static function scopeList(mixed $value): array
    {
        if (is_string($value)) $value = preg_split('/[\s,]+/', trim($value));
        if (!is_array($value) || !array_is_list($value)) return [];
        foreach ($value as $scope) {
            if (!is_string($scope) || $scope === '' || preg_match('/[\s,]/', $scope)) return [];
        }
        if (count($value) !== count(array_unique($value))) return [];
        sort($value, SORT_STRING);
        return $value;
    }
}
