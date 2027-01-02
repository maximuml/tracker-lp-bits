<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PrepareCommentRequest;
use App\Http\Resources\CommentResource;
use App\Models\Comment;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\CommentRepository;
use App\Services\CommentService;
use App\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CommentController extends Controller
{
    private CommentRepository $repository;

    public function __construct(CommentRepository $repository, private readonly CommentService $commentService)
    {
        $this->repository = $repository;
    }

    /**
     * Display a listing of the resource.
     *
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $request->validate([
            'type' => ['nullable', Rule::in(array_keys(Comment::TYPE_MAPS))],
            'parent_id' => 'nullable|integer',
        ]);
        // Audit5 N13: torrent comments follow the torrent view policy.
        // getList keys on parent_id, not torrent_id — authorize the actual parent.
        if ($request->type === 'torrent' || (! $request->filled('type') && $request->filled('parent_id'))) {
            $parentId = Cast::toInt($request->input('parent_id', $request->input('torrent_id', 0)));
            if ($parentId > 0) {
                $torrent = Torrent::findOrFail($parentId);
                Gate::forUser($request->user())->authorize('view', $torrent);
            }
        }
        $authUser = Auth::user();
        if (! $authUser instanceof User) {
            throw new \RuntimeException('unauthenticated');
        }
        $comments = $this->repository->getList($request, $authUser);
        $resource = CommentResource::collection($comments);

        return $this->success($resource);
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareData(Request $request)
    {
        $allTypes = array_keys(Comment::TYPE_MAPS);
        $data = [
            'type' => $request->type,
            'torrent' => $request->torrent_id,
            'text' => $request->text,
            'ori_text' => $request->text,
            'offer' => $request->offer_id,
            'request' => $request->request_id,
            'anonymous' => $request->boolean('anonymous'),
        ];
        // Audit C1: bare array_filter drops every falsy value — the
        // perfectly valid comment text "0" vanished before insert while
        // the parent counter still incremented. Only null means absent.
        $data = array_filter($data, fn ($value) => $value !== null);
        $dataType = $data['type'] ?? '';
        foreach ($allTypes as $type) {
            if ($dataType == $type && empty($data[$type])) {
                throw new \InvalidArgumentException("require {$type}_id");
            }
        }

        return $data;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return array<string, mixed>
     */
    public function store(PrepareCommentRequest $request): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new \RuntimeException('unauthenticated');
        }
        $data = $this->prepareData($request);
        $type = Cast::toStr($data['type'] ?? null);
        $id = $this->commentService->post($user, $type, Cast::toInt($data[$type] ?? null), Cast::toStr($data['text'] ?? null), (bool) $data['anonymous']);
        $resource = new CommentResource(Comment::query()->findOrFail($id));

        return $this->success($resource);
    }
}
