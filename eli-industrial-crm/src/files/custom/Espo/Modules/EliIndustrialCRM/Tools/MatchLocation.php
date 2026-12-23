<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

final class MatchLocation
{
    // Conservative fallback for common NJ municipalities and mailing localities.
    // Missing entries need a recorded county. Repeated names are ambiguous.
    private const TOWNS = [
        'Atlantic' => 'Absecon|Atlantic City|Egg Harbor City|Egg Harbor|Galloway|Hammonton|Pleasantville',
        'Bergen' => 'Carlstadt|East Rutherford|Elmwood Park|Englewood|Fair Lawn|Fort Lee|Garfield|Hackensack|Hasbrouck Heights|Lodi|Mahwah|Moonachie|North Arlington|Paramus|Ridgefield|Ridgefield Park|Ridgewood|Rutherford|Saddle Brook|South Hackensack|Teaneck|Teterboro|Wallington',
        'Burlington' => 'Bordentown|Burlington|Cinnaminson|Delanco|Delran|Florence|Maple Shade|Moorestown|Mount Holly|Mount Laurel|Palmyra|Riverside|Willingboro',
        'Camden' => 'Bellmawr|Camden|Cherry Hill|Gloucester City|Gloucester|Pennsauken|Voorhees',
        'Cape May' => 'Cape May|Cape May Court House|Ocean City|Wildwood',
        'Cumberland' => 'Bridgeton|Millville|Vineland',
        'Essex' => 'Belleville|Bloomfield|Caldwell|East Orange|Fairfield|Irvington|Livingston|Maplewood|Millburn|Montclair|Newark|Nutley|Orange|West Caldwell|West Orange',
        'Gloucester' => 'Bridgeport|Deptford|Glassboro|Logan|Monroe|Paulsboro|Swedesboro|West Deptford|Woodbury|Woolwich',
        'Hudson' => 'Bayonne|Harrison|Hoboken|Jersey City|Kearny|North Bergen|Secaucus|Union City|Weehawken|West New York',
        'Hunterdon' => 'Clinton|Flemington|Lebanon|Readington|Union',
        'Mercer' => 'East Windsor|Ewing|Hamilton|Hightstown|Hopewell|Lawrence|Pennington|Princeton|Robbinsville|Trenton|West Windsor',
        'Middlesex' => 'Avenel|Carteret|Cranbury|Dayton|East Brunswick|Edison|Highland Park|Iselin|Jamesburg|Metuchen|Middlesex|Milltown|Monroe|New Brunswick|North Brunswick|Old Bridge|Perth Amboy|Piscataway|Plainsboro|Sayreville|South Amboy|South Brunswick|South Plainfield|Spotswood|Woodbridge',
        'Monmouth' => 'Aberdeen|Asbury Park|Eatontown|Freehold|Hazlet|Holmdel|Howell|Keyport|Manalapan|Marlboro|Matawan|Middletown|Millstone|Ocean|Red Bank|Tinton Falls|Wall',
        'Morris' => 'Boonton|Denville|Dover|East Hanover|Hanover|Lincoln Park|Montville|Morris|Morris Plains|Morristown|Mount Olive|Parsippany|Parsippany-Troy Hills|Pequannock|Rockaway|Washington|Whippany',
        'Ocean' => 'Brick|Jackson|Lakewood|Manchester|Ocean|Toms River',
        'Passaic' => 'Clifton|Haledon|Hawthorne|Little Falls|Passaic|Paterson|Pompton Lakes|Totowa|Wayne|Woodland Park',
        'Salem' => 'Carneys Point|Penns Grove|Pennsville|Salem',
        'Somerset' => 'Bedminster|Bound Brook|Bridgewater|Branchburg|Franklin|Hillsborough|Manville|Peapack-Gladstone|Somerset|Somerville|South Bound Brook|Warren|Watchung',
        'Sussex' => 'Franklin|Newton|Sparta|Sussex|Vernon',
        'Union' => 'Clark|Cranford|Elizabeth|Garwood|Hillside|Kenilworth|Linden|Mountainside|New Providence|Plainfield|Rahway|Roselle|Roselle Park|Scotch Plains|Springfield|Summit|Union|Westfield',
        'Warren' => 'Hackettstown|Phillipsburg|Washington',
    ];

