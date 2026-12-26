<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;
use App\ViewModels\Usercp\UsercpTrackerSection;

interface UsercpTrackerBuilderInterface
{
    public function build(ActorContext $actor): UsercpTrackerSection;
}
