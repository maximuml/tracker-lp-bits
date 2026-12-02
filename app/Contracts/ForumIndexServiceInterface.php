<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTOs\Auth\ActorContext;
use App\ViewModels\Forum\ForumIndexViewModel;

interface ForumIndexServiceInterface extends ForumIndexReaderInterface
{
    public function buildForumsIndex(ActorContext $actor, int $userId): ForumIndexViewModel;

    public function catchUp(): void;
}
