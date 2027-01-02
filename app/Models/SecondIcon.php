<?php

declare(strict_types=1);

/**
 * @property int $id
 * @property int $source
 * @property int $medium
 * @property int $codec
 * @property int $standard
 * @property int $processing
 * @property int $audiocodec
 * @property string $name
 * @property string|null $class_name
 * @property string $image
 * @property int $mode
 */

namespace App\Models;

use App\Models\Traits\NexusActivityLogTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecondIcon extends NexusModel
{
    use NexusActivityLogTrait;

    /** @var string */
    protected $table = 'secondicons';

    /** @var list<string> */
    protected $fillable = [
        'name', 'class_name', 'image', 'mode',
        'source', 'medium', 'codec', 'audiocodec', 'standard', 'processing',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function formatFormData(array $data): array
    {
        foreach (SearchBox::$taxonomies as $torrentField => $taxonomyTableModel) {
            /** @var array{mode: int|string|null, ...} $data */
            $mode = $data['mode'];
            $fieldValue = $data[$torrentField] ?? null;
            if ($mode === null || ! is_array($fieldValue) || empty($fieldValue[$mode])) {
                $data[$torrentField] = 0;
            } else {
                $data[$torrentField] = $fieldValue[$mode];
            }
        }
        if ($data['mode'] === null) {
            $data['mode'] = 0;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return  BelongsTo<SearchBox, $this> */
    public function search_box()
    {
        return $this->belongsTo(SearchBox::class, 'mode', 'id');
    }
}
