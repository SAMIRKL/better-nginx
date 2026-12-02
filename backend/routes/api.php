<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\REST\V1\Dashboard\AuthController;
use App\Http\Controllers\API\REST\V1\Dashboard\NginxController;
use App\Http\Controllers\API\REST\V1\Dashboard\PhpController;
use App\Http\Controllers\API\REST\V1\Dashboard\ServiceController;
use App\Http\Controllers\API\REST\V1\Dashboard\SearchController;
use App\Http\Controllers\API\REST\V1\Dashboard\SystemController;
use App\Http\Controllers\API\REST\V1\Dashboard\DiscoveryController;
use App\Http\Controllers\API\REST\V1\Dashboard\OperationController;
use App\Http\Controllers\API\REST\V1\Dashboard\ConfigurationFileController;
use App\Http\Controllers\API\REST\V1\Dashboard\DeploymentController;
use App\Http\Controllers\API\REST\V1\Dashboard\WebsiteController;
use App\Http\Controllers\API\REST\V1\Dashboard\WebsiteConfigController;
use App\Http\Controllers\API\REST\V1\Dashboard\SecurityController;
use App\Http\Controllers\API\REST\V1\Dashboard\BackupController;
use App\Http\Controllers\API\REST\V1\Dashboard\UpdateController;
use App\Http\Controllers\API\REST\V1\Dashboard\UpstreamController;
use App\Http\Controllers\API\REST\V1\Dashboard\CertificateController;
use App\Http\Controllers\API\REST\V1\Dashboard\DnsProviderController;
use App\Http\Controllers\API\REST\V1\Dashboard\DashboardController;
use App\Http\Controllers\API\REST\V1\Dashboard\MonitoringController;
use App\Http\Controllers\API\REST\V1\Dashboard\LogController;
use App\Http\Controllers\API\REST\V1\Dashboard\NotificationController;

