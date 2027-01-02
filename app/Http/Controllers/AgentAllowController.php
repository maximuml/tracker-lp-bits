<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AgentAllowCheckRequest;
use App\Http\Requests\AgentAllowIndexRequest;
use App\Http\Requests\AgentAllowRequest;
use App\Http\Resources\AgentAllowResource;
use App\Repositories\AgentAllowRepository;
use App\Support\Cast;

class AgentAllowController extends Controller
{
    private AgentAllowRepository $repository;

    /**
     * @return mixed
     */
    public function __construct(AgentAllowRepository $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Convert the legacy 'yes'/'no' string values for boolean columns
     * into actual booleans before persisting via the repository.
     *
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private function normalizeBooleanFields(array $data): array
    {
        $data['exception'] = ($data['exception'] ?? 'no') === 'yes';
        $data['allowhttps'] = ($data['allowhttps'] ?? 'no') === 'yes';

        return $data;
    }

    /**
     * Display a listing of the resource.
     *
     * @return array<string, mixed>
     */
    public function index(AgentAllowIndexRequest $request): array
    {
        $result = $this->repository->getList($request->validated());
        $resource = AgentAllowResource::collection($result);

        return $this->success($resource);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return array<string, mixed>
     */
    public function store(AgentAllowRequest $request): array
    {
        $data = $this->normalizeBooleanFields($request->validated());
        $result = $this->repository->store($data);
        $resource = new AgentAllowResource($result);

        return $this->success($resource);
    }

    /**
     * Display the specified resource.
     *
     * @param  mixed  $id
     * @return array<string, mixed>
     */
    public function show($id): array
    {
        $result = $this->repository->getDetail(Cast::toInt($id));
        $resource = new AgentAllowResource($result);

        return $this->success($resource);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  mixed  $id
     * @return array<string, mixed>
     */
    public function update(AgentAllowRequest $request, $id): array
    {
        $data = $this->normalizeBooleanFields($request->validated());
        $result = $this->repository->update($data, Cast::toInt($id));
        $resource = new AgentAllowResource($result);

        return $this->success($resource);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  mixed  $id
     * @return array<string, mixed>
     */
    public function destroy($id): array
    {
        $result = $this->repository->delete(Cast::toInt($id));

        return $this->success($result);
    }

    /** @return  array<string, mixed> */
    public function all(): array
    {
        $result = $this->repository->listLatest();
        $resource = AgentAllowResource::collection($result);

        return $this->success($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function check(AgentAllowCheckRequest $request): array
    {
        $result = $this->repository->checkClient($request->peer_id, $request->agent, true);

        return $this->success($result->toArray(), sprintf('Congratulations! the client is allowed by ID: %s', $result->id));
    }
}
