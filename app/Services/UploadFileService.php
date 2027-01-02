<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TorrentPromotion;
use App\Enums\TorrentType;
use App\Exceptions\NexusException;
use App\Exceptions\UploadValidationException;
use App\Support\Config\SiteConfig;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\Path;
use App\Support\Validators;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Rhilip\Bencode\Bencode;
use Rhilip\Bencode\ParseException;

class UploadFileService
{
    public function getTorrentFile(Request $request): UploadedFile
    {
        $file = $request->file('file');
        if (empty($file)) {
            throw new UploadValidationException(Locale::trans('upload.missing_torrent_file', [], null), 'file');
        }
        if (! $file->isValid()) {
            Logger::writeWithContext((string) ('torrent file is invalid: '.$file->getClientOriginalName().' (error: '.$file->getError().')'), (string) 'error', (bool) false);
            throw new UploadValidationException('upload torrent file error', 'file');
        }
        $size = $file->getSize();
        $maxAllowSize = SiteConfig::current()->main->maxTorrentSize();
        if ($size > $maxAllowSize) {
            $msg = sprintf('%s%s%s',
                Locale::trans('upload.torrent_file_too_big', [], null),
                number_format($maxAllowSize),
                Locale::trans('upload.remake_torrent_note', [], null)
            );
            throw new UploadValidationException($msg, 'file');
        }
        if ($size == 0) {
            throw new UploadValidationException('upload.empty_file', 'file');
        }
        $filename = $file->getClientOriginalName();
        if (! Validators::isUploadFilename($filename)) {
            throw new UploadValidationException('upload.invalid_filename', 'file');
        }
        if (! preg_match('/^(.+)\.torrent$/si', $filename, $matches)) {
            throw new UploadValidationException('upload.filename_not_torrent', 'file');
        }

        $mime = $file->getMimeType();
        $allowedMimes = ['application/x-bittorrent', 'application/octet-stream', 'application/x-torrent'];
        if (! in_array($mime, $allowedMimes, true)) {
            throw new UploadValidationException('upload.not_bencoded_file', 'file');
        }

        return $file;
    }

    /**
     * Decode, validate and normalize an uploaded .torrent: enforces v1
     * protocol, private flag and source marker, strips multi-tracker and
     * peer caches. Shared by initial upload and staff replacement — both
     * must produce identically-shaped files on disk.
     *
     * @return array{dict: array<int|string, mixed>, info: array<int|string, mixed>, dname: string, pieces: string, infoHash: string}
     */
    public function parseAndNormalizeTorrent(UploadedFile $torrentFile): array
    {
        try {
            $dict = Bencode::load($torrentFile->getRealPath());
        } catch (ParseException $e) {
            Logger::writeWithContext((string) ('Bencode load error:'.$e->getMessage()), (string) 'error', (bool) false);
            throw new UploadValidationException('upload.not_bencoded_file', 'file');
        }
        /** @var array{info: array<int|string, mixed>, ...} $dict */
        /** @var array<int|string, mixed> $info */
        $info = $this->checkTorrentDict($dict, 'info');
        if (isset($dict['piece layers']) || isset($info['files tree']) || (isset($info['meta version']) && $info['meta version'] == 2)) {
            throw new UploadValidationException('Torrent files created with Bittorrent Protocol v2, or hybrid torrents are not supported.', 'file');
        }
        /** @var int $pieceLength */
        $pieceLength = $this->checkTorrentDict($info, 'piece length', 'integer');
        if ($pieceLength <= 0) {
            throw new UploadValidationException(Locale::trans('upload.invalid_entry_in_dictionary', [], null), 'file');
        }
        /** @var string $dname */
        $dname = $this->checkTorrentDict($info, 'name', 'string');
        /** @var string $pieces */
        $pieces = $this->checkTorrentDict($info, 'pieces', 'string');
        if (strlen($pieces) % 20 != 0) {
            throw new UploadValidationException(Locale::trans('upload.invalid_pieces', [], null), 'file');
        }
        // The piece hashes must cover exactly the content length — a
        // mismatch is a corrupt torrent no client can verify.
        $totalLength = $this->getFileListInfo($info, $dname)['totalLength'];
        $expectedPieces = intdiv((int) $totalLength + $pieceLength - 1, $pieceLength) * 20;
        if (strlen($pieces) !== $expectedPieces) {
            throw new UploadValidationException(Locale::trans('upload.invalid_pieces', [], null), 'file');
        }
        $dict['info']['private'] = 1;
        $siteConfig = SiteConfig::current();
        $dict['info']['source'] = sprintf('[%s] %s', $siteConfig->basic->baseUrl(), $siteConfig->basic->siteName());
        unset($dict['announce-list']);
        unset($dict['nodes']);

        $infoHash = pack('H*', sha1(Bencode::encode($dict['info'])));

        return ['dict' => $dict, 'info' => $dict['info'], 'dname' => $dname, 'pieces' => $pieces, 'infoHash' => $infoHash];
    }

