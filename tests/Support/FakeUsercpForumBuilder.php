<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\UsercpForumBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\ViewModels\Usercp\UsercpForumSection;

final class FakeUsercpForumBuilder implements UsercpForumBuilderInterface
{
    /** @var list<array{actorId: int}> */
    private array $calls = [];

    public function build(ActorContext $actor): UsercpForumSection
    {
        $this->calls[] = ['actorId' => $actor->id];

        return new UsercpForumSection(
            formId: 'fake-forum',
            showTooltipSetting: false,
            topicsPerPage: 0,
            postsPerPage: 0,
            avatars: false,
            signatures: false,
            showLastPost: false,
            clicktopic: 'firstpage',
            signature: '',
        );
    }

    /** @return list<array{actorId: int}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
