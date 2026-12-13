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

namespace Joomla\Component\Externallogin\Administrator\Model;

use Exception;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Table\Table;
use Joomla\Component\Externallogin\Administrator\Helper\ExternalloginHelper;
use Joomla\Database\DatabaseInterface;

// No direct access to this file
defined('_JEXEC') or die;

/**
 * Download Model of External Login component.
 *
 * @since       2.0.0
 */
class DownloadModel extends BaseDatabaseModel
{
    /**
     * Method to auto-populate the model state.
     *
     * @note  Calling getState in this method will result in recursion.
     *
     * @since  2.0.0
     */
    protected function populateState()
    {
        // Get the pk of the record from the request.
        $pk = Factory::getApplication()->getInput()->getInt('id');
        $this->setState($this->getName() . '.id', $pk);
    }

    /**
     * Returns a reference to the a Table object, always creating it.
     *
     * @param string $type The table type to instantiate
     * @param string $prefix A prefix for the table class name. Optional.
     * @param array $config Configuration array for model. Optional.
     *
     * @return Table A database object
     *
     * @since	2.0.0
     */
    public function getTable($type = 'Server', $prefix = 'ExternalloginTable', $config = [])
    {
        return $this->getMVCFactory()->createTable($type, $prefix, $config);
    }

    /**
     * Get file name.
     *
     * @return string The file name
     *
     * @since	1.6
     */
    public function getBaseName()
    {
        $table = $this->getTable();

        if (!$table->load($this->getState($this->getName() . '.id'))) {
            throw new Exception(Text::_('COM_EXTERNALLOGIN_ERROR_CANNOT_DOWNLOAD'));
        }
        /** @var CMSApplication */
        $app = Factory::getApplication();
        return $app->getConfig()->get('sitename') . '_' . $table->title . '_' . Factory::getDate();
    }

    /**
     * Get the content.
     *
     * @since	1.6
     */
    public function getContent()
    {
        $file = fopen('php://output', 'w');
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);
        $query->select('a.username, a.name, a.email');
        $query->from('#__users AS a');
        $query->leftJoin('#__externallogin_users AS e ON e.user_id = a.id');
        $query->where('e.server_id = ' . (int) $this->getState($this->getName() . '.id'));
        $query->leftJoin('#__user_usergroup_map AS g ON g.user_id = a.id');
        $query->group('a.id');
        $query->select('GROUP_CONCAT(g.group_id SEPARATOR ",")');
        $db->setQuery($query);
        $results = $db->loadRowList();

        foreach ($results as $result) {
            // Name and email come from users and identity providers. The username stays as it
            // is: the import matches accounts by it, and Joomla already rejects the quotes and
            // parentheses a formula needs.
            $result[1] = ExternalloginHelper::csvCell($result[1]);
            $result[2] = ExternalloginHelper::csvCell($result[2]);
            fputcsv($file, $result);
        }

        fclose($file);
    }
}
