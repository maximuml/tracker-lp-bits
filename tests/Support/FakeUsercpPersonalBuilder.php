<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\UsercpPersonalBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\ViewModels\Usercp\UsercpPersonalSection;

final class FakeUsercpPersonalBuilder implements UsercpPersonalBuilderInterface
{
    /** @var list<array{actorId: int}> */
    private array $calls = [];

    public function build(ActorContext $actor): UsercpPersonalSection
    {
        $this->calls[] = ['actorId' => $actor->id];

        return new UsercpPersonalSection(
            formId: 'fake-personal',
            parked: false,
            acceptpms: 'yes',
            deletepms: false,
            savepms: false,
            commentpm: false,
            notifCheckboxes: [],
            gender: 'N/A',
            trackerUrlId: '',
            trackerUrlOptions: [],
            country: '',
            countryOptions: [],
            avatar: '',
            defaultAvatarUrl: '',
            bitbucketOptions: [],
            enableBitbucket: false,
            info: '',
        );
    }

    /** @return list<array{actorId: int}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
