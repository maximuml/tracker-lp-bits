<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\MeiliSearchRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\DTOs\Torrent\TorrentReplacementPayload;
use App\Enums\TorrentApprovalStatus;
use App\Enums\TorrentOperationAction;
use App\Enums\TorrentPosState;
use App\Enums\TorrentPromotion;
use App\Events\TorrentUpdated;
use App\Exceptions\NexusException;
use App\Models\Category;
use App\Models\File;
use App\Models\SearchBox;
use App\Models\StaffMessage;
use App\Models\Torrent;
use App\Policies\TorrentPolicy;
use App\Services\TorrentReplacementService;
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

class TorrentEditRepository extends BaseRepository
{
    public function __construct(
        private UploadRepository $uploadRepository,
        private TorrentPolicy $policy,
        private readonly MeiliSearchRepositoryInterface $meiliSearchRepository,
        private readonly TorrentOperationLogRepository $operationLogRepository,
        private readonly TorrentReplacementService $replacementService,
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

        $id = (int) $request->input('id', 0);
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

        $name = trim((string) $request->input('name', ''));
        $descr = (string) $request->input('descr', '');
        $categoryId = (int) $request->input('type', 0);

        if (empty($name) || empty($descr) || $categoryId <= 0) {
            throw new NexusException(Locale::trans('takeedit.missing_form_data', [], null));
        }

        $category = Category::query()->find($categoryId);
        if (! $category) {
            throw new NexusException(Locale::trans('upload.invalid_category', [], null));
        }

        $oldMode = (int) Category::query()->where('id', $torrentOld->category)->value('mode');
        $newMode = (int) $category->mode;
        if ($oldMode != $newMode && ! $this->policy->move($user)) {
            throw new NexusException(Locale::trans('takeedit.cannot_move_torrent', [], null));
        }

        $siteConfig = SiteConfig::current();
        $maxPrice = $siteConfig->torrent->maxPrice();
        $paidTorrentEnabled = $siteConfig->torrent->paidTorrentEnabled();
        if ($maxPrice > 0 && $paidTorrentEnabled) {
            $price = (int) $request->input('price', 0);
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
        $extraUpdate['media_info'] = (string) $request->input('technical_info', '');
        $updateset['url'] = null;
        $updateset['category'] = $categoryId;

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
                $selSpState = (int) $request->input('sel_spstate');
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
                if (! empty($promotionUntil) && $addedTime !== false && $addedTime <= strtotime((string) $promotionUntil)) {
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
            $posState = $request->input('pos_state');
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

        $updateset['cover'] = $this->uploadRepository->getCover($request);

        $replacementPayload = null;
        $replacementHashChanged = false;
        if ($request->hasFile('file')) {
            $replacementPayload = $this->replacementService->prepare($request, $torrentOld);
            $replacementHashChanged = ! hash_equals((string) ($torrentOld->info_hash ?? ''), $replacementPayload->infoHash);
            $updateset = array_merge($updateset, $replacementPayload->updates);
            if ($replacementHashChanged) {
                $updateset['seeders'] = 0;
                $updateset['leechers'] = 0;
                if ((int) $torrentOld->approval_status !== TorrentApprovalStatus::DENY->value) {
                    $updateset['approval_status'] = $this->uploadRepository->getApprovalStatus($request);
                }
            }
        }

        $replacementFileInstalled = false;
        $originalTorrentContents = null;
        try {
            $torrentNew = DB::transaction(function () use ($id, $updateset, $extraUpdate, $request, $category, $tagIdArr, $replacementPayload, $replacementHashChanged, &$replacementFileInstalled, &$originalTorrentContents) {
                /** @var array<string, mixed> $updateset */
                Torrent::query()->where('id', $id)->update($updateset);
                if ($replacementPayload instanceof TorrentReplacementPayload) {
                    File::query()->where('torrent', $id)->delete();
                    $fileRows = [];
                    foreach ($replacementPayload->fileList as $fileItem) {
                        $fileRows[] = [
                            'torrent' => $id,
                            'filename' => $fileItem[0],
                            'size' => $fileItem[1],
                        ];
                    }
                    if ($fileRows !== []) {
                        File::query()->insert($fileRows);
                    }
                    if ($replacementHashChanged) {
                        DB::table('peers')->where('torrent', $id)->delete();
                    }
                }

                $torrentNew = Torrent::query()->findOrFail($id);
                $torrentNew->extra()->updateOrCreate(['torrent_id' => $id], $extraUpdate);

                $this->uploadRepository->saveCustomFields($request, $category, $id);
                TorrentTags::insert($id, $tagIdArr, (bool) true);

                if ($replacementPayload instanceof TorrentReplacementPayload) {
                    if (is_file($replacementPayload->targetPath)) {
                        $contents = file_get_contents($replacementPayload->targetPath);
                        $originalTorrentContents = $contents === false ? null : $contents;
                    }
                    $this->replacementService->write($replacementPayload);
                    $replacementFileInstalled = true;
                }

                return $torrentNew;
            });
        } catch (\Throwable $e) {
            if ($replacementFileInstalled && $replacementPayload instanceof TorrentReplacementPayload) {
                $this->replacementService->restoreOriginal($replacementPayload->targetPath, $originalTorrentContents);
            }

            throw $e;
        }

        if ($replacementPayload instanceof TorrentReplacementPayload) {
            $this->replacementService->syncPiecesHashCache($id, $replacementPayload->piecesHash, (string) ($torrentOld->pieces_hash ?? ''));
            Cache::clearTorrent((string) ($torrentOld->info_hash ?? ''));
            Cache::clearTorrent($replacementPayload->infoHash);
        }

        $this->writeEditLog($torrentOld, $torrentNew, $user, $replacementPayload instanceof TorrentReplacementPayload);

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
                'comment' => $replacementPayload instanceof TorrentReplacementPayload ? 'Torrent file replaced' : '',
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
     * @param  mixed  $user
     */
    private function writeEditLog(Torrent $torrentOld, Torrent $torrentNew, $user, bool $fileReplaced = false): void
    {
        $name = $torrentNew->name;
        $id = $torrentOld->id;
        $action = $fileReplaced ? 'edited and torrent file replaced' : 'edited';

        if ($user->id == $torrentOld->owner) {
            if ($torrentOld->anonymous == 1) {
                Log::writeWithContext("Torrent $id ($name) was {$action} by Anonymous");
            } else {
                Log::writeWithContext("Torrent $id ($name) was {$action} by {$user->username}");
            }
        } else {
            Log::writeWithContext("Torrent $id ($name) was {$action} by {$user->username}, Mod Edit");
        }
    }
}
