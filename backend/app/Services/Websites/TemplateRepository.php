<?php

namespace App\Services\Websites;

use App\Models\SiteTemplate;
use App\Services\Config\TemplateRenderer;

/**
 * Built-in templates live as files in templates/. Every name@version we ever
 * saw is copied into site_templates, so a site built with laravel@1 keeps
 * rendering with laravel@1 after the file moves on to @2.
 */
class TemplateRepository
{
    protected bool $synced = false;

    public function sync(): void
    {
        if ($this->synced) {
            return;
        }
        $dir = config('betternginx.templates_path');
        foreach (glob(rtrim($dir, '/') . '/*.conf') ?: [] as $file) {
            $content = file_get_contents($file);
            $meta = TemplateRenderer::meta($content);
            if (! preg_match('/^([a-z0-9_-]+)@(\d+)$/', $meta['template'] ?? '', $m)) {
                continue; // not a template file
            }
            SiteTemplate::updateOrCreate(
                ['name' => $m[1], 'version' => (int) $m[2]],
                [
                    'type' => $meta['type'] ?? 'custom',
                    'label' => $meta['label'] ?? $m[1],
                    'description' => $meta['description'] ?? null,
                    'content' => $content,
                    'is_builtin' => true,
                ],
            );
        }
        $this->synced = true;
    }

    /**
     * Latest version of every template, for the wizard.
     */
    public function all(): array
    {
        $this->sync();
        return SiteTemplate::orderBy('name')->orderByDesc('version')->get()
            ->unique('name')
            ->map(fn (SiteTemplate $t) => $this->describe($t))
            ->values()
            ->all();
    }

    public function latest(string $name): ?SiteTemplate
    {
        $this->sync();
        return SiteTemplate::where('name', $name)->orderByDesc('version')->first();
    }

    public function get(string $name, ?int $version = null): ?SiteTemplate
    {
        $this->sync();
        if ($version === null) {
            return $this->latest($name);
        }
        return SiteTemplate::where('name', $name)->where('version', $version)->first();
    }

    public function describe(SiteTemplate $t): array
    {
        $meta = TemplateRenderer::meta($t->content);
        return [
            'name' => $t->name,
            'version' => $t->version,
            'type' => $t->type,
            'label' => $t->label,
            'description' => $t->description,
            // what the wizard needs to ask for: root, php, proxy
            'fields' => array_values(array_filter(array_map('trim', explode(',', $meta['fields'] ?? '')))),
            'websocket' => ($meta['websocket'] ?? 'off') === 'on',
        ];
    }
}
