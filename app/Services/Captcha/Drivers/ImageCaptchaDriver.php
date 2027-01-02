<?php

declare(strict_types=1);

namespace App\Services\Captcha\Drivers;

use App\Repositories\RegImageRepository;
use App\Services\Captcha\CaptchaDriverInterface;
use App\Services\Captcha\Exceptions\CaptchaValidationException;
use App\Support\HeaderBag;
use App\Support\Html\SafeHtml;
use App\Support\Strings;

class ImageCaptchaDriver implements CaptchaDriverInterface
{
    /** @var array<string, mixed> */
    protected array $config;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config, private readonly HeaderBag $headerBag, private readonly RegImageRepository $regImageRepository)
    {
        $this->config = $config;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(array $context = []): SafeHtml
    {
        /** @var array{labels?: array<string, string>, secret?: string, layout?: string} $context */
        $labels = $context['labels'] ?? [];
        $imageLabel = $labels['image'] ?? 'Security Image';
        $codeLabel = $labels['code'] ?? 'Security Code';
        $secret = $context['secret'] ?? '';

        $imagehash = $this->issue();

        return SafeHtml::fromView('components.captcha.image', [
            'grid' => ($context['layout'] ?? '') === 'grid',
            'imageLabel' => $imageLabel,
            'imageUrl' => sprintf('/web/image?action=regimage&imagehash=%s&secret=%s', $imagehash, $secret),
            'codeLabel' => $codeLabel,
            'imagehash' => $imagehash,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    public function verify(array $payload, array $context = []): bool
    {
        /** @var array{imagehash?: string, imagestring?: string} $payload */
        $imagehash = trim((string) ($payload['imagehash'] ?? ''));
        $imagestring = trim((string) ($payload['imagestring'] ?? ''));

        if ($imagehash === '' || $imagestring === '') {
            throw new CaptchaValidationException('Missing captcha parameters.');
        }

        if (! $this->regImageRepository->consumeValid($imagehash, $imagestring)) {
            $this->deleteByHash($imagehash);

            throw new CaptchaValidationException('Invalid captcha response.');
        }

        return true;
    }

    public function issue(): string
    {
        $random = Strings::randomCode(6);
        // Audit5 N10: the identifier must not be derivable from the answer —
        // xxh128 of a 6-char code is brute-forced in seconds, letting a
        // solver precompute every hash/answer pair without ever looking at
        // an image. Random identifier, answer stays server-side only.
        $imagehash = bin2hex(random_bytes(16));
        $dateline = time();
        $this->regImageRepository->insert([
            'imagehash' => $imagehash,
            'dateline' => $dateline,
            'imagestring' => $random,
        ]);

        return $imagehash;
    }

    /**
     * Render the captcha PNG and return its bytes — for controllers that
     * wrap the binary in a Response instead of echoing it.
     */
    public function imageBytes(string $imagehash): string
    {
        ob_start();
        $this->outputImage($imagehash);

        return (string) ob_get_clean();
    }

    public function outputImage(string $imagehash): void
    {
        $imagestring = (string) ($this->regImageRepository->findAnswerByHash($imagehash) ?? '');

        if ($imagestring === '') {
            $this->renderFallback();

            return;
        }

        $characters = implode(' ', str_split($imagestring));

        if (! function_exists('imagecreatefrompng')) {
            $this->renderFallback();

            return;
        }

        $fontwidth = imagefontwidth(5);
        $fontheight = imagefontheight(5);
        $textwidth = $fontwidth * strlen($characters);
        $textheight = $fontheight;

        $randimg = random_int(1, 5);
        $imagePath = ROOT_PATH."public/pic/regimages/reg{$randimg}.png";

        if (! is_file($imagePath)) {
            $this->renderFallback();

            return;
        }

        $im = imagecreatefrompng($imagePath);
        if ($im === false) {
            $this->renderFallback();

            return;
        }
        $imgheight = imagesy($im);
        $imgwidth = imagesx($im);
        $textposh = (int) floor(($imgwidth - $textwidth) / 2);
        $textposv = (int) floor(($imgheight - $textheight) / 2);

        $dots = (int) floor($imgheight * $imgwidth / 35);
        for ($i = 1; $i <= $dots; $i++) {
            $color = imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255));
            if ($color === false) {
                continue;
            }
            imagesetpixel($im, random_int(0, $imgwidth - 1), random_int(0, $imgheight - 1), $color);
        }

        $textcolor = imagecolorallocate($im, 0, 0, 0);
        if ($textcolor === false) {
            $textcolor = 0;
        }
        imagestring($im, 5, $textposh, $textposv, $characters, $textcolor);

        // T-11: Use HeaderBag instead of SAPI header() to avoid
        // cross-request header leakage.
        $this->headerBag->set('Content-Type', 'image/png');
        imagepng($im);
    }

    protected function deleteByHash(string $imagehash): void
    {
        if ($imagehash === '') {
            return;
        }

        $this->regImageRepository->deleteByHash($imagehash);
    }

    protected function renderFallback(): void
    {
        // T-11: Use HeaderBag instead of SAPI http_response_code() to
        // avoid cross-request status code leakage.
        $this->headerBag->setStatusCode(404);
    }
}
