<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserClass as UserClassEnum;
use App\Models\User;

class BasePolicy
{
    /**
     * Abilities denied even under the staff-leader override — operations
     * no panel user may perform because the records are system-managed
     * (e.g. ip-log rows are audit writes, settings rows are seeded).
     *
     * @return list<string>
     */
    protected function hardDeniedAbilities(): array
    {
        return [];
    }

    /**
     * @param  string  $ability
     * @return void|bool
     */
    public function before(User $user, $ability)
    {
        if (in_array($ability, $this->hardDeniedAbilities(), true)) {
            return false;
        }

        if ($user->class >= UserClassEnum::STAFFLEADER->value) {
            return true;
        }
    }
}
