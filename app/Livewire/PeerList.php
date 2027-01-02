<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Contracts\Repositories\TorrentAjaxRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Support\Html\SafeHtml;
use App\ViewModels\Torrent\PeerTableFactory;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The expandable peer list on details.php — replaces the
 * viewpeerlist.php AJAX fragment: show()/hide() morph the seeder/leecher
 * tables server-side. `openOnLoad` mirrors the legacy ?dllist=1 autoload.
 */
final class PeerList extends Component
{
    #[Locked]
    public int $torrentId = 0;

    #[Locked]
    public int $seeders = 0;

    #[Locked]
    public int $leechers = 0;

    public bool $open = false;

    private ?TorrentAjaxRepositoryInterface $torrentAjaxRepository = null;

    private ?PeerTableFactory $peerTableFactory = null;

    private ?ActorContext $actor = null;

    public function boot(
        TorrentAjaxRepositoryInterface $torrentAjaxRepository,
        PeerTableFactory $peerTableFactory,
        ActorContext $actor,
    ): void {
        $this->torrentAjaxRepository = $torrentAjaxRepository;
        $this->peerTableFactory = $peerTableFactory;
        $this->actor = $actor;
    }

    public function mount(int $torrentId, int $seeders = 0, int $leechers = 0, bool $openOnLoad = false): void
    {
        $this->torrentId = $torrentId;
        $this->seeders = $seeders;
        $this->leechers = $leechers;
        $this->open = $openOnLoad;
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
        $data = ['seederTable' => null, 'leecherTable' => null];
        if ($this->open) {
            $curUser = $this->actor()->toLegacyArray();
            $currentUser = $this->actor()->user;
            $peerData = $this->torrentAjaxRepository()->peerList($this->torrentId, $currentUser);
            /** @var array{seeders: array<array<string, mixed>>, leechers: array<array<string, mixed>>, torrent: array<string, mixed>, privacyData: array<int, string>, showLocationColumn: bool, enablelocationTweak: mixed, peerIpInfo: array<int, list<array<string, string>>>, usernameHtmlMap: array<int, SafeHtml>} $peerData */
            $data['seederTable'] = $this->peerTableFactory()->buildTable(
                (string) __('viewpeerlist.text_seeders'), $peerData['seeders'], $peerData['torrent'],
                $peerData['privacyData'], $peerData['showLocationColumn'], $peerData['enablelocationTweak'],
                $peerData['peerIpInfo'], $peerData['usernameHtmlMap'], $curUser
            );
            $data['leecherTable'] = $this->peerTableFactory()->buildTable(
                (string) __('viewpeerlist.text_leechers'), $peerData['leechers'], $peerData['torrent'],
                $peerData['privacyData'], $peerData['showLocationColumn'], $peerData['enablelocationTweak'],
                $peerData['peerIpInfo'], $peerData['usernameHtmlMap'], $curUser
            );
        }

        return view('livewire.peer-list', $data);
    }

    private function torrentAjaxRepository(): TorrentAjaxRepositoryInterface
    {
        return $this->torrentAjaxRepository ?? throw new \LogicException('PeerList used before boot()');
    }

    private function peerTableFactory(): PeerTableFactory
    {
        return $this->peerTableFactory ?? throw new \LogicException('PeerList used before boot()');
    }

    private function actor(): ActorContext
    {
        return $this->actor ?? throw new \LogicException('PeerList used before boot()');
    }
}
