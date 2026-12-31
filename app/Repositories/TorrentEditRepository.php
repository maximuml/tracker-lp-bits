<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\TorrentApprovalStatus;
use App\Enums\TorrentOperationAction;
use App\Enums\TorrentPosState;
use App\Enums\TorrentPromotion;
use App\Enums\TorrentType;
use App\Events\TorrentUpdated;
use App\Exceptions\NexusException;
use App\Models\Category;
use App\Models\File;
use App\Models\SearchBox;
use App\Models\StaffMessage;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\TorrentPolicy;
use App\Services\UploadFileService;
use App\Support\Cache;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\Log;
use App\Support\Logger;
use App\Support\Time;
use App\Support\TorrentTags;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Rhilip\Bencode\Bencode;

class TorrentEditRepository extends BaseRepository
{
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function toStr(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function __construct(
        private UploadRepository $uploadRepository,
        private TorrentPolicy $policy,
        private readonly MeiliSearchRepositoryInterface $meiliSearchRepository,
        private readonly TorrentOperationLogRepository $operationLogRepository,
        private readonly UploadFileService $uploadFileService,
        private readonly TorrentRepository $torrentRepository,
        private readonly TorrentDownloadRepository $torrentDownloadRepository,
    ) {}

    /**
     * @throws NexusException
     */
    public function update(Request $request): Torrent
    {
        $user = ActorContext::current()->user;
        if (! $user) {
            throw new NexusException(Locale::trans('takeedit.missing_form_data', [], null));
        }

        $id = self::toInt($request->input('id', 0));
        if ($id <= 0) {
            throw new NexusException(Locale::trans('takeedit.missing_form_data', [], null));
        }

        $torrentOld = Torrent::query()->find($id);
        if (! $torrentOld) {
            throw new NexusException(Locale::trans('takeedit.missing_form_data', [], null));
        }

        if (! $this->policy->update($user, $torrentOld)) {
            throw new NexusException(Locale::trans('takeedit.not_owner', [], null));
        }

        $name = trim(self::toStr($request->input('name', '')));
        $descr = self::toStr($request->input('descr', ''));
        $categoryId = self::toInt($request->input('type', 0));

        if (empty($name) || empty($descr) || $categoryId <= 0) {
            throw new NexusException(Locale::trans('takeedit.missing_form_data', [], null));
        }

        $category = Category::query()->find($categoryId);
        if (! $category) {
            throw new NexusException(Locale::trans('upload.invalid_category', [], null));
        }

        $oldMode = self::toInt(Category::query()->where('id', $torrentOld->category)->value('mode'));
        $newMode = self::toInt($category->mode);
        if ($oldMode != $newMode && ! $this->policy->move($user)) {
            throw new NexusException(Locale::trans('takeedit.cannot_move_torrent', [], null));
        }

        $siteConfig = SiteConfig::current();
        $maxPrice = $siteConfig->torrent->maxPrice();
        $paidTorrentEnabled = $siteConfig->torrent->paidTorrentEnabled();
        if ($maxPrice > 0 && $paidTorrentEnabled) {
            $price = self::toInt($request->input('price', 0));
            if ($price > $maxPrice) {
                throw new NexusException(Locale::trans('upload.price_too_much', [], null));
            }
        }

        /** @var array<string, mixed> $updateset */
        $updateset = [];
        /** @var array<string, mixed> $extraUpdate */
        $extraUpdate = [];

        $updateset['anonymous'] = $request->input('anonymous') ? 1 : 0;
        $updateset['name'] = $name;
        $extraUpdate['descr'] = $descr;
        $extraUpdate['media_info'] = self::toStr($request->input('technical_info', ''));
        $updateset['url'] = null;
        $updateset['category'] = $categoryId;

        // Editing metadata is not an upload and skips the section upload
        // permission — but replacing the .torrent IS an upload in every
        // sense that matters, so the check applies when a file is present.
        $subCategoriesAndTags = $this->uploadRepository->getSubCategoriesAndTags($request, $category, $request->hasFile('file'));
        $subCategories = $subCategoriesAndTags['subCategories'];
        $tagIdArr = $subCategoriesAndTags['tags'];

        foreach (SearchBox::$taxonomies as $field => $info) {
            $updateset[$field] = $subCategories[$field] ?? 0;
        }

        if ($this->policy->manage($user)) {
            $updateset['visible'] = $request->input('visible') ? 1 : 0;
        }

        if ($this->policy->setPromotion($user)) {
            $spState = TorrentPromotion::NORMAL->value;
            if ($request->has('sel_spstate')) {
                $selSpState = self::toInt($request->input('sel_spstate'));
                if (in_array($selSpState, [2, 3, 4, 5, 6, 7])) {
                    $spState = $selSpState;
                }
            }
            $updateset['sp_state'] = $spState;

            $promotionTimeType = 0;
            $promotionUntil = null;
            if ($request->input('promotion_time_type') == 1) {
                $promotionTimeType = 1;
                $promotionUntil = null;
            } elseif ($request->input('promotion_time_type') == 2) {
                $promotionUntil = $request->input('promotionuntil');
                $addedTime = $torrentOld->added instanceof Carbon ? strtotime($torrentOld->added->toDateTimeString()) : 0;
                if (! empty($promotionUntil) && $addedTime !== false && $addedTime <= strtotime(self::toStr($promotionUntil))) {
                    $promotionTimeType = 2;
                } else {
                    $promotionTimeType = 0;
                    $promotionUntil = null;
                }
            }
            $updateset['promotion_time_type'] = $promotionTimeType;
            $updateset['promotion_until'] = $promotionUntil;
        }

        if ($this->policy->setPosState($user) && $request->has('pos_state')) {
            $posState = self::toStr($request->input('pos_state'));
            if (isset(Torrent::$posStates[$posState])) {
                $posStateUntil = $request->input('pos_state_until') ?: null;
                if ($posState == TorrentPosState::NONE->value) {
                    $posStateUntil = null;
                }
                $posStateUntilParsed = $posStateUntil ? Time::tryParse($posStateUntil) : null;
                if ($posStateUntil && ($posStateUntilParsed === null || $posStateUntilParsed->lte(now()))) {
                    $posState = TorrentPosState::NONE->value;
                    $posStateUntil = null;
                }
                $updateset['pos_state'] = $posState;
                $updateset['pos_state_until'] = $posStateUntil;
            }
        }

        if ($this->policy->setHitAndRun($user) && ($request->has("hr.{$category->mode}") || $request->has('hr'))) {
            $updateset['hr'] = $this->uploadRepository->getHitAndRun($request, $category);
        }

        if ($this->policy->setPrice($user) && $paidTorrentEnabled) {
            $updateset['price'] = $this->uploadRepository->getPrice($request);
        }

        // The replacement permission check runs before the cover write:
        // getCover() writes an uploaded file to disk, and a rejected
        // editor must not cause any writes at all.
        $hasReplacementFile = $request->hasFile('file');
        if ($hasReplacementFile && ! $this->policy->manage($user)) {
            throw new NexusException(Locale::trans('takeedit.not_owner', [], null));
        }

        $updateset['cover'] = $this->uploadRepository->getCover($request);

        // Staff-only .torrent replacement: a full re-upload in place —
        // size, file list, type, hashes and the size-based promotion are
        // all recomputed from the new file. The promotion pick block runs
        // before this point, so an explicit sel_spstate in the same edit
        // already sits in $updateset and must win over the size-based
        // default — hence the array_key_exists guard.
        $replacement = null;
        if ($hasReplacementFile) {
            $replacement = $this->prepareReplacement($request, $id);
            $updateset['info_hash'] = $replacement['infoHash'];
            $updateset['pieces_hash'] = $replacement['piecesHash'];
            $updateset['size'] = $replacement['fileListInfo']['totalLength'];
            $updateset['numfiles'] = count($replacement['fileListInfo']['fileList']);
            $updateset['type'] = TorrentType::fromStringSafe($replacement['fileListInfo']['type'])->value;
            $updateset['save_as'] = $replacement['dname'];
            $updateset['filename'] = $replacement['clientName'];
            if (! array_key_exists('sp_state', $updateset)) {
                $updateset['sp_state'] = $this->uploadFileService->getSpState($replacement['fileListInfo']['totalLength']);
            }
        }

        $torrentNew = DB::transaction(function () use ($id, $updateset, $extraUpdate, $request, $category, $tagIdArr, $replacement, $torrentOld) {
            /** @var array<string, mixed> $updateset */
            Torrent::query()->where('id', $id)->update($updateset);
            $torrentNew = Torrent::query()->findOrFail($id);
            $torrentNew->extra()->updateOrCreate(['torrent_id' => $id], $extraUpdate);

            $this->uploadRepository->saveCustomFields($request, $category, $id);
            /** @var array<int, int> $tagIds */
            $tagIds = array_map(fn (mixed $t): int => self::toInt($t), $tagIdArr);
            TorrentTags::insert($id, $tagIds, (bool) true);

            if ($replacement !== null) {
                // A byte-identical re-upload produces the same normalized
                // infohash — nothing about the swarm changed, so touching
                // swarm state here would only destroy the peer baselines
                // traffic accounting depends on. Compare the hash before
                // resetting anything.
                $hashChanged = $replacement['infoHash'] !== (string) $torrentOld->info_hash;

                if ($hashChanged) {
                    // The content is no longer what staff approved — the
                    // approval state is recomputed like a fresh upload.
                    // A denied verdict survives: it is a deliberate staff
                    // decision about the release, not about its bytes.
                    if ((int) $torrentOld->approval_status !== TorrentApprovalStatus::DENY->value) {
                        Torrent::query()->where('id', $id)->update(['approval_status' => $this->uploadRepository->getApprovalStatus($request)]);
                    }
                    DB::table('files')->where('torrent', $id)->delete();
                    File::query()->insert($replacement['fileRows']);

                    // Rows of the old swarm are meaningless the moment the
                    // infohash changes — clients still on it cannot
                    // reannounce against the new hash. The denormalized
                    // counters are zeroed with them: they are incrementally
                    // maintained from peer rows, so keeping them would
                    // inflate every future join. Download history
                    // (snatched) stays: it is per-release accounting, not
                    // swarm state.
                    DB::table('peers')->where('torrent', $id)->delete();
                    Torrent::query()->where('id', $id)->update(['seeders' => 0, 'leechers' => 0]);
                    $this->torrentDownloadRepository->delPiecesHashCache((string) $torrentOld->pieces_hash);
                    $this->torrentDownloadRepository->addPiecesHashCache($id, $replacement['piecesHash']);

                    // Write beside the target and rename after commit: a
                    // plain overwrite inside the transaction would destroy
                    // the old file if a later statement rolls back.
                    $tmpPath = $replacement['finalPath'].'.tmp-'.bin2hex(random_bytes(6));
                    if (Bencode::dump($tmpPath, $replacement['dict']) === false) {
                        throw new NexusException(Locale::trans('upload.save_torrent_file_failed', [], null));
                    }
                    $finalPath = $replacement['finalPath'];
                    $oldHashBinary = (string) $torrentOld->info_hash;
                    $newHashBinary = $replacement['infoHash'];
                    DB::afterCommit(function () use ($tmpPath, $finalPath, $oldHashBinary, $newHashBinary): void {
                        // A failed rename leaves the DB on the new hashes
                        // while the file on disk is still the old torrent —
                        // downloads would serve bytes inconsistent with the
                        // recorded infohash. Cannot throw past the commit;
                        // log at error level for ops to repair.
                        if (! rename($tmpPath, $finalPath)) {
                            Logger::writeWithContext("torrent replacement rename failed: $tmpPath -> $finalPath", 'error', false);
                        }
                        // Announce-side caches: the positive lookup of the
                        // old hash would keep resolving to this release for
                        // up to 350 s and re-admit the retired swarm under
                        // the new identity; the negative marker on the new
                        // hash (set by any earlier announce miss) would
                        // reject the replacement for up to 24 h.
                        Cache::clearTorrent($oldHashBinary);
                        Cache::clearTorrent($newHashBinary);
                    });
                    register_shutdown_function(static function () use ($tmpPath): void {
                        if (is_file($tmpPath)) {
                            @unlink($tmpPath);
                        }
                    });
                }
            }

            return $torrentNew;
        });

        $this->writeEditLog($torrentOld, $torrentNew, $user);

        $torrentUrl = sprintf('/web/details/%s', $torrentOld->id);
        if ($torrentOld->banned == 1 && $torrentOld->owner == $user->id) {
            StaffMessage::query()->insert([
                'sender' => $user->id,
                'subject' => Locale::trans('torrent.owner_update_torrent_subject', ['detail_url' => $torrentUrl, 'torrent_name' => $name], null),
                'msg' => Locale::trans('torrent.owner_update_torrent_msg', ['detail_url' => $torrentUrl, 'torrent_name' => $name], null),
                'added' => now(),
                'permission' => 'torrent-approval',
            ]);
            Cache::clearStaffMessage();
        }

        if ($torrentOld->owner != $user->id) {
            $this->operationLogRepository->add([
                'torrent_id' => $torrentOld->id,
                'uid' => $user->id,
                'action_type' => TorrentOperationAction::EDIT->value,
                'comment' => '',
            ], true);
        }

        event(new TorrentUpdated($torrentNew, $torrentOld));

        try {
            $meiliSearch = $this->meiliSearchRepository;
            $meiliSearch->doImportFromDatabase($torrentOld->id);
        } catch (\Throwable $e) {
            Logger::writeWithContext((string) ('MeiliSearch update on edit failed: '.$e->getMessage()), (string) 'error', (bool) false);
        }

        return $torrentNew;
    }

    /**
     * Decode and validate the replacement .torrent exactly like a fresh
     * upload: same normalization, same v1-only rule, same duplicate-hash
     * rejection (excluding this torrent itself, so re-uploading the
     * identical file is a harmless no-op rather than a fake conflict).
     *
     * @return array{dict: array<int|string, mixed>, dname: string, infoHash: string, piecesHash: string, fileListInfo: array{type: string, totalLength: int, fileList: list<array{0: string, 1: int}>}, fileRows: list<array<string, mixed>>, finalPath: string, clientName: string}
     */
    private function prepareReplacement(Request $request, int $torrentId): array
    {
        $torrentFile = $this->uploadFileService->getTorrentFile($request);
        $parsed = $this->uploadFileService->parseAndNormalizeTorrent($torrentFile);

        $existingId = $this->torrentRepository->findIdByInfoHash($parsed['infoHash']);
        if ($existingId !== null && $existingId !== $torrentId) {
            throw new NexusException(Locale::trans('upload.torrent_existed', ['id' => $existingId], null));
        }

        $fileListInfo = $this->uploadFileService->getFileListInfo($parsed['info'], $parsed['dname']);
        $fileRows = [];
        foreach ($fileListInfo['fileList'] as $fileItem) {
            $fileRows[] = [
                'torrent' => $torrentId,
                'filename' => $fileItem[0],
                'size' => $fileItem[1],
            ];
        }

        $torrentSavePath = $this->uploadFileService->getTorrentSavePath();

        return [
            'dict' => $parsed['dict'],
            'dname' => $parsed['dname'],
            'infoHash' => $parsed['infoHash'],
            'piecesHash' => sha1((string) $parsed['pieces']),
            'fileListInfo' => $fileListInfo,
            'fileRows' => $fileRows,
            'finalPath' => $torrentSavePath.'/'.$torrentId.'.torrent',
            'clientName' => (string) $torrentFile->getClientOriginalName(),
        ];
    }

    private function writeEditLog(Torrent $torrentOld, Torrent $torrentNew, User $user): void
    {
        $name = $torrentNew->name;
        $id = $torrentOld->id;

        if ($user->id == $torrentOld->owner) {
            if ($torrentOld->anonymous == 1) {
                Log::writeWithContext("Torrent $id ($name) was edited by Anonymous");
            } else {
                Log::writeWithContext("Torrent $id ($name) was edited by {$user->username}");
            }
        } else {
            Log::writeWithContext("Torrent $id ($name) was edited by {$user->username}, Mod Edit");
        }
    }
}