    public function getNfoContent(Request $request): string
    {
        $enableNfo = SiteConfig::current()->main->enableNfo();
        if (! $enableNfo) {
            return '';
        }
        $file = $request->file('nfo');
        if (empty($file)) {
            return '';
        }
        if (! $file->isValid()) {
            throw new UploadValidationException(Locale::trans('upload.nfo_upload_failed', [], null), 'nfo');
        }
        $size = $file->getSize();
        if ($size == 0) {
            throw new UploadValidationException(Locale::trans('upload.zero_byte_nfo', [], null), 'nfo');
        }
        if ($size > 65535) {
            throw new UploadValidationException(Locale::trans('upload.nfo_too_big', [], null), 'nfo');
        }

        return str_replace("\x0d\x0d\x0a", "\x0d\x0a", $file->getContent());
    }

    /**
     * @param  mixed  $dict
     * @param  mixed  $key
     * @param  mixed  $type
     * @return mixed
     */
    public function checkTorrentDict($dict, $key, $type = null)
    {
        /** @var int|string $key */
        /** @var string|null $type */
        if (! is_array($dict)) {
            throw new UploadValidationException(Locale::trans('upload.not_a_dictionary', [], null), 'file');
        }
        if (! isset($dict[$key])) {
            throw new UploadValidationException(Locale::trans('upload.dictionary_is_missing_key', [], null), 'file');
        }
        $value = $dict[$key];
        if ($type !== null) {
            $isFunction = 'is_'.$type;
            if (function_exists($isFunction) && ! $isFunction($value)) {
                throw new UploadValidationException(Locale::trans('upload.invalid_entry_in_dictionary', [], null), 'file');
            }
        }

        return $value;
    }

    /**
     * @param  array<int|string, mixed>  $info
     * @return array{type: string, totalLength: int, fileList: list<array{0: string, 1: int}>}
     *
     * @throws NexusException
     */
    public function getFileListInfo(array $info, string $dname): array
    {
        $filelist = [];
        $totallen = 0;
        if (isset($info['length'])) {
            // Audit5 N31: validate the single-file length like the
            // multi-file branch — negative lengths, strings and arrays
            // used to pass straight through.
            $totallenRaw = $this->checkTorrentDict($info, 'length', 'integer');
            $totallen = is_int($totallenRaw) ? $totallenRaw : 0;
            if ($totallen < 0) {
                throw new NexusException(Locale::trans('upload.invalid_entry_in_dictionary', [], null));
            }
            $filelist[] = [$dname, $totallen];
            $type = TorrentType::SINGLE->stringValue();
        } else {
            /** @var array<int, array<int|string, mixed>> $flist */
            $flist = $this->checkTorrentDict($info, 'files', 'array');

            if (! count($flist)) {
                throw new NexusException(Locale::trans('upload.empty_file', [], null));
            }
            foreach ($flist as $fn) {
                /** @var array<int|string, mixed> $fn */
                $llRaw = $this->checkTorrentDict($fn, 'length', 'integer');
                $ll = is_int($llRaw) ? $llRaw : 0;
                if ($ll < 0) {
                    throw new NexusException(Locale::trans('upload.invalid_entry_in_dictionary', [], null));
                }
                $path_key = isset($fn['path.utf-8']) ? 'path.utf-8' : 'path';
                $ff = $this->checkTorrentDict($fn, $path_key, 'list');

                $totallen += $ll;
                $ffa = [];
                if (! is_array($ff)) {
                    throw new NexusException(Locale::trans('upload.filename_errors', [], null));
                }
                foreach ($ff as $ffe) {
                    if (! is_string($ffe)) {
                        throw new NexusException(Locale::trans('upload.filename_errors', [], null));
                    }
                    $ffa[] = $ffe;
                }

                if (! count($ffa)) {
                    throw new NexusException(Locale::trans('upload.filename_errors', [], null));
                }
                $ffe = implode('/', $ffa);
                $filelist[] = [$ffe, $ll];
            }
            $type = TorrentType::MULTI->stringValue();
        }

        return [
            'type' => $type,
            'totalLength' => $totallen,
            'fileList' => $filelist,
        ];
    }

