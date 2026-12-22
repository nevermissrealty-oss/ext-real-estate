<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Tools;

interface AssistProvider
{
    public function choose(string $model, string $prompt, string $question, array $tools, ?int $timeoutSeconds = null): array;
}
