<?php

namespace Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;

/**
 * The plugins cannot load without the component, so removing the package must remove all of them.
 */
class PackageManifestTest extends TestCase
{
    private const SRC = __DIR__ . '/../../../src';

    private \SimpleXMLElement $package;

    protected function setUp(): void
    {
        $package = simplexml_load_file(self::SRC . '/pkg_externallogin.xml');
        $this->assertNotFalse($package);
        $this->package = $package;
    }

    /**
     * On removal Joomla looks up each child by this id and group, and skips it when they differ from
     * what was installed.
     */
    public function testEveryChildMatchesItsInstalledElement(): void
    {
        $this->assertCount(8, $this->package->files->file);

        foreach ($this->package->files->file as $file) {
            $id = (string) $file['id'];
            $manifest = match ((string) $file['type']) {
                'component' => "/$id.xml",
                'module' => ((string) $file['client'] === 'administrator' ? '/administrator' : '') . "/modules/$id/$id.xml",
                'plugin' => "/plugins/{$file['group']}/$id/$id.xml",
                default => '',
            };

            $this->assertFileExists(self::SRC . $manifest, "$file");
        }
    }

    public function testChildrenCannotBeRemovedOneByOne(): void
    {
        $this->assertSame('true', (string) $this->package->blockChildUninstall);
    }
}
