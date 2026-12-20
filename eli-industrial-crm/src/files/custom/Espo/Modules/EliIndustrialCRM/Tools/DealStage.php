<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class DealStage
{
    public const TENANT = 'Tenant & Buyer Representation';
    public const LANDLORD = 'Landlord & Seller Representation';
    public const NEW = 'New leads';
    public const QUALIFIED = 'Qualified Leads';
    public const UNQUALIFIED = 'Unqualified Leads';
    public const STAGES = [self::NEW, self::QUALIFIED, self::UNQUALIFIED];
    public const TRANSITIONS = [
        self::NEW => [self::QUALIFIED, self::UNQUALIFIED],
        self::QUALIFIED => [self::NEW],
        self::UNQUALIFIED => [self::NEW],
    ];
    public const PIPELINES = [
        self::TENANT => self::STAGES,
        self::LANDLORD => self::STAGES,
    ];
    private const LEGACY_PIPELINES = [
        self::TENANT => ['New Leads', 'Requirements qualified', 'Property matching', 'Properties submitted',
            'Property tour scheduled', 'Property tour completed', 'LOI submitted', 'Negotiations', 'Contract', 'Closed', 'Lost'],
        self::LANDLORD => ['New owner prospect', 'Initial contact', 'Property information received', 'Valuation completed',
            'Listing proposal', 'Listing agreement', 'Property marketed', 'Inquiries received', 'Offers received',
            'Negotiations', 'Contract', 'Closed', 'Lost'],
    ];
    public const TERMINAL = ['Closed', 'Lost'];

    public static function options(): array
    {
        return array_values(array_unique([...self::STAGES, ...array_merge(...array_values(self::LEGACY_PIPELINES)),
            'Qualified', 'Negotiation', 'Negotiation/Review', 'Won', 'Closed Won', 'Closed Lost', 'Tour scheduled']));
    }

    public static function valid(mixed $pipeline, mixed $stage): bool
    {
        return is_string($pipeline) && in_array($stage, self::PIPELINES[$pipeline] ?? [], true);
    }

    public static function canMove(mixed $from, mixed $to): bool
    {
        return is_string($from) && in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** Used for newly imported rows only. Historical CRM records require a separate reviewed mapping. */
    public static function importPipeline(mixed $pipeline): ?string
    {
        $pipeline = match ($pipeline) {
            'Tenant & Buyer' => self::TENANT,
            'Landlord & Seller' => self::LANDLORD,
            default => $pipeline,
        };
        return is_string($pipeline) && isset(self::PIPELINES[$pipeline]) ? $pipeline : null;
    }

    public static function stock(string $stage): string
    {
        return match ($stage) {
            self::NEW => 'Prospecting',
            self::UNQUALIFIED => 'Closed Lost',
            default => 'Qualification',
        };
    }
}
