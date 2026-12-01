<?php

use Illuminate\Support\Facades\Route;

// The SPA is built into public/app. Every non-api path serves its index.html
// and vue-router takes it from there.
// Only whole segments are excluded: /updates is a page, /up is the health check.
Route::get('/{any?}', function () {
    $index = public_path('app/index.html');
    if (! file_exists($index)) {
        return response('Frontend is not built yet. Run `npm run build` in frontend/.', 503);
    }
    return response()->file($index, ['Cache-Control' => 'no-cache']);
})->where('any', '^(?!(api|sanctum|up)(/|$)).*$');
