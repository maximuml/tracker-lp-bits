<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\UsercpSecurityBuilderInterface;
use App\DTOs\Auth\ActorContext;
use App\Support\Html\SafeHtml;
use App\ViewModels\Usercp\TwoStepState;
use App\ViewModels\Usercp\UsercpSecuritySection;

final class FakeUsercpSecurityBuilder implements UsercpSecurityBuilderInterface
{
    /** @var list<array{actorId: int, type: string}> */
    private array $calls = [];

    public function build(ActorContext $actor, string $type): UsercpSecuritySection
    {
        $this->calls[] = ['actorId' => $actor->id, 'type' => $type];

        return new UsercpSecuritySection(
            type: $type,
            isConfirm: $type === 'save',
            confirmHidden: [],
            savedFlags: [],
            savedMessage: '',
            showEmailChange: false,
            twoStep: new TwoStepState(false, '', ''),
            privacy: 'normal',
            email: (string) $actor->value('email', ''),
            passkeys: [],
            cspNonce: '',
            confirmHtml: SafeHtml::fromPlainText(''),
        );
    }

    /** @return list<array{actorId: int, type: string}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
