<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * W1-05: Authorization policy for user control panel mutations.
 * Users can only update their own settings.
 */
class UsercpPolicy extends BasePolicy
{
    /**
     * Self-service invariant: usercp mutations apply to the caller's own
     * account only, so the staff-leader override from BasePolicy must not
     * bypass the ownership check. Returning null here lets each method
     * decide purely by `$user->id === $target->id`; administrative access
     * to other users' settings would need a separate explicit ability.
     *
     * @param  string  $ability
     */
    public function before(User $user, $ability)
    {
        return null;
    }

    /**
     * Whether the authenticated user can update personal settings for $target.
     */
    public function updatePersonal(User $user, User $target): bool
    {
        return $user->id === $target->id;
    }

    /**
     * Whether the authenticated user can update forum settings for $target.
     */
    public function updateForum(User $user, User $target): bool
    {
        return $user->id === $target->id;
    }

    /**
     * Whether the authenticated user can update tracker settings for $target.
     */
    public function updateTracker(User $user, User $target): bool
    {
        return $user->id === $target->id;
    }

    /**
     * Whether the authenticated user can update security settings for $target.
     */
    public function updateSecurity(User $user, User $target): bool
    {
        return $user->id === $target->id;
    }
}
