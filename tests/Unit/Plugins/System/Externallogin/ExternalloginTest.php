<?php

namespace Tests\Unit\Plugins\System\Externallogin;

use Joomla\CMS\Event\User\LoginEvent;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use Joomla\DI\Container;
use Joomla\Plugin\System\Externallogin\Extension\Externallogin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * An account that is bound to an external server and has no Joomla password logs in through
 * its identity provider only. Constructed without the constructor, as the other plugin tests
 * are, to skip CMSPlugin's language loading and log registration.
 */
#[CoversClass(Externallogin::class)]
class ExternalloginTest extends TestCase
{
    protected function tearDown(): void
    {
        Factory::$container = null;
    }

    private function createPlugin(): Externallogin
    {
        return (new ReflectionClass(Externallogin::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param int $externalOnlyAccounts How many bound accounts with an empty password the
     *                                  username resolves to
     */
    private function bindDatabase(int $externalOnlyAccounts): void
    {
        $query = $this->createMock(QueryInterface::class);

        foreach (['select', 'from', 'join', 'where', 'bind'] as $method) {
            $query->method($method)->willReturnSelf();
        }

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($query);
        $database->method('createQuery')->willReturn($query);
        $database->method('quote')->willReturn("''");
        $database->method('loadResult')->willReturn($externalOnlyAccounts);

        $container = new Container();
        $container->set(DatabaseInterface::class, fn () => $database, true);
        Factory::$container = $container;
    }

    private function loginEvent(string $type): LoginEvent
    {
        return new LoginEvent('onUserLogin', [
            'subject' => ['type' => $type, 'username' => 'bob'],
            'options' => [],
        ]);
    }

    /**
     * A remember-me cookie or a passkey would let the account in without its identity provider,
     * and so without the server's block lists, binding and published state.
     */
    #[DataProvider('providerNativeLoginTypes')]
    public function testNativeLoginOfAnExternalOnlyAccountIsRefused(string $type): void
    {
        $this->bindDatabase(1);
        $event = $this->loginEvent($type);

        $this->createPlugin()->refuseNativeLoginOfExternalOnlyAccount($event);

        $this->assertSame([false], $event['result']);
        // plg_user_joomla puts the user into the session in its own onUserLogin: it must not run.
        $this->assertTrue($event->isStopped());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerNativeLoginTypes(): array
    {
        return [
            'remember-me cookie' => ['Cookie'],
            'passkey' => ['Passwordless'],
        ];
    }

    public function testExternalLoginOfAnExternalOnlyAccountIsLeftAlone(): void
    {
        $this->bindDatabase(1);
        $event = $this->loginEvent('externallogin');

        $this->createPlugin()->refuseNativeLoginOfExternalOnlyAccount($event);

        $this->assertArrayNotHasKey('result', $event->getArguments());
        $this->assertFalse($event->isStopped());
    }

    public function testNativeLoginOfAnyOtherAccountIsLeftAlone(): void
    {
        $this->bindDatabase(0);
        $event = $this->loginEvent('Cookie');

        $this->createPlugin()->refuseNativeLoginOfExternalOnlyAccount($event);

        $this->assertArrayNotHasKey('result', $event->getArguments());
        $this->assertFalse($event->isStopped());
    }
}
