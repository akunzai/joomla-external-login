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
		<label for="mod-server-login-<?php echo (int) $module->id; ?>"><?php echo Text::_('MOD_EXTERNALLOGIN_SITE_SERVER_LABEL'); ?></label>
		<select id="mod-server-login-<?php echo (int) $module->id; ?>" class="span">
			<option value=""><?php echo Text::_('MOD_EXTERNALLOGIN_SITE_SELECT_OPTION'); ?></option>
			<?php foreach ($servers as $server) : ?>
				<?php if (preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $server->url)) : ?>
					<option value="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
		<div class="clr"></div>
		<button type="button" class="btn btn-primary"><?php echo htmlspecialchars(Text::_('JLOGIN'), ENT_QUOTES, 'UTF-8'); ?></button>
	</div>
	<div data-external-login-fallback>
	<div><?php echo Text::_('MOD_EXTERNALLOGIN_SITE_SERVER_LABEL'); ?></div>
	<?php foreach ($servers as $server) : ?>
		<?php if (preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $server->url)) : ?>
			<a class="btn btn-primary" href="<?php echo htmlspecialchars($server->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($server->title, ENT_QUOTES, 'UTF-8'); ?></a>
		<?php endif; ?>
	<?php endforeach; ?>
	</div>
</div>
<div class="clr"></div>
<script src="<?php echo htmlspecialchars(Uri::root(true) . '/modules/mod_externallogin_site/js/login.js', ENT_QUOTES, 'UTF-8'); ?>" defer></script>
