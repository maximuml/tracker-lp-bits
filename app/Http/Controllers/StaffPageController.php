<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Models\Setting;
use App\Models\User;
use App\Repositories\StaffDirectoryRepository;
use App\Services\PermissionChecker;
use App\Support\Cast;
use App\Support\Country;
use App\Support\UserClass;
use App\Support\UserDisplay;
use App\ViewModels\StaffPageViewModel;
use App\ViewModels\StaffpanelPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class StaffPageController extends BasePageController
{
    public function __construct(private readonly PermissionChecker $permissionChecker,
        private readonly ActorContext $actor,
        private readonly StaffDirectoryRepository $staffDirectoryRepository,
    ) {}

    public function staff(Request $request): View|RedirectResponse|Response
    {
        $actor = $this->actor->toLegacyArray();
        $currentUserId = (int) ($this->actor->id);

        if (! $this->permissionChecker->userCan(PermissionEnum::STAFF_MEMBER->value, false, $currentUserId)) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $secs = 900;
        $dt = time() - $secs;

        $buildUserRow = function (array $arr, string ...$extraKeys) use ($dt): array {
            $countryrow = Country::rowWithContext(Cast::toInt($arr['country'] ?? null)) ?? ['flagpic' => '', 'name' => ''];

            return [
                'id' => Cast::toInt($arr['id']),
                'username_html' => UserDisplay::username(Cast::toInt($arr['id'])),
                'flag_pic' => Cast::toStr($countryrow['flagpic'] ?? null),
                'flag_name' => Cast::toStr($countryrow['name'] ?? null),
                'is_online' => strtotime(Cast::toStr($arr['last_access'] ?? null)) > $dt,
                'extras' => array_map(fn (string $k): string => Cast::toStr($arr[$k] ?? null), $extraKeys),
            ];
        };

        $supportRows = $this->staffDirectoryRepository->listSupportStaff();

        $forumMods = $this->staffDirectoryRepository->listForumModerators();

        // Preload user display rows to avoid N+1 in buildUserRow
        $allUserIds = $supportRows->pluck('id')
            ->merge($forumMods->pluck('userid'))
            ->map(fn ($id) => Cast::toInt($id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        UserDisplay::preload($allUserIds);

        $supportRows = $supportRows->map(fn ($r) => $buildUserRow((array) $r->getAttributes(), 'supportlang', 'supportfor'))->all();

        $modUserIds = $forumMods->map(fn ($m) => Cast::toInt(((array) $m)['userid'] ?? null))->all();
        /** @var Collection<int|string, Collection<int, \stdClass>> $modForums */
        $modForums = $modUserIds === []
            ? collect()
            : $this->staffDirectoryRepository->listModeratedForums($modUserIds);

        $forumModRows = [];
        foreach ($forumMods as $modRow) {
            $arr = (array) $modRow;
            $userId = Cast::toInt($arr['userid'] ?? null);
            $forums = [];
            /** @var Collection<int, \stdClass> $userForums */
            $userForums = $modForums->get($userId, collect());
            foreach ($userForums as $forumRow) {
                $forums[] = ['id' => Cast::toInt($forumRow->id ?? null), 'name' => Cast::toStr($forumRow->name ?? null)];
            }
            $base = $buildUserRow($arr);
            $base['forums'] = $forums;
            $forumModRows[] = $base;
        }

        $staffRows = [];
        $vipClass = defined('UC_VIP') ? \constant('UC_VIP') : 0;
        $staffUsers = $this->staffDirectoryRepository->listStaffAbove($vipClass)
            ->map(fn ($r) => (array) $r->getAttributes())
            ->all();

        $currentClass = null;
        foreach ($staffUsers as $arr) {
            if ($currentClass !== $arr['class']) {
                $currentClass = $arr['class'];
                $staffRows[] = ['header' => true, 'class_name' => UserClass::name(Cast::toInt($arr['class']), false, true, true)];
            }
            $staffRows[] = $buildUserRow($arr, 'stafffor');
        }

        $vipRows = $this->staffDirectoryRepository->listAtClass($vipClass)
            ->map(fn ($r) => $buildUserRow((array) $r->getAttributes(), 'stafffor'))
            ->all();

        return $this->renderPage($request, 'staff', true, [
            'vm' => new StaffPageViewModel(
                supportRows: $supportRows,
                forumModRows: $forumModRows,
                staffRows: $staffRows,
                vipRows: $vipRows,
                siteName: Setting::getSiteName(),
            ),
        ]);

    }

    public function staffpanel(Request $request): View|RedirectResponse|Response
    {
        $moderatorClass = defined('UC_MODERATOR') ? \constant('UC_MODERATOR') : 0;
        if (UserDisplay::currentClass() < $moderatorClass) {
            return $this->abortResponse('Error', 'Access denied!!!');
        }

        $sysopPanels = [];
        $adminPanels = [];
        $modPanels = [];

        $sysopClass = defined('UC_SYSOP') ? \constant('UC_SYSOP') : PHP_INT_MAX;
        $adminClass = defined('UC_ADMINISTRATOR') ? \constant('UC_ADMINISTRATOR') : PHP_INT_MAX;

        if (UserDisplay::currentClass() >= $sysopClass) {
            $sysopPanels = $this->staffDirectoryRepository->listSysopPanels();
        }
        if (UserDisplay::currentClass() >= $adminClass) {
            $adminPanels = $this->staffDirectoryRepository->listAdminPanels();
        }
        if (UserDisplay::currentClass() >= $moderatorClass) {
            $modPanels = $this->staffDirectoryRepository->listModPanels();
        }

        return $this->renderPage($request, 'staffpanel', true, [
            'vm' => new StaffpanelPageViewModel(
                sysopPanels: $sysopPanels,
                adminPanels: $adminPanels,
                modPanels: $modPanels,
            ),
        ]);

    }
}
