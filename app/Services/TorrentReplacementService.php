<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\TorrentDownloadRepositoryInterface;
use App\Contracts\Repositories\TorrentRepositoryInterface;
use App\DTOs\Torrent\TorrentReplacementPayload;
use App\Enums\TorrentType;
use App\Exceptions\UploadValidationException;
use App\Models\Torrent;
use App\Support\Locale;
use App\Support\Logger;
use Illuminate\Http\Request;
use Rhilip\Bencode\Bencode;

class TorrentReplacementService
{
    public function __construct(
        private readonly UploadFileService $fileService,
        private readonly TorrentRepositoryInterface $torrentRepository,
        private readonly TorrentDownloadRepositoryInterface $torrentDownloadRepository,
    ) {}

    public function prepare(Request $request, Torrent $torrent): TorrentReplacementPayload
    {
        $torrentFile = $this->fileService->getTorrentFile($request);
        $parsedTorrent = $this->fileService->parseTorrentForTracker((string) $torrentFile->getRealPath());
        $dict = $parsedTorrent['dict'];
        $info = $parsedTorrent['info'];
        $dname = $parsedTorrent['name'];
        $pieces = $parsedTorrent['pieces'];

        $infoHash = pack('H*', sha1(Bencode::encode($dict['info'])));
        $duplicateId = $this->torrentRepository->findIdByInfoHash($infoHash);
        if ($duplicateId !== null && $duplicateId !== (int) $torrent->id) {
            throw new UploadValidationException(Locale::trans('upload.torrent_existed', ['id' => $duplicateId], null), 'file');
        }

        $fileListInfo = $this->fileService->getFileListInfo($info, $dname);
        $piecesHash = sha1($pieces);
        $savePath = $this->fileService->getTorrentSavePath();
        $targetPath = $savePath.'/'.$torrent->id.'.torrent';
        $temporaryPath = $savePath.'/.replacement-'.$torrent->id.'-'.bin2hex(random_bytes(8)).'.tmp';

        return new TorrentReplacementPayload(
            dict: $dict,
            fileList: $fileListInfo['fileList'],
            updates: [
                'filename' => $torrentFile->getClientOriginalName(),
                'size' => $fileListInfo['totalLength'],
                'numfiles' => count($fileListInfo['fileList']),
                'type' => TorrentType::fromStringSafe($fileListInfo['type'])->value,
                'save_as' => $dname,
                'info_hash' => $infoHash,
                'pieces_hash' => $piecesHash,
                'cache_stamp' => time(),
            ],
            infoHash: $infoHash,
            piecesHash: $piecesHash,
            targetPath: $targetPath,
            temporaryPath: $temporaryPath,
        );
    }

    public function write(TorrentReplacementPayload $payload): void
    {
        $encoded = Bencode::encode($payload->dict);
        $written = file_put_contents($payload->temporaryPath, $encoded, LOCK_EX);
        if ($written !== strlen($encoded)) {
            @unlink($payload->temporaryPath);
            Logger::writeWithContext((string) "save replacement torrent failed: {$payload->temporaryPath}", (string) 'error', (bool) false);
            throw new UploadValidationException(Locale::trans('upload.save_torrent_file_failed', [], null), 'file');
        }

        if (! rename($payload->temporaryPath, $payload->targetPath)) {
            @unlink($payload->temporaryPath);
            Logger::writeWithContext((string) "replace torrent file failed: {$payload->targetPath}", (string) 'error', (bool) false);
            throw new UploadValidationException(Locale::trans('upload.save_torrent_file_failed', [], null), 'file');
        }
    }

    public function restoreOriginal(string $targetPath, ?string $originalContents): void
    {
        if ($originalContents === null) {
            $restored = ! is_file($targetPath) || unlink($targetPath);
        } else {
            $temporaryPath = $targetPath.'.restore-'.bin2hex(random_bytes(8)).'.tmp';
            $written = file_put_contents($temporaryPath, $originalContents, LOCK_EX);
            $restored = $written === strlen($originalContents) && rename($temporaryPath, $targetPath);
            if (! $restored) {
                @unlink($temporaryPath);
            }
        }

        if (! $restored) {
            Logger::writeWithContext((string) "failed to restore original torrent file: {$targetPath}", (string) 'error', (bool) false);
        }
    }

    public function syncPiecesHashCache(int $torrentId, string $piecesHash, ?string $oldPiecesHash): void
    {
        if ($oldPiecesHash !== null && $oldPiecesHash !== '' && $oldPiecesHash !== $piecesHash) {
            $this->torrentDownloadRepository->delPiecesHashCache($oldPiecesHash);
        }
        $this->torrentDownloadRepository->addPiecesHashCache($torrentId, $piecesHash);
    }
}
