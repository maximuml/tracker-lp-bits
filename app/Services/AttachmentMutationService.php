<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attachment;
use App\Repositories\AttachmentRepository;
use App\Support\Attachment\AttachmentService;
use App\Support\AttachmentStorage;
use App\Support\Cast;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use App\Support\ImageLimits;
use App\Support\Logger;
use App\Support\Path;

class AttachmentMutationService
{
    // GD allocates ~4-8 bytes/px when decoding; cap dimensions to bound memory.
    private const MAX_IMAGE_PIXELS = ImageLimits::MAX_PIXELS;

    public function __construct(
        private readonly AttachmentRepository $attachmentRepository,
    ) {}

    /**
     * @param  array<string, mixed>  $CURUSER
     * @param  array<string, mixed>|null  $file
     * @return array{warning: string, script: SafeHtml|string, count_left: int}
     */
    public function processUpload(array $CURUSER, AttachmentService $Attach, string $altsize, string $callbackFunc, ?array $file): array
    {
        $warning = '';
        $script = '';
        $count_left = $Attach->get_count_left();
        $size_limit = $Attach->get_size_limit_byte();
        $allowed_exts = $Attach->get_allowed_ext();

        if ($file === null || ! isset($file['tmp_name'], $file['size'], $file['type'], $file['name'])) {
            return ['warning' => (string) __('attachment.text_nothing_received'), 'script' => SafeHtml::fromPlainText(''), 'count_left' => $count_left];
        }

        $config = SiteConfig::current()->attachment;
        $savedirectorytype_attachment = $config->saveDirectoryType('monthdir');
        $savedirectory_attachment = $config->saveDirectory('attachments');
        $thumbnailtype_attachment = $config->thumbnailType('createthumb');
        $thumbwidth_attachment = $config->thumbWidth(200);
        $thumbheight_attachment = $config->thumbHeight(200);
        $thumbquality_attachment = $config->thumbQuality(80);
        $altthumbwidth_attachment = $config->altThumbWidth(100);
        $altthumbheight_attachment = $config->altThumbHeight(100);

        $isimage = false;
        $width = 0;
        $height = 0;
        $it = 0;
        $orig = false;
        $thumb = false;
        $location = '';
        $url = '';
        $hasthumb = false;
        $abandonorig = false;
        $maycreatethumb = false;
        $stop = false;
        $savepath = '';
        $filemd5 = '';
        $filename = '';
        $file_location = '';
        $db_file_location = '';

        /* $file passed as parameter */
        $file['size'] = Cast::toInt($file['size']);
        $file['type'] = Cast::toStr($file['type']);
        $file['name'] = Cast::toStr($file['name']);
        $file['tmp_name'] = Cast::toStr($file['tmp_name']);
        $filesize = (int) $file['size'];
        $filetype = (string) $file['type'];
        $origfilename = (string) $file['name'];
        $ext_l = strrpos($origfilename, '.');
        if ($ext_l === false) {
            $ext = '';
        } else {
            $ext = strtolower(substr($origfilename, $ext_l + 1, strlen($origfilename) - ($ext_l + 1)));
        }
        $banned_ext = [
            'exe', 'com', 'bat', 'msi',
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phtm', 'pht', 'phps',
            'pl', 'py', 'sh', 'cgi', 'cmd', 'scr', 'vbs', 'wsf',
            'html', 'htm', 'xhtml', 'shtml', 'js', 'css',
            'htaccess', 'htpasswd', 'ini', 'json', 'log',
            'jsp', 'asp', 'aspx', 'asa', 'cer', 'xml', 'svg',
        ];
        $img_ext = Attachment::IMG_EXTENSIONS;

        if ($filesize == 0 || $file['name'] == '') { // nothing received
            $warning = (string) __('attachment.text_nothing_received');
        } elseif ($count_left <= 0) { // user cannot upload more files
            $warning = (string) __('attachment.text_file_number_limit_reached');
        } elseif ($filesize > $size_limit || $filesize >= 5242880) { // do not allow file bigger than 5 MB
            $warning = (string) __('attachment.text_file_size_too_big');
        } elseif (! in_array($ext, $allowed_exts) || in_array($ext, $banned_ext)) { // the file extension is banned
            $warning = (string) __('attachment.text_file_extension_not_allowed');
        } elseif (self::isDangerousMimeType($file['tmp_name'])) { // actual file content is a script/executable
            $warning = (string) __('attachment.text_file_extension_not_allowed');
        } else { // everythins is okay
            if (in_array($ext, $img_ext)) {
                $isimage = true;
            } else {
                $isimage = false;
            }
            $width = $height = 0;
            $imagesize = [];
            if ($isimage) {
                $imagesize = getimagesize($file['tmp_name']);
                if ($imagesize === false) {
                    $warning = (string) __('attachment.text_invalid_image_file');

                    return compact('warning', 'script', 'count_left');
                }
                $height = (int) $imagesize[1];
                $width = (int) $imagesize[0];
                if ($width <= 0 || $height <= 0 || $width * $height > self::MAX_IMAGE_PIXELS) {
                    $warning = (string) __('attachment.text_invalid_image_file');

                    return compact('warning', 'script', 'count_left');
                }
            }
            // get driver
            $storageDriver = SiteConfig::current()->imageHosting->driver('local');
            if ($storageDriver == 'local' || ! $isimage) {
                if ($savedirectorytype_attachment == 'onedir') {
                    $savepath = '';
                } elseif ($savedirectorytype_attachment == 'monthdir') {
                    $savepath = date('Ym').'/';
                } elseif ($savedirectorytype_attachment == 'daydir') {
                    $savepath = date('Ymd').'/';
                }
                $filemd5 = md5_file($file['tmp_name']);
                $filename = date('YmdHis').$filemd5;
                $file_location = Path::makeFolder($savedirectory_attachment.'/', $savepath, \ROOT_PATH).$filename;
                Logger::writeWithContext((string) "file_location: {$file_location}", 'info');
                $db_file_location = $savepath.$filename;
                $abandonorig = false;
                $hasthumb = false;
                if ($isimage) { // the uploaded file is a image
                    $maycreatethumb = false;
                    $stop = false;
                    if ($imagesize) {
                        $it = $imagesize[2];
                        if ($it != 1 || ! $Attach->is_gif_ani($file['tmp_name'])) { // if it is an animation GIF, stop creating thumbnail
                            if ($thumbnailtype_attachment != 'no') { // create thumbnail for big image
                                // determine the size of thumbnail
                                if ($altsize == 'yes') {
                                    $targetwidth = $altthumbwidth_attachment;
                                    $targetheight = $altthumbheight_attachment;
                                } else {
                                    $targetwidth = $thumbwidth_attachment;
                                    $targetheight = $thumbheight_attachment;
                                }
                                $hscale = $height / $targetheight;
                                $wscale = $width / $targetwidth;
                                $scale = ($hscale < 1 && $wscale < 1) ? 1 : (($hscale > $wscale) ? $hscale : $wscale);
                                $newwidth = max(1, (int) floor($width / $scale));
                                $newheight = max(1, (int) floor($height / $scale));
                                if ($scale != 1) { // thumbnail is needed
                                    if ($it == 1) {
                                        $orig = @imagecreatefromgif($file['tmp_name']);
                                    } elseif ($it == 2) {
                                        $orig = @imagecreatefromjpeg($file['tmp_name']);
                                    } else {
                                        $orig = @imagecreatefrompng($file['tmp_name']);
                                    }
                                    if ($orig) {
                                        $thumb = imagecreatetruecolor($newwidth, $newheight);
                                        if ($thumb === false) {
                                            $warning = (string) __('attachment.text_invalid_image_file');

                                            return compact('warning', 'script', 'count_left');
                                        }
                                        imagecopyresampled($thumb, $orig, 0, 0, 0, 0, $newwidth, $newheight, $width, $height);
                                        if ($thumbnailtype_attachment == 'createthumb') {
                                            $hasthumb = true;
                                            imagejpeg($thumb, $file_location.'.'.$ext.'.thumb.jpg', $thumbquality_attachment);
                                        } elseif ($thumbnailtype_attachment == 'resizebigimg') {
                                            $ext = 'jpg';
                                            $filetype = 'image/jpeg';
                                            $it = 2;
                                            $height = $newheight;
                                            $width = $newwidth;
                                            $maycreatethumb = true;
                                            $abandonorig = true;
                                        }
                                    }
                                }
                            }
                            if ($maycreatethumb) { // create the thumbnail now for the above resized image.
                                if ($thumb === false) {
                                    $warning = (string) __('attachment.text_invalid_image_file');

                                    return compact('warning', 'script', 'count_left');
                                }
                                imagejpeg($thumb, $file_location.'.'.$ext, $thumbquality_attachment);
                                $filesize = filesize($file_location.'.'.$ext);
                            }
                        }
                    } else {
                        $warning = (string) __('attachment.text_invalid_image_file');
                    }
                }
                if (! $abandonorig) {
                    if (! move_uploaded_file($file['tmp_name'], $file_location.'.'.$ext)) {
                        $warning = (string) __('attachment.text_cannot_move_file');
                    }
                }
                $url = '';
                $location = $db_file_location.'.'.$ext;
            } else {
                try {
                    $driver = AttachmentStorage::driver();
                    $location = $driver->uploadGetLocation($file['tmp_name'], $file['name']);
                    Logger::writeWithContext((string) "location: {$location}", 'info');
                    $url = $driver->getImageUrl($location);
                } catch (\Exception $exception) {
                    Logger::writeWithContext((string) ('upload failed: '.$exception->getMessage().$exception->getTraceAsString()), 'error');
                    $warning = $exception->getMessage();
                }
            }
            if (! $warning) { // insert into database and add code to editor
                $dlkey = bin2hex(random_bytes(16));
                $this->attachmentRepository->insertAttachment([
                    'userid' => $CURUSER['id'],
                    'width' => $width,
                    'added' => date('Y-m-d H:i:s'),
                    'filename' => $origfilename,
                    'filetype' => $filetype,
                    'filesize' => $filesize,
                    'location' => $location,
                    'dlkey' => $dlkey,
                    'isimage' => $isimage ? 1 : 0,
                    'thumb' => $hasthumb ? 1 : 0,
                    'driver' => $storageDriver,
                ]);
                $count_left--;
                $Attach->countsofar++; // keep the shared quota in sync for multi-file batches
                if ($url === '') {
                    // Local driver: nginx serves /attachments/ as `internal`
                    // (X-Accel-Redirect only), so the preview URL must go
                    // through the app — emit the dlkey-gated inline route.
                    $inserted = $this->attachmentRepository->findByDlkey($dlkey);
                    if ($inserted !== null) {
                        $url = sprintf('/web/getattachment?id=%d&dlkey=%s&inline=1', Cast::toInt($inserted['id'] ?? null), $dlkey);
                        if (($inserted['thumb'] ?? 0) == 1) {
                            $url .= '&thumb=1';
                        }
                    }
                }
                $nonce = Cast::toStr(request()->attributes->get('csp_nonce', ''));
                $callback = ! empty($callbackFunc) && preg_match('/^preview_custom_field_image_\d+$/', $callbackFunc)
                    ? (string) $callbackFunc
                    : '';
                $script = view('attachment.callback-script', [
                    'nonce' => $nonce,
                    'callback' => $callback,
                    'dlkey' => $dlkey,
                    'url' => SafeHtml::fromTrustedHtml((string) json_encode($url)),
                ])->render();
            }
        }

        return compact('warning', 'script', 'count_left');
    }

    /**
     * Reject files whose actual content is a script/executable regardless of
     * the allowed extension list configured by an admin.
     */
    private static function isDangerousMimeType(string $tmpName): bool
    {
        if (! file_exists($tmpName)) {
            return false;
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo !== false ? finfo_file($finfo, $tmpName) : false;
        } elseif (function_exists('mime_content_type')) {
            $mime = mime_content_type($tmpName);
        } else {
            $mime = false;
        }

        if ($mime === false) {
            return false;
        }

        $dangerous = [
            'text/x-php', 'application/x-php', 'application/php',
            'text/x-perl', 'text/x-python', 'application/x-python',
            'application/x-sh', 'application/x-shellscript',
            'application/x-msdownload', 'application/x-msdos-program', 'application/x-exe',
            'application/javascript', 'text/javascript', 'application/x-javascript',
            'text/html', 'application/xhtml+xml', 'text/x-asp', 'application/x-asp',
            'application/x-java-archive', 'application/java-archive',
        ];

        foreach ($dangerous as $prefix) {
            if (str_starts_with((string) $mime, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
