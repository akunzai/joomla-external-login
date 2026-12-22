<?php

/**
 * @author      Charley Wu <akunzai@gmail.com>
 * @copyright   Copyright (C) Charley Wu. All rights reserved.
 * @license     GNU General Public License, version 2 or later. http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @link        https://github.com/akunzai/joomla-external-login
 */

use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;

defined('_JEXEC') or die;

/**
 * Installer script. The component's own classes may not be autoloadable here, so do not use them.
 *
 * @see https://manual.joomla.org/docs/building-extensions/install-update/installation/install-process/
 */
return new class () implements InstallerScriptInterface {
    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type !== 'uninstall') {
            $this->removeStaleManifest($adapter->getParent()->getPath('extension_administrator'));
        }

        return true;
    }

    /**
     * Releases before 3.2.2 installed the manifest as externallogin.xml. Joomla's namespace map reads
     * that name first, so a leftover without a namespace hides com_externallogin.xml and no component
     * class can be loaded. Joomla rebuilds the map itself once the update has finished.
     *
     * @see https://github.com/joomla/joomla-cms/blob/6.2.2/libraries/namespacemap.php#L308-L314
     */
    private function removeStaleManifest(string $dir): void
    {
        $stale = $dir . '/externallogin.xml';

        if (!is_file($stale) || !is_file($dir . '/com_externallogin.xml')) {
            return;
        }

        $xml = @simplexml_load_file($stale);

        if ($xml === false || (string) $xml->namespace === '') {
            @unlink($stale);
        }
    }
};
