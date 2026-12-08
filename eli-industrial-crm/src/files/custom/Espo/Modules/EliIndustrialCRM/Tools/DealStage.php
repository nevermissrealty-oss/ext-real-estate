<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class DealStage
{
    public const OPTIONS = ['Qualified', 'Shortlisting/Listing Active', 'Showing', 'Proposal/LOI', 'Negotiation', 'Won', 'Lost'];

    public static function normalize(string $stage): string
    {
        return match (strtolower(trim($stage))) {
            'qualification', 'prospecting', 'needs analysis', 'value proposition', 'qualified' => 'Qualified',
            'shortlisting', 'listing active', 'shortlisting/listing active' => 'Shortlisting/Listing Active',
            'inquiries/showings', 'tour scheduled', 'showing' => 'Showing',
            'proposal', 'proposal/price quote', 'proposal/loi' => 'Proposal/LOI',
            'negotiation/review', 'negotiation' => 'Negotiation',
            'closed won', 'won' => 'Won',
            'closed lost', 'lost' => 'Lost',
            default => $stage,
        };
    }

    public static function stock(string $stage): string
    {
        return match ($stage) {
            'Proposal/LOI' => 'Proposal',
            'Negotiation' => 'Negotiation',
            'Won' => 'Closed Won',
            'Lost' => 'Closed Lost',
            default => 'Qualification',
        };
    }
}
