<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\Website;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class SearchController
{
    /**
     * Command palette search over websites (name + domains), certificates and config files.
     */
    public function index(Request $request): Response
    {
        $q = trim((string) $request->input('q'));
        if (mb_strlen($q) < 2) {
            return APIResponse::ok([]);
        }
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';

        $websites = Website::with('domains')
            ->where(fn ($w) => $w->where('name', 'like', $like)->orWhereHas('domains', fn ($d) => $d->where('name', 'like', $like)))
            ->limit(8)->get()
            ->map(fn ($w) => ['type' => 'website', 'id' => $w->id, 'label' => $w->name, 'hint' => $w->primary_domain]);

        $certs = Certificate::where('name', 'like', $like)->orWhere('domains', 'like', $like)
            ->limit(5)->get()
            ->map(fn ($c) => ['type' => 'certificate', 'id' => $c->id, 'label' => $c->name, 'hint' => $c->status]);

        $files = ConfigurationFile::where('path', 'like', $like)
            ->limit(8)->get()
            ->map(fn ($f) => ['type' => 'file', 'id' => $f->id, 'label' => $f->path, 'hint' => $f->ownership]);

        return APIResponse::ok([...$websites, ...$certs, ...$files]);
    }
}
