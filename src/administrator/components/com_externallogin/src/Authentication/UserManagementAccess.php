<?php

/**
 * @author      Charley Wu <akunzai@gmail.com>
 * @copyright   Copyright (C) 2008-2026 Christophe Demko, Ioannis Barounis, Alexandre Gandois, Charley Wu. All rights reserved.
 * @license     GNU General Public License, version 2. http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @link        https://github.com/akunzai/joomla-external-login
 */

namespace Joomla\Component\Externallogin\Administrator\Authentication;

defined('_JEXEC') or die;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;

/**
 * Who may change accounts and servers through this component.
 *
 * Binding an account, disabling its Joomla login, importing users, and configuring a server
 * (its default group, group mapping, and which IdP it trusts) all decide who can log in as whom
 * and with which groups. core.manage on this component is not enough for that: these actions
 * follow the rules of com_users, so delegating this component grants no more than com_users
 * would. A non-Super-User never changes a Super User account nor grants a Super User group,
 * as in com_users.
 *
 * The checks are injected so the rules can be tested without a Joomla application.
 *
 * @since 5.3.1
 */
final class UserManagementAccess
{
    /** @var callable(string, string): bool */
    private $actorAuthorise;

    /** @var callable(int): bool */
    private $isSuperUserAccount;

    /** @var callable(int): bool */
    private $isSuperUserGroup;

    /**
     * @param callable(string, string): bool $actorAuthorise Whether the acting user has the action on the asset
     * @param callable(int): bool $isSuperUserAccount Whether a user id has core.admin on the root asset
     * @param callable(int): bool $isSuperUserGroup Whether a group id has core.admin on the root asset
     */
    public function __construct(callable $actorAuthorise, callable $isSuperUserAccount, callable $isSuperUserGroup)
    {
        $this->actorAuthorise = $actorAuthorise;
        $this->isSuperUserAccount = $isSuperUserAccount;
        $this->isSuperUserGroup = $isSuperUserGroup;
    }

    /**
     * The rules for the user of the current request.
     */
    public static function forCurrentUser(): self
    {
        $actor = Factory::getApplication()->getIdentity();

        return new self(
            static fn (string $action, string $asset): bool => $actor !== null && (bool) $actor->authorise($action, $asset),
            static fn (int $userId): bool => (bool) Access::check($userId, 'core.admin'),
            static fn (int $groupId): bool => (bool) Access::checkGroup($groupId, 'core.admin')
        );
    }

    /**
     * Bind, unbind, or switch the Joomla login of existing accounts.
     *
     * core.manage is part of it: Joomla's default root rules give core.edit (and core.create)
     * to the Manager group, which com_users keeps out with core.manage alone.
     */
    public function canEditAccounts(): bool
    {
        return ($this->actorAuthorise)('core.manage', 'com_users')
            && ($this->actorAuthorise)('core.edit', 'com_users');
    }

    /**
     * Import users from a CSV file, which both creates and edits accounts.
     */
    public function canImportAccounts(): bool
    {
        return ($this->actorAuthorise)('core.create', 'com_users') && $this->canEditAccounts();
    }

    /**
     * Create, edit, delete or publish a server. Its settings decide which identity logs in to the
     * accounts bound to it (CAS URL, issuer, username claim) and which groups those accounts get
     * (group mapping), Super Users included, so only a Super User may change them. Joomla's
     * default Administrator group holds core.admin on com_users, which is not enough.
     */
    public function canConfigureServers(): bool
    {
        return $this->isSuperUser();
    }

    public function isSuperUser(): bool
    {
        return ($this->actorAuthorise)('core.admin', 'root.1');
    }

    /**
     * Whether the actor may change this account: only a Super User changes a Super User.
     */
    public function mayChangeAccount(int $userId): bool
    {
        return $this->isSuperUser() || !($this->isSuperUserAccount)($userId);
    }

    /**
     * Whether the actor may grant this group: only a Super User grants a Super User group.
     */
    public function mayAssignGroup(int $groupId): bool
    {
        return $this->isSuperUser() || !($this->isSuperUserGroup)($groupId);
    }

    /**
     * The account ids of the list that the actor may change.
     *
     * @param int[] $userIds
     *
     * @return int[] The allowed ids, keys kept
     */
    public function filterChangeableAccounts(array $userIds): array
    {
        if ($this->isSuperUser()) {
            return $userIds;
        }

        return array_filter($userIds, fn ($userId): bool => !($this->isSuperUserAccount)((int) $userId));
    }
}
