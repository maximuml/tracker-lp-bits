<?php

declare(strict_types=1);

namespace App\Repositories\Topten;

use Illuminate\Support\Collection;

/**
 * Shared formatting helpers for the top-ten section builders.
 */
abstract class SectionQueries
{
    protected function caption(string $topPrefix, int $limit, string $label, ?string $note = null): string
    {
        $html = $topPrefix.$limit.' '.$label;

        if ($note !== null && $note !== '') {
            $html .= view('components.topten.caption-note', ['note' => $note])->render();
        }

        return $html;
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    protected function toArray(Collection $rows): array
    {
        return array_values($rows->map(function ($row) {
            /** @var array<string, mixed> $arr */
            $arr = (array) $row;

            return $arr;
        })->all());
    }
}
