<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\Repositories\AttachmentRepositoryInterface;
use App\DTOs\Auth\ActorContext;
use App\Enums\UserFontsize;
use App\Enums\UserTheme;
use App\Http\Requests\AttachmentUploadRequest;
use App\Services\AttachmentMutationService;
use App\Support\Attachment\AttachmentService;
use App\Support\Cache\NexusCache;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\Style;
use App\ViewModels\AttachmentPageViewModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends BasePageController
{
    public function __construct(
        private readonly AttachmentRepositoryInterface $attachmentRepository,
        private readonly ActorContext $actor,
        private readonly ?NexusCache $cache,
    ) {}

    public function attachment(Request $request): Response
    {
        $currentUser = $this->actor->toLegacyArray();
        $Attach = new AttachmentService((int) ($this->actor->id));

        return $this->renderAttachment($request, $currentUser, $Attach);
    }

    public function attachmentUpload(AttachmentUploadRequest $request, AttachmentMutationService $attachmentMutationService): Response
    {
        $currentUser = $this->actor->toLegacyArray();
        $Attach = new AttachmentService((int) ($this->actor->id));

        $warning = '';
        $script = '';
        $countLeft = null;

        if ($Attach->enable_attachment()) {
            $uploaded = $request->file('file');
            if ($uploaded instanceof UploadedFile) {
                $uploaded = [$uploaded];
            }
            $uploaded = is_array($uploaded) ? $uploaded : [];

            $altsize = Cast::toStr($request->input('altsize', ''));
            $callbackFunc = Cast::toStr($request->input('callback_func', ''));

            $warnings = [];
            foreach ($uploaded as $item) {
                if (! $item instanceof UploadedFile) {
                    continue;
                }
                $file = [
                    'tmp_name' => $item->getPathname(),
                    'size' => $item->getSize(),
                    'type' => $item->getMimeType(),
                    'name' => $item->getClientOriginalName(),
                ];
                $result = $attachmentMutationService->processUpload($currentUser, $Attach, $altsize, $callbackFunc, $file);
                if (($result['warning'] ?? '') !== '') {
                    $warnings[] = (string) $result['warning'];
                }
                $script .= (string) ($result['script'] ?? '');
                $countLeft = isset($result['count_left']) ? (int) $result['count_left'] : $countLeft;
            }
            if ($uploaded === []) {
                $warnings[] = (string) __('attachment.text_nothing_received');
            }
            $warning = implode(' ', $warnings);
        }

        return $this->renderAttachment($request, $currentUser, $Attach, $warning, $script, $countLeft);
    }

    /**
     * @param  array<string, mixed>  $currentUser
     */
    private function renderAttachment(Request $request, array $currentUser, AttachmentService $Attach, string $warning = '', string $script = '', ?int $countLeft = null): Response
    {
        $allowedextsblock = rtrim(implode('/', $Attach->get_allowed_ext()), '/');
        if ($allowedextsblock === '') {
            $allowedextsblock = 'N/A';
        }

        $cspNonce = Cast::toStr($request->attributes->get('csp_nonce', ''));
        if ($script !== '' && $cspNonce !== '') {
            $script = (string) preg_replace('/<script(?![^>]*\snonce=)/i', '<script nonce="'.htmlspecialchars($cspNonce, ENT_QUOTES).'"', $script);
        }

        $content = view('attachment.index', [
            'vm' => new AttachmentPageViewModel(
                theme: UserTheme::fromStringSafe(is_string($this->actor->value('theme', null)) ? Cast::toStr($this->actor->value('theme')) : null)->value,
                fontSize: UserFontsize::fromMixed($this->actor->value('fontsize', null))->stringValue(),
                css_uri: Style::cssUriWithContext(),
                script: SafeHtml::fromTrustedHtml($script),
                enableAttachment: $Attach->enable_attachment(),
                callback_func: Cast::toStr($request->input('callback_func', '')),
                altsize: Cast::toStr($request->input('altsize', '')),
                warning: $warning,
                count_left: $countLeft ?? $Attach->get_count_left(),
                count_limit: (int) $Attach->get_count_limit(),
                size_limit: $Attach->get_size_limit_byte(),
                allowedextsblock: $allowedextsblock,
            ),
        ])->render();

        return response($content, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function getattachment(Request $request): Response|RedirectResponse|StreamedResponse
    {
        $id = Cast::toInt($request->input('id', 0));
        $dlkey = Cast::toStr($request->input('dlkey', ''));

        if ($id <= 0 || $dlkey === '') {
            return response('Invalid id or key.', 400, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $row = $this->attachmentRepository->findByIdAndDlkey($id, $dlkey) ?? [];
        if ($row === []) {
            return response('No attachment found.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        // `inline` serves the file for <img> embedding instead of download —
        // /attachments/ is `internal` in nginx (X-Accel-Redirect only), so
        // stored images must go through the app. Restricted to isimage rows.
        $inline = Cast::toStr($request->input('inline', '')) === '1'
            && Cast::toInt($row['isimage'] ?? null) === 1;
        $thumb = $inline
            && Cast::toStr($request->input('thumb', '')) === '1'
            && Cast::toInt($row['thumb'] ?? null) === 1;

        $location = Cast::toStr($row['location'] ?? null);
        if ($thumb) {
            $location .= '.thumb.jpg';
        }

        // Uploads are written under savedirectory (resolved against
        // ROOT_PATH) — resolve reads the same way; a bare relative path
        // would resolve against the php-fpm CWD (public/) and miss the
        // real location.
        $saveDirectory = SiteConfig::current()->attachment->saveDirectory();
        $saveDirectory = $saveDirectory !== '' ? $saveDirectory : 'attachments';
        $basePath = realpath(base_path($saveDirectory));
        $realFile = realpath($basePath === false ? '' : $basePath.DIRECTORY_SEPARATOR.$location);

        // Prefix must include the trailing separator — a bare prefix
        // match would also admit sibling dirs like "attachments_evil/".
        if ($basePath === false
            || $realFile === false
            || ! str_starts_with($realFile, rtrim($basePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
            || ! is_file($realFile)
            || ! is_readable($realFile)) {
            return response('File not found or cannot be read.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $filename = basename(Cast::toStr($row['filename'] ?? null));
        $filename = str_replace(['"', '\\', "\r", "\n"], '', $filename);
        if ($filename === '') {
            $filename = 'attachment';
        }

        $stream = function () use ($realFile) {
            $f = fopen($realFile, 'rb');
            if (! $f) {
                return;
            }

            fpassthru($f);
            fclose($f);
        };

        if ($inline) {
            $contentType = $thumb ? 'image/jpeg' : Cast::toStr($row['filetype'] ?? null);
            if (! str_starts_with($contentType, 'image/')) {
                $contentType = 'image/jpeg';
            }

            return new StreamedResponse($stream, 200, [
                'Content-Type' => $contentType,
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=86400',
            ]);
        }

        $this->attachmentRepository->incrementDownloads($id);

        if ($this->cache !== null) {
            $this->cache->forget('attachment_'.$dlkey.'_content');
        }

        return new StreamedResponse($stream, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            // No X-Accel-Redirect here: the body is streamed by PHP, and a
            // user-controlled location value in the redirect header could
            // point nginx's internal alias outside the attachments dir.
        ]);
    }

    /**
     * Serve generated cover thumbnails (attachments/covers/<xx>/<md5>.jpg).
     * Cover files have no attachments row/dlkey — they are deterministic
     * JPEGs derived from torrent covers — so this route only validates the
     * path stays inside the covers directory.
     */
    public function coverImage(Request $request): Response|StreamedResponse
    {
        $path = ltrim(Cast::toStr($request->query('p', '')), '/');

        if ($path === '' || ! str_starts_with($path, 'covers/') || ! str_ends_with($path, '.jpg')) {
            return response('Invalid path.', 400, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $saveDirectory = SiteConfig::current()->attachment->saveDirectory();
        $basePath = realpath(base_path($saveDirectory !== '' ? $saveDirectory : 'attachments'));
        $coversPath = $basePath === false ? false : realpath($basePath.DIRECTORY_SEPARATOR.'covers');
        $realFile = $coversPath === false ? false : realpath($coversPath.DIRECTORY_SEPARATOR.substr($path, strlen('covers/')));

        if ($coversPath === false
            || $realFile === false
            || ! str_starts_with($realFile, $coversPath.DIRECTORY_SEPARATOR)
            || ! is_file($realFile)
            || ! is_readable($realFile)) {
            return response('File not found or cannot be read.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return new StreamedResponse(function () use ($realFile) {
            $f = fopen($realFile, 'rb');
            if (! $f) {
                return;
            }

            fpassthru($f);
            fclose($f);
        }, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            // 'private': the route is auth-gated — a shared cache must not
            // serve a stored cover to a later, unauthenticated request.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
