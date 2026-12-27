<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use InvalidArgumentException;

final class Matcher
{
    public const SPECS = [
        'eliClearHeight' => ['Clear height', ' ft', 'min'],
        'eliDocks' => ['Loading docks', '', 'min'],
        'eliDriveIns' => ['Drive-ins', '', 'min'],
        'eliSprinkler' => ['Sprinkler', '', 'exact'],
        'eliPowerAmps' => ['Power', ' A', 'min'],
        'eliOfficePercent' => ['Office', '%', 'max'],
        'eliParking' => ['Parking spaces', '', 'min'],
        'eliTrailerParking' => ['Trailer parking spaces', '', 'min'],
        'eliYard' => ['Yard', '', 'exact'],
        'eliRail' => ['Rail', '', 'exact'],
    ];

    public const PROPERTY_FIELDS = [
        'name', 'addressCity', 'status', 'eliOffering', 'eliAvailableSf', 'eliDivisibility',
        'eliDivisibleMin', 'eliDivisibleMax', 'eliListingExpires', 'eliSaleQuote', 'eliSaleBasis',
        'eliSaleTotal', 'eliSalePerSf', 'eliAskingRent', 'eliRentBasis',
    ];

    public const REQUIREMENT_FIELDS = [
        'eliTransaction', 'eliMinSf', 'eliMaxSf', 'eliTowns', 'eliPreferences',
        'eliBudget', 'eliBudgetBasis', 'eliBudgetHard',
    ];

    public function missingCriteria(array $requirement): array
    {
        return array_values($this->missingCriteriaFields($requirement));
    }

    public function missingCriteriaFields(array $requirement): array
    {
        $min = $requirement['eliMinSf'] ?? null;
        $max = $requirement['eliMaxSf'] ?? null;
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('Minimum SF cannot exceed maximum SF.');
        }
        $missing = [];
        if (!in_array($requirement['eliTransaction'] ?? null, ['Buy', 'Lease'], true)) {
            $missing['eliTransaction'] = 'Choose Buy or Lease.';
        }
        if (($requirement['eliBudgetHard'] ?? false) &&
            (!isset($requirement['eliBudget']) || !($requirement['eliBudgetBasis'] ?? null))) {
            $field = isset($requirement['eliBudget']) ? 'eliBudgetBasis' : 'eliBudget';
            $missing[$field] = 'Enter a budget amount and basis for the hard cap.';
        }

