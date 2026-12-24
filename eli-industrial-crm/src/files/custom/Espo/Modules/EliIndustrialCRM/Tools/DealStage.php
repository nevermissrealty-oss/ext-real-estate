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
    // Joseph Dec 22: an opportunity may move to any stage; Lost is not terminal.
    // Closed/Won is the only terminal stage. Lead TRANSITIONS above stay sequential.
    public const OPPORTUNITY_TRANSITIONS = [
        self::UNQUALIFIED => [self::NEW, self::QUALIFIED, self::MATCHING, self::SUBMITTED, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::NEW => [self::UNQUALIFIED, self::QUALIFIED, self::MATCHING, self::SUBMITTED, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::QUALIFIED => [self::UNQUALIFIED, self::NEW, self::MATCHING, self::SUBMITTED, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::MATCHING => [self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::SUBMITTED, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::SUBMITTED => [self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::MATCHING, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::TOUR_COMPLETED => [self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::MATCHING, self::SUBMITTED, self::LISTING_AGREEMENT, self::WON, self::LOST],
        self::LISTING_AGREEMENT => [self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::MATCHING, self::SUBMITTED, self::TOUR_COMPLETED, self::WON, self::LOST],
        self::WON => [],
        self::LOST => [self::UNQUALIFIED, self::NEW, self::QUALIFIED, self::MATCHING, self::SUBMITTED, self::TOUR_COMPLETED, self::LISTING_AGREEMENT, self::WON],
    ];
    public const PIPELINES = [
        self::TENANT => self::STAGES,
        self::LANDLORD => self::STAGES,
    ];
    public const CLOSED = [self::WON, self::LOST];

    public static function valid(mixed $pipeline, mixed $stage): bool
    {
        return is_string($pipeline) && in_array($stage, self::PIPELINES[$pipeline] ?? [], true);
    }

    public static function canMove(mixed $from, mixed $to, bool $opportunity = false): bool
    {
        $transitions = $opportunity ? self::OPPORTUNITY_TRANSITIONS : self::TRANSITIONS;

        return is_string($from) && in_array($to, $transitions[$from] ?? [], true);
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
        // Espo uses its own closed values for reporting and forecast logic.
        return match ($stage) {
            self::WON => 'Closed Won',
            self::LOST => 'Closed Lost',
            default => $stage,
        };
    }
}
