<?php

namespace Tests\Unit\Administrator\Helper;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;
use Joomla\Component\Externallogin\Administrator\Helper\ExternalloginHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Traits\TestDatabaseTrait;

#[CoversClass(ExternalloginHelper::class)]
class ExternalloginHelperTest extends TestCase
{
    use TestDatabaseTrait;

    /**
     * Builds a database mock whose quote() wraps values in single quotes and
     * whose getQuery(true) returns $query — the setup shared by every test
     * that reaches ExternalloginHelper::getGroups()'s query-building path.
     */
    private function createQuotingDatabase(QueryInterface $query): DatabaseInterface
    {
        $database = $this->createMock(DatabaseInterface::class);
        $database->method('quote')->willReturnCallback(fn ($text) => "'" . $text . "'");
        $database->method('getQuery')->willReturn($query);

        return $database;
    }

    public function testReturnsEmptyArrayWhenPathIsEmpty(): void
    {
        // No database method should ever be called for a malformed path —
        // a bare stub with no expectations proves that.
        $this->bindDatabase($this->createStub(DatabaseInterface::class));

        $this->assertSame([], ExternalloginHelper::getGroups(''));
    }

    public function testReturnsEmptyArrayWhenPathEndsWithSeparator(): void
    {
        $this->bindDatabase($this->createStub(DatabaseInterface::class));

        $this->assertSame([], ExternalloginHelper::getGroups('Public/Registered/', '/'));
    }

    public function testReturnsEmptyArrayWhenAnIntermediateSegmentIsEmpty(): void
    {
        // "Public//Author": the empty segment is neither the last one nor the
        // root (index 0), which the method treats as an incorrect path. The
        // query for the last segment ("Author") is already built by the time
        // this is detected, but setQuery()/loadColumn() must never be reached.
        $query = $this->createMockQuery();

        $database = $this->createQuotingDatabase($query);
        $database->expects($this->never())->method('setQuery');
        $database->expects($this->never())->method('loadColumn');

        $this->bindDatabase($database);

        $this->assertSame([], ExternalloginHelper::getGroups('Public//Author', '/'));
    }

    public function testResolvesAHierarchicalGroupPath(): void
    {
        $joins = [];
        $whereClauses = [];

        $query = $this->createMockQuery();
        $query->method('where')->willReturnCallback(function ($condition) use ($query, &$whereClauses) {
            $whereClauses[] = $condition;

            return $query;
        });
        $query->method('leftJoin')->willReturnCallback(function ($join) use ($query, &$joins) {
            $joins[] = $join;

            return $query;
        });

        $database = $this->createQuotingDatabase($query);
        $database->expects($this->once())->method('setQuery')->with($query);
        $database->method('loadColumn')->willReturn([42]);

        $this->bindDatabase($database);

        $this->assertSame([42], ExternalloginHelper::getGroups('Public/Registered/Author', '/'));
        $this->assertSame(
            [
                '#__usergroups AS a1 ON a1.id = a2.parent_id',
                '#__usergroups AS a0 ON a0.id = a1.parent_id',
            ],
            $joins
        );
        $this->assertSame(
            ["a2.title = 'Author'", "a1.title LIKE 'Registered'", "a0.title LIKE 'Public'"],
            $whereClauses
        );
    }

    public function testAbsolutePathConstrainsTheRootGroupToHaveNoParent(): void
    {
        // A leading separator ("/Public/Registered") means the top-level
        // segment must be a root group (parent_id = 0) rather than matching
        // any group whose title happens to be empty.
        $whereClauses = [];

        $query = $this->createMockQuery();
        $query->expects($this->once())
            ->method('leftJoin')
            ->with('#__usergroups AS a1 ON a1.id = a2.parent_id')
            ->willReturnSelf();
        $query->method('where')->willReturnCallback(function ($condition) use ($query, &$whereClauses) {
            $whereClauses[] = $condition;

            return $query;
        });

        $database = $this->createQuotingDatabase($query);
        $database->method('loadColumn')->willReturn([1]);

        $this->bindDatabase($database);

        $this->assertSame([1], ExternalloginHelper::getGroups('/Public/Registered', '/'));
        $this->assertSame(
            ["a2.title = 'Registered'", "a1.title LIKE 'Public'", 'a1.parent_id = 0'],
            $whereClauses
        );
    }

