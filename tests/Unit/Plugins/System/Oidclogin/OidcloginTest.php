<?php

namespace Tests\Unit\Plugins\System\Oidclogin;

use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Authentication\AuthenticationResponse;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\PasswordField;
use Joomla\Component\Externallogin\Administrator\Authentication\ExternalAuthenticationResponse;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Event;
use Joomla\Plugin\System\Oidclogin\Extension\Oidclogin;
use Joomla\Plugin\System\Oidclogin\Field\SecretField;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Traits\TestDatabaseTrait;

/**
 * Exercises Oidclogin::onExternalLogin() — the dot-path claims-extraction
 * logic that turns merged ID Token + UserInfo claims into an
 * AuthenticationResponse.
 *
 * Constructed via ReflectionClass::newInstanceWithoutConstructor() to skip
 * CMSPlugin's language-loading/log-registration constructor, and with
 * $claims/$server pre-seeded directly — no live IdP, HTTP, or JWT
 * verification runs as part of this test.
 */
#[CoversClass(Oidclogin::class)]
class OidcloginTest extends TestCase
{
    use TestDatabaseTrait;

    protected function setUp(): void
    {
        // The email_verified denial branch calls Text::_(...), which goes through
        // Factory::getLanguage(). Stub Factory::$language so unit tests never hit the
        // createLanguage() path (needs JPATH_CONFIGURATION / a full CMS bootstrap).
        Factory::$language = new class {
            public function _($string, $jsSafe = false, $interpretBackSlashes = true): string
            {
                return $string;
            }
        };
    }

    protected function tearDown(): void
    {
        // Keep TestDatabaseTrait's container reset — class tearDown replaces the trait method.
        Factory::$container = null;
        Factory::$language = null;
    }

    /**
     * Builds an Oidclogin instance with $claims/$server pre-set via
     * reflection, ready to call onExternalLogin() on directly.
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $params
     */
    private function createPlugin(array $claims, array $params, int $serverId = 5): Oidclogin
    {
        $reflection = new ReflectionClass(Oidclogin::class);
        $plugin = $reflection->newInstanceWithoutConstructor();

        $server = (object) ['id' => $serverId, 'params' => new Registry($params)];

        foreach (['claims' => $claims, 'server' => $server] as $property => $value) {
            $reflectionProperty = $reflection->getProperty($property);
            $reflectionProperty->setValue($plugin, $value);
        }

        return $plugin;
    }

    private function dispatch(Oidclogin $plugin, AuthenticationResponse $response): Event
    {
        $event = new Event('onExternalLogin', ['response' => $response]);
        $plugin->onExternalLogin($event);

        return $event;
    }

    private const BASE_CLAIMS = [
        'sub' => 'abc123',
        'preferred_username' => 'alice',
        'email' => 'alice@example.com',
        'name' => 'Alice Example',
    ];

    private const BASE_PARAMS = [
        'username_claim' => 'preferred_username',
        'email_claim' => 'email',
        'name_claim' => 'name',
    ];

    public function testExtractsUsernameEmailAndFullnameFromTheMergedClaims(): void
    {
        $plugin = $this->createPlugin(self::BASE_CLAIMS, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertSame('alice', $response->username);
        $this->assertSame('alice@example.com', $response->email);
        $this->assertSame('Alice Example', $response->fullname);
        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame('system.oidclogin', $response->type);
        $this->assertContains(true, $event->getArgument('result', []));
    }

    public function testResolvesNestedDotPathClaims(): void
    {
        $claims = [
            'identity' => ['username' => 'bob', 'contact' => ['email' => 'bob@example.com']],
            'name' => 'Bob Example',
        ];
        $params = [
            'username_claim' => 'identity.username',
            'email_claim' => 'identity.contact.email',
            'name_claim' => 'name',
        ];

        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame('bob', $response->username);
        $this->assertSame('bob@example.com', $response->email);
    }

    /**
     * Joomla rejects <, >, ", ', %, ;, (, ), &, \ in a username. In username mode the username
     * claim chooses the account, so removing those characters would let "ad;min" log in as
     * "admin": the login is denied instead.
     */
    public function testUsernameWithCharactersJoomlaRejectsIsDeniedInUsernameMode(): void
    {
        $claims = ['preferred_username' => 'ad;min'] + self::BASE_CLAIMS;

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_DENIED, $response->status);
        $this->assertContains(true, $event->getArgument('result', []));
        $this->assertNotSame('', (string) $response->error_message);
    }

