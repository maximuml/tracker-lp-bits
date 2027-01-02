<?php

declare(strict_types=1);

namespace App\DTOs\Usercp;

use App\Enums\UserClickTopic;
use App\Support\Cast;
use Illuminate\Http\Request;

/**
 * Immutable DTO for forum display settings on the user control panel.
 */
final readonly class ForumSettingsDto
{
    public function __construct(
        public int $topicsperpage,
        public int $postsperpage,
        public bool $avatars,
        public bool $signatures,
        public ?int $clicktopic,
        public string $signature,
        public ?bool $showlastpost,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $topicsperpage = max(0, min(100, Cast::toInt($request->input('topicsperpage', 0))));
        $postsperpage = max(0, min(100, Cast::toInt($request->input('postsperpage', 0))));
        $avatars = $request->input('avatars') === 'yes';
        $signatures = $request->input('signatures') === 'yes';

        $clicktopicRaw = $request->input('clicktopic', '');
        if (is_int($clicktopicRaw) || (is_string($clicktopicRaw) && ctype_digit($clicktopicRaw))) {
            $clicktopic = Cast::toInt($clicktopicRaw);
        } elseif (is_string($clicktopicRaw) && $clicktopicRaw !== '') {
            $clicktopic = UserClickTopic::fromStringSafe($clicktopicRaw)->value;
        } else {
            $clicktopic = null;
        }

        $signature = trim(Cast::toStr($request->input('signature', '')));

        // ttlastpost is a plain checkbox: absent from POST means the user
        // unchecked it — that is an explicit "no", not "leave unchanged".
        $showlastpost = $request->input('ttlastpost') === 'yes';

        return new self(
            $topicsperpage,
            $postsperpage,
            $avatars,
            $signatures,
            $clicktopic,
            $signature,
            $showlastpost,
        );
    }
}
