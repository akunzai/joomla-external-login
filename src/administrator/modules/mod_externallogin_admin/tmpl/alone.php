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

// No direct access to this file
defined('_JEXEC') or die;

$servers ??= [];

if ($servers === [] || !preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $servers[0]->url)) {
    return;
}
?>
<h4><?php echo htmlspecialchars($servers[0]->title, ENT_QUOTES, 'UTF-8'); ?></h4>
<div class="control-group">
	<div class="controls">
		<div class="btn-group pull-left">
			<a tabindex="3" class="btn btn-primary btn-large" href="<?php echo htmlspecialchars($servers[0]->url, ENT_QUOTES, 'UTF-8'); ?>">
				<i class="icon-lock icon-white"></i> <?php echo Text::_('MOD_EXTERNALLOGIN_ADMIN_LOGIN'); ?>
			</a>
		</div>
	</div>
</div>
