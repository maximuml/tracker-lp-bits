<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;
use App\Models\User;
use App\ViewModels\Usercp\UsercpHomeSection;

interface UsercpHomeBuilderInterface
{
    public function build(ActorContext $actor, User $userInfo): UsercpHomeSection;
}
