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
use Joomla\Registry\Registry;

// No direct access to this file
defined('_JEXEC') or die;

/** @var Registry $params */
/** @var array<int, object> $servers */
$params ??= new Registry();
$servers ??= [];

if ($servers === [] || !preg_match('#^(?:https?://|/(?!/))[^\x00-\x20\\\\]*$#i', $servers[0]->url)) {
    return;
}
?>
<?php if ($params->get('show_title', 0)) : ?>
	<h4><?php echo htmlspecialchars($servers[0]->title, ENT_QUOTES, 'UTF-8'); ?></h4>
<?php endif; ?>
<a class="btn btn-primary" href="<?php echo htmlspecialchars($servers[0]->url, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(Text::_('JLOGIN'), ENT_QUOTES, 'UTF-8'); ?></a>
