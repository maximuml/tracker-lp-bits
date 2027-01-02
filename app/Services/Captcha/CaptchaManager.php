<?php

declare(strict_types=1);

namespace App\Services\Captcha;

use App\Services\Captcha\Exceptions\CaptchaValidationException;
use App\Support\Cast;
use App\Support\Config;
use App\Support\Config\SiteConfig;
use App\Support\Html\SafeHtml;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;

class CaptchaManager
{
    public function __construct(private readonly Container $container) {}

    /** @var array<string, CaptchaDriverInterface> */
    protected array $drivers = [];

    /** @var array<string, mixed>|null */
    protected ?array $config = null;

    public function driver(?string $name = null): CaptchaDriverInterface
    {
        $name = $name ?? $this->getDefaultDriver();

        $driver = $this->getDriverInstance($name);

        if ($name !== 'image' && ! $driver->isEnabled()) {
            return $this->driver('image');
        }

        return $driver;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(array $context = []): SafeHtml
    {
        return $this->driver()->render($context);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    public function verify(array $payload, array $context = []): bool
    {
        try {
            return $this->driver()->verify($payload, $context);
        } catch (CaptchaValidationException $exception) {
            throw $exception;
        }
    }

    public function isEnabled(): bool
    {
        return $this->driver()->isEnabled();
    }

    protected function getDriverInstance(string $name): CaptchaDriverInterface
    {
        if (! isset($this->drivers[$name])) {
            try {
                $this->drivers[$name] = $this->resolveDriver($name);
            } catch (\InvalidArgumentException $exception) {
                if ($name !== 'image') {
                    return $this->getDriverInstance('image');
                }
                throw $exception;
            }
        }

        return $this->drivers[$name];
    }

    protected function resolveDriver(string $name): CaptchaDriverInterface
    {
        $config = $this->getConfigValue("drivers.$name", []);

        if (! is_array($config) || empty($config)) {
            throw new \InvalidArgumentException("Captcha driver [$name] is not defined.");
        }

        /** @var string|null $driverClass */
        $driverClass = Arr::get($config, 'class');

        if (! $driverClass || ! class_exists($driverClass)) {
            throw new \InvalidArgumentException("Captcha driver class for [$name] is invalid.");
        }

        $driver = $this->container->make($driverClass, ['config' => $config]);

        if (! $driver instanceof CaptchaDriverInterface) {
            throw new \InvalidArgumentException("Captcha driver [$name] must implement ".CaptchaDriverInterface::class);
        }

        return $driver;
    }

    protected function getDefaultDriver(): string
    {
        return Cast::toStr($this->getConfigValue('default', 'image'));
    }

    /**
     * @param  mixed  $default
     */
    protected function getConfigValue(string $key, $default = null): mixed
    {
        if ($this->config === null) {
            $config = null;
            if (function_exists('app')) {
                try {
                    $config = config('captcha');
                } catch (\Throwable $exception) {
                    $config = null;
                }
            }

            if (! is_array($config) && function_exists('nexus_config')) {
                $config = Config::get('captcha', []);
            }

            if (! is_array($config)) {
                $path = (defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3).DIRECTORY_SEPARATOR).'config/captcha.php';
                $config = is_file($path) ? require $path : [];
            }

            /** @var array<string, mixed> $configArr */
            $configArr = is_array($config) ? $config : [];
            $this->config = $configArr;

            try {
                $settings = SiteConfig::current()->captcha->toArray();
                if (! empty($settings)) {
                    /** @var array<string, mixed> $merged */
                    $merged = array_replace_recursive($this->config, $settings);
                    $this->config = $merged;
                }
            } catch (\Throwable $exception) {
                // ignore database errors at bootstrap phase
            }
        }

        return Arr::get($this->config, $key, $default);
    }
}
