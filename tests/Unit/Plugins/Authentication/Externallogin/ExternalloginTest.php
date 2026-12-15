<?php

namespace Tests\Unit\Plugins\Authentication\Externallogin;

use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Authentication\AuthenticationResponse;
use Joomla\CMS\Event\User\AuthenticationEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Component\Externallogin\Administrator\Authentication\ExternalAuthenticationResponse;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use Joomla\DI\Container;
use Joomla\Event\Dispatcher;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Plugin\Authentication\Externallogin\Extension\Externallogin;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Exercises Externallogin::onUserAuthenticate() against real Joomla event objects to prove that
 * the blocked/autoregister/autoupdate business logic acts on the true AuthenticationEvent subject
 * (the object Joomla core's CMSApplication::login()/Authentication::authorise() actually inspect),
 * not a locally-reassigned copy — and that it runs exactly once per login.
 *
 * Constructed via ReflectionClass::newInstanceWithoutConstructor() to skip CMSPlugin's
 * language-loading/log-registration constructor, matching CasloginTest's approach.
 */
#[CoversClass(Externallogin::class)]
class ExternalloginTest extends TestCase
{
    protected function setUp(): void
    {
        // The isActivatedForServer denial branch calls Factory::getApplication()->enqueueMessage(
        // Text::_(...)). Stub just enough of the application/language surface to satisfy that —
        // Factory::$language short-circuits Factory::getLanguage() before it reaches the deprecated
        // createLanguage() path, which needs a real config/container/LanguageFactoryInterface.
        Factory::$application = new class {
            public function enqueueMessage($msg, $type = 'message'): void
            {
            }
        };
        Factory::$language = new class {
            public function _($string, $jsSafe = false, $interpretBackSlashes = true): string
            {
                return $string;
            }
        };
    }

    protected function tearDown(): void
    {
        // Factory::$container/$database/$application/$language are static and shared across tests.
        Factory::$container = null;
        Factory::$database = null;
        Factory::$application = null;
        Factory::$language = null;
    }

    private function createPlugin(): Externallogin
    {
        $reflection = new ReflectionClass(Externallogin::class);

        return $reflection->newInstanceWithoutConstructor();
    }

    /**
     * Registers a fake dispatcher whose "onExternalLogin" listener mimics exactly what a
     * protocol plugin (e.g. Caslogin::onExternalLogin) does: build a new
     * ExternalAuthenticationResponse carrying username/email/fullname/server/groups, and sync
     * only status/type/username/email/fullname back onto the original response object when it
     * differs from the newly-built one.
     */
    private function bindDispatcherWithProtocolPlugin(object $server, string $username, string $email, ?array $groups = null): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->addListener('onExternalLogin', function (Event $event) use ($server, $username, $email, $groups) {
            $response = $event->getArgument('response');
            $extResponse = ExternalAuthenticationResponse::fromResponse($response);
            $extResponse->status = Authentication::STATUS_SUCCESS;
            $extResponse->server = $server;
            $extResponse->type = 'system.faketest';
            $extResponse->username = $username;
            $extResponse->email = $email;
            $extResponse->fullname = 'Test User';

            if ($groups !== null) {
                $extResponse->groups = $groups;
            }

            if ($response !== $extResponse) {
                $response->status = $extResponse->status;
                $response->type = $extResponse->type;
                $response->username = $extResponse->username;
                $response->email = $extResponse->email;
                $response->fullname = $extResponse->fullname;
            }

            $event->setArgument('response', $extResponse);
            $results = $event->getArgument('result', []);
            $results[] = true;
            $event->setArgument('result', $results);
        });

        $container = new Container();
        $container->set(DispatcherInterface::class, fn () => $dispatcher, true);
        Factory::$container = $container;
    }

    private function bindDatabase(DatabaseInterface $database): void
    {
        $container = Factory::$container ?? new Container();
        $container->set(DatabaseInterface::class, fn () => $database, true);
        Factory::$container = $container;
    }

    private function createMockQuery(): QueryInterface
    {
        $query = $this->createMock(QueryInterface::class);
        $query->method('select')->willReturnSelf();
        $query->method('from')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('delete')->willReturnSelf();
        $query->method('insert')->willReturnSelf();
        $query->method('columns')->willReturnSelf();
        $query->method('values')->willReturnSelf();
        $query->method('bind')->willReturnSelf();
        $query->method('setLimit')->willReturnSelf();

        return $query;
    }

    private function dispatch(Externallogin $plugin): AuthenticationEvent
    {
        $subject = new AuthenticationResponse();
        $event = new AuthenticationEvent('onUserAuthenticate', [
            'credentials' => ['username' => 'irrelevant'],
            'options' => [],
            'subject' => $subject,
        ]);
        $plugin->onUserAuthenticate($event);

        return $event;
    }

    public function testBlockedUserStatusPropagatesToTheTrueEventSubject(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '(?!)',
            'regex_email' => '(?!)',
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'alice', 'alice@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        $database->method('loadResult')->willReturn(null);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        // The object authenticate()/CMSApplication::login() actually inspects is
        // $event->getAuthenticationResponse() — not any locally-reassigned copy.
        $this->assertSame(
            Authentication::STATUS_DENIED,
            $event->getAuthenticationResponse()->status,
            'Blocked user must be denied on the true event subject, not just a disconnected local copy.'
        );
        $this->assertTrue(
            $event->isStopped(),
            'A denied login is still a definitive decision by this plugin — propagation must stop so a later plugin (e.g. authentication/joomla) cannot overwrite it (issue #249).'
        );
    }

    /**
     * Reproduces issue #249: once the protocol plugin has made a decision on this login attempt
     * (here, a denial because auto-register is disabled for an unknown user), a later
     * authentication/joomla-like plugin — which always fails on the empty credentials CAS/OIDC
     * logins submit — must never get a chance to run and clobber the specific denial reason with
     * its own generic message.
     */
    public function testDeniedLoginStopsPropagationBeforeTheCoreJoomlaPluginCanOverwriteIt(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoregister' => 0,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'dave', 'dave@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        $database->method('loadResult')->willReturn(null); // unknown user
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();

        // Simulate the real onUserAuthenticate chain: externallogin (ordering 0) runs first,
        // then a core-Joomla-like plugin (ordering 2) that always fails empty credentials and
        // unconditionally overwrites the shared response, exactly like plugins/authentication/joomla.
        $coreJoomlaLikePluginRan = false;
        $chainDispatcher = new Dispatcher();
        $chainDispatcher->addListener('onUserAuthenticate', [$plugin, 'onUserAuthenticate']);
        $chainDispatcher->addListener('onUserAuthenticate', function (AuthenticationEvent $event) use (&$coreJoomlaLikePluginRan) {
            $coreJoomlaLikePluginRan = true;
            $response = $event->getAuthenticationResponse();
            $response->status = Authentication::STATUS_FAILURE;
            $response->error_message = 'Empty password not allowed.';
        });

        $subject = new AuthenticationResponse();
        $event = new AuthenticationEvent('onUserAuthenticate', [
            'credentials' => ['username' => '', 'password' => ''],
            'options' => [],
            'subject' => $subject,
        ]);
        $chainDispatcher->dispatch('onUserAuthenticate', $event);

        $this->assertFalse(
            $coreJoomlaLikePluginRan,
            'Propagation must stop after externallogin denies the login, before a later core plugin can run.'
        );
        // userLoginFail()'s default status for an unknown user with auto-register disabled.
        $this->assertSame(Authentication::STATUS_DENIED | Authentication::STATUS_UNKNOWN, $event->getAuthenticationResponse()->status);
        $this->assertNotSame('Empty password not allowed.', $event->getAuthenticationResponse()->error_message);
    }

    /**
     * Unpublishing a server is how an administrator cuts off a retired or compromised IdP. A
     * login that a protocol plugin still verified against such a server must be denied here,
     * even for a user that is bound to it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('providerNotPublishedStates')]
    public function testLoginThroughAServerThatIsNotPublishedIsDenied(object $server): void
    {
        $server->id = 1;
        $server->params = new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoregister' => 1,
            'autoupdate' => 0,
        ]);
        $this->bindDispatcherWithProtocolPlugin($server, 'bob', 'bob@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        // An existing user (id 42) bound to this very server (id 1).
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'bob']);
        $database->method('loadResult')->willReturn(1);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        $this->assertSame(Authentication::STATUS_DENIED, $event->getAuthenticationResponse()->status);
        $this->assertTrue($event->isStopped());
    }

    /**
     * @return array<string, array{object}>
     */
    public static function providerNotPublishedStates(): array
    {
        return [
            'unpublished' => [(object) ['published' => 0]],
            'trashed' => [(object) ['published' => -2]],
            'state missing' => [(object) []],
        ];
    }

    public function testSuccessfulExistingUserLoginDoesNotAddDynamicPropertiesToTheSubject(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 0,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'bob', 'bob@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        // loadAssoc() resolves the username to an existing account; loadResult() resolves that
        // user's #__externallogin_users.server_id, which must match $server->id for the login
        // to be allowed through.
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'bob']);
        $database->method('loadResult')->willReturn(1);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);
        $subject = $event->getAuthenticationResponse();

        $this->assertSame(Authentication::STATUS_SUCCESS, $subject->status);
        $this->assertSame('externallogin', $subject->type);
        $this->assertSame('bob', $subject->username);

        // Only base AuthenticationResponse properties may exist on the plain core object —
        // ExternalAuthenticationResponse-only properties (server/groups/subtype/message) must
        // never be written onto it via a blind get_object_vars() copy (PHP 8.2 dynamic property
        // deprecation, issue #231).
        $this->assertFalse(isset($subject->server), 'server must not be set as a dynamic property on the plain AuthenticationResponse subject.');
        $this->assertFalse(isset($subject->groups), 'groups must not be set as a dynamic property on the plain AuthenticationResponse subject.');
    }

    /**
     * Reproduces issue #254: without this check, a login resolving to an existing Joomla user
     * succeeds regardless of which server (if any) that user is actually bound to, letting a
     * matching username on an unrelated server hijack — or, with autoupdate on, silently
     * overwrite the profile of — an account bound to a different server.
     */
    /**
     * The database collation of #__users.username ignores case, accents and trailing spaces, so
     * the lookup finds an account for usernames that only resemble the claim.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function usernamesFoundByTheLookup(): array
    {
        return [
            'exact' => ['eve', 'eve', true],
            'case only' => ['Eve', 'eve', true],
            'upper case claim' => ['eve', 'EVE', true],
            'accent' => ['évé', 'eve', false],
            'trailing space' => ['eve', 'eve ', false],
        ];
    }

    #[DataProvider('usernamesFoundByTheLookup')]
    public function testAnAccountFoundByUsernameMustMatchTheClaimExceptForCase(string $stored, string $claimed, bool $allowed): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, $claimed, 'eve@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => $stored]);
        $database->method('loadResult')->willReturn(1); // bound to server 1
        $this->bindDatabase($database);

        $event = $this->dispatch($this->createPlugin());

        $this->assertSame(
            $allowed ? Authentication::STATUS_SUCCESS : Authentication::STATUS_DENIED,
            $event->getAuthenticationResponse()->status
        );
    }

    public function testExistingUserLinkedToDifferentServerIsDeniedWithAutoupdateOn(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 1, // must not matter: the binding check runs before autoupdate
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'eve', 'eve@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        // Existing user id 42, bound to server 99 — not server 1, which is authenticating now.
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'eve']);
        $database->method('loadResult')->willReturn(99);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        $this->assertSame(Authentication::STATUS_DENIED, $event->getAuthenticationResponse()->status);
    }

    public function testExistingUserLinkedToDifferentServerIsDeniedWithAutoupdateOff(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 0,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'eve', 'eve@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        // Existing user id 42, bound to server 99 — not server 1, which is authenticating now.
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'eve']);
        $database->method('loadResult')->willReturn(99);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        $this->assertSame(Authentication::STATUS_DENIED, $event->getAuthenticationResponse()->status);
    }

    /**
     * Mirrors Caslogin's own NO_ACTIVATED_SERVER case: a Joomla username collision with an
     * account that was never activated for external login at all (no #__externallogin_users row)
     * must not silently succeed just because autoupdate happens to be on.
     */
    public function testExistingUserWithNoServerBindingAtAllIsDenied(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 1,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'frank', 'frank@example.com');

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($this->createMockQuery());
        $database->method('createQuery')->willReturn($this->createMockQuery());
        // Existing user id 42, but no #__externallogin_users row at all.
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'frank']);
        $database->method('loadResult')->willReturn(null);
        $this->bindDatabase($database);

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        $this->assertSame(Authentication::STATUS_DENIED, $event->getAuthenticationResponse()->status);
    }

    public function testAutoupdateWithGroupsRunsExactlyOnce(): void
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 1,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'carol', 'carol@example.com', ['7']);

        $query = $this->createMockQuery();

        $existingUser = $this->createMock(User::class);
        $existingUser->method('load')->willReturn(true);
        $existingUser->email = 'carol@example.com'; // matches response -> no save() needed
        $existingUser->name = 'Test User';

        $userFactory = $this->createMock(UserFactoryInterface::class);
        $userFactory->method('loadUserById')->willReturn($existingUser);

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($query);
        $database->method('createQuery')->willReturn($query);
        // loadAssoc() resolves the username to an existing account; loadResult() resolves that
        // user's #__externallogin_users.server_id, matching $server->id.
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'carol']);
        $database->method('loadResult')->willReturn(1);
        // updateUser() issues exactly one DELETE + one INSERT against #__user_usergroup_map per
        // invocation. onUserAuthenticate() is the ONLY place this logic runs (onUserAuthorisation
        // was removed as dead code — see class docblock note), so a single onUserAuthenticate
        // dispatch must never produce more than this one DELETE+INSERT pair.
        $database->expects($this->exactly(2))->method('execute');

        $container = new Container();
        $container->set(DatabaseInterface::class, fn () => $database, true);
        $container->set(UserFactoryInterface::class, fn () => $userFactory, true);
        $dispatcher = Factory::$container->get(DispatcherInterface::class);
        $container->set(DispatcherInterface::class, fn () => $dispatcher, true);
        Factory::$container = $container;

        $plugin = $this->createPlugin();
        $event = $this->dispatch($plugin);

        $this->assertSame(Authentication::STATUS_SUCCESS, $event->getAuthenticationResponse()->status);
    }

    /**
     * Runs one autoupdate login of user 42 (bound to server 1) and records the
     * #__user_usergroup_map rows written and whether User::save() ran.
     *
     * @return array{values: list<string>, executes: int, user: User}
     */
    private function runAutoupdateLogin(?array $groups, string $storedEmail, array $storedGroups): array
    {
        $server = (object) ['id' => 1, 'published' => 1, 'params' => new Registry([
            'regex_user' => '.*',
            'regex_email' => '.*',
            'autoupdate' => 1,
            'usergroup' => 2,
        ])];
        $this->bindDispatcherWithProtocolPlugin($server, 'carol', 'carol@example.com', $groups);

        $recorded = (object) ['values' => [], 'executes' => 0];
        $query = $this->createMockQuery();
        $query->method('values')->willReturnCallback(function ($value) use ($query, $recorded) {
            $recorded->values[] = $value;

            return $query;
        });

        $existingUser = $this->createMock(User::class);
        $existingUser->method('load')->willReturn(true);
        $existingUser->method('save')->willReturn(true);
        $existingUser->email = $storedEmail;
        $existingUser->name = 'Test User';
        $existingUser->groups = $storedGroups;

        $userFactory = $this->createMock(UserFactoryInterface::class);
        $userFactory->method('loadUserById')->willReturn($existingUser);

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($query);
        $database->method('createQuery')->willReturn($query);
        $database->method('loadAssoc')->willReturn(['id' => 42, 'username' => 'carol']);
        $database->method('loadResult')->willReturn(1);
        $database->method('execute')->willReturnCallback(function () use ($recorded) {
            $recorded->executes++;

            return true;
        });

        $container = new Container();
        $container->set(DatabaseInterface::class, fn () => $database, true);
        $container->set(UserFactoryInterface::class, fn () => $userFactory, true);
        $dispatcher = Factory::$container->get(DispatcherInterface::class);
        $container->set(DispatcherInterface::class, fn () => $dispatcher, true);
        Factory::$container = $container;

        $event = $this->dispatch($this->createPlugin());
        $this->assertSame(Authentication::STATUS_SUCCESS, $event->getAuthenticationResponse()->status);

        return ['values' => $recorded->values, 'executes' => $recorded->executes, 'user' => $existingUser];
    }

    public function testAutoupdateWithNoMappedGroupReplacesOldGroupsWithTheServerDefault(): void
    {
        // The IdP revoked the role that mapped to Super Users (8): the old membership must go.
        $result = $this->runAutoupdateLogin([], 'carol@example.com', [8 => 8]);

        $this->assertSame(2, $result['executes'], 'one DELETE and one INSERT of #__user_usergroup_map');
        $this->assertSame(['42,2'], $result['values']);
    }

    public function testAutoupdateWithoutGroupMappingLeavesGroupsAlone(): void
    {
        // null: the server maps no groups, so Joomla-side group management stays in charge.
        $result = $this->runAutoupdateLogin(null, 'carol@example.com', [8 => 8]);

        $this->assertSame(0, $result['executes']);
        $this->assertSame([], $result['values']);
    }

    public function testAutoupdateSavesTheNewGroupsWhenTheProfileAlsoChanged(): void
    {
        // User::save() syncs the map to $user->groups; it must carry the new groups, not the
        // loaded ones, or the save would restore a revoked group.
        $result = $this->runAutoupdateLogin(['3', '3', '4'], 'old@example.com', [8 => 8]);

        $this->assertSame(['42,3', '42,4'], $result['values']);
        $this->assertSame([3 => 3, 4 => 4], $result['user']->groups);
    }
}
