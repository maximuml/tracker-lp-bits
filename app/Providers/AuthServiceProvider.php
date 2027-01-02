<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\NexusWebGuard;
use App\Auth\NexusWebUserProvider;
use App\Contracts\Repositories\AuthRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\UserClass;
use App\Models\AgentAllow;
use App\Models\AgentDeny;
use App\Models\AudioCodec;
use App\Models\Category;
use App\Models\Codec;
use App\Models\HitAndRun;
use App\Models\Icon;
use App\Models\IpLog;
use App\Models\Media;
use App\Models\Message;
use App\Models\Post;
use App\Models\Processing;
use App\Models\SearchBox;
use App\Models\SecondIcon;
use App\Models\Setting;
use App\Models\Source;
use App\Models\Standard;
use App\Models\Tag;
use App\Models\Topic;
use App\Models\Torrent;
use App\Models\TorrentCustomField;
use App\Models\TorrentState;
use App\Models\User;
use App\Policies\AgentAllowPolicy;
use App\Policies\AgentDenyPolicy;
use App\Policies\CodecPolicy;
use App\Policies\HitAndRunPolicy;
use App\Policies\IpLogPolicy;
use App\Policies\MessagePolicy;
use App\Policies\PostPolicy;
use App\Policies\SettingPolicy;
use App\Policies\TagPolicy;
use App\Policies\TopicPolicy;
use App\Policies\TorrentPolicy;
use App\Policies\TorrentStatePolicy;
use App\Policies\UserPolicy;
use App\Repositories\AnnounceUserRepository;
use App\Services\WebAuthService;
use App\Support\AuthCookie;
use App\Support\Cast;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        SearchBox::class => CodecPolicy::class,
        Category::class => CodecPolicy::class,
        Icon::class => CodecPolicy::class,
        SecondIcon::class => CodecPolicy::class,
        TorrentCustomField::class => CodecPolicy::class,

        Codec::class => CodecPolicy::class,
        AudioCodec::class => CodecPolicy::class,
        Source::class => CodecPolicy::class,
        Media::class => CodecPolicy::class,
        Standard::class => CodecPolicy::class,        Processing::class => CodecPolicy::class,

        Torrent::class => TorrentPolicy::class,

        Topic::class => TopicPolicy::class,
        Post::class => PostPolicy::class,
        Message::class => MessagePolicy::class,

        AgentAllow::class => AgentAllowPolicy::class,
        AgentDeny::class => AgentDenyPolicy::class,
        HitAndRun::class => HitAndRunPolicy::class,
        IpLog::class => IpLogPolicy::class,
        Setting::class => SettingPolicy::class,
        Tag::class => TagPolicy::class,
        TorrentState::class => TorrentStatePolicy::class,
        User::class => UserPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        // some plugin use this guard
        Auth::viaRequest('nexus-cookie', function (Request $request) {
            /** @var array<string, mixed> $cookies */
            $cookies = $request->cookies->all();

            return AuthCookie::userFromCookie($cookies, (bool) false);
        });

        Auth::extend('nexus-web', function (Application $app, $name, array $config) {
            // 返回 Illuminate\Contracts\Auth\Guard 的实例 ...
            /** @var Request $request */
            $request = $app['request'];
            $guard = new NexusWebGuard($request, new NexusWebUserProvider($app->make(AuthRepositoryInterface::class), $app->make(UserRepositoryInterface::class)), $app->make(WebAuthService::class), $app->make(CurrentUser::class), $app->make(UserRepositoryInterface::class));
            // Built-in drivers get request rebinding from AuthManager;
            // custom guards must register it themselves or they keep
            // reading cookies from a stale request.
            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });

        Auth::viaRequest('passkey', function (Request $request) {
            $passkey = Cast::toStr($request->passkey ?? '');
            if (strlen($passkey) != 32) {
                return null;
            }

            return $this->app->make(AnnounceUserRepository::class)->findByPasskey($passkey);
        });

        Gate::before(function ($user, $ability, array $arguments) {
            if (! $user instanceof User || ! self::isAdminPanelContext()) {
                return null;
            }

            $model = $arguments[0] ?? null;
            $modelClass = is_object($model) ? $model::class : (is_string($model) ? $model : null);
            if ($modelClass === null || ! is_subclass_of($modelClass, Model::class)) {
                return null;
            }

            if (Gate::getPolicyFor($modelClass) !== null) {
                return null;
            }

            if ((int) $user->class >= UserClass::ADMINISTRATOR->value) {
                return null;
            }

            return false;
        });
    }

    private static function isAdminPanelContext(): bool
    {
        $request = request();
        $routeName = $request->route()?->getName();
        if (is_string($routeName) && str_starts_with($routeName, 'filament.admin.')) {
            return true;
        }

        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = json_decode(Cast::toStr(is_array($component) ? ($component['snapshot'] ?? '') : ''), true);
            $name = is_array($snapshot) && is_array($snapshot['memo'] ?? null) ? ($snapshot['memo']['name'] ?? null) : null;
            if (is_string($name) && str_starts_with($name, 'App\\Filament\\')) {
                return true;
            }
        }

        return false;
    }
}