        return $missing;
    }

    public static function missingPropertyFields(array $property): array
    {
        $fields = ['addressStreet' => 'Street', 'addressCity' => 'Town', 'eliOffering' => 'Transaction type',
            'status' => 'Status', 'eliAvailableSf' => 'Available SF'];
        foreach (self::SPECS as $field => [$label]) {
            $fields[$field] = $label;
        }
        $missing = array_filter($fields, static fn ($field) =>
            ($property[$field] ?? null) === null || $property[$field] === '', ARRAY_FILTER_USE_KEY);
        if (self::hasAmbiguousQuote($property)) {
            $missing['eliSaleBasis'] = 'Unverified sale quote';
        }

        return $missing;
    }

    public function evaluate(array $requirement, array $property, string $today): array
    {
        $location = MatchLocation::parse($requirement['eliTowns'] ?? null);
        $criteria = $this->missingCriteria($requirement);
        $result = [
            'id' => $property['id'], 'name' => $property['name'], 'passed' => [],
            'failed' => [], 'missing' => [], 'warnings' => [], 'score' => 0,
            'eligible' => false, 'comparablePrice' => null,
            'town' => $property['addressCity'] ?? null,
            'street' => $property['addressStreet'] ?? null,
            'state' => $property['addressState'] ?? null,
            'status' => $property['status'] ?? null,
            'offering' => $property['eliOffering'] ?? null,
            'clearHeight' => $property['eliClearHeight'] ?? null,
            'availableSf' => $property['eliAvailableSf'] ?? null,
        ];
        if ($criteria) {
            $result['missing'] = $criteria;
            return $result;
        }
        if ($location['review'] !== null) $result['warnings'][] = $location['review'];
        if (!$location['towns'] && !$location['counties'] && $location['literal'] === null &&
            !array_filter(array_intersect_key($requirement, array_flip([
                'eliMinSf', 'eliMaxSf', 'eliBudget', ...array_keys(self::SPECS),
            ])), $this->known(...))) {
            $result['missing'][] = 'Add a size, budget, or building specification to find a fit.';
            return $result;
        }

        $transaction = $requirement['eliTransaction'];
        $offering = $transaction === 'Buy' ? 'Sale' : 'Lease';
        $actualOffering = $property['eliOffering'] ?? null;
        $this->criterion($result, 'Transaction type', $actualOffering, in_array($actualOffering, [$offering, 'Both'], true), $offering);
        $status = $property['status'] ?? null;
        $this->criterion($result, 'Status', $status, $status === 'Available', 'Available');
        $expiration = $property['eliListingExpires'] ?? null;
        if ($expiration && $expiration < $today) {
            $result['failed'][] = 'Listing expired on ' . $expiration . '.';
        }

        foreach (MatchLocation::evidence($location, $property) as $key => $reasons) {
            $result[$key] = [...$result[$key], ...$reasons];
        }
        $this->checkSize($result, $requirement, $property);

        $preferences = $requirement['eliPreferences'] ?? [];
        foreach (self::SPECS as $field => [$label, $unit, $rule]) {
            $target = $requirement[$field] ?? null;
            if (!$this->known($target)) {
                continue;
            }
            $actual = $property[$field] ?? null;
            $passes = $this->known($actual) && match ($rule) {
                'min' => $actual >= $target,
                'max' => $actual <= $target,
                'exact' => $actual === $target,
            };
            $condition = match ($rule) {'min' => 'at least ', 'max' => 'at most ', default => ''};
            if (in_array($field, $preferences, true)) {
                if ($passes) {
                    $result['score']++;
                    $result['passed'][] = "$label: {$actual}{$unit} satisfies preference ({$condition}{$target}{$unit}).";
                } else {
                    $result['warnings'][] = $this->known($actual)
                        ? "$label: {$actual}{$unit} misses preference ({$condition}{$target}{$unit})."
                        : "$label is unknown; no preference credit ({$condition}{$target}{$unit}).";
                }
                continue;
            }
            $this->criterion($result, $label, $this->known($actual) ? "$actual$unit" : null, $passes, "$condition$target$unit");
        }

        $basis = $requirement['eliBudgetBasis'] ?? ($transaction === 'Buy' ? 'USD total' : 'USD/SF/year');
        $price = $this->price($property, $transaction, $basis);
        $result['prices'] = $this->displayPrices($property);
        if (self::hasAmbiguousQuote($property)) {
            $result['warnings'][] = 'Sale quote has no verified basis; review the source before using it.';
        }
        if ($requirement['eliBudgetHard'] ?? false) {
            $budget = $requirement['eliBudget'];
            $this->criterion($result, 'Budget', $price, $price !== null && $price <= $budget, "at most $budget $basis");
        }

        $result['eligible'] = !$result['missing'] && !$result['failed'];
        $result['comparablePrice'] = $result['eligible'] ? $price : null;
        if ($result['eligible']) {
            $result['unverified'] = array_values(self::missingPropertyFields($property));
            if (!$this->known($property['eliDivisibility'] ?? null)) {
                $result['unverified'][] = 'Divisibility (whole-space fit assumed)';
            }
        }

        return $result;
    }

    public static function hasAmbiguousQuote(array $property): bool
    {
        return trim((string) ($property['eliSaleQuote'] ?? '')) !== '' &&
            !in_array($property['eliSaleBasis'] ?? null, ['USD total', 'USD/SF'], true);
    }

    public function compare(array $left, array $right): int
    {
        return ($right['score'] <=> $left['score'])
            ?: (($left['comparablePrice'] ?? INF) <=> ($right['comparablePrice'] ?? INF))
            ?: strcmp($left['id'], $right['id']);
    }

    private function checkSize(array &$result, array $requirement, array $property): void
    {
        $min = $requirement['eliMinSf'] ?? null;
        $max = $requirement['eliMaxSf'] ?? null;
        $available = $property['eliAvailableSf'] ?? null;
        $this->criterion($result, 'Available space', $available === null ? null : "$available SF", $available > 0, 'positive available SF');
        if (($min === null && $max === null) || $available === null || $available <= 0) {
            return;
        }
        $target = ($min ?? 'any minimum') . ' to ' . ($max ?? 'any maximum') . ' SF';
        $mode = $property['eliDivisibility'] ?? null;
        if ($mode === 'Whole' || $mode === null || $mode === '') {
            $label = $mode === 'Whole' ? 'Offered size (Whole)' : 'Offered size (Whole, assumed)';
            $this->criterion($result, $label, "$available SF", $available >= ($min ?? 0) && $available <= ($max ?? INF), $target);
            return;
        }
        $low = $property['eliDivisibleMin'] ?? null;
        $high = $property['eliDivisibleMax'] ?? null;
        if ($mode !== 'Divisible' || $low === null || $high === null || $low <= 0 || $high < $low) {
            $result['missing'][] = 'Verified contiguous/divisible size is unknown; manual review required.';
            return;
        }
        $high = min($high, $available);
        $this->criterion(
            $result, 'Divisible size', "{$low}–{$high} SF",
            max($low, $min ?? 0) <= min($high, $max ?? INF), $target
        );
    }

    private function price(array $property, string $transaction, string $basis): ?float
    {
        if ($transaction === 'Lease') {
            return ($property['eliRentBasis'] ?? null) === $basis && isset($property['eliAskingRent'])
                ? (float) $property['eliAskingRent'] : null;
        }
        if (self::hasAmbiguousQuote($property)) {
            return null;
        }
        $field = match ($basis) {'USD total' => 'eliSaleTotal', 'USD/SF' => 'eliSalePerSf', default => null};

        return $field !== null && isset($property[$field]) ? (float) $property[$field] : null;
    }

    private function criterion(array &$result, string $label, mixed $actual, bool $passes, string $target): void
    {
        if (!$this->known($actual) || ($label === 'Transaction type' && $actual === 'Unknown')) {
            $result['missing'][] = "$label: Missing; required: $target.";
        } elseif (!$passes) {
            $result['failed'][] = "$label: $actual; required: $target.";
        } else {
            $result['passed'][] = "$label: $actual meets $target.";
        }
    }

    private function displayPrices(array $property): array
    {
        $prices = [];
        $offering = $property['eliOffering'] ?? null;
        if ($offering !== 'Sale' && isset($property['eliAskingRent'])) {
            $prices[] = ['amount' => $property['eliAskingRent'], 'basis' => $property['eliRentBasis'] ?? null];
        }
        if ($offering !== 'Lease' && !self::hasAmbiguousQuote($property)) {
            foreach (['eliSaleTotal' => 'USD total', 'eliSalePerSf' => 'USD/SF'] as $field => $basis) {
                if (isset($property[$field])) {
                    $prices[] = ['amount' => $property[$field], 'basis' => $basis];
                }
            }
        }
        return $prices;
    }

    private function known(mixed $value): bool
    {
        return $value !== null && (!is_string($value) || trim($value) !== '');
    }
}
