<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\HitAndRunStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HitAndRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'uid' => 'required|integer|exists:users,id',
            'snatched_id' => 'required|integer|exists:snatched,id',
            'torrent_id' => 'required|integer|exists:torrents,id',
            'status' => ['sometimes', 'integer', Rule::enum(HitAndRunStatus::class)],
            'comment' => 'sometimes|string',
        ];
    }
}
