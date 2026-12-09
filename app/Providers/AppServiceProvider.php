<?php

namespace App\Providers;

use App\Services\Ai\AnthropicLanguageModel;
use App\Services\Ai\LanguageModel;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Feeds\Discovery\FeedSearch;
use App\Services\Feeds\Parsing\FeedIoParser;
use App\Services\Feeds\Parsing\FeedParser;
use App\Services\Feeds\Resolvers\BlueskyResolver;
use App\Services\Feeds\Resolvers\MastodonResolver;
use App\Services\Feeds\Resolvers\SourceResolverChain;
use App\Services\Feeds\Resolvers\YouTubeResolver;
use App\Services\Http\DnsHostResolver;
use App\Services\Http\HostResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HostResolver::class, DnsHostResolver::class);
        $this->app->bind(FeedParser::class, FeedIoParser::class);
        $this->app->singleton(LanguageModel::class, AnthropicLanguageModel::class);

        // Order matters: YouTube also uses /@handle paths, which Mastodon would claim.
        $this->app->bind(SourceResolverChain::class, fn ($app) => new SourceResolverChain([
            $app->make(YouTubeResolver::class),
            $app->make(MastodonResolver::class),
            $app->make(BlueskyResolver::class),
        ], $app->make(FeedDiscoverer::class), $app->make(FeedSearch::class)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        if (config('app.trusted_proxies') !== []) {
            TrustProxies::at(config('app.trusted_proxies'));
        }

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
