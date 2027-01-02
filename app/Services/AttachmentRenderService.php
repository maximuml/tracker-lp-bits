<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\AttachmentRepositoryInterface;
use App\Support\AttachmentStorage;
use App\Support\Cast;
use App\Support\Format;
use App\Support\Html\SafeHtml;
use App\Support\Json;
use App\Support\Locale;
use App\Support\Logger;
use App\Support\Time;
use App\Support\Url;
use Illuminate\Support\Facades\Cache;

/**
 * Attachment lookup + HTML emitter drained out of `Support\Attachment`.
 * Backs the legacy `print_attachment()` / `bbcode_attach_to_img()`
 * flows; DB access goes through {@see AttachmentRepositoryInterface}
 * and markup through the components.support.attach-* views.
 */
final class AttachmentRenderService
{
    public function __construct(
        private readonly AttachmentRepositoryInterface $attachmentRepository,
    ) {}

    /**
     * @param  array<string, mixed>  $row  Attachment row from the DB.
     * @param  array<string, string>  $labels  Localised labels:
     *                                         'size', 'downloads'.
     */
    public function render(
        array $row,
        string $dlkey,
        bool $enableImage,
        bool $imageResizer,
        string $url,
        string $sizeText,
        SafeHtml $timeText,
        array $labels,
    ): string {
        /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
        $id = (int) ($row['id'] ?? 0);
        $filename = (string) ($row['filename'] ?? '');

        if (($row['isimage'] ?? 0) == 1 && $enableImage) {
            return $this->renderImage($id, $filename, $url, $imageResizer, $sizeText, $timeText, (string) ($labels['size'] ?? ''));
        }

        return $this->renderFile($row, $id, $dlkey, $filename, $sizeText, $timeText, (string) ($labels['downloads'] ?? ''));
    }

