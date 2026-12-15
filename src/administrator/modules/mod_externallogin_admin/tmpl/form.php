<?php

/**
 * @author      Christophe Demko <chdemko@gmail.com>
 * @author      Ioannis Barounis <contact@johnbarounis.com>
 * @author      Alexandre Gandois <alexandre.gandois@etudiant.univ-lr.fr>
 * @copyright   Copyright (C) 2008-2018 Christophe Demko, Ioannis Barounis, Alexandre Gandois. All rights reserved.
 * @license     GNU General Public License, version 2. http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @link        https://github.com/akunzai/joomla-external-login
 */

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

// No direct access to this file
defined('_JEXEC') or die;

/** @var array<int, object> $servers */
$module ??= (object) ['id' => 0, 'showtitle' => 0, 'title' => ''];
$servers ??= [];

/** @var CMSApplication $app */
$app = Factory::getApplication();
$app->getDocument()->getWebAssetManager()
    ->registerAndUseScript('com_externallogin.login', 'com_externallogin/login.js', [], ['defer' => true]);
?>
<div data-external-login>
	<div data-external-login-selector hidden>
		<label for="mod-server-login-<?php echo (int) $module->id; ?>"><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SERVER_LABEL'); ?></label>
		<select id="mod-server-login-<?php echo (int) $module->id; ?>">
			<option value=""><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SELECT_OPTION'); ?></option>
			<?php foreach ($servers as $server) : ?>
				<option value="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?></option>
			<?php endforeach; ?>
		</select>
		<div class="clr"></div>
		<div class="control-group">
			<div class="controls">
				<div class="btn-group pull-left">
					<button type="button" tabindex="3" class="btn btn-primary btn-large">
						<i class="icon-lock icon-white"></i> <?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_LOGIN'); ?>
					</button>
				</div>
			</div>
		</div>
	</div>
	<div data-external-login-fallback>
		<div><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SERVER_LABEL'); ?></div>
		<div class="control-group">
			<div class="controls">
				<?php foreach ($servers as $server) : ?>
					<a tabindex="3" class="btn btn-primary btn-large" href="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>">
						<i class="icon-lock icon-white"></i> <?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?>
					</a>
				<?php endforeach; ?>
			</div>
		</div>
	</div>
</div>
