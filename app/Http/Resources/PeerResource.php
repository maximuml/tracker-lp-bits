<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Auth\Permission;
use App\Enums\UserPrivacy;
use App\Models\Peer;
use App\Models\User;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Peer
 */
class PeerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array<int|string, mixed>
     */
    public function toArray($request): array
    {
        /** @var Peer $peer */
        $peer = $this->resource;

        return [
            'id' => $this->id,
            'connectable_text' => $this->connectableText,
            'upload_text' => $peer->getAttribute('upload_text'),
            'download_text' => $peer->getAttribute('download_text'),
            'share_ratio' => $peer->getAttribute('share_ratio'),
            'download_progress' => $peer->getAttribute('download_progress'),
            'connect_time_total' => $peer->getAttribute('connect_time_total'),
            'last_action_human' => $peer->getAttribute('last_action_human'),
            'agent_human' => $peer->getAttribute('agent_human'),
            'user' => $this->revealPeerUser($request) ? new UserResource($this->whenLoaded('user')) : null,

        ];
    }

    /**
     * @param  \Illuminate\Http\Request  $request
     */
    private function revealPeerUser($request): bool
    {
        // whenLoaded keeps the old absent-key semantics for callers that
        // never eager-load the relation — and avoids a lazy-load N+1.
        $peerUser = $this->whenLoaded('user');
        if (! $peerUser instanceof User) {
            return true;
        }
        if ($peerUser->privacy !== UserPrivacy::STRONG) {
            return true;
        }
        $viewer = $request->user();

        return $viewer instanceof User
            && ((int) $peerUser->id === (int) $viewer->id || Permission::canViewAnonymous($viewer));
    }
}
