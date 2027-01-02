<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Exceptions\NexusException;
use App\Http\Requests\DownloadNoticeRequest;
use App\Models\User;
use App\Repositories\IpLogRepository;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\Http;
use App\Support\Logger;
use App\Support\Network;
use App\Support\Path;
use App\Support\Security\PasskeyGenerator;
use App\Support\Time;
use App\Support\Tracker;
use App\Support\Url;
use App\ViewModels\DownloadnoticePageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Rhilip\Bencode\TorrentFile;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class TorrentDownloadController extends BasePageController
{
    public function __construct(
        private readonly ActorContext $actor,
        private readonly IpLogRepository $ipLogRepository,
        private readonly PasskeyGenerator $passkeyGenerator,
        private readonly TorrentRepositoryInterface $torrentRepository,
        private readonly UserRepositoryInterface $userRepository,
    ) {}

    public function download(Request $request, TorrentDownloadRepositoryInterface $torrentRepository): SymfonyResponse
    {
        $downhash = $request->downhash;
        $passkey = $request->passkey;
        $id = Cast::toInt($request->id);

        if (! empty($downhash)) {
            $params = explode('.', Cast::toStr($downhash), 2);
            if (empty($params[0]) || empty($params[1])) {
                throw new NexusException('download.invalid_downhash_format');
            }
            $uid = (int) $params[0];
            $hash = $params[1];
            $user = $this->userRepository->findById($uid);
            if (! $user) {
                throw new NexusException('download.invalid_uid');
            }
            if (! $user->enabled || $user->parked) {
                throw new NexusException('download.account_disabled_or_parked');
            }
            $decrypted = $torrentRepository->decryptDownHash($hash, $user);
            if (empty($decrypted)) {
                Logger::writeWithContext((string) sprintf('downhash invalid: uid=%d, torrent_id=%d', $uid, $id), (string) 'error', (bool) false);
                throw new NexusException('download.invalid_downhash_decrypt');
            }
            $id = Cast::toInt($decrypted[0]);
        } elseif (SiteConfig::current()->torrent->downloadSupportPasskey() && ! empty($passkey) && ! empty($id)) {
            $user = $this->userRepository->findByPasskey(Cast::toStr($passkey));
            if (! $user) {
                throw new NexusException('download.invalid_passkey');
            }
            if (! $user->enabled || $user->parked) {
                throw new NexusException('download.account_disabled_or_parked');
            }
        } else {
            if (! $id) {
                abort(404);
            }
            $user = Auth::guard('nexus-web')->user();
            if (! $user instanceof User) {
                return redirect('/login?returnto='.urlencode($request->fullUrl()));
            }
            if ($user->parked) {
                throw new NexusException('download.account_parked');
            }
            if (! $request->letdown) {
                if ($user->showclienterror) {
                    return redirect('/web/downloadnotice?torrentid='.$id.'&type=client');
                }
                if ($user->leechwarn) {
                    return redirect('/web/downloadnotice?torrentid='.$id.'&type=ratio');
                }
            }
        }

        $ip = Network::clientIp();
        $this->userRepository->updateFields((int) $user->id, [
            'last_access' => now()->toDateTimeString(),
            'ip' => $ip,
        ]);
        $this->ipLogRepository->saveToCache($user->id, $request->getPathInfo(), [$ip]);

        $torrent = $this->torrentRepository->findOrFailById($id);

        Gate::forUser($user)->authorize('download', $torrent);

        if (strlen((string) $user->passkey) != 32) {
            $passkey = $this->passkeyGenerator->generate();
            $this->userRepository->updateFields((int) $user->id, ['passkey' => $passkey]);
            $user->passkey = $passkey;
        }

        $torrentSavePath = Path::resolve(SiteConfig::current()->main->torrentDir(), \ROOT_PATH);
        $fn = $torrentSavePath.'/'.$torrent->id.'.torrent';
        if (! is_file($fn) || ! is_readable($fn) || filesize($fn) == 0) {
            abort(404);
        }

        /** @var TorrentFile $dict */
        $dict = TorrentFile::load($fn);
        $trackerHost = Tracker::schemaAndHost((int) $user->tracker_url_id, true);
        $trackerHost = is_array($trackerHost) ? implode('', $trackerHost) : $trackerHost;
        $dict->cleanRootFields();
        $dict->setAnnounce($trackerHost.'?passkey='.(string) $user->passkey);
        $dict->setComment(Url::schemeAndHost(true).'/web/details/'.$torrent->id);
        $dict->setCreatedBy(SiteConfig::current()->basic->siteName());
        $dict->setCreationDate($torrent->added?->getTimestamp() ?? time());

        $torrent->increment('hits');

        $filename = SiteConfig::current()->main->torrentNamePrefix().$torrent->save_as.'.torrent';
        $headers = [
            'Content-Type' => 'application/x-bittorrent',
            'Content-Disposition' => Http::contentDisposition($filename, 'attachment'),
        ];

        /** @var string $torrentBody */
        $torrentBody = $dict->dumpToString();

        return response($torrentBody, 200, $headers);
    }

    public function downloadnotice(Request $request): Response|RedirectResponse|View
    {
        if ($this->actor->isGuest()) {
            $qs = $request->getQueryString();

            return redirect('/web/downloadnotice'.($qs ? '?'.$qs : ''));
        }

        $torrentid = Cast::toInt($request->input('torrentid'));
        $type = Cast::toStr($request->input('type'));
        $timenow = time();

        switch ($type) {
            case 'client':
                $title = __('downloadnotice.text_client_banned_notice');
                $note = SafeHtml::fromView('components.downloadnotice.note', ['type' => 'client']);
                $noticenexttime = __('downloadnotice.text_notice_not_show_again');
                $showrationotice = false;
                $showclientnotice = true;
                $forcecheck = false;
                break;
            case 'ratio':
                $leechwarnuntiltime = strtotime(Cast::toStr($this->actor->value('leechwarnuntil', '')));
                $note = SafeHtml::fromPlainText('');
                if ($leechwarnuntiltime && $timenow < $leechwarnuntiltime) {
                    $kicktimeout = Time::format($this->actor->value('leechwarnuntil'), false, false, true);
                    $note = SafeHtml::fromView('components.downloadnotice.note', ['type' => 'ratio', 'kicktimeout' => $kicktimeout]);
                }
                $title = __('downloadnotice.text_low_ratio_notice');
                $noticenexttime = __('downloadnotice.text_notice_always_show');
                $showrationotice = true;
                $showclientnotice = false;
                $forcecheck = true;
                break;
            case 'firsttime':
            default:
                $type = 'firsttime';
                $title = __('downloadnotice.text_first_time_download_notice');
                $note = SafeHtml::fromView('components.downloadnotice.note', ['type' => 'firsttime']);
                $noticenexttime = __('downloadnotice.text_notice_not_show_again');
                $showrationotice = true;
                $showclientnotice = true;
                $forcecheck = false;
        }

        $tdattr = ($showrationotice && $showclientnotice) ? 'width="50%"' : 'colspan="2" width="100%"';

        return $this->renderPage($request, 'downloadnotice', true, [
            'vm' => new DownloadnoticePageViewModel(
                torrentid: $torrentid,
                type: $type,
                title: $title,
                note: $note,
                noticenexttime: $noticenexttime,
                showrationotice: $showrationotice,
                showclientnotice: $showclientnotice,
                forcecheck: $forcecheck,
                tdattr: $tdattr,
            ),
        ]);
    }

    public function downloadnoticeSubmit(DownloadNoticeRequest $request): Response|RedirectResponse
    {
        if ($this->actor->isGuest()) {
            return redirect('/web/downloadnotice');
        }

        $torrentid = Cast::toInt($request->input('id', 0));
        $type = $request->input('type');
        $hidenotice = $request->input('hidenotice');
        if (! $torrentid || ! in_array($type, ['firsttime', 'client', 'ratio'], true)) {
            return response('error');
        }

        $userId = (int) ($this->actor->id);
        if ($hidenotice && $userId > 0) {
            $update = [];
            if ($type === 'firsttime') {
                $update['showdlnotice'] = 0;
            } elseif ($type === 'client') {
                $update['showclienterror'] = false;
            }
            if (! empty($update)) {
                $this->userRepository->updateFields((int) $userId, $update);
            }
        }

        return redirect('/download?id='.$torrentid.'&letdown=1');
    }
}
