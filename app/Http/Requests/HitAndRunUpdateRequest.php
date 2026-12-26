<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\HitAndRunStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HitAndRunUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uid' => 'sometimes|integer|exists:users,id',
            'snatched_id' => 'sometimes|integer|exists:snatched,id',
            'torrent_id' => 'sometimes|integer|exists:torrents,id',
            'status' => ['sometimes', 'integer', Rule::enum(HitAndRunStatus::class)],
            'comment' => 'sometimes|string',
        ];
    }
}
