<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\TagRepositoryInterface;
use App\Models\SearchBox;
use App\Support\Html\SafeHtml;
use App\Support\Locale;
use Filament\Forms;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Search-box taxonomy/form schema builder: legacy <select> HTML, taxonomy
 * info lists and Filament form schemas for sections/categories/tags.
 * Extracted from SearchBoxRepository to keep both classes under the
 * 400-line ratchet.
 */
class SearchBoxSchemaBuilder
{
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function __construct(
        private readonly TagRepositoryInterface $tagRepository,
    ) {}

    /**
     * @param  mixed  $searchBox
     * @param  array<int|string, mixed>  $torrentInfo
     */
    public function renderTaxonomySelect($searchBox, array $torrentInfo = []): SafeHtml
    {
        if (! $searchBox instanceof SearchBox) {
            $searchBox = SearchBox::get(self::toInt($searchBox));
        }
        if (! $searchBox instanceof SearchBox) {
            return SafeHtml::fromPlainText('');
        }
        $results = [];
        // Keep the order
        $taxonomyLabels = $searchBox->extra[SearchBox::EXTRA_TAXONOMY_LABELS] ?? null;
        if (is_array($taxonomyLabels) && $taxonomyLabels !== []) {
            foreach ($taxonomyLabels as $taxonomy) {
                $torrentField = is_array($taxonomy) ? self::toStr($taxonomy['torrent_field'] ?? null) : '';
                $select = $this->buildTaxonomySelect($searchBox, $torrentField, $torrentInfo);
                if ($select) {
                    $results[] = $select;
                }
            }
        } else {
            foreach (SearchBox::$taxonomies as $torrentField => $taxonomyTableModel) {
                $select = $this->buildTaxonomySelect($searchBox, $torrentField, $torrentInfo);
                if ($select) {
                    $results[] = $select;
                }
            }
        }

        return SafeHtml::fromView('components.upload.taxonomy-selects', ['selects' => $results]);
    }

    /**
     * @param  mixed  $searchBox
     * @param  array<int|string, mixed>  $torrentWithTaxonomy
     * @return array<int|string, mixed>
     */
    public function listTaxonomyInfo($searchBox, array $torrentWithTaxonomy): array
    {
        if (! $searchBox instanceof SearchBox) {
            $searchBox = SearchBox::get(self::toInt($searchBox));
        }
        if (! $searchBox instanceof SearchBox) {
            return [];
        }
        $results = [];
        // Keep the order
        $taxonomyLabels = $searchBox->extra[SearchBox::EXTRA_TAXONOMY_LABELS] ?? null;
        if (is_array($taxonomyLabels) && $taxonomyLabels !== []) {
            foreach ($taxonomyLabels as $item) {
                $torrentField = is_array($item) ? self::toStr($item['torrent_field'] ?? null) : '';
                $taxonomy = $this->getTaxonomyInfo($searchBox, $torrentWithTaxonomy, $torrentField);
                if ($taxonomy) {
                    $results[] = $taxonomy;
                }
            }
        } else {
            foreach (SearchBox::$taxonomies as $torrentField => $taxonomyTableModel) {
                $taxonomy = $this->getTaxonomyInfo($searchBox, $torrentWithTaxonomy, $torrentField);
                if ($taxonomy) {
                    $results[] = $taxonomy;
                }
            }
        }

        return $results;
    }

    /**
     * @param  array<int|string, mixed>  $torrentWithTaxonomy
     * @return array<int|string, mixed>|null
     */
    private function getTaxonomyInfo(SearchBox $searchBox, array $torrentWithTaxonomy, string $torrentField)
    {
        if (! isset(SearchBox::$taxonomies[$torrentField])) {
            return null;
        }
        $searchBoxField = 'show'.$torrentField;
        $torrentTaxonomyField = $torrentField.'_name';
        if ($searchBox->showsubcat && $searchBox->{$searchBoxField} && ! empty($torrentWithTaxonomy[$torrentTaxonomyField])) {
            return [
                'field' => $torrentField,
                'label' => $searchBox->getTaxonomyLabel($torrentField),
                'value' => $torrentWithTaxonomy[$torrentTaxonomyField],
            ];
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $torrentInfo
     */
    private function buildTaxonomySelect(SearchBox $searchBox, string $torrentField, array $torrentInfo): SafeHtml|string
    {
        if (! isset(SearchBox::$taxonomies[$torrentField])) {
            return '';
        }
        $searchBoxId = $searchBox->id;
        $searchBoxField = 'show'.$torrentField;
        if ($searchBox->showsubcat && $searchBox->{$searchBoxField}) {
            $table = SearchBox::$taxonomies[$torrentField]['table'];
            $list = DB::table($table)->where(function (Builder $query) use ($searchBox) {
                return $query->where('mode', $searchBox->id)->orWhere('mode', 0);
            })->orderBy('sort_index', 'desc')->get();
            $options = [[
                'value' => 0,
                'label' => Locale::trans('nexus.select_one_please', [], null),
                'selected' => false,
            ]];
            foreach ($list as $item) {
                $options[] = [
                    'value' => $item->id,
                    'label' => self::toStr($item->name ?? null),
                    'selected' => isset($torrentInfo[$torrentField]) && $torrentInfo[$torrentField] == $item->id,
                ];
            }

            return SafeHtml::fromView('components.upload.taxonomy_select', [
                'label' => $searchBox->getTaxonomyLabel($torrentField),
                'field' => $torrentField,
                'searchBoxId' => $searchBoxId,
                'options' => $options,
            ]);
        }

        return '';
    }

    /**
     * @param  mixed  $searchBox
     * @return array<int|string, mixed>
     */
    public function listTaxonomyFormSchema($searchBox): array
    {
        if (! $searchBox instanceof SearchBox) {
            $searchBox = SearchBox::get(self::toInt($searchBox));
        }
        if (! $searchBox instanceof SearchBox) {
            return [];
        }
        $results = [];
        // Keep the order
        $taxonomyLabels = $searchBox->extra[SearchBox::EXTRA_TAXONOMY_LABELS] ?? null;
        if (is_array($taxonomyLabels) && $taxonomyLabels !== []) {
            foreach ($taxonomyLabels as $taxonomy) {
                $torrentField = is_array($taxonomy) ? self::toStr($taxonomy['torrent_field'] ?? null) : '';
                $select = $this->buildTaxonomyFormSchema($searchBox, $torrentField);
                if ($select) {
                    $results[] = $select;
                }
            }
        } else {
            foreach (SearchBox::$taxonomies as $torrentField => $taxonomyTableModel) {
                $select = $this->buildTaxonomyFormSchema($searchBox, $torrentField);
                if ($select) {
                    $results[] = $select;
                }
            }
        }

        return $results;
    }

    private function buildTaxonomyFormSchema(SearchBox $searchBox, string $torrentField): ?Forms\Components\Select
    {
        if (! isset(SearchBox::$taxonomies[$torrentField])) {
            return null;
        }
        $searchBoxId = $searchBox->id;
        $searchBoxField = 'show'.$torrentField;
        $name = sprintf('%s.%s', $torrentField, self::toStr($searchBoxId));
        if ($searchBox->showsubcat && $searchBox->{$searchBoxField}) {
            $items = SearchBox::listTaxonomyItems($searchBox, $torrentField);

            /** @var array<int|string, string> $taxonomyOptions */
            $taxonomyOptions = $items->pluck('name', 'id')->all();

            return Forms\Components\Select::make($name)
                ->options($taxonomyOptions)
                ->label(self::toStr($searchBox->getTaxonomyLabel($torrentField)));
        }

        return null;
    }
}
