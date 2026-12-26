<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\TorrentPosState;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * W1-06: Validation for legacy POST /takeedit.
 */
class TorrentEditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'id' => 'required|integer|min:1',
            'name' => 'required|string|min:1|max:255',
            'descr' => 'required|string|min:1',
            'type' => 'required|integer|min:1',
            'anonymous' => 'sometimes|integer|in:0,1',
            'visible' => 'sometimes|integer|in:0,1',
            'price' => 'sometimes|integer|min:0',
            'sel_spstate' => 'sometimes|integer|in:1,2,3,4,5,6,7',
            'promotion_time_type' => 'sometimes|integer|in:0,1,2',
            'promotionuntil' => 'sometimes|nullable|string|max:30',
            'pos_state' => ['sometimes', Rule::enum(TorrentPosState::class)],
            'pos_state_until' => 'sometimes|nullable|string|max:30',
            'cover' => 'sometimes|nullable|string|max:500',
            'technical_info' => 'sometimes|nullable|string|max:30000',
            'returnto' => 'sometimes|nullable|string|max:500',
            'file' => 'sometimes|nullable|file|mimetypes:application/x-bittorrent,application/octet-stream,application/x-torrent|max:'.$this->maxTorrentKb(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.file' => Locale::trans('upload.missing_torrent_file', [], null),
            'file.uploaded' => Locale::trans('upload.missing_torrent_file', [], null),
            'file.mimetypes' => Locale::trans('upload.not_bencoded_file', [], null),
            'file.max' => Locale::trans('upload.torrent_file_too_big', [], null)
                .number_format(SiteConfig::current()->main->maxTorrentSize())
                .Locale::trans('upload.remake_torrent_note', [], null),
        ];
    }

    private function maxTorrentKb(): int
    {
        return max(1, intdiv(SiteConfig::current()->main->maxTorrentSize(), 1024));
    }
}
