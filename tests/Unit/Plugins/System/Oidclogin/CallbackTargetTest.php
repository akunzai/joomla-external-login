<?php

namespace Tests\Unit\Plugins\System\Oidclogin;

use Joomla\Plugin\System\Oidclogin\Session\CallbackTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CallbackTarget::class)]
class CallbackTargetTest extends TestCase
{
    private const ROOT = 'https://example.test/joomla/';

    public function testCanonicalCallbacksRespectTheInstallationPathAndClient(): void
    {
        self::assertSame(self::ROOT, CallbackTarget::callback(self::ROOT, false, 7));
        self::assertSame(self::ROOT . 'administrator/index.php?server=7', CallbackTarget::callback(self::ROOT, true, 7));
    }

    public function testPreservesLocalPathAndQueryAndRemovesProtocolCredentials(): void
    {
        self::assertSame(self::ROOT . 'articles?Itemid=12', CallbackTarget::validate(self::ROOT . 'articles?Itemid=12&code=secret&state=state&access_token=token#fragment', self::ROOT, false));
        self::assertSame(self::ROOT . 'administrator/index.php?option=com_content', CallbackTarget::validate(self::ROOT . 'administrator/index.php?option=com_content', self::ROOT, true));
    }

    public function testRejectsExternalAmbiguousAndCrossClientDestinations(): void
    {
        foreach ([
            'https://evil.test/joomla/',
            'https://example.test:8443/joomla/',
            'http://example.test/joomla/',
            'https://user:password@example.test/joomla/',
            '//example.test/joomla/',
            self::ROOT . '../administrator/',
            self::ROOT . '%2e%2e/administrator/',
            self::ROOT . 'administrator%2findex.php',
            self::ROOT . '%252e%252e/administrator/',
            self::ROOT . 'administrator/index.php',
            self::ROOT . 'path\\evil',
            self::ROOT . 'path%0d%0aLocation:evil',
            self::ROOT . 'path?q=%09tab',
            self::ROOT . 'my page',
            'https://example.test/joomla-evil/',
            'https://example.test/elsewhere/',
        ] as $target) {
            self::assertNull(CallbackTarget::validate($target, self::ROOT, false), $target);
        }

        self::assertNull(CallbackTarget::validate(self::ROOT . 'index.php', self::ROOT, true));
    }

    public function testAdministratorReturnRemovesDispatchServerAndHtmlEscaping(): void
    {
        self::assertSame(
            self::ROOT . 'administrator/index.php?option=com_content&view=articles',
            CallbackTarget::validate(self::ROOT . 'administrator/index.php?option=com_content&amp;view=articles&amp;server=7', self::ROOT, true)
        );
    }

    public function testPreservesUtf8PathsAndEncodedQueryValues(): void
    {
        self::assertSame(self::ROOT . '%E6%96%87%E7%AB%A0?search=a%26b', CallbackTarget::validate(self::ROOT . '%E6%96%87%E7%AB%A0?search=a%26b', self::ROOT, false));
        self::assertSame(self::ROOT . '文章', CallbackTarget::validate(self::ROOT . '文章', self::ROOT, false));
        self::assertSame(self::ROOT . 'my%20page?search=a%20b', CallbackTarget::validate(self::ROOT . 'my%20page?search=a%20b', self::ROOT, false));
    }
}
