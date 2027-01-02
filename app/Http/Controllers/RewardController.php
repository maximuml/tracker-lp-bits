<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\RewardIndexRequest;
use App\Http\Requests\RewardRequest;
use App\Http\Resources\RewardResource;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\RewardRepository;
use App\Services\MagicRewardService;
use App\Support\Cast;
use App\Support\Locale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class RewardController extends Controller
{
    private RewardRepository $repository;

    private MagicRewardService $magicRewardService;

    /**
     * @return mixed
     */
    public function __construct(RewardRepository $repository, MagicRewardService $magicRewardService)
    {
        $this->repository = $repository;
        $this->magicRewardService = $magicRewardService;
    }

    /**
     * @return array<string, mixed>
     */
    public function index(RewardIndexRequest $request): array
    {
        Gate::authorize('view', Torrent::query()->findOrFail(Cast::toInt($request->torrent_id)));
        $result = $this->repository->getList($request->validated());
        $resource = RewardResource::collection($result);
        $resource->additional([
            'page_title' => Locale::trans('reward.index.page_title', [], null),
        ]);

        return $this->success($resource);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return array<string, mixed>
     */
    public function store(RewardRequest $request): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new \RuntimeException('unauthenticated');
        }
        Gate::forUser($user)->authorize('view', Torrent::query()->findOrFail(Cast::toInt($request->torrent_id)));
        $reward = $this->magicRewardService->give($user, Cast::toInt($request->torrent_id), Cast::toInt($request->value));
        $resource = new RewardResource($reward);

        return $this->success($resource, __('details.text_reward_sent'));
    }
}
