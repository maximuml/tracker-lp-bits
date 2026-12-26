<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Captcha\CaptchaDriverInterface;
use App\Support\Html\SafeHtml;

final class FakeCaptchaDriver implements CaptchaDriverInterface
{
    public function __construct(private readonly bool $verifyResult = true) {}

    public function isEnabled(): bool
    {
        return true;
    }

    public function render(array $context = []): SafeHtml
    {
        return SafeHtml::fromTrustedHtml('<div class="fake-captcha">captcha</div>');
    }

    public function verify(array $payload, array $context = []): bool
    {
        return $this->verifyResult;
    }
}
