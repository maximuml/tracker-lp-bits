<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Auth\Permission;
use App\Models\SearchBox;
use App\Models\Torrent;
use App\Models\User;
use App\Support\Cast;
use App\Support\Format;
use App\Support\Time;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Torrent
 */
class TorrentResource extends JsonResource
{
    const NAME = 'torrent';

    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array<int|string, mixed>
     */
    public function toArray($request): array
    {
        $viewer = $request->user();
        $revealOwner = ! $this->anonymous
            || ($viewer instanceof User
                && ((int) $this->owner === (int) $viewer->id || Permission::canViewAnonymous($viewer)));

        $out = [
            'id' => $this->id,
            'name' => $this->name,
            'filename' => $this->filename,
            'hash' => preg_replace_callback('/./s', [$this, 'hex_esc'], (string) $this->info_hash),
            'cover' => $this->cover,
            'category' => $this->category,
            'category_info' => new CategoryResource($this->whenLoaded('basic_category')),
            'size' => $this->size,
            'size_human' => Format::size($this->size),
            'added' => Time::formatDateTime($this->added),
            'added_human' => Time::format($this->added),
            'numfiles' => $this->numfiles ?: 0,
            'leechers' => $this->leechers ?: 0,
            'seeders' => $this->seeders ?: 0,
            'times_completed' => $this->times_completed ?: 0,
            'views' => $this->views ?: 0,
            'hits' => $this->hits ?: 0,
            'comments' => $this->comments ?: 0,
            'pos_state' => $this->pos_state,
            'pos_state_until' => Time::formatDateTime($this->pos_state_until),
            'pos_state_until_human' => Time::format($this->pos_state_until),
            'sp_state' => $this->sp_state,
            'sp_state_real' => $this->sp_state_real,
            'promotion_info' => $this->promotionInfo,
            'hr' => $this->hr ?: 0,
            'anonymous' => $this->anonymous,
            'last_action' => Time::formatDateTime($this->last_action),
            'last_action_human' => Time::format($this->last_action),
            'thank_users_count' => $this->whenCounted('thank_users'),
            'reward_logs_count' => $this->whenCounted('reward_logs'),
            'has_bookmarked' => $this->whenHas('has_bookmarked'),
            'has_thanked' => $this->whenHas('has_thanked'),
            'has_rewarded' => $this->whenHas('has_rewarded'),
            'description' => $this->whenHas('description'),
            'images' => $this->whenHas('images'),
            'download_url' => $this->whenHas('download_url'),
            'active_status' => $this->whenHas('active_status'),
            'user' => $revealOwner ? new UserResource($this->whenLoaded('user')) : null,
            'extra' => new TorrentExtraResource($this->whenLoaded('extra')),
            'tags' => TagResource::collection($this->whenLoaded('tags')),
            'thanks' => ThankResource::collection($this->whenLoaded('thanks')),
            'reward_logs' => RewardResource::collection($this->whenLoaded('reward_logs')),
        ];
        /** @var Torrent $torrent */
        $torrent = $this->resource;
        $subCategories = [];
        foreach (SearchBox::$taxonomies as $field => $info) {
            $relation = "basic_$field";
            if ($torrent->{$field} > 0 && $torrent->relationLoaded($relation)) {
                $subCategories[$field] = [
                    'label' => $torrent->getSubCategoryLabel($field),
                    'value' => $torrent->{$relation} instanceof Model ? Cast::toStr($torrent->{$relation}->getAttribute('name') ?? '') : '',
                ];
            }
        }
        $out['sub_categories'] = empty($subCategories) ? null : $subCategories;

        return $out;

    }

    /**
     * @param  array<int, string>  $matches
     */
    protected function hex_esc(array $matches): string
    {
        return sprintf('%02x', ord($matches[0]));
    }
}
