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
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Table\User;
use Joomla\Database\DatabaseDriver;

// No direct access to this file
defined('_JEXEC') or die;

/**
 * User Model of External Login component.
 *
 * @property DatabaseDriver $_db
 *
 * @since       2.1.0
 */
class UserModel extends BaseDatabaseModel
{
    /**
     * Method to enable the Joomla login for a set of user.
     *
     * @param array $pks a list of the primary keys to change
     *
     * @return bool true on success
     *
     * @since   2.1.0
     */
    public function enableJoomla(&$pks)
    {
        // Initialise variables.
        $table = new User($this->_db);
        $pks = (array) $pks;

        // Attempt to change the state of the records.
        foreach ($pks as $i => $pk) {
            if ($table->load($pk) && $table->password === '') {
                $table->password = 'empty';
                $table->store();
            } else {
                unset($pks[$i]);
            }
        }

        return true;
    }

    /**
     * Method to disable the Joomla login for a set of user.
     *
     * @param array $pks a list of the primary keys to change
     *
     * @return bool true on success
     *
     * @since   2.1.0
     */
    public function disableJoomla(&$pks)
    {
        // Initialise variables.
        $table = new User($this->_db);
        $pks = (array) $pks;

        // Attempt to change the state of the records.
        foreach ($pks as $i => $pk) {
            if ($table->load($pk) && $table->password !== '') {
                $query = $this->_db->getQuery(true);
                $query->select('user_id');
                $query->from('#__externallogin_users');
                $query->where('user_id = ' . (int) $pk);
                $this->_db->setQuery($query);

                if ($this->_db->loadResult()) {
                    $table->password = '';
                    $table->store();
                } else {
                    unset($pks[$i]);
                }
            } else {
                unset($pks[$i]);
            }
        }

        return true;
    }

    /**
     * Method to disable the external login for a set of user.
     *
     * @param array $pks a list of the primary keys to change
     *
     * @return bool true on success
     *
     * @since   2.1.0
     */
    public function disableExternallogin(&$pks)
    {
        // Initialise variables.
        $table = new User($this->_db);
        $pks = (array) $pks;

        // Attempt to change the state of the records.
        foreach ($pks as $i => $pk) {
            if ($table->load($pk) && $table->password !== '') {
                $query = $this->_db->getQuery(true);
                $query->select('user_id');
                $query->from('#__externallogin_users');
                $query->where('user_id = ' . (int) $pk);
                $this->_db->setQuery($query);

                if ($this->_db->loadResult()) {
                    $query = $this->_db->getQuery(true);
                    $query->delete();
                    $query->from('#__externallogin_users');
                    $query->where('user_id = ' . (int) $pk);
                    $this->_db->setQuery($query);
                    $this->_db->execute();
                } else {
                    unset($pks[$i]);
                }
            } else {
                unset($pks[$i]);
            }
        }

        return true;
    }

    /**
     * Method to disable the external login for a set of user.
     *
     * @param int $sid server id
     * @param callable(int): bool|null $mayChange Whether the current user may change an account; null allows all
     *
     * @return bool true on success
     *
     * @since   2.1.0
     */
    public function disableExternalloginGlobal($sid, ?callable $mayChange = null)
    {
        // Like disableExternallogin(), keep the accounts that have no Joomla password: unbound,
        // nothing would stop a remember-me cookie or a passkey from logging them in without the
        // identity provider.
        $db = $this->_db;
        $query = $db->getQuery(true);
        $query->select($db->quoteName('e.user_id'));
        $query->from($db->quoteName('#__externallogin_users', 'e'));
        $query->join('INNER', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('e.user_id'));
        $query->where($db->quoteName('e.server_id') . ' = ' . (int) $sid);
        $query->where($db->quoteName('u.password') . ' <> ' . $db->quote(''));
        $db->setQuery($query);

        // Get application
        $app = Factory::getApplication();
        $userIds = [];

        try {
            $userIds = array_map('intval', $this->_db->loadColumn());
        } catch (Exception $exc) {
            $app->enqueueMessage($exc->getMessage(), 'error');
        }

        if ($mayChange !== null) {
            $userIds = array_values(array_filter($userIds, $mayChange));
        }

        if (!empty($userIds)) {
            $query = $this->_db->getQuery(true);
            $query->delete();
            $query->from('#__externallogin_users');
            $query->where('server_id = ' . (int) $sid);
            $query->where('user_id IN (' . implode(',', $userIds) . ')');
            $this->_db->setQuery($query);

            try {
                $this->_db->execute();
            } catch (Exception $exc) {
                $app->enqueueMessage($exc->getMessage(), 'error');
            }
        }

        return true;
    }

