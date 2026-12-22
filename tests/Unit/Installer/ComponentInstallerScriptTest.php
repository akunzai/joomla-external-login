<?php

namespace Tests\Unit\Installer;

use Joomla\CMS\Installer\Adapter\ComponentAdapter;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerScriptInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Releases before 3.2.2 installed the component manifest as externallogin.xml, which Joomla's
 * namespace map prefers over com_externallogin.xml.
 */
class ComponentInstallerScriptTest extends TestCase
{
    private const LEGACY = '<extension type="component"><version>3.1.2.2</version></extension>';
    private const NAMESPACED = '<extension type="component"><namespace path="src">Joomla\Component\Externallogin</namespace></extension>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/externallogin-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{string, array<string, string>, bool}>
     */
    public static function manifests(): array
    {
        $current = ['com_externallogin.xml' => self::NAMESPACED];

        return [
            'legacy manifest is removed' => ['update', $current + ['externallogin.xml' => self::LEGACY], false],
            'unreadable manifest is removed' => ['update', $current + ['externallogin.xml' => '<extension'], false],
            'namespaced manifest is kept' => ['update', $current + ['externallogin.xml' => self::NAMESPACED], true],
            'only manifest is kept' => ['update', ['externallogin.xml' => self::LEGACY], true],
            'uninstall leaves files alone' => ['uninstall', $current + ['externallogin.xml' => self::LEGACY], true],
            'nothing to remove' => ['update', $current, false],
        ];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('manifests')]
    public function testPostflight(string $type, array $files, bool $legacyRemains): void
    {
        foreach ($files as $name => $content) {
            file_put_contents($this->dir . '/' . $name, $content);
        }

        $installer = $this->createStub(Installer::class);
        $installer->method('getPath')->willReturn($this->dir);
        $adapter = $this->createStub(ComponentAdapter::class);
        $adapter->method('getParent')->willReturn($installer);

        $script = require dirname(__DIR__, 3) . '/src/script.php';

        $this->assertInstanceOf(InstallerScriptInterface::class, $script);
        $this->assertTrue($script->postflight($type, $adapter));
        $this->assertSame($legacyRemains, is_file($this->dir . '/externallogin.xml'));
        $this->assertSame(isset($files['com_externallogin.xml']), is_file($this->dir . '/com_externallogin.xml'));
    }
}