    private const AMBIGUOUS_TOWNS = [
        'fairfield', 'franklin', 'greenwich', 'hamilton', 'harrison', 'hopewell', 'lawrence', 'lebanon',
        'mansfield', 'millstone', 'monroe', 'ocean', 'springfield', 'union', 'washington',
    ];

    private const STATE = '(?:new\s+jersey|n\.?\s*j\.?)';
    private const REGION = '(?:(?:north(?:ern)?|south(?:ern)?)(?:[ -]+central)?|central)[ -]+(?:jersey|' . self::STATE . ')|' . self::STATE;

    /** @return array{towns: array, counties: array, literal: ?string, review: ?string, nj: bool} */
    public static function parse(?string $value): array
    {
        $result = ['towns' => [], 'counties' => [], 'literal' => null, 'review' => null, 'nj' => false];
        $text = self::normalize($value);
        if (in_array($text, ['', 'all', 'all towns'], true)) {
            return $result;
        }

        $result['nj'] = preg_match('/\b(?:' . self::REGION . ')(?![\pL\pN])/u', $text) === 1;
        $text = preg_replace('/(\bcounties)[,\s]+' . self::STATE . '$/uD', '$1', $text);
        $text = preg_replace('~^(?:' . self::REGION . ')(?:\s+area)?(?=$|[\s,:;/|&–—-])\s*~u', '', $text);
        $text = preg_replace('~^(?:[\s,:;/|&–—-]+|(?:and|or)\s+)+~u', '', $text);
        $countyList = preg_match('/^counties\s*(?:of\s+|:\s*)|\bcounties[.\s]*$/u', $text) === 1;
        $text = preg_replace('/^counties\s*(?:of\s+|:\s*)|\s+counties[.\s]*$/u', '', $text);

        $parts = preg_split('~[,;/|&\r\n–—]+|\s+-\s+|\s+\b(?:and|or)\b\s+~u', $text);
        $parts = array_values(array_filter(array_map(self::part(...), $parts), static fn ($part) => $part !== ''));
        // A single town followed by a comma-qualified county is an address,
        // not an instruction to match every town in that county.
        if (count($parts) === 2 &&
            preg_match('~^[^,;/|&\r\n–—]+,\s*[^,;/|&\r\n–—]+(?:,\s*(?:' . self::STATE . ')\s*)?$~uD', $text) &&
            !preg_match('/\b(?:and|or)\b|\s+-\s+/u', $parts[0]) &&
            !self::county($parts[0]) && self::county($parts[1]) &&
            preg_match('/\s+(?:county|co\.?)$/uD', $parts[1])) {
            array_pop($parts);
        }
        $parts = array_merge(...array_map(static function ($part) {
            // Preserve hyphenated towns and split compact dashes only for recognizable alternatives.
            if (!str_contains($part, '-') || self::townCounties($part)) return [$part];
            $pieces = array_map(self::part(...), explode('-', $part));
            foreach ($pieces as $piece) {
                if (!self::county($piece) && !self::townCounties($piece)) return [$part];
            }
            return $pieces;
        }, $parts));

        // A list made entirely of county names, such as Middlesex / Somerset, names counties.
        $countyList = $countyList || count(array_unique($parts)) > 1 && !in_array(null, array_map(self::county(...), $parts), true);
        $unknown = [];
        foreach (array_unique($parts) as $part) {
            $county = self::county($part);
            $explicitCounty = preg_match('/\s+(?:county|co\.?)$/uD', $part) === 1;
            if ($county && ($explicitCounty || $countyList || !self::townCounties($part))) {
                $result['counties'][] = $county;
            } elseif ($explicitCounty || $county || $countyList || self::ambiguousTown($part)) {
                $unknown[] = $part;
            } elseif (self::townCounties($part)) {
                $result['towns'][] = self::town($part);
            } else {
                $unknown[] = $part;
            }
        }

        if (count($parts) === 1 && count($unknown) === 1 && !$countyList
            && !self::county($unknown[0]) && !self::ambiguousTown($unknown[0])
            && !preg_match('/\b(?:county|region|metro|corridor|near|around|within|between|prefer|except|not|only|all|any|tbd|unknown|missing|central|northern|southern)\b/u', $unknown[0])
            && preg_match('/^\pL[\pL\x{27}. -]*$/uD', $unknown[0])) {
            // An exact CRM city can corroborate a lone literal name outside the fallback table.
            $result['literal'] = self::town($unknown[0]);
        } elseif ($unknown || !$parts) {
            $result['review'] = 'Could not read the town or county selection. Searching all towns.';
        }

        $result['towns'] = array_values(array_unique($result['towns']));
        $result['counties'] = array_values(array_unique($result['counties']));
        return $result;
    }

