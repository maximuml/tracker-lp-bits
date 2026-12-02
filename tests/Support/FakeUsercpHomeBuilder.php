<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\UsercpHomeBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Models\User;
use App\Support\Html\SafeHtml;
use App\ViewModels\Usercp\UsercpHomeSection;
use App\ViewModels\Usercp\UsercpTokenSection;

final class FakeUsercpHomeBuilder implements UsercpHomeBuilderInterface
{
    /** @var list<array{actorId: int, userInfoId: int}> */
    private array $calls = [];

    public function build(ActorContext $actor, User $userInfo): UsercpHomeSection
    {
        $this->calls[] = ['actorId' => $actor->id, 'userInfoId' => (int) $userInfo->id];

        return self::section($actor);
    }

    /** @return list<array{actorId: int, userInfoId: int}> */
    public function calls(): array
    {
        return $this->calls;
    }

    public static function section(ActorContext $actor): UsercpHomeSection
    {
        return new UsercpHomeSection(
            joinDate: '2024-01-01 00:00:00',
            email: (string) $actor->value('email', 'fake@example.com'),
            ipLocation: SafeHtml::fromPlainText(''),
            showAvatar: false,
            avatarUrl: '',
            passkey: SafeHtml::fromPlainText(''),
            passkeyLogin: null,
            invites: 0,
            seedbonus: '0',
            commentCount: 0,
            forumPosts: null,
            tokens: new UsercpTokenSection(
                label: 'API tokens',
                columnName: 'Name',
                columnPermission: 'Permission',
                columnCreatedAt: 'Created at',
                actionLabel: 'Action',
                actionCreate: 'Create',
                permissions: [],
                items: [],
                deleteLabel: 'Delete',
                confirmRemoveLabel: 'Confirm remove',
            ),
            readTopics: [],
            userId: $actor->id,
            invitesLinkTitle: 'Invites',
            karmaLinkTitle: 'Karma',
            commentsLinkTitle: 'Comments',
            postsLinkTitle: 'Posts',
        );
    }
}
