<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

use InvalidArgumentException;

final class ProviderToolSchema
{
    public static function assertValid(array $schema): void
    {
        if (isset($schema['enum']) && (!$schema['enum'] || in_array('', $schema['enum'], true))) {
            throw new InvalidArgumentException('Provider tool enums must contain non-empty values.');
        }
        foreach ($schema as $value) {
            if (is_array($value) || $value instanceof \stdClass) {
                self::assertValid((array) $value);
            }
        }
    }
}
