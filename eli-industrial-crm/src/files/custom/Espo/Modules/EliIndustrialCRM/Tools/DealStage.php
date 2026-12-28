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
    public const MATCHING = 'Property matching';
    public const SUBMITTED = 'Properties submitted';
    public const TOUR_COMPLETED = 'Property tour completed';
    public const LISTING_AGREEMENT = 'Listing agreement';
    public const WON = 'Closed/Won';
    public const LOST = 'Lost';
    public const LABELS = [self::UNQUALIFIED => 'Unqualified', self::NEW => 'New', self::QUALIFIED => 'Qualified'];
    public const STAGES = [
        self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::MATCHING, self::SUBMITTED,
        self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST,
    ];
    public const TRANSITIONS = [
        self::UNQUALIFIED => [self::NEW],
        self::NEW => [self::UNQUALIFIED, self::QUALIFIED],
        self::QUALIFIED => [self::MATCHING, self::LOST],
        self::MATCHING => [self::SUBMITTED, self::LOST],
        self::SUBMITTED => [self::TOUR_COMPLETED, self::LOST],
        self::TOUR_COMPLETED => [self::LISTING_AGREEMENT, self::LOST],
        self::LISTING_AGREEMENT => [self::WON, self::LOST],
        self::WON => [],
        self::LOST => [],
    ];
    public const LANDLORD_NEW = 'New lead';
    public const LANDLORD_QUALIFIED = 'Qualified';
    public const LANDLORD_STAGES = [
        self::LANDLORD_NEW, self::LANDLORD_QUALIFIED, 'Listing pitch', self::LISTING_AGREEMENT,
        'Marketing', 'Offers', 'Negotiation', self::WON, self::LOST,
    ];
    public const PIPELINES = [
        self::TENANT => self::STAGES,
        self::LANDLORD => self::LANDLORD_STAGES,
    ];

    public static function opportunityStages(): array
    {
        return array_values(array_unique([...self::STAGES, ...self::LANDLORD_STAGES]));
    }

    public static function opportunityTransitions(): array
    {
        $result = [];
        foreach (self::PIPELINES as $pipeline => $stages) {
            foreach ($stages as $stage) {
                $result[$pipeline][$stage] = $stage === self::WON ? [] :
                    array_values(array_diff($stages, [$stage]));
            }
        }
        return $result;
    }

    public static function canMoveOpportunity(mixed $pipeline, mixed $from, mixed $to): bool
    {
        return $from !== self::WON && $from !== $to &&
            self::valid($pipeline, $from) && self::valid($pipeline, $to);
    }

    public const CLOSED = [self::WON, self::LOST];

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

    public static function legacy(mixed $pipeline, mixed $stage): ?array
    {
        $pipeline = match ($pipeline) {
            'Tenant & Buyer' => self::TENANT,
            'Landlord & Seller' => self::LANDLORD,
            default => $pipeline,
        };
        if ($pipeline === self::LANDLORD) {
            $stage = match ($stage) {
                self::UNQUALIFIED, self::NEW => self::LANDLORD_NEW,
                self::QUALIFIED => self::LANDLORD_QUALIFIED,
                self::MATCHING, self::SUBMITTED => 'Marketing',
                self::TOUR_COMPLETED => 'Offers',
                default => $stage,
            };
        }
        $stage = match ($stage) {
            'Won', 'Closed Won' => self::WON,
            'Closed Lost' => self::LOST,
            default => $stage,
        };
        return self::valid($pipeline, $stage) ? [$pipeline, $stage] : null;
    }

    public static function stock(string $stage): string
    {
        // Espo uses its own closed values for reporting and forecast logic.
        return match ($stage) {
            self::WON => 'Closed Won',
            self::LOST => 'Closed Lost',
            default => $stage,
        };
    }
}
