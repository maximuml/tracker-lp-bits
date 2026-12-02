<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;
use App\ViewModels\Usercp\UsercpSecuritySection;

interface UsercpSecurityBuilderInterface
{
    public function build(ActorContext $actor, string $type): UsercpSecuritySection;
}
