<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class ConnectorCatalog
{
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
        'googledrive' => ['COMPOSIO_DRIVE_AUTH_CONFIG', ['https://www.googleapis.com/auth/drive.metadata.readonly'],
            'Google Drive / Docs', 'Find flyers, leases and reports. Queue a reference to a CRM record without uploading a file.'],
        'mailchimp' => ['', [], 'Mailchimp',
            'Review audience and campaign summaries. Proposed campaigns stay in Approval Queue.'],
        'docusign' => ['', [], 'DocuSign',
            'Review envelope status. Proposed signature requests stay in Approval Queue.'],
    ];

    // A null action is fixture-only. There is no generic execution endpoint.
    public const READS = [
        'microsoft_excel' => ['ranges' => ['Read sample range', null, ['Worksheet', 'Range', 'Rows']]],
        'outlook' => [
            'mail' => ['Read inquiries and alerts', 'OUTLOOK_LIST_MESSAGES', ['subject', 'receivedDateTime', 'importance', 'bodyPreview']],
            'calendar' => ['Read showings and follow-ups', 'OUTLOOK_LIST_EVENTS', ['subject', 'start', 'end']],
        ],
        'googledrive' => ['files' => ['List files', 'GOOGLEDRIVE_LIST_FILES', ['name', 'mimeType', 'webViewLink']]],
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
}
