<?php

namespace Tests\Unit\Config;

use App\Services\Config\TemplateException;
use App\Services\Config\TemplateRenderer;
use PHPUnit\Framework\TestCase;

class TemplateRendererTest extends TestCase
{
    public function test_values_if_each_and_raw(): void
    {
        $tpl = "root {{ root }};\n{{#if ws}}\nproxy_set_header Upgrade \$http_upgrade;\n{{else}}\nproxy_set_header Connection \"\";\n{{/if}}\n{{#each names}}# {{ this }}\n{{/each}}{{{ custom }}}\n";
        $out = (new TemplateRenderer())->render($tpl, ['root' => '/var/www/a', 'ws' => true, 'names' => ['a.test', 'b.test'], 'custom' => "gzip on;\n"]);
        $this->assertSame("root /var/www/a;\nproxy_set_header Upgrade \$http_upgrade;\n# a.test\n# b.test\ngzip on;\n", $out);
    }

    public function test_else_branch_and_nginx_syntax_passes_through(): void
    {
        $tpl = "{{#if ws}}\nA\n{{else}}\nB\n{{/if}}\nlocation ~ \\.php\$ { try_files \$uri =404; }\n";
        $this->assertSame("B\nlocation ~ \\.php\$ { try_files \$uri =404; }\n", (new TemplateRenderer())->render($tpl, ['ws' => false]));
    }

    public function test_dangerous_values_are_refused(): void
    {
        foreach (['/var/www; include /etc/shadow', "a\nb", 'a}', '"x"', '$host', 'a b', 'x#y'] as $bad) {
            try {
                (new TemplateRenderer())->render('root {{ root }};', ['root' => $bad]);
                $this->fail('accepted ' . json_encode($bad));
            } catch (TemplateException $e) {
                $this->assertStringContainsString('root', $e->getMessage());
            }
        }
    }

    public function test_missing_value_and_broken_blocks(): void
    {
        $this->expectException(TemplateException::class);
        (new TemplateRenderer())->render('root {{ root }};', []);
    }

    public function test_unclosed_block(): void
    {
        $this->expectException(TemplateException::class);
        (new TemplateRenderer())->render('{{#if a}} x', ['a' => true]);
    }

    public function test_meta_and_body(): void
    {
        $tpl = "# template: php@2\n# type: php\n# fields: root, php\nroot {{ root }};\n";
        $this->assertSame(['template' => 'php@2', 'type' => 'php', 'fields' => 'root, php'], TemplateRenderer::meta($tpl));
        $this->assertSame("root {{ root }};\n", TemplateRenderer::body($tpl));
    }
}
