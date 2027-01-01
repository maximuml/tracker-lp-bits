<?php

declare(strict_types=1);

namespace App\Services\Offer;

use App\Support\Category;
use App\ViewModels\Offer\OfferCategoryOption;

/**
 * Builds the "add offer" form data (category options + empty body).
 */
final class OfferAddBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(mixed $browsecatmode): array
    {
        /** @var int|string $browsecatmode */
        $typeOptions = [];
        foreach (Category::listByModeWithContext($browsecatmode) as $row) {
            /** @var array{id: int|string, name: string} $rowArr */
            $rowArr = (array) $row;
            $typeOptions[] = new OfferCategoryOption((int) $rowArr['id'], (string) $rowArr['name']);
        }

        return [
            'typeOptions' => $typeOptions,
            'bodyContent' => '',
        ];
    }
}
