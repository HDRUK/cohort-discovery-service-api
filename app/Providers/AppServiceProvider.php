<?php

namespace App\Providers;

use App\Models\Collection;
use App\Models\CollectionMetadata;
use App\Models\Task;
use App\Models\User;
use App\Observers\CollectionMetadataObserver;
use App\Observers\CollectionObserver;
use App\Observers\TaskObserver;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /**
         * Configure what token scopes are available to request.
         *
         * Contains a few 'demo' scopes to test oauth2, client
         * creation and code requests.
         */
        Passport::tokensCan(User::CLIENT_TOKEN_SCOPES);

        Passport::tokensExpireIn(CarbonInterval::days(config('passport.token_expire')));
        Passport::refreshTokensExpireIn(CarbonInterval::days(config('passport.refresh_expire')));
        Passport::personalAccessTokensExpireIn(CarbonInterval::months(config('passport.access_expire')));

        Collection::observe(CollectionObserver::class);
        CollectionMetadata::observe(CollectionMetadataObserver::class);
        Task::observe(TaskObserver::class);

        RateLimiter::for('polling', function (Request $request) {
            return Limit::perMinute(config('api.rate_limit'))->by($request->ip());
        });

        RateLimiter::for('click-tracking', function (Request $request) {
            return Limit::perMinute(config('api.click_rate_limit'))
                ->by($request->user()?->id ?: $request->ip());
        });
    }
}
