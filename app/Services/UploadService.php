<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Contracts\BonusLedgerServiceInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\BusinessType;
use App\Enums\TorrentType;
use App\Events\TorrentCreated;
use App\Exceptions\NexusException;
use App\Exceptions\TorrentAlreadyExistsException;
use App\Exceptions\UploadValidationException;
use App\Models\Category;
use App\Models\Torrent;
use App\Models\User;
use App\Repositories\MessageRepository;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\CustomField;
use App\Support\Locale;
use App\Support\Log;
use App\Support\Logger;
use App\Support\TorrentTags;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Rhilip\Bencode\Bencode;

class UploadService
{
    public function __construct(
        private UploadMetadataService $metadataService,
        private UploadFileService $fileService,
        private UploadRepositories $repositories,
        private CustomField $customField,
        private MessageRepository $messageRepository,
        private ActorContext $actor,
        private BonusLedgerServiceInterface $ledger,
    ) {}

    /**
     * @return Torrent
     *
     * @throws NexusException
     */
    public function upload(Request $request)
    {
        $user = $this->actor->user;
        if (! $user instanceof User) {
            throw new NexusException('Unauthenticated');
        }
        if (empty($request->descr)) {
            throw new UploadValidationException(Locale::trans('upload.blank_description', [], null), 'descr');
        }
        if (empty($request->type)) {
            throw new UploadValidationException(Locale::trans('upload.category_unselected', [], null), 'type');
        }
        $category = $this->repositories->category->findById(Cast::toInt($request->type));
        if (! $category instanceof Category) {
            throw new UploadValidationException(Locale::trans('upload.invalid_category', [], null), 'type');
        }
        $torrentFile = $this->fileService->getTorrentFile($request);
        $parsed = $this->fileService->parseAndNormalizeTorrent($torrentFile);
        $dict = $parsed['dict'];
        $info = $parsed['info'];
        $dname = $parsed['dname'];
        $infoHash = $parsed['infoHash'];
        // The upload form documents the name as optional ("Taken from
        // filename if not specified") — fall back to the torrent's own
        // info.name so an empty field no longer fails the whole upload.
        $name = trim(Cast::toStr($request->name ?? ''));
        if ($name === '') {
            $name = trim((string) $dname);
        }
        if ($name === '') {
            throw new UploadValidationException(Locale::trans('upload.require_name', [], null), 'name');
        }
        $existingId = $this->repositories->torrent->findIdByInfoHash($infoHash);
        if ($existingId !== null) {
            throw new TorrentAlreadyExistsException($existingId);
        }
        $subCategoriesAngTags = $this->metadataService->getSubCategoriesAndTags($request, $category);
        $fileListInfo = $this->fileService->getFileListInfo($info, $dname);
        $posStateInfo = $this->metadataService->getPosStateInfo($request);
        $anonymous = 0;
        $uploaderUsername = $user->username;
        if ($request->uplver == 'yes') {
            if (! Permission::canBeAnonymous()) {
                throw new UploadValidationException(Locale::trans('upload.no_permission_to_be_anonymous', [], null), 'uplver');
            }
            $anonymous = 1;
            $uploaderUsername = 'Anonymous';
        }
        $torrentSavePath = $this->fileService->getTorrentSavePath();
        $nowStr = Carbon::now()->toDateTimeString();
        $torrentInsert = [
            'filename' => $torrentFile->getClientOriginalName(),
            'owner' => $user->id,
            'visible' => 1,
            'anonymous' => $anonymous,
            'name' => $name,
            'size' => $fileListInfo['totalLength'],
            'numfiles' => count($fileListInfo['fileList']),
            'type' => TorrentType::fromStringSafe($fileListInfo['type'])->value,
            'url' => null,
            'category' => $category->id,
            'source' => $subCategoriesAngTags['subCategories']['source'],
            'medium' => $subCategoriesAngTags['subCategories']['medium'],
            'codec' => $subCategoriesAngTags['subCategories']['codec'],
            'audiocodec' => $subCategoriesAngTags['subCategories']['audiocodec'],
            'standard' => $subCategoriesAngTags['subCategories']['standard'],
            'processing' => $subCategoriesAngTags['subCategories']['processing'],
            'save_as' => $dname,
            'sp_state' => $this->fileService->getSpState($fileListInfo['totalLength']),
            'added' => $nowStr,
            'last_action' => $nowStr,
            'info_hash' => $infoHash,
            'cover' => $this->metadataService->getCover($request),
            'pieces_hash' => sha1(Cast::toStr($info['pieces'] ?? null)),
            'cache_stamp' => time(),
            'hr' => $this->metadataService->getHitAndRun($request, $category),
            'pos_state' => $posStateInfo['posState'],
            'pos_state_until' => $posStateInfo['posStateUntil'],
            'approval_status' => $this->metadataService->getApprovalStatus($request),
            'price' => $this->metadataService->getPrice($request),
        ];
        $extraInsert = [
            'descr' => $request->descr ?? '',
            'media_info' => $request->technical_info ?? '',
            'nfo' => $this->fileService->getNfoContent($request),
            'created_at' => $nowStr,
        ];
        $writtenTorrentFile = null;
        try {
            $newTorrent = DB::transaction(function () use ($request, $category, $torrentInsert, $extraInsert, $fileListInfo, $subCategoriesAngTags, $dict, $torrentSavePath, &$writtenTorrentFile) {
                $newTorrent = $this->repositories->torrentUpload->createTorrent($torrentInsert);
                $id = $newTorrent->id;
                $torrentFilePath = "$torrentSavePath/$id.torrent";
                $saveResult = Bencode::dump($torrentFilePath, $dict);
                // The file was written before commit — if it is a partial
                // dump or a later statement rolls the transaction back the
                // row disappears but the file would stay; the catch below
                // removes that orphan.
                $writtenTorrentFile = $torrentFilePath;
                if ($saveResult === false) {
                    Logger::writeWithContext((string) "save torrent failed: {$torrentFilePath}", (string) 'error', (bool) false);
                    throw new UploadValidationException(Locale::trans('upload.save_torrent_file_failed', [], null), 'file');
                }
                $extraInsert['torrent_id'] = $id;
                $this->repositories->torrentUpload->insertExtra($extraInsert);
                $fileInsert = [];
                foreach ($fileListInfo['fileList'] as $fileItem) {
                    $fileInsert[] = [
                        'torrent' => $id,
                        'filename' => $fileItem[0],
                        'size' => $fileItem[1],
                    ];
                }
                $this->repositories->torrentUpload->insertFiles($fileInsert);
                if (! empty($subCategoriesAngTags['tags'])) {
                    /** @var array<int, int> $uploadTagIds */
                    $uploadTagIds = array_map(fn (mixed $t): int => is_numeric($t) ? (int) $t : 0, $subCategoriesAngTags['tags']);
                    TorrentTags::insert($id, $uploadTagIds, (bool) false);
                }
                $this->saveCustomFields($request, $category, $id);
                $this->sendReward($id);

                return $newTorrent;
            });
        } catch (\Throwable $e) {
            if ($writtenTorrentFile !== null && is_file($writtenTorrentFile)) {
                @unlink($writtenTorrentFile);
            }
            // Audit2-15: two concurrent uploads of the same torrent both
            // pass the pre-insert info_hash check; the loser hits the
            // unique index inside the transaction. Translate the constraint
            // violation into the friendly duplicate redirect, not a 500.
            if ($e instanceof QueryException && Cast::toInt($e->errorInfo[1] ?? null) === 1062) {
                $winnerId = $this->repositories->torrent->findIdByInfoHash($infoHash);
                if ($winnerId !== null) {
                    throw new TorrentAlreadyExistsException($winnerId);
                }
            }

            throw $e;
        }
        $id = $newTorrent->id;
        $this->repositories->torrentDownload->addPiecesHashCache($id, $newTorrent->pieces_hash);
        $this->handleOffer($request, $newTorrent, $user);
        Log::writeWithContext("Torrent $id ($newTorrent->name) was uploaded by $uploaderUsername");
        event(new TorrentCreated($newTorrent));

        return $newTorrent;
    }

