<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Contracts\Repositories\TorrentAjaxRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Support\Cast;
use App\Support\Format;
use App\Support\Torrent\FileBadge;
use App\ViewModels\ViewFileListRow;
use App\ViewModels\ViewFileListViewModel;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The expandable file list on details.php — replaces the
 * viewfilelist.php AJAX fragment: show()/hide() morph the toggle links
 * and the file table server-side.
 */
final class TorrentFileList extends Component
{
    #[Locked]
    public int $torrentId = 0;

    public bool $open = false;

    private ?TorrentAjaxRepositoryInterface $torrentAjaxRepository = null;

    private ?ActorContext $actor = null;

    public function boot(TorrentAjaxRepositoryInterface $torrentAjaxRepository, ActorContext $actor): void
    {
        $this->torrentAjaxRepository = $torrentAjaxRepository;
        $this->actor = $actor;
    }

    public function mount(int $torrentId): void
    {
        $this->torrentId = $torrentId;
    }

    public function show(): void
    {
        $this->open = true;
    }

    public function hide(): void
    {
        $this->open = false;
    }

    public function render(): View
    {
        $files = $this->open
            ? $this->torrentAjaxRepository()->fileList($this->torrentId)
                ->map(fn ($fileRow): ViewFileListRow => new ViewFileListRow(
                    badge: FileBadge::forFilename(Cast::toStr(((array) $fileRow)['filename'] ?? '')),
                    filename: Cast::toStr(((array) $fileRow)['filename'] ?? ''),
                    size: Format::size(Cast::toFloat(((array) $fileRow)['size'] ?? 0)),
                ))
                ->all()
            : [];

        return view('livewire.torrent-file-list', ['vm' => new ViewFileListViewModel(array_values($files)), 'CURUSER' => $this->actor()->toLegacyArray()]);
    }

    private function torrentAjaxRepository(): TorrentAjaxRepositoryInterface
    {
        return $this->torrentAjaxRepository ?? throw new \LogicException('TorrentFileList used before boot()');
    }

    private function actor(): ActorContext
    {
        return $this->actor ?? throw new \LogicException('TorrentFileList used before boot()');
    }
}
