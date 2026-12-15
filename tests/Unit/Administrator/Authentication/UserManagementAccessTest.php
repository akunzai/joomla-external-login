<?php

namespace Tests\Unit\Administrator\Authentication;

use Joomla\Component\Externallogin\Administrator\Authentication\UserManagementAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(UserManagementAccess::class)]
class UserManagementAccessTest extends TestCase
{
    private const SUPER_USER_ID = 1;

    private const SUPER_USERS_GROUP = 8;

    /**
     * @param list<string> $granted "action@asset" pairs the actor has
     */
    private function access(array $granted): UserManagementAccess
    {
        return new UserManagementAccess(
            static fn (string $action, string $asset): bool => in_array($action . '@' . $asset, $granted, true),
            static fn (int $userId): bool => $userId === self::SUPER_USER_ID,
            static fn (int $groupId): bool => $groupId === self::SUPER_USERS_GROUP
        );
    }

    public function testComponentManagerAloneMayNotChangeAccountsImportOrConfigureServers(): void
    {
        // core.manage on com_externallogin is what the dispatcher checks; it is not a
        // user-management right, so none of these follow from it.
        $access = $this->access(['core.manage@com_externallogin']);

        $this->assertFalse($access->canEditAccounts());
        $this->assertFalse($access->canImportAccounts());
        $this->assertFalse($access->canConfigureServers());
    }

    public function testDefaultManagerRightsInComUsersAreNotEnough(): void
    {
        // Joomla's default root rules give the Manager group core.create and core.edit, which
        // com_users inherits; only the missing core.manage keeps Managers out of com_users.
        $access = $this->access(['core.manage@com_externallogin', 'core.create@com_users', 'core.edit@com_users']);

        $this->assertFalse($access->canEditAccounts());
        $this->assertFalse($access->canImportAccounts());
    }

    public function testImportNeedsManageCreateAndEditInComUsers(): void
    {
        $this->assertFalse($this->access(['core.manage@com_users', 'core.create@com_users'])->canImportAccounts());
        $this->assertFalse($this->access(['core.manage@com_users', 'core.edit@com_users'])->canImportAccounts());
        $this->assertTrue($this->access(['core.manage@com_users', 'core.create@com_users', 'core.edit@com_users'])->canImportAccounts());
    }

    public function testEditingAccountsDoesNotAllowConfiguringServers(): void
    {
        $access = $this->access(['core.manage@com_users', 'core.edit@com_users']);

        $this->assertTrue($access->canEditAccounts());
        $this->assertFalse($access->canConfigureServers());
    }

    public function testOnlyASuperUserConfiguresServers(): void
    {
        // A server decides which identity logs in to its bound accounts and which groups they get,
        // so configuring one is as powerful as being a Super User. The default Administrator group
        // holds core.admin on com_users but must not cross that line.
        $administrator = $this->access(['core.manage@com_users', 'core.edit@com_users', 'core.admin@com_users']);

        $this->assertFalse($administrator->canConfigureServers());
        $this->assertTrue($this->access(['core.admin@root.1'])->canConfigureServers());
    }

    public static function actors(): array
    {
        return [
            'Administrator' => [['core.manage@com_users', 'core.edit@com_users', 'core.admin@com_users'], false],
            'Super User' => [['core.admin@root.1'], true],
        ];
    }

    #[DataProvider('actors')]
    public function testOnlyASuperUserChangesASuperUserAccount(array $granted, bool $isSuperUser): void
    {
        $access = $this->access($granted);

        $this->assertSame($isSuperUser, $access->mayChangeAccount(self::SUPER_USER_ID));
        $this->assertTrue($access->mayChangeAccount(42));
    }

    #[DataProvider('actors')]
    public function testOnlyASuperUserGrantsASuperUserGroup(array $granted, bool $isSuperUser): void
    {
        $access = $this->access($granted);

        $this->assertSame($isSuperUser, $access->mayAssignGroup(self::SUPER_USERS_GROUP));
        $this->assertTrue($access->mayAssignGroup(2));
    }

    public function testFilterDropsSuperUserAccountsForOthersAndKeepsKeys(): void
    {
        $this->assertSame([0 => 42, 2 => 43], $this->access(['core.manage@com_users', 'core.edit@com_users'])->filterChangeableAccounts([42, self::SUPER_USER_ID, 43]));
        $this->assertSame([42, self::SUPER_USER_ID], $this->access(['core.admin@root.1'])->filterChangeableAccounts([42, self::SUPER_USER_ID]));
    }
}