    /** @param  mixed  $torrentId */
    private function sendReward($torrentId): void
    {
        $torrentId = Cast::toInt($torrentId);
        $user = ActorContext::current()->user;
        if (! $user instanceof User) {
            throw new NexusException('Unauthenticated');
        }
        $delta = SiteConfig::current()->bonus->uploadTorrent();
        if ($delta > 0) {
            $this->ledger->credit((int) $user->id, (float) $delta, BusinessType::UPLOAD_TORRENT, "Upload torrent: $torrentId");
            Logger::writeWithContext((string) "upload torrent: {$torrentId}, success send reward: {$delta}", (string) 'info', (bool) false);
        } else {
            Logger::writeWithContext((string) "upload torrent: {$torrentId}, no reward", (string) 'info', (bool) false);
        }
    }

    public function saveCustomFields(Request $request, Category $category, int $torrentId): void
    {
        if (! $request->has('custom_fields')) {
            return;
        }
        $data = $request->input("custom_fields.{$category->mode}", []);
        if (empty($data)) {
            return;
        }
        /** @var array<int|string, mixed> $data */
        $this->customField->saveFieldValues($category->mode, $torrentId, $data);
    }

    private function handleOffer(Request $request, Torrent $torrent, User $user): void
    {
        $offerId = Cast::toInt($request->offer);
        if ($offerId <= 0) {
            return;
        }
        if (! $this->repositories->torrentUpload->isAllowedOffer($offerId, $user->id)) {
            return;
        }

        $voterIds = $this->repositories->torrentUpload->getOfferVoterIds($offerId, $user->id);
        foreach ($voterIds as $voterId) {
            $locale = Locale::userLocale($voterId);
            $msg = Locale::trans('torrent.msg_offer_you_voted', [], $locale)
                .$torrent->name
                .Locale::trans('torrent.msg_was_uploaded_by', [], $locale)
                .$user->username
                .Locale::trans('torrent.msg_you_can_download', [], $locale)
                .'[url=/web/details/'.$torrent->id.'?hit=1]'
                .Locale::trans('torrent.msg_here', [], $locale)
                .'[/url]';
            $subject = Locale::trans('torrent.msg_offer', [], $locale)
                .$torrent->name
                .Locale::trans('torrent.msg_was_just_uploaded', [], $locale);
            $this->messageRepository->add([
                'sender' => null,
                'subject' => $subject,
                'receiver' => $voterId,
                'added' => now()->toDateTimeString(),
                'msg' => $msg,
            ]);
        }
        $this->repositories->torrentUpload->finalizeOffer($offerId, $user->id);
    }
}
