<?php

namespace Tests\Unit\Modules;

use Joomla\CMS\Factory;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The single-server login layouts must start login without an inline handler, which a strict
 * Content-Security-Policy blocks (#328), and keep the routed URL's query intact.
 */
class SingleServerLayoutTest extends TestCase
{
    private mixed $language = null;

    protected function setUp(): void
    {
        $this->language = Factory::$language;
        // Text::_() only needs a translator; keys come back untranslated.
        Factory::$language = new class () {
            public function _(string $string): string
            {
                return $string;
            }
        };
    }

    protected function tearDown(): void
    {
        Factory::$language = $this->language;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function layouts(): array
    {
        return [
            'site' => ['src/modules/mod_externallogin_site/tmpl/alone.php'],
            'administrator' => ['src/administrator/modules/mod_externallogin_admin/tmpl/alone.php'],
        ];
    }

    #[DataProvider('layouts')]
    public function testRendersALinkWithoutInlineScript(string $layout): void
    {
        $html = $this->render($layout, '/index.php?option=com_externallogin&view=server&server=1');

        $this->assertStringContainsString('href="/index.php?option=com_externallogin&amp;view=server&amp;server=1"', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=|<script/i', $html);
    }

    #[DataProvider('layouts')]
    public function testEscapesTheUrlForTheAttribute(string $layout): void
    {
        $html = $this->render($layout, '/login?x="><script>alert(1)</script>');

        $this->assertStringContainsString('href="/login?x=&quot;&gt;&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    private function render(string $layout, string $url): string
    {
        $servers = [(object) ['id' => 1, 'title' => 'Server', 'url' => $url]];
        $params = new Registry();

        ob_start();
        require dirname(__DIR__, 3) . '/' . $layout;

        return (string) ob_get_clean();
    }
}