Route::prefix('/v1')->group(function () {

    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::put('/auth/password', [AuthController::class, 'updatePassword']);

        Route::get('/system/health', [SystemController::class, 'health']);
        Route::get('/system/info', [SystemController::class, 'info']);
        Route::get('/system/ports', [SystemController::class, 'ports']);

        Route::get('/search', [SearchController::class, 'index']);

        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/monitoring/series', [MonitoringController::class, 'series']);
        Route::get('/monitoring/status', [MonitoringController::class, 'status']);
        Route::put('/monitoring/settings', [MonitoringController::class, 'updateSettings']);
        Route::post('/monitoring/status-endpoint', [MonitoringController::class, 'enableStatusEndpoint'])->middleware('throttle:system-actions');

        // read only, the live view polls these every few seconds
        Route::get('/logs', [LogController::class, 'index']);
        Route::get('/logs/read', [LogController::class, 'read']);
        Route::get('/logs/download', [LogController::class, 'download']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read', [NotificationController::class, 'markRead']);
        Route::delete('/notifications/read', [NotificationController::class, 'clearRead']);
        Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])->whereNumber('notification');

        Route::get('/operations', [OperationController::class, 'index']);
        Route::get('/operations/{operation}', [OperationController::class, 'show']);

        Route::get('/discovery', [DiscoveryController::class, 'index']);
        Route::get('/discovery/latest', [DiscoveryController::class, 'latest']);
        Route::get('/discovery/servers', [DiscoveryController::class, 'servers']);
        Route::get('/discovery/{discoveryRun}', [DiscoveryController::class, 'show'])->whereNumber('discoveryRun');
        Route::post('/discovery/run', [DiscoveryController::class, 'run'])->middleware('throttle:system-actions');
        Route::post('/discovery/import', [DiscoveryController::class, 'import'])->middleware('throttle:system-actions');

        Route::get('/config/files', [ConfigurationFileController::class, 'index']);
        Route::get('/config/files/{configurationFile}', [ConfigurationFileController::class, 'show']);
        Route::get('/config/files/{configurationFile}/diff', [ConfigurationFileController::class, 'diff']);
        Route::post('/config/files/{configurationFile}/check', [ConfigurationFileController::class, 'checkEdit']);
        Route::get('/config/files/{configurationFile}/history', [ConfigurationFileController::class, 'history']);
        Route::get('/config/files/{configurationFile}/history/{version}', [ConfigurationFileController::class, 'version'])->whereNumber('version');

        Route::get('/config/integration', [ConfigurationFileController::class, 'integration']);
        Route::middleware('throttle:system-actions')->group(function () {
            Route::post('/config/files/{configurationFile}/adopt', [ConfigurationFileController::class, 'adopt']);
            Route::post('/config/files/{configurationFile}/accept', [ConfigurationFileController::class, 'accept']);
            Route::post('/config/files/{configurationFile}/overwrite', [ConfigurationFileController::class, 'overwrite']);
            // with test=1 this writes, tests and restores, so it sits with the actions
            Route::post('/config/files/{configurationFile}/validate', [ConfigurationFileController::class, 'validateEdit']);
            Route::put('/config/files/{configurationFile}', [ConfigurationFileController::class, 'update']);
            Route::post('/config/files/{configurationFile}/restore', [ConfigurationFileController::class, 'restore']);
            Route::delete('/config/files/{configurationFile}', [ConfigurationFileController::class, 'destroy']);
            Route::post('/config/snippets', [ConfigurationFileController::class, 'storeSnippet']);
            Route::post('/config/drift', [ConfigurationFileController::class, 'drift']);
            Route::post('/config/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback']);
        });
        Route::get('/config/deployments', [DeploymentController::class, 'index']);
        Route::get('/config/deployments/{deployment}', [DeploymentController::class, 'show']);

        Route::get('/websites', [WebsiteController::class, 'index']);
        Route::get('/websites/templates', [WebsiteController::class, 'templates']);
        Route::get('/websites/options', [WebsiteController::class, 'options']);
        Route::post('/websites/conflicts', [WebsiteController::class, 'conflicts']);
        Route::post('/websites/preview', [WebsiteController::class, 'preview']);
        Route::get('/websites/{website}', [WebsiteController::class, 'show'])->whereNumber('website');
        Route::get('/websites/{website}/security', [SecurityController::class, 'show'])->whereNumber('website');
        Route::get('/security/audit', [SecurityController::class, 'audit']);
        Route::get('/security/settings', [SecurityController::class, 'settings']);
        Route::get('/updates', [UpdateController::class, 'index']);
        Route::post('/updates/check', [UpdateController::class, 'check']);
        Route::post('/updates/inspect', [UpdateController::class, 'inspect']);
        Route::get('/backups', [BackupController::class, 'index']);
        Route::get('/backups/settings', [BackupController::class, 'settings']);
        Route::get('/backups/{backup}', [BackupController::class, 'show'])->whereNumber('backup');
        Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->whereNumber('backup');
        Route::post('/websites/{website}/preview', [WebsiteController::class, 'previewUpdate'])->whereNumber('website');
        Route::get('/websites/{website}/config', [WebsiteConfigController::class, 'show'])->whereNumber('website');
        Route::post('/websites/{website}/config/preview', [WebsiteConfigController::class, 'preview'])->whereNumber('website');
        Route::middleware('throttle:system-actions')->group(function () {
            Route::post('/websites', [WebsiteController::class, 'store']);
            Route::put('/websites/{website}', [WebsiteController::class, 'update'])->whereNumber('website');
            Route::post('/websites/{website}/config/test', [WebsiteConfigController::class, 'test'])->whereNumber('website');
            Route::put('/websites/{website}/config', [WebsiteConfigController::class, 'update'])->whereNumber('website');
            Route::put('/websites/{website}/security', [SecurityController::class, 'update'])->whereNumber('website');
            Route::put('/security/settings', [SecurityController::class, 'updateSettings']);
            Route::post('/updates/download', [UpdateController::class, 'download']);
            Route::post('/updates/upload', [UpdateController::class, 'upload']);
            Route::delete('/updates/packages/{name}', [UpdateController::class, 'discard']);
            Route::post('/updates/apply', [UpdateController::class, 'apply']);
            Route::post('/updates/rollback', [UpdateController::class, 'rollback']);
            Route::post('/backups', [BackupController::class, 'store']);
            Route::put('/backups/settings', [BackupController::class, 'updateSettings']);
            Route::post('/backups/{backup}/verify', [BackupController::class, 'verify'])->whereNumber('backup');
            Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->whereNumber('backup');
            Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->whereNumber('backup');
            Route::delete('/websites/{website}', [WebsiteController::class, 'destroy'])->whereNumber('website');
            Route::post('/websites/{website}/enable', [WebsiteController::class, 'enable'])->whereNumber('website');
            Route::post('/websites/{website}/disable', [WebsiteController::class, 'disable'])->whereNumber('website');
            Route::post('/websites/{website}/clone', [WebsiteController::class, 'clone'])->whereNumber('website');
        });

        Route::get('/ssl/certificates', [CertificateController::class, 'index']);
        Route::get('/ssl/certificates/{certificate}', [CertificateController::class, 'show'])->whereNumber('certificate');
        Route::get('/ssl/options', [CertificateController::class, 'options']);
        Route::get('/ssl/dns-providers', [DnsProviderController::class, 'index']);
        Route::get('/php', [PhpController::class, 'index']);
        Route::get('/php/pools/{phpPool}', [PhpController::class, 'showPool'])->whereNumber('phpPool');
        Route::get('/php/versions/{phpVersion}/pool-defaults', [PhpController::class, 'defaults'])->whereNumber('phpVersion');
        Route::post('/php/versions/{phpVersion}/pools/preview', [PhpController::class, 'preview'])->whereNumber('phpVersion');
        Route::post('/php/pools/{phpPool}/preview', [PhpController::class, 'previewUpdate'])->whereNumber('phpPool');
        Route::get('/proxy/upstreams', [UpstreamController::class, 'index']);
        Route::get('/proxy/upstreams/{upstream}', [UpstreamController::class, 'show'])->whereNumber('upstream');
        Route::post('/proxy/upstreams/preview', [UpstreamController::class, 'preview']);
        Route::middleware('throttle:system-actions')->group(function () {
            // the precheck makes outgoing http requests, so it is throttled too
            Route::post('/ssl/precheck', [CertificateController::class, 'precheck']);
            Route::post('/ssl/issue', [CertificateController::class, 'issue']);
            Route::post('/ssl/import', [CertificateController::class, 'import']);
            Route::put('/ssl/certificates/{certificate}', [CertificateController::class, 'update'])->whereNumber('certificate');
            Route::post('/ssl/certificates/{certificate}/renew', [CertificateController::class, 'renew'])->whereNumber('certificate');
            Route::post('/ssl/certificates/{certificate}/recheck', [CertificateController::class, 'recheck'])->whereNumber('certificate');
            Route::delete('/ssl/certificates/{certificate}', [CertificateController::class, 'destroy'])->whereNumber('certificate');
            Route::post('/ssl/dns-providers', [DnsProviderController::class, 'store']);
            Route::delete('/ssl/dns-providers/{dnsProvider}', [DnsProviderController::class, 'destroy'])->whereNumber('dnsProvider');
            Route::post('/php/versions/{phpVersion}/pools', [PhpController::class, 'store'])->whereNumber('phpVersion');
            Route::put('/php/pools/{phpPool}', [PhpController::class, 'update'])->whereNumber('phpPool');
            Route::delete('/php/pools/{phpPool}', [PhpController::class, 'destroy'])->whereNumber('phpPool');
            Route::post('/php/versions/{phpVersion}/reload', [PhpController::class, 'reload'])->whereNumber('phpVersion');
            Route::post('/php/refresh', [PhpController::class, 'refresh']);
            Route::post('/proxy/upstreams', [UpstreamController::class, 'store']);
            Route::put('/proxy/upstreams/{upstream}', [UpstreamController::class, 'update'])->whereNumber('upstream');
            Route::delete('/proxy/upstreams/{upstream}', [UpstreamController::class, 'destroy'])->whereNumber('upstream');
        });

        Route::get('/services', [ServiceController::class, 'index']);
        Route::post('/services/{unit}/{action}', [ServiceController::class, 'control'])
            ->where('unit', '[A-Za-z0-9@._-]+')
            ->middleware('throttle:system-actions');
        Route::get('/nginx/status', [NginxController::class, 'status']);
        Route::post('/nginx/test', [NginxController::class, 'test'])->middleware('throttle:system-actions');
        Route::post('/nginx/{action}', [NginxController::class, 'control'])
            ->whereIn('action', ['start', 'stop', 'reload', 'restart'])
            ->middleware('throttle:system-actions');
    });
});
