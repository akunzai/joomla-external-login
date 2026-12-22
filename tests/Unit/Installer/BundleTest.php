<?php

namespace Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;

/**
 * Joomla only finds the installer script next to the manifest, and skips it silently when missing.
 */
class BundleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/externallogin-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/com_demo.xml', '<extension type="component"><scriptfile>script.php</scriptfile></extension>');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testAddsTheInstallerScriptNextToTheManifest(): void
    {
        file_put_contents($this->dir . '/script.php', '<?php');

        [$exitCode, $output] = $this->bundle();

        $this->assertSame(0, $exitCode, $output);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->dir . '/demo.zip'));
        $this->assertNotFalse($zip->locateName('/com_demo.xml'));
        $this->assertNotFalse($zip->locateName('/script.php'));
        $zip->close();
    }

    public function testFailsWhenTheInstallerScriptIsMissing(): void
    {
        [$exitCode, $output] = $this->bundle();

        $this->assertNotSame(0, $exitCode);
        $this->assertStringContainsString('script.php', $output);
    }

    public function testFailsWhenAListedFileIsMissing(): void
    {
        file_put_contents($this->dir . '/com_demo.xml', '<extension type="component"><files><filename>demo.php</filename></files></extension>');

        [$exitCode, $output] = $this->bundle();

        $this->assertNotSame(0, $exitCode);
        $this->assertStringContainsString('demo.php', $output);
    }

    public function testFailsWhenTheManifestIsMissing(): void
    {
        unlink($this->dir . '/com_demo.xml');

        $this->assertNotSame(0, $this->bundle()[0]);
    }

    /**
     * @return array{int, string}
     */
    private function bundle(): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 3) . '/bundle.php', $this->dir . '/com_demo.xml', $this->dir . '/demo.zip'];
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
