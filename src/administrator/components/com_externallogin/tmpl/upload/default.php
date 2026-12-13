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

// No direct access to this file
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Joomla\Component\Externallogin\Administrator\View\Upload\HtmlView $this */
$fieldSets = $this->form->getFieldsets();

?>
<form action="<?php echo Route::_('index.php?option=com_externallogin&task=server.upload'); ?>" method="post" name="adminForm" id="upload-form" enctype="multipart/form-data">
	<?php foreach ($fieldSets as $name => $fieldSet) : ?>
        <fieldset class="panelform">
            <legend><?php echo sprintf(Text::_($fieldSet->label), $this->escape($this->item->title)); ?></legend>

			<?php if (isset($fieldSet->description) && $desc = trim(Text::_($fieldSet->description))) : ?>
				<p class="tip"><?php echo $desc; ?></p>
			<?php endif; ?>
			<ul class="adminformlist">
				<?php foreach ($this->form->getFieldset($name) as $field) : ?>
					<?php if ($field->__get('hidden')) : ?>
						<?php echo $field->renderField(); ?>
					<?php else : ?>
						<li><?php echo $field->renderField(); ?></li>
					<?php endif; ?>
				<?php endforeach; ?>
			</ul>
			<button type="button" onclick="this.form.submit();"><?php echo Text::_('COM_EXTERNALLOGIN_BUTTON_UPLOAD'); ?></button>
			<button type="button" onclick="window.parent.SqueezeBox.close();"><?php echo Text::_('COM_EXTERNALLOGIN_BUTTON_CANCEL'); ?></button>
			<?php echo HTMLHelper::_('form.token'); ?>
		</fieldset>
	<?php endforeach; ?>