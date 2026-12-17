<?php

declare(strict_types=1);

namespace Espo\Modules\EliIndustrialCRM\Classes\Select\Contact;

use Espo\Core\Select\Text\DefaultFilter;
use Espo\Core\Select\Text\Filter;
use Espo\Core\Select\Text\Filter\Data;
use Espo\ORM\Query\SelectBuilder;

final class TextFilter implements Filter
{
    public function __construct(private DefaultFilter $default) {}

    public function apply(SelectBuilder $queryBuilder, Data $data): void
    {
        $query = trim($data->getFilter());
        if (!$data->skipWildcards() && preg_match('/^\+?[\d\s().-]+$/D', $query)) {
            $digits = preg_replace('/\D/', '', $query);
            if (strlen($digits) >= 3) $data = $data->withFilter('%' . $digits . '%');
        }
        $this->default->apply($queryBuilder, $data);
    }
}
