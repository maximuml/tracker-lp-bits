<?php

declare(strict_types=1);

namespace App\Models\Traits;

use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\RequestValues;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Eloquent attribute accessors / mutators for the SearchBox model.
 */
trait HasSearchBoxAccessors
{
    /** @return Attribute<mixed, mixed> */
    protected function customFields(): Attribute
    {
        return new Attribute(
            get: fn ($value) => is_string($value) ? explode(',', $value) : $value,
            set: fn ($value) => is_array($value) ? implode(',', array_map(Cast::toStr(...), $value)) : $value,
        );
    }

    /**
     * @param  mixed  $value
     * @return array<int|string, mixed>
     */
    public function getCustomFieldsAttribute($value): array
    {
        if (! is_array($value)) {
            return explode(',', Cast::toStr($value));
        }

        return $value;
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    public function setCustomFieldsAttribute($value)
    {
        if (is_array($value)) {
            $this->attributes['custom_fields'] = implode(',', array_map(Cast::toStr(...), $value));
        }
    }

    /**
     * @param  mixed  $torrentField
     * @return mixed
     */
    public function getTaxonomyLabel($torrentField)
    {
        $lang = Locale::folderFromCookie(RequestValues::cookieValue('c_lang_folder', ''), (bool) false);
        $fieldStr = Cast::toStr($torrentField);
        $extra = $this->extra;
        /** @var list<array<string, mixed>> $items */
        $items = is_array($extra) && is_array($extra[self::EXTRA_TAXONOMY_LABELS] ?? null) ? $extra[self::EXTRA_TAXONOMY_LABELS] : [];
        foreach ($items as $item) {
            if (($item['torrent_field'] ?? null) == $torrentField) {
                /** @var array<string, string> $displayText */
                $displayText = is_array($item['display_text'] ?? null) ? $item['display_text'] : [];
                if (! empty($displayText[$lang])) {
                    return $displayText[$lang];
                }
            }
        }

        return Locale::trans("searchbox.sub_category_{$fieldStr}_label", [], null) ?: ucfirst($fieldStr);
    }

    /** @return mixed */
    public function getDisplaySectionNameAttribute()
    {
        $locale = \App\Http\Middleware\Locale::getDefault();
        if (! empty($this->section_name[$locale])) {
            return $this->section_name[$locale];
        }
        $defaultLang = SiteConfig::current()->main->defaultLang();
        if (! empty($this->section_name[$defaultLang])) {
            return $this->section_name[$defaultLang];
        }
        if ($this->isSectionBrowse()) {
            return Locale::trans('searchbox.sections.browse', [], null);
        }

        return $this->name;
    }
}
