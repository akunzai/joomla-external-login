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
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\CMS\User\UserHelper;
use Joomla\Database\DatabaseDriver;
use Joomla\Component\Externallogin\Administrator\Authentication\UserManagementAccess;
use Joomla\Component\Externallogin\Administrator\Helper\ExternalloginHelper;
use Joomla\Registry\Registry;
use Joomla\Utilities\ArrayHelper;

// No direct access to this file
defined('_JEXEC') or die;

/**
 * Server Model of External Login component.
 *
 * @property DatabaseDriver $_db
 *
 * @since       2.0.0
 */
class ServerModel extends AdminModel
{
    /**
     * Stock method to auto-populate the model state.
     *
     * @since   2.0.0
     */
    protected function populateState()
    {
        parent::populateState();

        // Get the plugin from the request.
        $plugin = Factory::getApplication()->getInput()->get('plugin');
        $this->setState($this->getName() . '.plugin', $plugin);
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
     * Method to get the record form.
     *
     * @param array $data data for the form
     * @param bool $loadData true if the form is to load its own data (default case), false if not
     *
     * @return mixed A JForm object on success, false on failure
     *
     * @since  2.0.0
     */
    public function getForm($data = [], $loadData = true)
    {
        // Get the form.
        $plugin = $data['plugin'] ?? $this->getState($this->getName() . '.plugin');

        if (empty($plugin)) {
            $item = parent::getItem();
            $plugin = $item->plugin;
        }

        $form = $this->loadForm('com_externallogin.server.' . $plugin, 'server', ['control' => 'jform', 'load_data' => $loadData]);

        if (!$form) {
            return false;
        }

        return $form;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return mixed the data for the form
     *
     * @since  2.0.0
     */
    protected function loadFormData()
    {
        // Check the session for previously entered form data.
        /** @var CMSApplication */
        $app = Factory::getApplication();
        $data = $app->getUserState('com_externallogin.edit.server.data', []);

        if (empty($data)) {
            $data = parent::getItem();
            if (is_array($data->params) && isset($data->params['data'])) {
                $registry = new Registry($data->params['data']);
                $data->params = $registry->toArray();
            } elseif ($data->params instanceof Registry) {
                $data->params = $data->params->toArray();
            }
        }

        if (is_object($data) && empty($data->plugin)) {
            $data->plugin = $this->getState($this->getName() . '.plugin');
        } elseif (is_array($data) && empty($data['plugin'])) {
            $data['plugin'] = $this->getState($this->getName() . '.plugin');
        }

        return $data;
    }

    /**
     * Method to delete one or more records.
     *
     * @param array $pks an array of record primary keys
     *
     * @return bool true if successful, false if an error occurs
     *
     * @since   11.1
     */
    public function delete(&$pks)
    {
        if (!parent::delete($pks)) {
            return false;
        }
        if (!empty($pks)) {
            ArrayHelper::toInteger($pks);
            $query = $this->_db->getQuery(true);
            $query->delete();
            $query->from('#__externallogin_users');
            $query->where('server_id IN (' . implode(',', $pks) . ')');
            $this->_db->setQuery($query)->execute();
        }
        return true;
    }

    /**
     * Deleting a server also removes every account binding to it, so it needs the same rights
     * as configuring one (see ServerController::allowEdit()).
     *
     * @param object $record A record object
     */
    protected function canDelete($record)
    {
        return parent::canDelete($record) && UserManagementAccess::forCurrentUser()->canConfigureServers();
    }

    /**
     * Publishing, unpublishing, and ordering decide which servers accept logins, so they need
     * the same rights as configuring one.
     *
     * @param object $record A record object
     */
    protected function canEditState($record)
    {
        return parent::canEditState($record) && UserManagementAccess::forCurrentUser()->canConfigureServers();
    }

    /**
     * Only a Super User may make a Super User group the default group of a server, as in
     * com_users: the plugin writes that group to every account the server registers. A server
     * that already has one keeps it when someone else edits its other settings.
     *
     * AdminModel::save() turns the exception into the error the form shows.
     *
     * @param Table $table The table about to be stored
     *
     * @throws Exception When the current user may not grant the default group
     */
    protected function prepareTable($table)
    {
        parent::prepareTable($table);

        $usergroup = (int) (new Registry($table->params))->get('usergroup', 0);

        if ($usergroup <= 0 || UserManagementAccess::forCurrentUser()->mayAssignGroup($usergroup)) {
            return;
        }

        $stored = $this->getTable();

        if ($table->id && $stored->load($table->id) && (int) $stored->params->get('usergroup', 0) === $usergroup) {
            return;
        }

        throw new Exception(Text::_('COM_EXTERNALLOGIN_ERROR_SUPER_USER_GROUP_NOT_ALLOWED'));
    }

    /**
     * Upload users.
     *
     * @param Form $form Form
     * @param UserManagementAccess|null $access The rules of the current user; null for the current request
     *
     * @return int The rows skipped because they change a Super User or grant a Super User group
     */
    public function upload($form, ?UserManagementAccess $access = null)
    {
        $access ??= UserManagementAccess::forCurrentUser();
        $skipped = 0;

        $files = Factory::getApplication()->getInput()->files->get('jform', null, 'array');
        $sid = (int) $form['id'];

        if ($files['file']['type'] != 'text/csv') {
            throw new Exception(Text::_('COM_EXTERNALLOGIN_ERROR_BAD_FILE'));
        }

        $handle = fopen($files['file']['tmp_name'], "r");
        do {
            $data = fgetcsv($handle);

            if ($data && count($data) != 4) {
                continue;
            }

            if (is_array($data)) {
                // The export puts a quote in front of values a spreadsheet would run as a formula.
                $data = array_map([ExternalloginHelper::class, 'csvValue'], $data);
            }
            $userFactory = Factory::getContainer()->get(UserFactoryInterface::class);
            $user = $userFactory->loadUserById(0);

            if ($id = intval(UserHelper::getUserId($data[0]))) {
                if (!$access->mayChangeAccount($id)) {
                    $skipped++;
                    continue;
                }

                $user->load($id);
            }

            $user->username = $data[0];
            $user->name = $data[1];
            $user->email = $data[2];
            $user->groups = [];
            $groups = explode(',', $data[3]);

            foreach ($groups as $group) {
                if (is_numeric($group)) {
                    $user->groups[] = intval($group);
                } else {
                    $user->groups = array_merge((array) $user->groups, (array) ExternalloginHelper::getGroups($group));
                }
            }

            foreach ($user->groups as $group) {
                if (!$access->mayAssignGroup((int) $group)) {
                    $skipped++;
                    continue 2;
                }
            }

            if ($user->save()) {
                $query = $this->_db->getQuery(true);
                $query->select('user_id');
                $query->from('#__externallogin_users');
                $query->where('user_id = ' . (int) $user->id);
                $this->_db->setQuery($query);

                $query = $this->_db->getQuery(true);
                $query->set('server_id = ' . (int) $sid);

                if ($this->_db->loadResult()) {
                    $query->update('#__externallogin_users');
                    $query->where('user_id = ' . (int) $user->id);
                    // A rebind (even to the same server) clears the stored OIDC subject (ADR 0002).
                    $query->set('issuer = NULL')->set('subject = NULL');
                } else {
                    $query->insert('#__externallogin_users');
                    $query->set('user_id = ' . (int) $user->id);
                }

                $this->_db->setQuery($query);
                $this->_db->execute();
            }
        } while ($data);

        fclose($handle);

        return $skipped;
    }
}
