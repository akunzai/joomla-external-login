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

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

// No direct access to this file
defined('_JEXEC') or die;

/** @var array<int, object> $servers */
$module ??= (object) ['id' => 0, 'showtitle' => 0, 'title' => ''];
$servers ??= [];
?>
<div data-external-login>
	<div data-external-login-selector hidden>
		<label for="mod-server-login-<?php echo (int) $module->id; ?>"><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SERVER_LABEL'); ?></label>
		<select id="mod-server-login-<?php echo (int) $module->id; ?>">
			<option value=""><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SELECT_OPTION'); ?></option>
			<?php foreach ($servers as $server) : ?>
				<?php if (preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $server->url)) : ?>
					<option value="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
		<div class="clr"></div>
		<div class="control-group"><div class="controls"><div class="btn-group pull-left">
			<button type="button" tabindex="3" class="btn btn-primary btn-large"><i class="icon-lock icon-white"></i> <?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_LOGIN'); ?></button>
		</div></div></div>
	</div>
	<div data-external-login-fallback>
	<div><?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_SERVER_LABEL'); ?></div>
<div class="control-group">
	<div class="controls">
		<?php foreach ($servers as $server) : ?>
			<?php if (preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $server->url)) : ?>
				<a tabindex="3" class="btn btn-primary btn-large" href="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>"><i class="icon-lock icon-white"></i> <?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?></a>
			<?php endif; ?>
		<?php endforeach; ?>
	</div>
</div>
	</div>
</div>
<script src="<?php echo htmlspecialchars(Uri::root(true) . '/administrator/modules/mod_externallogin_admin/js/login.js', ENT_QUOTES, 'UTF-8'); ?>" defer></script>
