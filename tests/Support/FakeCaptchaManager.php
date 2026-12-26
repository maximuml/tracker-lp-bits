<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Captcha\CaptchaDriverInterface;
use App\Services\Captcha\CaptchaManager;
use App\Support\Html\SafeHtml;

final class FakeCaptchaManager extends CaptchaManager
{
    private readonly FakeCaptchaDriver $fakeDriver;

    public function __construct(bool $verifyResult = true)
    {
        $this->fakeDriver = new FakeCaptchaDriver($verifyResult);
    }

    public function driver(?string $name = null): CaptchaDriverInterface
    {
        return $this->fakeDriver;
    }

    public function render(array $context = []): SafeHtml
    {
        return $this->fakeDriver->render($context);
    }

    public function verify(array $payload, array $context = []): bool
    {
        return $this->fakeDriver->verify($payload, $context);
    }

    public function isEnabled(): bool
    {
        return true;
    }
}
