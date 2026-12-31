<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Permission;
use App\Enums\Permission\PermissionEnum;
use App\Enums\UserPrivacy;
use App\Exceptions\InsufficientPermissionException;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\Query\SortDirection;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Http\Request;

class BaseRepository
{
    /**
     * Whitelist of columns allowed for sorting.
     *
     * Override in subclasses to define repository-specific sort columns.
     * If the requested sort field is not in this list, the default ('id')
     * is used instead — user input is never passed directly to orderBy().
     *
     * @return list<string>
     */
    protected function allowedSortColumns(): array
    {
        return ['id'];
    }

    /**
     * @param  array<int|string, mixed>  $params
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    protected function getSortFieldAndType(array $params): array
    {
        $sortFieldRaw = $params['sort_field'] ?? '';
        $requested = is_scalar($sortFieldRaw) ? (string) $sortFieldRaw : '';
        $allowed = $this->allowedSortColumns();
        $field = in_array($requested, $allowed, true) ? $requested : 'id';
        $sortTypeRaw = $params['sort_type'] ?? null;
        $type = SortDirection::fromInput(
            is_scalar($sortTypeRaw) ? (string) $sortTypeRaw : null
        )->value;

        return [$field, $type];
    }

    protected function getPerPageFromRequest(Request $request): ?int
    {
        $perPage = $request->get('per_page');
        if ($perPage !== null && (! is_numeric($perPage) || (int) $perPage < 1)) {
            return null;
        }
        if ($perPage && $perPage > 100) {
            Logger::writeWithContext((string) "per_page: {$perPage} > 100", (string) 'warning', (bool) false);
            $perPage = 100;
        }

        return $perPage === null ? null : (int) $perPage;
    }

    /**
     * @param  mixed  $username
     * @param  mixed  $user
     * @return mixed
     */
    protected function handleAnonymous($username, $user, User $authenticator, ?Torrent $torrent = null)
    {
        if (! $user) {
            return '';
        }
        if (! $user instanceof User) {
            return is_scalar($username) ? (string) $username : '';
        }
        if ($user->privacy === UserPrivacy::STRONG || ($torrent && $torrent->anonymous == 1 && $user->id == $torrent->owner)) {
            // 用户强私密，或者种子作者匿名而当前项作者刚好为种子作者
            $anonymousText = Locale::trans('label.anonymous', [], null);
            if (Permission::can(PermissionEnum::VIEW_ANONYMOUS, $authenticator) || $user->id == $authenticator->id) {
                // 但当前用户权限可以查看匿名者，或当前用户查看自己的数据，显示个匿名，后边加真实用户名
                return sprintf('%s(%s)', $anonymousText, is_scalar($username) ? (string) $username : '');
            } else {
                return $anonymousText;
            }
        } else {
            return $username;
        }
    }

    /**
     * @param  mixed  $user
     * @param  mixed  $fields
     */
    protected function getUser($user, $fields = null): ?User
    {
        if ($user === null) {
            return null;
        }
        if ($user instanceof User) {
            return $user;
        }
        if ($fields === null) {
            $fields = User::$commonFields;
        }

        $userId = is_scalar($user) ? intval($user) : 0;
        $columns = is_array($fields) || is_string($fields) ? $fields : User::$commonFields;
        /** @var array<int, Expression|string>|string $columns */

        return User::query()->findOrFail($userId, $columns);
    }

    /**
     * @param  mixed  $operator
     * @param  mixed  $minAuthClass
     * @return void
     */
    protected function checkPermission($operator, User $user, $minAuthClass = 'authority.prfmanage')
    {
        $operator = $this->getUser($operator);
        if ($operator === null) {
            throw new \RuntimeException('Operator not found');
        }
        if ($operator->id == $user->id) {
            return;
        }
        $minAuthClassStr = is_string($minAuthClass) ? $minAuthClass : '';
        $permissionName = str_starts_with($minAuthClassStr, 'authority.')
            ? substr($minAuthClassStr, strlen('authority.'))
            : $minAuthClassStr;
        $classRequire = SiteConfig::current()->authority->permission($permissionName);
        if ($classRequire === null || $operator->class < $classRequire || $operator->class <= $user->class) {
            throw new InsufficientPermissionException;
        }
    }
}
