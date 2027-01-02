<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\LocationServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Http\Requests\LocationPostRequest;
use App\Http\Requests\UserBanLogRequest;
use App\Repositories\UserModerationRepository;
use App\Support\Cast;
use App\Support\Html\SafeHtml;
use App\Support\Network;
use App\Support\Pagination;
use App\Support\RequestValues;
use App\Support\UserDisplay;
use App\Support\Validators;
use App\ViewModels\LocationPageViewModel;
use App\ViewModels\UserBanLogPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class AdminToolsController extends BasePageController
{
    public function __construct(private readonly UserModerationRepository $userModerationRepository,
        private readonly LocationServiceInterface $locationService,
        private readonly ActorContext $actor,
    ) {}

    public function userBanLog(Request $request): View|RedirectResponse|Response
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/web/user-ban-log'.($qs ? '?'.$qs : ''));
        }

        $isModerator = UserDisplay::currentClass() >= UC_MODERATOR;

        $perPage = 50;
        if ($isModerator) {
            $q = is_scalar($request->input('q', '')) ? Cast::toStr($request->input('q', '')) : '';
            $queryParam = $q === '' ? null : $q;
            $total = $this->userModerationRepository->countBanLogs($queryParam);
            [, , , $offset, , , $pager] = Pagination::pager($perPage, $total, '?');
            $rows = $this->userModerationRepository->listBanLogs($queryParam, $offset, $perPage)
                ->toArray();
        } else {
            $q = '';
            $rows = $this->userModerationRepository->banLogsForUser($this->actor->id)->toArray();
            [, , , , , , $pager] = Pagination::pager($perPage, count($rows), '?');
        }

        $header = [
            'id' => 'ID',
            'uid' => 'UID',
            'username' => 'Username',
            'reason' => 'Reason',
            'created_at' => 'Created at',
        ];

        return $this->renderPage($request, 'user-ban-log', true, [
            'vm' => UserBanLogPageViewModel::fromPageData([
                'q' => $q,
                'header' => $header,
                'rows' => $rows,
                'pager' => $pager,
                'serverRequestUri' => RequestValues::serverValue('REQUEST_URI'),
                'isModerator' => $isModerator,
            ])]);
    }

    public function userBanLogSubmit(UserBanLogRequest $request): View|RedirectResponse|Response
    {
        return $this->userBanLog($request);
    }

    public function location(Request $request): View|RedirectResponse|Response
    {
        $sysopClass = UC_SYSOP;
        if (UserDisplay::currentClass() < $sysopClass) {
            return $this->abortResponse('Error', 'Access denied.');
        }

        $actionUrl = '/web/location';
        $success = false;
        $error = '';
        $editRow = [];
        $mode = 'list';

        $rangeStartIp = (string) ($request->query('range_start_ip') ?? '');
        $rangeEndIp = (string) ($request->query('range_end_ip') ?? '');

        $sure = (string) ($request->query('sure') ?? '');
        $delid = (int) ($request->query('delid') ?? 0);
        if ($sure === 'yes' && $delid > 0) {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        if ($delid > 0) {
            $confirm = view('components.location.confirm-delete', ['delid' => $delid, 'actionUrl' => $actionUrl])->render();

            return $this->abortResponse('Confirm', $confirm, false);
        }

        $edited = (string) ($request->query('edited') ?? '');
        if ($edited === '1') {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        $editid = (int) ($request->query('editid') ?? 0);
        if ($editid > 0) {
            $editRow = $this->locationService->findLocation($editid);
            if (empty($editRow)) {
                $error = 'Location not found.';
            } else {
                $mode = 'edit';

                return $this->renderPage($request, 'location', true, [
                    'vm' => new LocationPageViewModel(
                        mode: $mode,
                        actionUrl: $actionUrl,
                        editRow: $editRow,
                    ),
                ]);
            }
        }

        $add = (string) ($request->query('add') ?? '');
        if ($add === 'true') {
            return $this->abortResponse('Error', 'Permission denied.');
        }

        return $this->renderLocationList($request, $success, $error, $rangeStartIp, $rangeEndIp);
    }

    public function locationSubmit(LocationPostRequest $request): View|RedirectResponse|Response
    {
        $sysopClass = UC_SYSOP;
        if (UserDisplay::currentClass() < $sysopClass) {
            return $this->abortResponse('Error', 'Access denied.');
        }

        $actionUrl = '/web/location';
        $success = false;
        $error = '';

        $rangeStartIp = (string) ($request->post('range_start_ip') ?? '');
        $rangeEndIp = (string) ($request->post('range_end_ip') ?? '');

        $sure = (string) ($request->post('sure') ?? '');
        $delid = (int) ($request->post('delid') ?? 0);
        if ($sure === 'yes' && $delid > 0) {
            if (Validators::isId($delid)) {
                $this->locationService->deleteLocation($delid);
            }

            return $this->abortResponse('Success', 'Location successfully removed, click <a class=altlink href="'.$actionUrl.'">here</a> to go back.', false);
        }

        $edited = (string) ($request->post('edited') ?? '');
        if ($edited === '1') {
            $id = (int) ($request->post('id') ?? 0);
            $name = Cast::toStr($request->post('name'));
            $flagpic = Cast::toStr($request->post('flagpic'));
            $locationMain = Cast::toStr($request->post('location_main'));
            $locationSub = Cast::toStr($request->post('location_sub'));
            $startIp = Cast::toStr($request->post('start_ip'));
            $endIp = Cast::toStr($request->post('end_ip'));
            $theoryUpspeed = Cast::toStr($request->post('theory_upspeed'));
            $practicalUpspeed = Cast::toStr($request->post('practical_upspeed'));
            $theoryDownspeed = Cast::toStr($request->post('theory_downspeed'));
            $practicalDownspeed = Cast::toStr($request->post('practical_downspeed'));

            if (! Network::isValidIpv4Format($startIp) || ! Network::isValidIpv4Format($endIp)) {
                $error = 'Invalid IP Address Format !!!';
            } elseif (ip2long($endIp) <= ip2long($startIp)) {
                $error = 'The end IP address should be larger than the start one, or equal for single IP check!';
            } elseif (Validators::isId($id)) {
                $this->locationService->updateLocation($id, [
                    'name' => $name,
                    'flagpic' => $flagpic,
                    'location_main' => $locationMain,
                    'location_sub' => $locationSub,
                    'start_ip' => $startIp,
                    'end_ip' => $endIp,
                    'theory_upspeed' => $theoryUpspeed,
                    'practical_upspeed' => $practicalUpspeed,
                    'theory_downspeed' => $theoryDownspeed,
                    'practical_downspeed' => $practicalDownspeed,
                ]);

                return $this->abortResponse('Success!', 'Location has been edited, click <a class=altlink href="'.$actionUrl.'">here</a> to go back', false);
            }

            return $this->renderLocationList($request, $success, $error, $rangeStartIp, $rangeEndIp);
        }

        $add = (string) ($request->post('add') ?? '');
        if ($add === 'true') {
            $name = Cast::toStr($request->post('name'));
            $flagpic = Cast::toStr($request->post('flagpic'));
            $locationMain = Cast::toStr($request->post('location_main'));
            $locationSub = Cast::toStr($request->post('location_sub'));
            $startIp = Cast::toStr($request->post('start_ip'));
            $endIp = Cast::toStr($request->post('end_ip'));
            $theoryUpspeed = Cast::toStr($request->post('theory_upspeed'));
            $practicalUpspeed = Cast::toStr($request->post('practical_upspeed'));
            $theoryDownspeed = Cast::toStr($request->post('theory_downspeed'));
            $practicalDownspeed = Cast::toStr($request->post('practical_downspeed'));

            if (! Network::isValidIpv4Format($startIp) || ! Network::isValidIpv4Format($endIp)) {
                $error = 'Invalid IP Address Format !!!';
            } elseif (ip2long($endIp) <= ip2long($startIp)) {
                $error = 'The end IP address should be larger than the start one, or equal for single IP check!';
            } else {
                $this->locationService->createLocation([
                    'name' => $name,
                    'flagpic' => $flagpic,
                    'location_main' => $locationMain,
                    'location_sub' => $locationSub,
                    'start_ip' => $startIp,
                    'end_ip' => $endIp,
                    'theory_upspeed' => $theoryUpspeed,
                    'practical_upspeed' => $practicalUpspeed,
                    'theory_downspeed' => $theoryDownspeed,
                    'practical_downspeed' => $practicalDownspeed,
                ]);
                $success = true;
            }

            return $this->renderLocationList($request, $success, $error, $rangeStartIp, $rangeEndIp);
        }

        return $this->location($request);
    }

    private function renderLocationList(Request $request, bool $success, string $error, string $rangeStartIp, string $rangeEndIp): View|RedirectResponse
    {
        $actionUrl = '/web/location';
        $perpage = 50;
        $hasRangeFilter = false;
        $message = '';

        $checkRange = Cast::toStr($request->input('check_range') ?? '');
        if ($checkRange === 'true') {
            if (! Network::isValidIpv4Format($rangeStartIp) || ! Network::isValidIpv4Format($rangeEndIp)) {
                $error = 'Invalid IP Address Format !!!';
            } elseif (ip2long($rangeEndIp) <= ip2long($rangeStartIp)) {
                $error = 'The end IP Address should be larger than the start one, or equal for single IP check!';
            } else {
                $hasRangeFilter = true;
                $message = 'Conforming Locations:';
            }
        }

        $rangeStartInt = $hasRangeFilter ? (int) ip2long($rangeStartIp) : null;
        $rangeEndInt = $hasRangeFilter ? (int) ip2long($rangeEndIp) : null;

        $count = $this->locationService->countLocations($rangeStartInt, $rangeEndInt);
        [$pagertop, $pagerbottom, , $offset, $rpp, , $pager] = Pagination::pager($perpage, $count, '/web/location?');

        $locations = $this->locationService->listLocations($offset, $rpp, $rangeStartInt, $rangeEndInt);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = [];
        foreach ($locations as $loc) {
            /** @var array<string, mixed> $row */
            $row = (array) $loc;
            $row['flagpic_url'] = $row['flagpic'] !== '' ? asset('pic/location/'.Cast::toStr($row['flagpic'] ?? null)) : '';
            $countSub = strlen(Cast::toStr($row['location_sub'] ?? null));
            if ($countSub > 40) {
                $row['location_sub'] = substr(Cast::toStr($row['location_sub'] ?? null), 0, 40).'..';
            }
            $rows[] = $row;
        }

        return $this->renderPage($request, 'location', true, [
            'vm' => new LocationPageViewModel(
                mode: 'list',
                actionUrl: $actionUrl,
                success: $success,
                error: $error,
                message: SafeHtml::fromPlainText($message),
                rangeStartIp: $rangeStartIp,
                rangeEndIp: $rangeEndIp,
                hasRangeFilter: $hasRangeFilter,
                pager: $pager,
                rows: $rows,
            ),
        ]);

    }
}