    /** @return array{passed: array, failed: array, missing: array} */
    public static function evidence(array $location, array $property): array
    {
        $result = ['passed' => [], 'failed' => [], 'missing' => []];
        if ($location['review'] !== null) return $result;
        $city = self::town($property['addressCity'] ?? null);
        $state = self::normalize($property['addressState'] ?? null);
        $newJersey = in_array($state, ['nj', 'n.j.', 'new jersey'], true);

        if ($location['literal'] !== null && $city !== $location['literal']) {
            $result['missing'][] = 'Town: Missing; verify the requirement town against the property city.';
            return $result;
        }

        $options = [];
        $towns = $location['literal'] !== null ? [$location['literal']] : $location['towns'];
        if ($towns) {
            $target = implode(' or ', $towns);
            $options[] = match (true) {
                $city === '' => ['missing', "Town: Missing; required: $target."],
                $location['nj'] && $state !== '' && !$newJersey => ['failed', 'Town: the property is outside New Jersey.'],
                in_array($city, $towns, true) => ['passed', 'Town: ' . $property['addressCity'] . ' matches the requirement.'],
                default => ['failed', 'Town: ' . $property['addressCity'] . "; required: $target."],
            };
        }

        if ($location['counties']) {
            $target = implode(' or ', $location['counties']);
            $recorded = self::normalize($property['eliCounty'] ?? null);
            $county = self::county($recorded);
            $fallback = $newJersey && $recorded === '' && !self::ambiguousTown($city) ? self::townCounties($city) : [];
            $inferred = count($fallback) === 1 ? $fallback[0] : null;
            $actual = $county ?? $inferred;
            $options[] = match (true) {
                $state !== '' && !$newJersey => ['failed', 'County: the property is outside New Jersey.'],
                $actual === null => ['missing', "County: Missing; verify the property county. Required: $target."],
                in_array($actual, $location['counties'], true) => ['passed', "County: $actual matches the requirement."
                    . ($inferred ? ' From the recorded New Jersey city.' : '')],
                default => ['failed', "County: $actual; required: $target."],
            };
        }

        foreach ($options as [$key, $message]) {
            $result[$key][] = $message;
        }
        // Listed towns and counties are alternatives. One verified location is enough.
        if ($result['passed']) {
            $result['missing'] = $result['failed'] = [];
        } elseif ($result['missing']) {
            // An unknown alternative means the location cannot yet be conclusively rejected.
            $result['missing'] = [...$result['missing'], ...$result['failed']];
            $result['failed'] = [];
        }
        return $result;
    }

    private static function part(string $value): string
    {
        $value = trim($value, " \t\n\r\v\x00:.()");
        if (preg_match('/^(?:' . self::REGION . ')(?:\s+area)?$/uD', $value)) return '';
        $value = preg_replace('/\s+area$/u', '', $value);
        $value = preg_replace('/\s+(?:' . self::REGION . ')$/uD', '', $value);
        return preg_replace('/^county\s+of\s+(.+)$/uD', '$1 county', $value);
    }

    private static function county(string $value): ?string
    {
        $value = preg_replace('/^county\s+of\s+|\s+(?:county|co\.?)$/u', '', $value);
        foreach (array_keys(self::TOWNS) as $county) {
            if (strtolower($county) === $value) return $county;
        }
        return null;
    }

    private static function ambiguousTown(string $value): bool
    {
        return in_array(self::town($value), self::AMBIGUOUS_TOWNS, true);
    }

    private static function town(?string $value): string
    {
        return preg_replace('/^(?:city|township|borough|village)\s+of\s+|\s+(?:township|borough|village)$/u', '', self::normalize($value));
    }

    private static function townCounties(string $value): array
    {
        static $counties = [];
        if (!$counties) {
            foreach (self::TOWNS as $county => $towns) {
                foreach (explode('|', $towns) as $town) {
                    $counties[self::town($town)][] = $county;
                }
            }
        }
        return $counties[self::town($value)] ?? [];
    }

    private static function normalize(?string $value): string
    {
        return trim(preg_replace('/[^\S\r\n]+/u', ' ', mb_strtolower($value ?? '')) ?? '');
    }
}
