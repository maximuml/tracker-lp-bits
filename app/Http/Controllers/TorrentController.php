<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Permission;
use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\Permission\PermissionEnum;
use App\Enums\TorrentOperationAction;
use App\Enums\UserFontsize;
use App\Enums\UserTheme;
use App\Http\Requests\TorrentApprovalRequest;
use App\Http\Requests\TorrentIdRequest;
use App\Http\Requests\TorrentPiecesHashRequest;
use App\Http\Requests\TorrentRequest;
use App\Http\Resources\TorrentResource;
use App\Models\Setting;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\TorrentApprovalRepository;
use App\Repositories\TorrentModerationRepository;
use App\Repositories\UploadRepository;
use App\Support\Cast;
use App\Support\Logger;
use App\ViewModels\Torrent\TorrentApprovalPageViewModel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

class TorrentController extends Controller
{
    private TorrentRepositoryInterface $repository;

    private TorrentDownloadRepositoryInterface $downloadRepository;

    private TorrentModerationRepository $moderationRepository;

    private UploadRepository $uploadRepository;

    public function __construct(private readonly TorrentApprovalRepository $torrentApprovalRepository, TorrentRepositoryInterface $repository, TorrentDownloadRepositoryInterface $downloadRepository, TorrentModerationRepository $moderationRepository, UploadRepository $uploadRepository)
    {
        $this->repository = $repository;
        $this->downloadRepository = $downloadRepository;
        $this->moderationRepository = $moderationRepository;
        $this->uploadRepository = $uploadRepository;
    }

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request, ?string $section = null): array
    {
        Logger::writeWithContext((string) 'controller torrent index entry', (string) 'info', (bool) false);
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new \RuntimeException('unauthenticated');
        }
        $result = $this->repository->getList($request, $user, $section);
        Logger::writeWithContext((string) 'controller torrent index getList', (string) 'info', (bool) false);
        $resource = TorrentResource::collection($result);
        Logger::writeWithContext((string) 'controller torrent index prepare resource', (string) 'info', (bool) false);

        return $this->success($resource);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return array<string, mixed>
     */
    public function store(TorrentRequest $request): array
    {
        $uploadRep = $this->uploadRepository;
        $newTorrent = $uploadRep->upload($request);
        $resource = new JsonResource(['id' => $newTorrent->id]);

        return $this->success($resource);
    }

    /**
     * Display the specified resource.
     *
     * @return array<string, mixed>
     */
    public function show(Request $request, int $id): array
    {
        Logger::writeWithContext((string) 'controller torrent show entry', (string) 'info', (bool) false);
        /**
         * @var User
         */
        $user = Auth::user();
        $torrent = $this->repository->getDetail($id, $user);
        Logger::writeWithContext((string) 'controller torrent show getDetail', (string) 'info', (bool) false);
        $resource = new TorrentResource($torrent);
        $additional = [];
        if ($this->hasExtraField($request, 'bonus_reward_values')) {
            $additional['bonus_reward_values'] = Setting::getBonusRewardOptions();
        }
        $this->appendExtraSettings($request, $additional, []);
        $resource->additional($additional);
        Logger::writeWithContext((string) 'controller torrent show prepare resource', (string) 'info', (bool) false);

        return $this->success($resource);
    }

    /** @return  array<string, mixed> */
    public function searchBox(): array
    {
        $result = $this->repository->getSearchBox();

        return $this->success($result);
    }

    public function approvalPage(TorrentIdRequest $request): View
    {
        Permission::assertCan(PermissionEnum::TORRENT_APPROVAL);
        $torrentId = Cast::toInt($request->torrent_id);
        $torrent = $this->repository->findOrFailById($torrentId, Torrent::$commentFields);
        $denyReasons = $this->torrentApprovalRepository->listDenyReasons();
        $logs = $this->torrentApprovalRepository->paginateApprovalLogs($torrentId, [
            TorrentOperationAction::APPROVAL_NONE->value,
            TorrentOperationAction::APPROVAL_ALLOW->value,
            TorrentOperationAction::APPROVAL_DENY->value,
        ], 20);
        $actor = ActorContext::current();
        $theme = $actor->value('theme');

        return view('torrent/approval', [
            'vm' => new TorrentApprovalPageViewModel(
                torrent: $torrent,
                denyReasons: $denyReasons,
                logs: $logs,
                approvalStatuses: Torrent::listApprovalStatus(true),
                theme: UserTheme::fromStringSafe(is_string($theme) ? $theme : null)->value,
                fontSize: UserFontsize::fromMixed($actor->value('fontsize'))->stringValue(),
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function approval(TorrentApprovalRequest $request): array
    {
        Permission::assertCan(PermissionEnum::TORRENT_APPROVAL);
        $params = $request->validated();
        $this->moderationRepository->approval(Auth::user(), $params);

        return $this->success($params);
    }

    /**
     * @return array<string, mixed>
     */
    public function queryByPiecesHash(TorrentPiecesHashRequest $request): array
    {
        $result = $this->downloadRepository->getPiecesHashCache($request->pieces_hash);

        return $this->success($result ?: (object) []);
    }
}