    /**
     * In subject mode the verified issuer + subject choose the account and the username claim
     * only names it, so the characters are still removed.
     */
    public function testSanitizesUsernameInSubjectMode(): void
    {
        $claims = ['iss' => 'https://idp.example', 'preferred_username' => "a'b\"c&d"] + self::BASE_CLAIMS;

        $plugin = $this->createPlugin($claims, ['binding_mode' => 'subject'] + self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame('abcd', $response->username);
    }

    public function testSanitizesEmailButNotFullname(): void
    {
        // email_claim strips <, >, ", ', %, ;, (, ), &, \ from the resolved value; name_claim
        // does not go through that filter.
        $claims = [
            'email' => "a'b\"c&d",
            'name' => "a'b\"c&d",
        ] + self::BASE_CLAIMS;

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame('alice', $response->username);
        $this->assertSame('abcd', $response->email);
        $this->assertSame('a\'b"c&d', $response->fullname);
    }

    public function testFallsBackToUsernameWhenNameClaimIsUnresolvable(): void
    {
        $claims = ['preferred_username' => 'alice', 'email' => 'alice@example.com'];

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame('alice', $response->fullname);
    }

    public function testMissingUsernameClaimPreventsLoginWithoutAddingAResult(): void
    {
        $claims = ['email' => 'alice@example.com', 'name' => 'Alice Example'];

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertNotSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame([], $event->getArgument('result', []));
    }

    public function testMissingEmailClaimPreventsLoginWithoutAddingAResult(): void
    {
        $claims = ['preferred_username' => 'alice', 'name' => 'Alice Example'];

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertNotSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame([], $event->getArgument('result', []));
    }

    public function testExplicitlyUnverifiedEmailDeniesLoginAndClaimsTheAttempt(): void
    {
        $claims = self::BASE_CLAIMS + ['email_verified' => false];

        $plugin = $this->createPlugin($claims, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        // Must claim the attempt (non-empty result) so authentication/externallogin stops
        // propagation and the core authentication/joomla plugin cannot overwrite the denial
        // with "Empty password not allowed." (#249-class bug on the email_verified deny path).
        $this->assertSame(Authentication::STATUS_DENIED, $response->status);
        $this->assertContains(true, $event->getArgument('result', []));
        $this->assertNotSame('', (string) $response->error_message);
        $this->assertStringNotContainsStringIgnoringCase('Empty password', (string) $response->error_message);
    }

    public function testMissingEmailVerifiedClaimDeniesWhenUsernameIsEmail(): void
    {
        // Production default username_claim is email: missing email_verified must fail closed (audit F-04).
        $params = ['username_claim' => 'email', 'email_claim' => 'email', 'name_claim' => 'name'];
        $plugin = $this->createPlugin(self::BASE_CLAIMS, $params);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_DENIED, $response->status);
        $this->assertContains(true, $event->getArgument('result', []));
    }

    public function testMissingEmailVerifiedAllowedWhenAdminOptsIn(): void
    {
        $params = [
            'username_claim' => 'email',
            'email_claim' => 'email',
            'name_claim' => 'name',
            'allow_unverified_email' => 1,
        ];
        $plugin = $this->createPlugin(self::BASE_CLAIMS, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame('alice@example.com', $response->username);
    }

    public function testMissingEmailVerifiedSucceedsWhenUsernameIsNotEmailClaim(): void
    {
        // BASE_PARAMS uses preferred_username — email_verified absence is allowed.
        $plugin = $this->createPlugin(self::BASE_CLAIMS, self::BASE_PARAMS);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame('alice', $response->username);
    }

    public function testExplicitlyVerifiedEmailStillSucceeds(): void
    {
        $params = ['username_claim' => 'email', 'email_claim' => 'email', 'name_claim' => 'name'];
        $claims = self::BASE_CLAIMS + ['email_verified' => true];

        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame('alice@example.com', $response->username);
    }

    public function testUsesCustomConfiguredClaimNames(): void
    {
        $claims = ['sub' => 'x', 'upn' => 'carol', 'mail' => 'carol@example.com', 'display_name' => 'Carol Example'];
        $params = ['username_claim' => 'upn', 'email_claim' => 'mail', 'name_claim' => 'display_name'];

        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame('carol', $response->username);
        $this->assertSame('carol@example.com', $response->email);
        $this->assertSame('Carol Example', $response->fullname);
    }

    public function testGroupsClaimEmptyLeavesGroupsUnset(): void
    {
        $plugin = $this->createPlugin(self::BASE_CLAIMS, self::BASE_PARAMS + ['groups_claim' => '']);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertFalse(isset($response->groups));
    }

    /**
     * A page the provider returned to after a failed login still carries its response in the
     * query. Sent back as the next redirect_uri, it fails the provider's redirect URI check, and
     * its error would reject that login's own callback (#331).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('providerRedirectUris')]
    public function testWithoutCallbackParamsDropsTheProviderResponse(string $url, string $expected): void
    {
        $this->assertSame($expected, Oidclogin::withoutCallbackParams($url));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providerRedirectUris(): array
    {
        return [
            'failed silent login' => [
                'https://example.test/?error=login_required&state=abc&iss=https%3A%2F%2Fidp.test',
                'https://example.test/',
            ],
            'other query kept' => [
                'https://example.test/index.php?option=com_content&error=access_denied&error_description=no&session_state=x',
                'https://example.test/index.php?option=com_content',
            ],
            'clean url untouched' => [
                'https://example.test/administrator/index.php?server=2&amp;option=com_login',
                'https://example.test/administrator/index.php?server=2&amp;option=com_login',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerCallbackErrors')]
    public function testErrorCodeForLogKeepsOnlyAShortErrorCode(string $error, string $expected): void
    {
        $this->assertSame($expected, Oidclogin::errorCodeForLog($error));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providerCallbackErrors(): array
    {
        return [
            'no error' => ['', ''],
            'registered code' => ['login_required', 'login_required'],
            'free text' => ['<script>alert(1)</script> lots of attacker text', 'unrecognised error code'],
            'too long' => [str_repeat('a', 65), 'unrecognised error code'],
            'trailing line break' => ["login_required\n", 'unrecognised error code'],
            'line break' => ["access_denied\nforged log line", 'unrecognised error code'],
        ];
    }

    public function testFormatClaimsForLogEncodesClaimsAsJson(): void
    {
        $json = Oidclogin::formatClaimsForLog([
            'sub' => 'abc',
            'email' => 'alice@example.com',
            'email_verified' => true,
            'realm_access' => ['roles' => ['user']],
        ]);

        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded);
        $this->assertSame('alice@example.com', $decoded['email']);
        $this->assertSame(['user'], $decoded['realm_access']['roles']);
    }

    public function testFormatClaimsForLogRedactsCredentialShapedKeys(): void
    {
        $json = Oidclogin::formatClaimsForLog([
            'sub' => 'abc',
            'access_token' => 'should-not-appear',
            'nested' => ['id_token' => 'also-secret', 'name' => 'ok'],
        ]);

        $this->assertStringNotContainsString('should-not-appear', $json);
        $this->assertStringNotContainsString('also-secret', $json);

        $decoded = json_decode($json, true);
        $this->assertSame('[redacted]', $decoded['access_token']);
        $this->assertSame('[redacted]', $decoded['nested']['id_token']);
        $this->assertSame('ok', $decoded['nested']['name']);
    }

    public function testGroupsClaimMissingFromClaimsGrantsNoGroups(): void
    {
        // Group mapping is configured, so a missing claim is "no groups" (an empty array),
        // not "unknown" (null): autoupdate must then drop the groups the user had before.
        $params = self::BASE_PARAMS + ['groups_claim' => 'realm_access.roles'];
        $plugin = $this->createPlugin(self::BASE_CLAIMS, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame([], $response->groups);
    }

    public function testGroupsClaimResolvesNestedKeycloakRealmAccessRolesShape(): void
    {
        // Keycloak's default claim shape: realm_access.roles, a flat array of role names.
        $query = $this->createMockQuery();
        $query->method('leftJoin')->willReturnSelf();

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('quote')->willReturnCallback(fn ($text) => "'" . $text . "'");
        $database->method('getQuery')->willReturn($query);
        $database->method('loadColumn')->willReturn([5]);

        $this->bindDatabase($database);

        $claims = self::BASE_CLAIMS + ['realm_access' => ['roles' => ['Public/Editors']]];
        $params = self::BASE_PARAMS + ['groups_claim' => 'realm_access.roles', 'group_separator' => '/'];
        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame([5], $response->groups);
    }

    /**
     * @return iterable<string, array{string, int|null, array<string>}>
     */
    public static function numericGroupProvider(): iterable
    {
        yield 'existing group' => ['7', 7, ['7']];
        yield 'missing group' => ['999', null, []];
    }

    #[DataProvider('numericGroupProvider')]
    public function testNumericGroupWhenGroupIntegerEnabled(string $group, ?int $databaseResult, array $expectedGroups): void
    {
        $query = $this->createMockQuery();

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('getQuery')->willReturn($query);
        $database->method('loadResult')->willReturn($databaseResult);

        $this->bindDatabase($database);

        $claims = self::BASE_CLAIMS + ['roles' => [$group]];
        $params = self::BASE_PARAMS + ['groups_claim' => 'roles', 'group_integer' => 1];
        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame($expectedGroups, $response->groups);
    }

    public function testGroupSeparatorControlsHowStringGroupsAreSplit(): void
    {
        $query = $this->createMockQuery();
        $query->method('leftJoin')->willReturnSelf();

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('quote')->willReturnCallback(fn ($text) => "'" . $text . "'");
        $database->method('getQuery')->willReturn($query);
        $database->method('loadColumn')->willReturn([9]);

        $this->bindDatabase($database);

        $claims = self::BASE_CLAIMS + ['roles' => ['Public:Editors']];
        $params = self::BASE_PARAMS + ['groups_claim' => 'roles', 'group_separator' => ':'];
        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $this->dispatch($plugin, $response);

        $this->assertSame([9], $response->groups);
    }

    public function testGroupValuesWithNoMatchingJoomlaGroupStillSucceedsWithEmptyGroups(): void
    {
        $query = $this->createMockQuery();
        $query->method('leftJoin')->willReturnSelf();

        $database = $this->createMock(DatabaseInterface::class);
        $database->method('quote')->willReturnCallback(fn ($text) => "'" . $text . "'");
        $database->method('getQuery')->willReturn($query);
        $database->method('loadColumn')->willReturn([]);

        $this->bindDatabase($database);

        $claims = self::BASE_CLAIMS + ['roles' => ['no-such-group']];
        $params = self::BASE_PARAMS + ['groups_claim' => 'roles'];
        $plugin = $this->createPlugin($claims, $params);
        $response = new ExternalAuthenticationResponse();

        $event = $this->dispatch($plugin, $response);

        $this->assertSame(Authentication::STATUS_SUCCESS, $response->status);
        $this->assertSame([], $response->groups);
        $this->assertContains(true, $event->getArgument('result', []));
    }

    public function testKeepStoredSecretFillsABlankSubmittedSecret(): void
    {
        $data = ['id' => 5, 'params' => ['client_id' => 'joomla', 'client_secret' => '']];

        $this->assertSame('stored', Oidclogin::keepStoredSecret($data, 'stored')['params']['client_secret']);

        unset($data['params']['client_secret']);
        $this->assertSame('stored', Oidclogin::keepStoredSecret($data, 'stored')['params']['client_secret']);
    }

    public function testKeepStoredSecretKeepsANewlySubmittedSecret(): void
    {
        $data = ['id' => 5, 'params' => ['client_secret' => 'rotated']];

        $this->assertSame('rotated', Oidclogin::keepStoredSecret($data, 'stored')['params']['client_secret']);
    }

    public function testKeepStoredSecretLeavesDataAloneWithoutAStoredSecret(): void
    {
        $data = ['id' => 0, 'params' => ['client_secret' => '']];

        $this->assertSame($data, Oidclogin::keepStoredSecret($data, ''));
        $this->assertSame(['id' => 5], Oidclogin::keepStoredSecret(['id' => 5], 'stored'));
    }

    /**
     * The form's validation and rendering need a booted Joomla application (covered by E2E);
     * these assertions pin the declarations that drive them.
     */
    private function serverFormField(string $name): \SimpleXMLElement
    {
        $xml = simplexml_load_file(dirname(__DIR__, 5) . '/src/plugins/system/oidclogin/forms/oidc.xml');
        $fields = $xml->xpath('//field[@name="' . $name . '"]');
        $this->assertCount(1, $fields);

        return $fields[0];
    }

    public function testClientSecretIsAWriteOnlyRequiredSecretField(): void
    {
        $field = $this->serverFormField('client_secret');

        $this->assertSame('secret', (string) $field['type']);
        $this->assertSame('true', (string) $field['required'], 'A new server must still require a secret');

        $fieldset = $field->xpath('parent::fieldset')[0];
        $this->assertSame('Joomla\\Plugin\\System\\Oidclogin\\Field', (string) $fieldset['addfieldprefix']);
        $this->assertTrue(is_subclass_of(SecretField::class, PasswordField::class));
    }

    public function testIssuerFieldOnlyAcceptsHttps(): void
    {
        $field = $this->serverFormField('issuer');

        $this->assertSame('url', (string) $field['validate']);
        $this->assertSame('https', (string) $field['schemes']);
    }
}
