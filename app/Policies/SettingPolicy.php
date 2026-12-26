<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserClass as UserClassEnum;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class SettingPolicy extends BasePolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     *
     * @return Response|bool
     */
    public function viewAny(User $user)
    {
        return $this->can($user);
    }

    /**
     * Determine whether the user can view the model.
     *
     * @return Response|bool
     */
    public function view(User $user, Setting $setting)
    {
        return $this->can($user);
    }

    /**
     * Determine whether the user can create models.
     *
     * @return Response|bool
     */
    public function create(User $user)
    {
        //

        return false;
    }

    /**
     * Determine whether the user can update the model.
     *
     * @return Response|bool
     */
    public function update(User $user, Setting $setting)
    {
        return $this->can($user);
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @return Response|bool
     */
    public function delete(User $user, Setting $setting)
    {

        return false;
    }

    /**
     * @return list<string>
     */
    protected function hardDeniedAbilities(): array
    {
        return ['create', 'delete'];
    }

    private function can(User $user): bool
    {
        if ($user->class >= UserClassEnum::SYSOP->value) {
            return true;
        }

        return false;
    }
}
