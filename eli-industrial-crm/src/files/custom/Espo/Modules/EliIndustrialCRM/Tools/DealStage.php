<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class DealStage
{
    public const TENANT = 'Tenant & Buyer Representation';
    public const LANDLORD = 'Landlord & Seller Representation';
    public const PIPELINES = [
        self::TENANT => ['New Leads', 'Requirements qualified', 'Property matching', 'Properties submitted',
            'Property tour scheduled', 'Property tour completed', 'LOI submitted', 'Negotiations', 'Contract', 'Closed', 'Lost'],
        self::LANDLORD => ['New owner prospect', 'Initial contact', 'Property information received', 'Valuation completed',
            'Listing proposal', 'Listing agreement', 'Property marketed', 'Inquiries received', 'Offers received',
            'Negotiations', 'Contract', 'Closed', 'Lost'],
    ];
    public const TERMINAL = ['Closed', 'Lost'];

    public static function options(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::PIPELINES))));
    }

    public static function valid(mixed $pipeline, mixed $stage): bool
    {
        return is_string($pipeline) && in_array($stage, self::PIPELINES[$pipeline] ?? [], true);
    }

    /** A null result means the recorded values need human review. */
    public static function legacy(mixed $pipeline, mixed $stage): ?array
    {
        $pipeline = match ($pipeline) {
            'Tenant & Buyer' => self::TENANT,
            'Landlord & Seller' => self::LANDLORD,
            default => $pipeline,
        };
        $stage = match ($stage) {
            'Qualified' => $pipeline === self::TENANT ? 'Requirements qualified' : null,
            'Negotiation', 'Negotiation/Review' => 'Negotiations',
            'Won', 'Closed Won' => 'Closed',
            'Closed Lost' => 'Lost',
            'Tour scheduled' => $pipeline === self::TENANT ? 'Property tour scheduled' : null,
            default => $stage,
        };
        return self::valid($pipeline, $stage) ? [$pipeline, $stage] : null;
    }

    public static function stock(string $stage): string
    {
        return match ($stage) {
            'New Leads', 'New owner prospect' => 'Prospecting',
            'LOI submitted', 'Listing proposal' => 'Proposal',
            'Negotiations', 'Contract' => 'Negotiation',
            'Closed' => 'Closed Won',
            'Lost' => 'Closed Lost',
            default => 'Qualification',
        };
    }
}
