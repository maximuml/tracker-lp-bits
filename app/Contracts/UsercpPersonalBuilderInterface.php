<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;
use App\ViewModels\Usercp\UsercpPersonalSection;

interface UsercpPersonalBuilderInterface
{
    public function build(ActorContext $actor): UsercpPersonalSection;
}