    public function testEmptySeparatorTreatsTheWholePathAsASingleGroupName(): void
    {
        $query = $this->createMockQuery();
        $query->expects($this->once())
            ->method('where')
            ->with('a0.title = \'Public/Registered\'')
            ->willReturnSelf();

        $database = $this->createQuotingDatabase($query);
        $database->method('loadColumn')->willReturn([7]);

        $this->bindDatabase($database);

        $this->assertSame([7], ExternalloginHelper::getGroups('Public/Registered', ''));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerCsvCells')]
    public function testCsvCellNeutralisesFormulaInitiatingValues(mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, ExternalloginHelper::csvCell($value));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerCsvCells')]
    public function testCsvValueRestoresWhatCsvCellWrote(mixed $value): void
    {
        $this->assertSame($value, ExternalloginHelper::csvValue(ExternalloginHelper::csvCell($value)));
    }

    public function testCsvValueLeavesAnOrdinaryLeadingQuoteAlone(): void
    {
        $this->assertSame("'quoted", ExternalloginHelper::csvValue("'quoted"));
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function providerCsvCells(): array
    {
        return [
            'formula' => ['=HYPERLINK("https://example.org")', "'=HYPERLINK(\"https://example.org\")"],
            'plus' => ['+1', "'+1"],
            'minus' => ['-1', "'-1"],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'tab' => ["\t=1", "'\t=1"],
            'full-width equals' => ['＝1', "'＝1"],
            'plain text' => ['alice', 'alice'],
            'email' => ['alice@example.com', 'alice@example.com'],
            'group ids' => ['2,8', '2,8'],
            'empty' => ['', ''],
            'null' => [null, null],
        ];
    }

    /**
     * Binds a cache that holds $stored (false: nothing cached) and returns what gets stored.
     *
     * @return \ArrayObject<int, string>
     */
    private function bindAliveCache(string|false $stored): \ArrayObject
    {
        $writes = new \ArrayObject();
        $cache = $this->createMock(\Joomla\CMS\Cache\Cache::class);
        $cache->method('get')->willReturn($stored);
        $cache->method('store')->willReturnCallback(function ($data) use ($writes) {
            $writes->append($data);

            return true;
        });
        $controller = $this->createMock(\Joomla\CMS\Cache\CacheController::class);
        $controller->cache = $cache;
        $factory = $this->createMock(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class);
        $factory->method('createCacheController')->willReturn($controller);

        $container = new \Joomla\DI\Container();
        $container->set(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class, fn () => $factory, true);
        Factory::$container = $container;

        return $writes;
    }

    public function testIsServerAliveProbesAndRemembersTheAnswer(): void
    {
        $writes = $this->bindAliveCache(false);

        $this->assertTrue(ExternalloginHelper::isServerAlive('cas.1', fn (): bool => true));
        $this->assertFalse(ExternalloginHelper::isServerAlive('cas.1', fn (): bool => false));
        $this->assertSame(['1', '0'], $writes->getArrayCopy());
    }

    public function testIsServerAliveStillProbesWhenTheCacheCannotBeUsed(): void
    {
        $cache = $this->createMock(\Joomla\CMS\Cache\Cache::class);
        $cache->method('get')->willReturn(false);
        $cache->method('store')->willThrowException(new \ValueError('Path must not be empty'));
        $controller = $this->createMock(\Joomla\CMS\Cache\CacheController::class);
        $controller->cache = $cache;
        $factory = $this->createMock(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class);
        $factory->method('createCacheController')->willReturnOnConsecutiveCalls(
            $controller,
            $this->throwException(new \RuntimeException('cache handler unavailable'))
        );
        $container = new \Joomla\DI\Container();
        $container->set(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class, fn () => $factory, true);
        Factory::$container = $container;

        $this->assertTrue(ExternalloginHelper::isServerAlive('cas.1', fn (): bool => true), 'store() failing');
        $this->assertFalse(ExternalloginHelper::isServerAlive('cas.1', fn (): bool => false), 'no cache at all');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerRememberedAnswers')]
    public function testIsServerAliveDoesNotProbeWhileAnAnswerIsRemembered(string $stored, bool $expected): void
    {
        $this->bindAliveCache($stored);

        $alive = ExternalloginHelper::isServerAlive('cas.1', function (): bool {
            $this->fail('The provider must not be probed while an answer is remembered.');
        });

        $this->assertSame($expected, $alive);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function providerRememberedAnswers(): array
    {
        return ['alive' => ['1', true], 'down' => ['0', false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerOrigins')]
    public function testIsSameOriginComparesSchemeHostAndPort(string $url, bool $expected): void
    {
        $this->assertSame($expected, ExternalloginHelper::isSameOrigin($url, 'https://example.com/joomla/'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function providerOrigins(): array
    {
        return [
            'same site' => ['https://example.com/joomla/index.php?a=b', true],
            'default port written out' => ['https://example.com:443/', true],
            'host in another case' => ['https://EXAMPLE.com/', true],
            'origin that is a prefix of the site' => ['https://example.co?x', false],
            'site as a subdomain label' => ['https://example.com.evil.example/', false],
            'site in the user part' => ['https://example.com@evil.example/', false],
            'backslash before the real host' => ['https://evil.example\\@example.com/', false],
            'other scheme' => ['http://example.com/', false],
            'other port' => ['https://example.com:8443/', false],
            'not a URL' => ['index.php', false],
        ];
    }
}