    public function getTorrentSavePath(): string
    {
        $torrentSavePath = Path::resolve(SiteConfig::current()->main->torrentDir(), \ROOT_PATH);
        if (! is_dir($torrentSavePath)) {
            Logger::writeWithContext((string) sprintf('torrentSavePath: %s not exists', $torrentSavePath), (string) 'error', (bool) false);
            throw new NexusException(Locale::trans('upload.torrent_save_dir_not_exists', [], null));
        }
        if (! is_writable($torrentSavePath)) {
            Logger::writeWithContext((string) sprintf('torrentSavePath: %s not writable', $torrentSavePath), (string) 'error', (bool) false);
            throw new NexusException(Locale::trans('upload.torrent_save_dir_not_writable', [], null));
        }

        return $torrentSavePath;
    }

    /** @param  mixed  $torrentSize */
    public function getSpState($torrentSize): int
    {
        $siteConfig = SiteConfig::current();
        $largeTorrentSize = $siteConfig->torrent->largeSize();
        if ($largeTorrentSize > 0 && $torrentSize > $largeTorrentSize * 1073741824) {
            $largeTorrentSpState = $siteConfig->torrent->largeSpState();
            if (TorrentPromotion::tryFrom((int) $largeTorrentSpState) !== null) {
                Logger::writeWithContext((string) "large torrent, sp state from config: {$largeTorrentSpState}", (string) 'info', (bool) false);

                return $largeTorrentSpState;
            }
            Logger::writeWithContext((string) "invalid large torrent sp state: {$largeTorrentSpState}", (string) 'error', (bool) false);

            return TorrentPromotion::NORMAL->value;
        } else {
            $torrentConfig = SiteConfig::current()->torrent;
            $probabilities = [
                TorrentPromotion::FREE->value => $torrentConfig->randomFreeProbability(),
                TorrentPromotion::TWO_TIMES_UP->value => $torrentConfig->randomTwoTimesUpProbability(),
                TorrentPromotion::FREE_TWO_TIMES_UP->value => $torrentConfig->randomFreeTwoTimesUpProbability(),
                TorrentPromotion::HALF_DOWN->value => $torrentConfig->randomHalfDownProbability(),
                TorrentPromotion::HALF_DOWN_TWO_TIMES_UP->value => $torrentConfig->randomHalfDownTwoTimesUpProbability(),
                TorrentPromotion::ONE_THIRD_DOWN->value => $torrentConfig->randomOneThirdDownProbability(),
            ];
            $sum = array_sum($probabilities);
            if ($sum == 0) {
                Logger::writeWithContext((string) 'no random sp state', (string) 'warning', (bool) false);

                return TorrentPromotion::NORMAL->value;
            }
            $random = random_int(1, $sum);
            $currentProbability = 0;
            foreach ($probabilities as $k => $v) {
                $currentProbability += $v;
                if ($random <= $currentProbability) {
                    Logger::writeWithContext((string) sprintf('random sp state, probabilities: %s, get result: %s by probability: %s', json_encode($probabilities), $k, $v), (string) 'info', (bool) false);

                    return $k;
                }
            }
            throw new \RuntimeException;
        }
    }
}