    private function renderImage(
        int $id,
        string $filename,
        string $url,
        bool $imageResizer,
        string $sizeText,
        SafeHtml $timeText,
        string $sizeLabel,
    ): string {
        return trim(view('components.support.attach-img', [
            'id' => $id,
            'filename' => $filename,
            'url' => $url,
            'imageResizer' => $imageResizer,
            'sizeLabel' => $sizeLabel,
            'sizeText' => $sizeText,
            'timeText' => $timeText,
        ])->render());
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function renderFile(
        array $row,
        int $id,
        string $dlkey,
        string $filename,
        string $sizeText,
        SafeHtml $timeText,
        string $downloadsLabel,
    ): string {
        /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
        $icon = $this->iconForFileType((string) ($row['filetype'] ?? ''));
        $downloadCount = number_format((int) ($row['downloads'] ?? 0));
        $href = "/web/getattachment?id=$id&dlkey=$dlkey";

        return trim(view('components.support.attach-file', [
            'iconAlt' => $icon['alt'],
            'iconName' => $icon['icon'],
            'href' => $href,
            'id' => $id,
            'filename' => $filename,
            'downloadsLabel' => $downloadsLabel,
            'downloadCount' => $downloadCount,
            'timeText' => $timeText,
            'sizeText' => $sizeText,
        ])->render());
    }

    /**
     * Fetch an attachment row by dlkey (with one-hour file cache) and
     * return the public URL for its content/thumbnail.
     *
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    public function rowAndUrlByKey(string $dlkey): array
    {
        $row = Cache::get('attachment_'.$dlkey.'_content');

        if (empty($row) && strlen($dlkey) == 32) {
            $row = $this->attachmentRepository->findByDlkey($dlkey);
            Cache::put('attachment_'.$dlkey.'_content', $row, 86400);
        }

        if (empty($row)) {
            return [null, ''];
        }

        /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
        $driver = $row['driver'] ?? 'local';
        if ($driver == 'local') {
            // nginx serves /attachments/ as `internal` (X-Accel-Redirect
            // only) — local images must go through the app.
            $url = Url::rootRelative(self::inlineUrl($row, $dlkey));
        } else {
            $url = AttachmentStorage::driver($driver)->getImageUrl($row['location']);
        }

        Logger::writeWithContext(sprintf('driver: %s, location: %s, url: %s', $driver, $row['location'], $url));

        return [$row, $url];
    }

    /**
     * Full `print_attachment()` flow: lookup by dlkey, build the public
     * URL and render the HTML fragment. Returns a not-found marker when
     * the key is invalid.
     */
    public function renderByKey(string $dlkey, bool $enableImage = true, bool $imageResizer = true): string
    {
        [$row, $url] = $this->rowAndUrlByKey($dlkey);

        if (empty($row)) {
            return trim(view('components.support.attach-notfound', [
                'before' => Locale::trans('attachment.text_key'),
                'dlkey' => $dlkey,
                'after' => Locale::trans('attachment.not_found'),
            ])->render());
        }

        /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
        return $this->render(
            $row,
            $dlkey,
            $enableImage,
            $imageResizer,
            $url,
            Format::size(Cast::toFloat($row['filesize'])),
            Time::formatHtml($row['added']),
            [
                'size' => Locale::trans('attachment.size'),
                'downloads' => Locale::trans('attachment.downloads'),
            ]
        );
    }

    /**
     * Replace `[attach]dlkey[/attach]` tags with `[img]url[/img]` tags.
     *
     * Mirrors `bbcode_attach_to_img()`.
     */
    public function bbcodeToImg(string $text): string
    {
        $pattern = '/\[attach\]([0-9a-zA-z][0-9a-zA-z]*)\[\/attach\]/is';

        return (string) preg_replace_callback($pattern, function ($matches) {
            $dlkey = $matches[1];
            $cached = Cache::get('attachment_'.$dlkey.'_content');
            $row = is_array($cached) ? $cached : ($this->attachmentRepository->findByDlkey($dlkey) ?? []);
            Cache::put('attachment_'.$dlkey.'_content', $row, 86400);

            /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
            if (empty($row) || ($row['isimage'] ?? 0) != 1) {
                Logger::writeWithContext(sprintf('dlkey: %s get attachment %s not exists or not image', $dlkey, Json::encode($row)));

                return $matches[0];
            }

            $driver = $row['driver'] ?? 'local';
            if ($driver === 'local') {
                $url = sprintf('%s%s', Url::schemeAndHost(true), self::inlineUrl($row, $dlkey));
            } else {
                $url = AttachmentStorage::driver($driver)->getImageUrl($row['location']);
            }

            return '[img]'.$url.'[/img]';
        }, $text, 20);
    }

    /**
     * App-served URL for a locally stored attachment image (id + dlkey
     * gate, optional thumbnail variant).
     *
     * @param  array<string, mixed>  $row
     */
    private static function inlineUrl(array $row, string $dlkey): string
    {
        /** @var array{id: int|string, filename: string, isimage: int|string, filetype: string, downloads: int|string, driver: string|null, location: string, filesize: int|string|float, added: string, thumb: int|string, ...} $row */
        $url = sprintf('/web/getattachment?id=%d&dlkey=%s&inline=1', (int) ($row['id'] ?? 0), $dlkey);
        if (($row['thumb'] ?? 0) == 1) {
            $url .= '&thumb=1';
        }

        return $url;
    }

    /**
     * @return array{alt: string, icon: string}
     */
    private function iconForFileType(string $filetype): array
    {
        [$alt, $icon] = match ($filetype) {
            'application/x-bittorrent' => ['torrent', 'torrent'],
            'application/zip',
            'application/rar',
            'application/x-7z-compressed',
            'application/x-gzip' => ['archive', 'archive'],
            'audio/mpeg',
            'audio/ogg' => ['audio', 'audio'],
            'video/x-flv' => ['flv', 'flv'],
            default => ['other', 'common'],
        };

        return ['alt' => $alt, 'icon' => $icon];
    }
}