    /**
     * Method to enable the external login for a set of user.
     *
     * @param array $pks a list of the primary keys to change
     * @param int $sid The server id
     *
     * @return bool true on success
     *
     * @since   2.1.0
     */
    public function enableExternallogin(&$pks, $sid)
    {
        // Initialise variables.
        $table = new User($this->_db);
        $pks = (array) $pks;

        // Attempt to change the state of the records.
        foreach ($pks as $i => $pk) {
            if ($table->load($pk)) {
                $query = $this->_db->getQuery(true);
                $query->select('user_id');
                $query->from('#__externallogin_users');
                $query->where('user_id = ' . (int) $pk);
                $this->_db->setQuery($query);

                $query = $this->_db->getQuery(true);
                $query->set('server_id = ' . (int) $sid);

                if ($this->_db->loadResult()) {
                    $query->update('#__externallogin_users');
                    $query->where('user_id = ' . (int) $pk);
                    // A rebind (even to the same server) clears the stored OIDC subject (ADR 0002).
                    $query->set('issuer = NULL')->set('subject = NULL');
                } else {
                    $query->insert('#__externallogin_users');
                    $query->set('user_id = ' . (int) $pk);
                }

                $this->_db->setQuery($query);
                $this->_db->execute();
            } else {
                unset($pks[$i]);
            }
        }

        return true;
    }

    /**
     * Method to enable the external login for all users.
     *
     * @param int $sid The server id
     * @param callable(int): bool|null $mayChange Whether the current user may change an account; null allows all
     *
     * @throws Exception
     *
     * @return bool true on success
     *
     * @since   2.1.1
     */
    public function enableExternalloginGlobal($sid, ?callable $mayChange = null)
    {
        // Get application
        $app = Factory::getApplication();

        // Get all user id's
        $query = $this->_db->getQuery(true);
        $query->select('id');
        $query->from('#__users');
        $this->_db->setQuery($query);

        try {
            $column = $this->_db->loadColumn();
        } catch (Exception $exc) {
            $app->enqueueMessage($exc->getMessage(), 'error');
            return false;
        }

        $sid = (int) $sid;

        // Check if user is already activated and update/insert value
        foreach ($column as $userID) {
            $userID = (int) $userID;

            if ($mayChange !== null && !$mayChange($userID)) {
                continue;
            }

            $query = $this->_db->getQuery(true);
            $query->select("user_id");
            $query->from("#__externallogin_users");
            $query->where("user_id = '$userID'");
            $this->_db->setQuery($query);

            // Get result if user is already activated
            try {
                $success = $this->_db->loadResult();
            } catch (Exception $exc) {
                $app->enqueueMessage($exc->getMessage(), 'error');
                continue;
            }

            $query = $this->_db->getQuery(true);
            $query->set("server_id = '$sid'");

            // Update if already activated/insert if not
            if ($success) {
                $query->update("#__externallogin_users");
                $query->where("user_id = '$userID'");
                // A rebind (even to the same server) clears the stored OIDC subject (ADR 0002).
                $query->set('issuer = NULL')->set('subject = NULL');
            } else {
                $query->insert("#__externallogin_users");
                $query->set("user_id = '$userID'");
            }

            $this->_db->setQuery($query);

            try {
                $this->_db->execute();
            } catch (Exception $exc) {
                $app->enqueueMessage($exc->getMessage(), 'error');
            }
        }

        return true;
    }
}
