<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TorrentUpdated
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public ?Model $model = null;

    public ?Model $modelOld = null;

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct(Model $model, ?Model $modelOld = null)
    {
        $this->model = $model;
        $this->modelOld = $modelOld;
    }
}
