<?php

namespace App\Providers;

use App\Services\Agent\AgentClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AgentClient::class, function () {
            return new AgentClient(
                config('betternginx.agent.socket'),
                config('betternginx.agent.key_file'),
                config('betternginx.agent.timeout'),
                $this->app->runningInConsole() ? (int) config('betternginx.agent.restart_grace') : 0,
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 5/min for one username from one ip, 20/min overall per ip.
        // the lockout in AuthController handles slow distributed guessing.
        RateLimiter::for('login', function (Request $request) {
            $username = strtolower((string) $request->input('username'));
            return [
                Limit::perMinute(5)->by('login:' . $request->ip() . '|' . $username),
                Limit::perMinute(20)->by('login-ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(240)->by($request->user()?->id ?: $request->ip());
        });

        // reload/restart/deploy shouldn't be spammable from a stuck button
        RateLimiter::for('system-actions', function (Request $request) {
            return Limit::perMinute(20)->by('sys:' . ($request->user()?->id ?: $request->ip()));
        });
    }
}
