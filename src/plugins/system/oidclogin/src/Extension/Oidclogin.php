<?php

/**
 * @author      Charley Wu <akunzai@gmail.com>
 * @copyright   Copyright (C) 2008-2026 Christophe Demko, Ioannis Barounis, Alexandre Gandois, Charley Wu. All rights reserved.
 * @license     GNU General Public License, version 2. http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @link        https://github.com/akunzai/joomla-external-login
 */

namespace Joomla\Plugin\System\Oidclogin\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Authentication\AuthenticationResponse;
use Joomla\CMS\Cache\CacheController;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Event\Model\BeforeValidateDataEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Result\ResultAwareInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Externallogin\Administrator\Authentication\ExternalAuthenticationResponse;
use Joomla\Component\Externallogin\Administrator\Authentication\SubjectBinding;
use Joomla\Component\Externallogin\Administrator\Helper\ExternalloginHelper;
use Joomla\Component\Externallogin\Administrator\Model\ServersModel;
use Joomla\Component\Externallogin\Administrator\Service\Logger\ExternalloginLogEntry;
use Joomla\Component\Externallogin\Administrator\Table\ServerTable;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Http\Http;
use Joomla\Http\HttpFactory;
use Joomla\Plugin\System\Oidclogin\Claims\ClaimsResolver;
use Joomla\Plugin\System\Oidclogin\Claims\IdTokenClaimsValidator;
use Joomla\Plugin\System\Oidclogin\Discovery\DiscoveryValidator;
use Joomla\Plugin\System\Oidclogin\Jwk\JwkConverter;
use Joomla\Plugin\System\Oidclogin\Session\CallbackTarget;
use Joomla\Plugin\System\Oidclogin\Session\LoginTransactions;
use Joomla\Registry\Registry;
use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use Lcobucci\JWT\Signer\Rsa\Sha512;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use RuntimeException;
use Throwable;

/**
 * External Login - OIDC (OpenID Connect) plugin.
 *
 * @since 5.2.0
 */
class Oidclogin extends CMSPlugin
{
    /**
     * Query parameters a provider adds to the redirect_uri when it answers an authorization request.
     */
    private const CALLBACK_PARAMS = ['code', 'state', 'error', 'error_description', 'session_state', 'iss'];

    /**
     * @var ServerTable|null
     */
    protected $server;

    /**
     * The merged ID Token + UserInfo claims for the current login attempt.
     *
     * @var array<string, mixed>
     */
    protected array $claims = [];

    /**
     * The externallogin server row bound to the user being logged out, captured by
     * onUserLogout (before Joomla destroys the session) for onUserAfterLogout to redirect with,
     * once the local session is already gone.
     *
     * @var object|null
     */
    protected $logoutServer;

    /**
     * The id_token retained from the user's OIDC login, captured by onUserLogout from session
     * state before Joomla's own onUserLogout listener destroys it.
     */
    protected ?string $logoutIdToken = null;

    /**
     * Constructor.
     *
     * @param DispatcherInterface $dispatcher The event dispatcher
     * @param array $config An array that holds the plugin configuration
     */
    public function __construct(DispatcherInterface $dispatcher, array $config = [])
    {
        parent::__construct($dispatcher, $config);
        $this->loadLanguage();
        require_once JPATH_ADMINISTRATOR . '/components/com_externallogin/src/Service/Logger/ExternalloginLogger.php';
        Log::addLogger(
            ['logger' => 'externallogin', 'db_table' => '#__externallogin_logs', 'plugin' => 'system-oidclogin'],
            Log::ALL,
            [
                'system-oidclogin-autologin',
                'system-oidclogin-login',
                'system-oidclogin-logout',
                'system-oidclogin-verify',
                'system-oidclogin-discovery',
                'system-oidclogin-groups',
                'system-oidclogin-claims',
            ]
        );
    }

    /**
     * Get icons.
     */
    public function onGetIcons(Event $event): void
    {
        /** @var CMSApplication */
        $app = Factory::getApplication();
        $context = $event->getArgument('context');
        if ($context == 'com_externallogin') {
            // Ensure language is loaded for translation
            $this->loadLanguage();
            $wa = $app->getDocument()->getWebAssetManager();
            $wa->addInlineStyle(
                '.icon-oidclogin {'
                    . 'width: 48px;'
                    . 'height: 48px;'
                    . 'background-image: url(../media/plg_system_oidclogin/images/administrator/icon-48-oidclogin.png);'
                    . 'background-position: center center;'
                    . '}'
            );
            $result   = $event->getArgument('result', []);
            $result[] = [
                [
                    'image'  => 'icon-oidclogin',
                    'link'   => Route::_('index.php?option=com_externallogin&task=server.add&plugin=system.oidclogin'),
                    'alt'    => Text::_('PLG_SYSTEM_OIDCLOGIN_ALT'),
                    'text'   => Text::_('PLG_SYSTEM_OIDCLOGIN_TEXT'),
                    'target' => '_parent',
                ],
            ];

            if ($event instanceof ResultAwareInterface) {
                $event->addResult($result);
            } else {
                $event->setArgument('result', $result);
            }
        }
    }

    /**
     * Get option.
     */
    public function onGetOption(Event $event): void
    {
        $context = $event->getArgument('context');

        if ($context == 'com_externallogin') {
            // Ensure language is loaded for translation
            $this->loadLanguage();
            $result   = $event->getArgument('result', []);
            $result[] = ['value' => 'system.oidclogin', 'text' => 'PLG_SYSTEM_OIDCLOGIN_OPTION'];

            if ($event instanceof ResultAwareInterface) {
                $event->addResult($result);
            } else {
                $event->setArgument('result', $result);
            }
        }
    }

    /**
     * Prepare Form.
     */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();

        if ($form->getName() != 'com_externallogin.server.system.oidclogin') {
            return;
        }

        // Ensure language is loaded for form labels
        $this->loadLanguage();
        Form::addFormPath(dirname(__DIR__, 2) . '/forms');
        $form->loadFile('oidc', false);

        // The stored client secret is never rendered, so on an existing server a blank field
        // means "keep it" and must not be blocked as a missing required value.
        if (self::getServerId($event->getData()) > 0) {
            $form->setFieldAttribute('client_secret', 'required', 'false', 'params');
        }
    }

    /**
     * Before validating a submitted server form: a blank client secret on an existing
     * server keeps the stored one (the form never renders it, see SecretField).
     * A new server still fails the field's required validation.
     */
    public function onContentBeforeValidateData(BeforeValidateDataEvent $event): void
    {
        $form = $event->getArgument('subject');

        if (!$form instanceof Form || $form->getName() !== 'com_externallogin.server.system.oidclogin') {
            return;
        }

        $data = $event->getArgument('data');

        if (!is_array($data)) {
            return;
        }

        $serverID = self::getServerId($data);

        if ($serverID <= 0) {
            return;
        }

        /** @var CMSApplication */
        $app = Factory::getApplication();
        /** @var MVCFactoryServiceInterface */
        $component = $app->bootComponent('com_externallogin');
        /** @var ServerTable|bool $server */
        $server = $component->getMVCFactory()->createTable('Server', 'Administrator');

        if (!$server || !$server->load($serverID) || $server->plugin !== 'system.oidclogin') {
            return;
        }

        $event->updateData(self::keepStoredSecret($data, (string) $server->params->get('client_secret', '')));
    }

    /**
     * Fill a blank submitted client secret from the stored one.
     * Public for unit tests — not an extension API.
     *
     * @param array<string, mixed> $data the submitted server form data
     *
     * @return array<string, mixed>
     *
     * @since 5.2.1
     */
    public static function keepStoredSecret(array $data, string $storedSecret): array
    {
        $params = $data['params'] ?? null;

        if (!is_array($params) || $storedSecret === '') {
            return $data;
        }

        if (!isset($params['client_secret']) || $params['client_secret'] === '') {
            $params['client_secret'] = $storedSecret;
            $data['params'] = $params;
        }

        return $data;
    }

    /**
     * Server id from form data (array or object), falling back to the request's "id".
     *
     * @param mixed $data
     */
    private static function getServerId($data): int
    {
        $id = is_array($data) ? ($data['id'] ?? null) : (is_object($data) ? ($data->id ?? null) : null);

        if (is_numeric($id) && (int) $id > 0) {
            return (int) $id;
        }

        return (int) Factory::getApplication()->getInput()->getInt('id', 0);
    }

    /**
     * Get Login URL.
     *
     * Redirects to the IdP's discovered authorization_endpoint using
     * Authorization Code Flow with PKCE. The state/nonce/code_verifier for
     * this attempt are stored in the Joomla session (user state), not the
     * database — they are one-time values for the return leg only.
     */
    public function onGetLoginUrl(Event $event): void
    {
        $server = $event->getArgument('subject');

        if (!$server || $server->plugin != 'system.oidclogin') {
            return;
        }

        /** @var Registry $params */
        $params = $server->params;
        $service = $event->getArgument('service');

        if ($service instanceof Uri) {
            $service = (string) $service;
        }

        $url = $this->buildAuthorizationUrl($params, $server->id, (string) $service);

        if ($url === null) {
            return;
        }

        $this->log($params, 'log_login', 'system-oidclogin-login', 'Redirecting to authorization endpoint on server ' . $server->id, Log::INFO);

        if ($event instanceof ResultAwareInterface) {
            $event->addResult($url);
        } else {
            $event->setArgument('result', $url);
        }
    }

    /**
     * After initialise event.
     *
     * 1. Autologin — when a guest has no OIDC callback in flight, redirect once
     *    per session to a published, autologin-enabled OIDC server using
     *    prompt=none (OIDC silent authentication).
     * 2. Callback — when the IdP returns a code/error, exchange the code for
     *    tokens, verify the ID Token, merge UserInfo claims, and rewire the
     *    request so Joomla's own login machinery picks it up.
     */
    public function onAfterInitialise(): void
    {
        // Ensure language is loaded for translation (early-lifecycle timing gap, issue #251)
        $this->loadLanguage();

        /** @var CMSApplication */
        $app = Factory::getApplication();
        $user = $app->getIdentity();

        if (!$user->guest) {
            return;
        }

        $input = $app->getInput();
        $code = $input->get('code', '', 'RAW');
        $state = $input->get('state', '', 'RAW');
        $error = $input->get('error', '', 'RAW');
        $serverID = $app->isClient('administrator') ? $input->get('server') : $app->getUserState('com_externallogin.server');
        /** @var MVCFactoryServiceInterface */
        $component = $app->bootComponent('com_externallogin');
        $mvcFactory = $component->getMVCFactory();

        // No OIDC callback in flight — try autologin (once per session per server).
        if (!$code && !$error) {
            if (!$serverID) {
                /** @var ServersModel $model */
                $model = $mvcFactory->createModel('Servers', 'Administrator', ['ignore_request' => true]);

                if (!$model) {
                    return;
                }

                $model->setState('filter.published', 1);
                $model->setState('filter.plugin', 'system.oidclogin');
                $model->setState('list.start', 0);
                $model->setState('list.limit', 0);
                $model->setState('list.ordering', 'a.ordering');
                $model->setState('list.direction', 'ASC');
                $servers = $model->getItems();

                foreach ($servers as $server) {
                    $params = new Registry($server->params);
                    $serverID = $server->id;

                    if (boolval($params->get('autologin')) && !$app->getUserState('system.oidclogin.autologin.' . $server->id)) {
                        $alive = ExternalloginHelper::isServerAlive(
                            'oidc.' . $server->id . '.' . $params->get('issuer'),
                            fn (): bool => $this->verifyServerIsAlive($params)
                        );

                        if (!$alive) {
                            $this->log(
                                $params,
                                'log_verify',
                                'system-oidclogin-verify',
                                'Unsuccessful verification of server ' . $serverID,
                                Log::WARNING
                            );

                            continue;
                        }

                        $this->log(
                            $params,
                            'log_verify',
                            'system-oidclogin-verify',
                            'Successful verification of server ' . $serverID,
                            Log::INFO
                        );

                        $service = (string) Uri::getInstance();
                        // prompt=none: silent auth when the IdP already has a session; otherwise
                        // the IdP returns error=login_required and we do not retry this session.
                        $url = $this->buildAuthorizationUrl($params, $server->id, $service, true);

                        if ($url === null) {
                            continue;
                        }

                        $this->log(
                            $params,
                            'log_autologin',
                            'system-oidclogin-autologin',
                            'Trying autologin on server ' . $serverID,
                            Log::INFO
                        );

                        $app->setUserState('com_externallogin.server', $server->id);
                        $app->setUserState('system.oidclogin.autologin.' . $server->id, 1);
                        $app->redirect($url, 302);

                        break;
                    }
                }

                return;
            }

            // serverID is set but no callback arrived — the visitor cancelled, the IdP was
            // unreachable after the probe, or a prior attempt left residual state. Log when
            // log_autologin is on (can fire on every subsequent guest request with residual
            // com_externallogin.server until the session ends).
            /** @var ServerTable|bool $server */
            $server = $mvcFactory->createTable('Server', 'Administrator');

            if ($server && $server->load($serverID) && $server->plugin == 'system.oidclogin') {
                $this->log(
                    $server->params,
                    'log_autologin',
                    'system-oidclogin-autologin',
                    'Autologin failed on server ' . $serverID,
                    Log::INFO
                );
            }

            return;
        }

        if (!$serverID) {
            return;
        }

        /** @var ServerTable|bool $server */
        $server = $mvcFactory->createTable('Server', 'Administrator');

        // A server that is not published accepts no logins, even for a callback whose login
        // started while it was still published (see Caslogin::onAfterInitialise).
        if (!$server || !$server->load($serverID) || $server->plugin != 'system.oidclogin' || (int) $server->published !== 1) {
            return;
        }

        /** @var Registry $params */
        $params = $server->params;
        // Consume only the transaction this callback's state belongs to: other pending logins
        // (another tab, a later manual login) survive a stale or forged callback, and the
        // consumed one cannot be replayed.
        $transactionsKey = 'system.oidclogin.transactions.' . $serverID;
        $stored = $app->getUserState($transactionsKey);
        [$transaction, $remaining] = LoginTransactions::consume(is_string($stored) ? $stored : null, (string) $state, time());
        $app->setUserState($transactionsKey, $remaining);

        $nonce = is_string($transaction['nonce'] ?? null) ? $transaction['nonce'] : '';
        $verifier = is_string($transaction['verifier'] ?? null) ? $transaction['verifier'] : '';
        $redirectUri = is_string($transaction['redirect_uri'] ?? null) ? $transaction['redirect_uri'] : '';

        $administrator = $app->isClient('administrator');

        if (isset($transaction['client']) && $transaction['client'] !== ($administrator ? 'administrator' : 'site')) {
            $this->log($params, 'log_login', 'system-oidclogin-login', 'Rejected OIDC callback on server ' . $serverID . ' (started on the other client)', Log::WARNING);

            return;
        }

        // With a fixed callback the provider returns every login to the same URL; the page the
        // login started from travels in the transaction instead (#327).
        $startPage = isset($transaction['return']) ? CallbackTarget::validate((string) $transaction['return'], Uri::root(), $administrator) : null;

        if ($transaction !== null && !$error && ($nonce === '' || $verifier === '' || $redirectUri === '')) {
            $this->log($params, 'log_login', 'system-oidclogin-login', 'Rejected OIDC callback on server ' . $serverID . ' (incomplete login transaction)', Log::WARNING);

            return;
        }

        if ($error || !$code || $transaction === null) {
            $error = self::errorCodeForLog($error);

            // prompt=none autologin failures surface as error=login_required (or interaction_required).
            if ($error && $app->getUserState('system.oidclogin.autologin.' . $serverID)) {
                $this->log(
                    $params,
                    'log_autologin',
                    'system-oidclogin-autologin',
                    'Autologin failed on server ' . $serverID . ': ' . $error,
                    Log::INFO
                );
            }

            $this->log(
                $params,
                'log_login',
                'system-oidclogin-login',
                'Rejected OIDC callback on server ' . $serverID . ($error ? (': ' . $error) : ' (state mismatch)'),
                Log::WARNING
            );

            // A failed or cancelled login, a silent autologin's login_required included, goes
            // back to where it started rather than staying on the fixed callback.
            if ($startPage !== null) {
                $app->redirect($startPage);
            }

            return;
        }

        $this->log($params, 'log_login', 'system-oidclogin-login', 'Attempt to login using authorization code on server ' . $serverID, Log::INFO);

        $discovery = $this->getDiscoveryDocument($params, $serverID);

        if ($discovery === null) {
            return;
        }

        $tokens = $this->exchangeCode($params, $discovery, (string) $code, $verifier, $redirectUri, $serverID);

        if ($tokens === null || empty($tokens['id_token']) || !is_string($tokens['id_token'])) {
            return;
        }

        $idTokenClaims = $this->verifyIdToken($params, $discovery, $tokens['id_token'], $nonce, $serverID);

        if ($idTokenClaims === null) {
            return;
        }

        $userInfoClaims = $this->fetchUserInfo($params, $discovery, (string) ($tokens['access_token'] ?? ''), $serverID);

        if ($userInfoClaims === null) {
            return;
        }

        $subjectError = IdTokenClaimsValidator::validateUserInfoSubject($idTokenClaims, $userInfoClaims);

        if ($subjectError !== null) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', $subjectError . ' on server ' . $serverID, Log::ERROR);

            return;
        }

        $this->claims = IdTokenClaimsValidator::merge($idTokenClaims, $userInfoClaims);
        $this->server = $server;

        // Opt-in claims dump (CAS log_xml parity): only after JWT/UserInfo verification, never raw tokens.
        if ($params->get('log_claims', 0)) {
            $this->log(
                $params,
                'log_claims',
                'system-oidclogin-claims',
                'Analyzing claims on server ' . $serverID . "\n" . self::formatClaimsForLog($this->claims),
                Log::INFO
            );
        }

        // Retained for RP-Initiated Logout's id_token_hint only when autologout is on. Must be read
        // back from session state during onUserLogout, before Joomla's own onUserLogout listener
        // destroys the session.
        $app->setUserState(
            'system.oidclogin.idtoken.' . $serverID,
            boolval($params->get('autologout')) ? $tokens['id_token'] : null
        );

        $service = $startPage !== null ? new Uri($startPage) : Uri::getInstance();

        foreach (self::CALLBACK_PARAMS as $var) {
            $service->delVar($var);
        }

        $query = $service->getQuery(true);
        $return = '';

        if (!empty($query) && count($query) === 1 && array_key_exists('Itemid', $query)) {
            $menu      = $app->getMenu();
            $menuEntry = $menu->getItem($query['Itemid']);

            if (!empty($menuEntry)) {
                $return = $menuEntry->link;
            }
        }

        if (!$return) {
            $return = 'index.php' . $service->toString(['query']);
        }

        if ($return == 'index.php?option=com_login') {
            $return = 'index.php';
        }

        $request = $input->getInputForRequestMethod();

        if ($app->isClient('administrator')) {
            $input->set('option', 'com_login');
            $input->set('task', 'login');
            $input->post->set(Session::getFormToken(), 1);
            $request->set('return', base64_encode($return));

            return;
        }

        $redirect = $params->get('redirect');

        if (!empty($redirect) && (!$params->get('noredirect') || $return != 'index.php')) {
            $return = 'index.php?Itemid=' . $redirect;
        } elseif ($startPage !== null) {
            // The query-only $return above drops a SEF path; the start page keeps it.
            $return = $startPage;
        }

        $input->set('option', 'com_users');
        $input->set('task', 'user.login');
        $request->set('Itemid', 0);
        $input->post->set(Session::getFormToken(), 1);
        $request->set('return', base64_encode($return));
    }

    /**
     * Claims this login attempt with an explicit denial rather than a silent early return.
     * Leaving result empty lets authentication/externallogin skip stopPropagation(), so a later
     * core plugin (authentication/joomla) overwrites the response with the misleading
     * "Empty password not allowed." message (same class of bug as #249).
     */
    private function deny(Event $event, AuthenticationResponse $response, ExternalAuthenticationResponse $extResponse, string $message): void
    {
        // @phpstan-ignore assign.propertyType
        $extResponse->status = Authentication::STATUS_DENIED;
        $extResponse->type = 'system.oidclogin';
        $extResponse->error_message = $message;

        if ($response !== $extResponse) {
            // @phpstan-ignore assign.propertyType
            $response->status = $extResponse->status;
            $response->type = $extResponse->type;
            $response->error_message = $extResponse->error_message;
        }

        $event->setArgument('response', $extResponse);

        if ($event instanceof ResultAwareInterface) {
            $event->addResult(true);
        } else {
            $results = $event->getArgument('result', []);
            $results[] = true;
            $event->setArgument('result', $results);
        }
    }

    /**
     * External Login event.
     */
    public function onExternalLogin(Event $event): void
    {
        /** @var AuthenticationResponse */
        $response = $event->getArgument('response');

        if (!$response || !$this->server) {
            return;
        }

        $extResponse = ExternalAuthenticationResponse::fromResponse($response);
        $server = $this->server;
        /** @var Registry $params */
        $params = $server->params;

        $username = ClaimsResolver::resolve($this->claims, (string) $params->get('username_claim', 'email'));
        $email = ClaimsResolver::resolve($this->claims, (string) $params->get('email_claim', 'email'));
        $fullname = ClaimsResolver::resolve($this->claims, (string) $params->get('name_claim', 'name'));

        if (!is_string($username) || $username === '' || !is_string($email) || $email === '') {
            $this->log($params, 'log_login', 'system-oidclogin-login', 'Missing username/email claim on server ' . $server->id, Log::WARNING);

            return;
        }

        // email_verified is the OIDC-standard signal that the provider confirmed the address.
        // username_claim defaults to email, so an unverified or missing claim can select which
        // Joomla account isActivatedForServer() matches. Policy:
        // - always deny email_verified === false;
        // - when username is taken from the email claim (default), also require
        //   email_verified === true unless admin opts into allow_unverified_email.
        // Providers that omit the claim must either verify email at the IdP and send true,
        // use a non-email username_claim, or enable allow_unverified_email.
        $usernameClaim = (string) $params->get('username_claim', 'email');
        $emailClaim = (string) $params->get('email_claim', 'email');
        $usernameFromEmailClaim = $usernameClaim === 'email' || $usernameClaim === $emailClaim;
        $allowUnverifiedEmail = boolval($params->get('allow_unverified_email', 0));
        $emailVerified = ClaimsResolver::resolve($this->claims, 'email_verified');
        $emailNotVerified = $emailVerified === false
            || ($usernameFromEmailClaim && !$allowUnverifiedEmail && $emailVerified !== true);

        if ($emailNotVerified) {
            $this->log(
                $params,
                'log_login',
                'system-oidclogin-login',
                'Unverified or missing email_verified claim on server ' . $server->id,
                Log::WARNING
            );

            $this->deny($event, $response, $extResponse, Text::_('PLG_SYSTEM_OIDCLOGIN_EMAIL_NOT_VERIFIED'));

            return;
        }

        // iss and sub are mandatory and verified in the ID token since 5.2.1, and the ID token's
        // values win the merge with UserInfo. Subject-mode servers bind accounts to them (ADR 0002).
        $issuer = $this->claims['iss'] ?? null;
        $subject = $this->claims['sub'] ?? null;

        if (is_string($issuer) && is_string($subject)) {
            if (SubjectBinding::isSubjectMode($params) && !SubjectBinding::fits($issuer, $subject)) {
                // Always logged: the denial is otherwise invisible to the administrator.
                Log::add(
                    new ExternalloginLogEntry(
                        'Issuer or subject longer than ' . SubjectBinding::MAX_LENGTH . ' characters on server ' . $server->id,
                        Log::WARNING,
                        'system-oidclogin-login'
                    )
                );
                $this->deny($event, $response, $extResponse, Text::_('PLG_SYSTEM_OIDCLOGIN_SUBJECT_TOO_LONG'));

                return;
            }

            $extResponse->issuer = $issuer;
            $extResponse->subject = $subject;
        }

        // Joomla rejects these characters in a username. Where the username claim chooses the
        // account (username mode), removing them would make two identities the provider keeps
        // apart reach the same account ("ad;min" and "admin"), so such a login is denied. In
        // subject mode the verified issuer + subject choose the account and the claim only
        // names it.
        $sanitizedUsername = str_replace(
            ['<', '>', '"', "'", '%', ';', '(', ')', '&', '\\'],
            '',
            $username
        );
        $isSubjectMode = $extResponse->issuer !== null && SubjectBinding::isSubjectMode($params);

        if ($sanitizedUsername !== $username && !$isSubjectMode) {
            $this->log(
                $params,
                'log_login',
                'system-oidclogin-login',
                'Username claim with characters that Joomla does not accept on server ' . $server->id,
                Log::WARNING
            );

            $this->deny($event, $response, $extResponse, Text::_('PLG_SYSTEM_OIDCLOGIN_USERNAME_NOT_ACCEPTED'));

            return;
        }

        // @phpstan-ignore assign.propertyType
        $extResponse->status = Authentication::STATUS_SUCCESS;
        $extResponse->server = $server;
        $extResponse->type = 'system.oidclogin';
        $extResponse->message = '';

        $extResponse->username = $sanitizedUsername;

        $extResponse->email = str_replace(
            ['<', '>', '"', "'", '%', ';', '(', ')', '&', '\\'],
            '',
            $email
        );

        $extResponse->fullname = is_string($fullname) ? $fullname : $extResponse->username;

        if ($response !== $extResponse) {
            // @phpstan-ignore assign.propertyType
            $response->status = $extResponse->status;
            $response->type = $extResponse->type;
            $response->username = $extResponse->username;
            $response->email = $extResponse->email;
            $response->fullname = $extResponse->fullname;
        }

        $event->setArgument('response', $extResponse);

        $groupsClaim = (string) $params->get('groups_claim', '');

        if ($groupsClaim === '') {
            if ($event instanceof ResultAwareInterface) {
                $event->addResult(true);
            } else {
                $results = $event->getArgument('result', []);
                $results[] = true;
                $event->setArgument('result', $results);
            }

            return;
        }

        $groupValues = ClaimsResolver::resolve($this->claims, $groupsClaim);

        if (!is_array($groupValues) || empty($groupValues)) {
            $this->log(
                $params,
                'log_groups',
                'system-oidclogin-groups',
                'Unsuccessful detection of groups for user "' . $extResponse->username . '" on server ' . $server->id,
                Log::WARNING
            );

            // Group mapping is configured, so an absent or empty claim means "no groups":
            // the bridge plugin must then drop previously mapped groups, not keep them.
            $extResponse->groups = [];

            if ($event instanceof ResultAwareInterface) {
                $event->addResult(true);
            } else {
                $results = $event->getArgument('result', []);
                $results[] = true;
                $event->setArgument('result', $results);
            }

            return;
        }

        $this->log(
            $params,
            'log_groups',
            'system-oidclogin-groups',
            'Successful detection of groups for user "' . $extResponse->username . '" on server ' . $server->id,
            Log::INFO
        );

        $extResponse->groups = [];

        foreach ($groupValues as $groupValue) {
            if (!is_scalar($groupValue)) {
                continue;
            }

            $group = (string) $groupValue;

            if ($group === '') {
                continue;
            }

            if (is_numeric($group) && $params->get('group_integer', 0)) {
                $this->log(
                    $params,
                    'log_groups',
                    'system-oidclogin-groups',
                    'Found integer group ' . $group . ' of groups for user "' . $extResponse->username . '" on server ' . $server->id,
                    Log::INFO
                );

                $dbo = Factory::getContainer()->get(DatabaseInterface::class);
                $query = $dbo->getQuery(true);
                $query->select('id')
                    ->from('#__usergroups')
                    ->where('id = ' . (int) $group);
                $dbo->setQuery($query);

                if ($dbo->loadResult()) {
                    $this->log(
                        $params,
                        'log_groups',
                        'system-oidclogin-groups',
                        'Added integer group ' . $group . ' of groups for user "' . $extResponse->username . '" on server ' . $server->id,
                        Log::INFO
                    );
                    $extResponse->groups[] = $group;
                }

                continue;
            }

            $this->log(
                $params,
                'log_groups',
                'system-oidclogin-groups',
                'Found string group(s) "' . $group . '" for user "' . $extResponse->username . '" on server ' . $server->id,
                Log::INFO
            );

            $newGroups = (array) ExternalloginHelper::getGroups($group, (string) $params->get('group_separator', ''));
            $extResponse->groups = array_merge($extResponse->groups, $newGroups);

            $message = empty($newGroups)
                ? 'No Joomla! groups found from "' . $group . '" on server ' . $server->id
                : 'Added groups (' . implode(',', $newGroups) . ') for user "' . $extResponse->username . '" on server ' . $server->id;
            $this->log($params, 'log_groups', 'system-oidclogin-groups', $message, Log::INFO);
        }

        $event->setArgument('response', $extResponse);

        if ($event instanceof ResultAwareInterface) {
            $event->addResult(true);
        } else {
            $results = $event->getArgument('result', []);
            $results[] = true;
            $event->setArgument('result', $results);
        }
    }

    /**
     * User logout event.
     *
     * Captures the externallogin server and retained id_token for the user being logged out,
     * while the session (and thus the id_token stored in it) is still intact — Joomla's own
     * onUserLogout listener destroys the session immediately after this event, before
     * onUserAfterLogout fires.
     *
     * @param array{id: int, username: string} $user
     * @param array<string, mixed> $options
     *
     * @return bool
     */
    public function onUserLogout($user, $options = [])
    {
        /** @var CMSApplication */
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);
        $query->select('a.*')
            ->from('#__externallogin_servers AS a')
            ->leftJoin('#__externallogin_users AS e ON e.server_id = a.id')
            ->where('a.plugin = ' . $db->quote('system.oidclogin'))
            ->where('e.user_id = ' . (int) $user['id']);
        $db->setQuery($query);
        $server = $db->loadObject();

        if (is_null($server)) {
            return true;
        }

        $params = new Registry($server->params);

        if (!boolval($params->get('autologout'))) {
            return true;
        }

        $idToken = $app->getUserState('system.oidclogin.idtoken.' . $server->id);

        if (!is_string($idToken) || $idToken === '') {
            return true;
        }

        $this->logoutServer = $server;
        $this->logoutIdToken = $idToken;

        return true;
    }

    /**
     * Redirect to the OIDC end_session_endpoint (RP-Initiated Logout) when a user logs out.
     *
     * Degrades to a local-only Joomla logout — never a hard failure — when autologout is off,
     * no id_token was captured, or the IdP's discovery document has no end_session_endpoint.
     */
    public function onUserAfterLogout($options)
    {
        /** @var CMSApplication */
        $app = Factory::getApplication();
        $local = $app->getInput()->get('local');

        if (isset($local) || $this->logoutServer === null || $this->logoutIdToken === null) {
            return true;
        }

        $server = $this->logoutServer;
        $params = new Registry($server->params);

        $this->log(
            $params,
            'log_logout',
            'system-oidclogin-logout',
            'Logout of user "' . $options['username'] . '" on server ' . $server->id,
            Log::INFO
        );

        // A null discovery document means the fetch itself failed; getDiscoveryDocument() has
        // already logged that unconditionally, so don't log a second, misleading message here.
        $discovery = $this->getDiscoveryDocument($params, $server->id);

        if ($discovery === null) {
            return true;
        }

        if (empty($discovery['end_session_endpoint'])) {
            $this->log(
                $params,
                'log_logout',
                'system-oidclogin-logout',
                'No end_session_endpoint in discovery document on server ' . $server->id . ', falling back to local-only logout',
                Log::WARNING
            );

            return true;
        }

        $query = [
            'id_token_hint' => $this->logoutIdToken,
        ];

        $postLogoutRedirect = $params->get('post_logout_redirect');

        if (!empty($postLogoutRedirect)) {
            $query['post_logout_redirect_uri'] = $postLogoutRedirect;
        }

        $separator = str_contains((string) $discovery['end_session_endpoint'], '?') ? '&' : '?';
        $redirect = $discovery['end_session_endpoint'] . $separator . http_build_query($query);

        $app->redirect($redirect, 302);

        return true;
    }

    /**
     * Build the IdP authorization URL (Authorization Code + PKCE), storing
     * state/nonce/verifier/redirect_uri in the session for the return leg.
     *
     * @param Registry $params
     * @param int|string $serverID
     * @param bool $promptNone when true, set prompt=none for OIDC silent authentication
     */
    private function buildAuthorizationUrl($params, $serverID, string $redirectUri, bool $promptNone = false): ?string
    {
        $discovery = $this->getDiscoveryDocument($params, $serverID);

        if ($discovery === null || empty($discovery['authorization_endpoint'])) {
            return null;
        }

        $redirectUri = self::withoutCallbackParams($redirectUri);
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = $this->base64UrlEncode(random_bytes(32));
        $challenge = $this->base64UrlEncode(hash('sha256', $verifier, true));

        /** @var CMSApplication */
        $app = Factory::getApplication();
        $data = ['nonce' => $nonce, 'verifier' => $verifier, 'redirect_uri' => $redirectUri];

        if ($params->get('fixed_callback', 0)) {
            $administrator = $app->isClient('administrator');
            $callback = CallbackTarget::callback(Uri::root(), $administrator, (int) $serverID);
            $data['return'] = CallbackTarget::validate($redirectUri, Uri::root(), $administrator) ?? $callback;
            $data['client'] = $administrator ? 'administrator' : 'site';
            $data['redirect_uri'] = $redirectUri = $callback;
        }

        $transactionsKey = 'system.oidclogin.transactions.' . $serverID;
        $stored = $app->getUserState($transactionsKey);
        $app->setUserState($transactionsKey, LoginTransactions::add(
            is_string($stored) ? $stored : null,
            $state,
            $data,
            time()
        ));

        $query = [
            'response_type' => 'code',
            'client_id' => (string) $params->get('client_id'),
            'redirect_uri' => $redirectUri,
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];

        if ($promptNone) {
            $query['prompt'] = 'none';
        }

        if ($params->get('locale')) {
            [$locale] = explode('-', Factory::getApplication()->getLanguage()->getTag());
            $query['ui_locales'] = $locale;
        }

        $separator = str_contains((string) $discovery['authorization_endpoint'], '?') ? '&' : '?';

        return $discovery['authorization_endpoint'] . $separator . http_build_query($query);
    }

    /**
     * Lightweight reachability probe for an OIDC IdP: GET the discovery
     * document at <issuer>/.well-known/openid-configuration.
     * On success, warms the discovery cache so the following
     * buildAuthorizationUrl() call does not re-fetch the same document.
     *
     * @param Registry $params
     */
    private function verifyServerIsAlive($params): bool
    {
        try {
            $document = $this->fetchDiscoveryDocument($params);
        } catch (Throwable $e) {
            $this->log(
                $params,
                'log_verify',
                'system-oidclogin-verify',
                'Error while verifying server is alive: ' . $e->getMessage(),
                Log::WARNING
            );

            return false;
        }

        $cache = $this->getCacheController();
        $cache->cache->store(json_encode($document), 'discovery.' . md5(rtrim((string) $params->get('issuer'), '/')));

        return true;
    }

    /**
     * Fetch (and cache) the OIDC discovery document for a server's issuer.
     * Cached documents are re-validated, so a configuration change (issuer, trusted
     * endpoint hosts) or an upgrade takes effect without clearing the cache.
     *
     * @param Registry $params
     * @param int|string $serverID
     *
     * @return array<string, mixed>|null
     */
    private function getDiscoveryDocument($params, $serverID): ?array
    {
        $issuer = rtrim((string) $params->get('issuer'), '/');
        $cache = $this->getCacheController();
        $id = 'discovery.' . md5($issuer);

        $cached = $cache->cache->get($id);

        if ($cached !== false) {
            $document = json_decode((string) $cached, true);

            if (is_array($document) && $this->validateDiscoveryDocument($params, $document) === null) {
                return $document;
            }
        }

        try {
            $document = $this->fetchDiscoveryDocument($params);
        } catch (Throwable $e) {
            // Unconditional: no usable cache and the live fetch failed or was rejected, so login is
            // about to hard-fail — this must always be visible, regardless of the log_discovery toggle.
            Log::add(
                new ExternalloginLogEntry(
                    'Unable to use discovery document on server ' . $serverID . ': ' . $e->getMessage(),
                    Log::ERROR,
                    'system-oidclogin-discovery'
                )
            );

            return null;
        }

        $this->log($params, 'log_discovery', 'system-oidclogin-discovery', 'Successful discovery on server ' . $serverID, Log::INFO);
        $cache->cache->store(json_encode($document), $id);

        return $document;
    }

    /**
     * Fetch and validate the discovery document at <issuer>/.well-known/openid-configuration.
     *
     * @param Registry $params
     *
     * @throws RuntimeException when the issuer or the document is not acceptable
     *
     * @return array<string, mixed>
     */
    private function fetchDiscoveryDocument($params): array
    {
        $issuer = rtrim((string) $params->get('issuer'), '/');
        $reason = DiscoveryValidator::validateIssuer($issuer);

        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        $response = $this->getHttp()->get($issuer . '/.well-known/openid-configuration', [], (int) $params->get('timeout', 5));

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Unexpected HTTP status ' . $response->getStatusCode());
        }

        $document = json_decode((string) $response->getBody(), true);

        if (!is_array($document)) {
            throw new RuntimeException('Malformed discovery document');
        }

        $reason = $this->validateDiscoveryDocument($params, $document);

        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        return $document;
    }

    /**
     * @param Registry $params
     * @param array<string, mixed> $document
     */
    private function validateDiscoveryDocument($params, array $document): ?string
    {
        return DiscoveryValidator::validate(
            $document,
            rtrim((string) $params->get('issuer'), '/'),
            DiscoveryValidator::parseTrustedHosts((string) $params->get('trusted_endpoint_hosts', ''))
        );
    }

    /**
     * HTTP client for identity provider calls. Redirects are never followed, so credentials,
     * codes and tokens are only ever sent to the validated endpoint itself.
     */
    private function getHttp(): Http
    {
        return (new HttpFactory())->getHttp(['follow_location' => false]);
    }

    /**
     * Fetch (and cache) the IdP's JWKS document.
     *
     * @param Registry $params
     * @param int|string $serverID
     *
     * @return array<string, mixed>|null
     */
    private function getJwks($params, string $jwksUri, $serverID, bool $forceRefresh = false): ?array
    {
        $cache = $this->getCacheController();
        $id = 'jwks.' . md5($jwksUri);

        if (!$forceRefresh) {
            $cached = $cache->cache->get($id);

            if ($cached !== false) {
                $jwks = json_decode((string) $cached, true);

                if (is_array($jwks)) {
                    return $jwks;
                }
            }
        }

        try {
            $http = $this->getHttp();
            $timeout = (int) $params->get('timeout', 5);
            $response = $http->get($jwksUri, [], $timeout);

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected HTTP status ' . $response->getStatusCode());
            }

            $jwks = json_decode((string) $response->getBody(), true);

            if (!is_array($jwks) || empty($jwks['keys'])) {
                throw new RuntimeException('Malformed JWKS document');
            }
        } catch (Throwable $e) {
            // Unconditional: no usable cache and the live fetch failed, so login is about to hard-fail —
            // this must always be visible, regardless of the log_verify toggle.
            Log::add(
                new ExternalloginLogEntry(
                    'Unable to fetch JWKS on server ' . $serverID . ': ' . $e->getMessage(),
                    Log::ERROR,
                    'system-oidclogin-verify'
                )
            );

            return null;
        }

        $cache->cache->store(json_encode($jwks), $id);

        return $jwks;
    }

    /**
     * Verify an ID Token's signature and standard claims against the IdP's
     * JWKS, refetching the JWKS once if the token's "kid" isn't cached yet
     * (accommodates routine IdP key rotation).
     *
     * @param Registry $params
     * @param array<string, mixed> $discovery
     * @param int|string $serverID
     *
     * @return array<string, mixed>|null
     */
    private function verifyIdToken($params, array $discovery, string $idToken, string $nonce, $serverID): ?array
    {
        try {
            $token = (new Parser(new JoseEncoder()))->parse($idToken);
        } catch (Throwable $e) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Malformed ID token on server ' . $serverID . ': ' . $e->getMessage(), Log::ERROR);

            return null;
        }

        if (!$token instanceof UnencryptedToken) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Unsupported ID token type on server ' . $serverID, Log::ERROR);

            return null;
        }

        // Reject an unsupported algorithm before touching the JWKS (no refetch for a token we cannot verify).
        $alg = $token->headers()->get('alg');
        $alg = is_string($alg) ? $alg : '';
        $signer = $this->getSigner($alg);

        if ($signer === null) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Unsupported ID token signing algorithm "' . $alg . '" on server ' . $serverID, Log::ERROR);

            return null;
        }

        $kid = $token->headers()->get('kid');
        $kid = is_string($kid) ? $kid : null;
        $tokenIssuer = $token->claims()->get('iss');
        $tokenIssuer = is_string($tokenIssuer) ? $tokenIssuer : '';
        $tenantId = $token->claims()->get('tid');
        $tenantId = is_string($tenantId) ? $tenantId : null;
        $jwksUri = (string) $discovery['jwks_uri'];

        $jwks = $this->getJwks($params, $jwksUri, $serverID);

        if ($jwks === null) {
            return null;
        }

        $jwk = JwkConverter::find($jwks, $kid, $alg, $tokenIssuer, $tenantId);

        if ($jwk === null) {
            // The key might be missing because the IdP just rotated its signing keys; refetch once.
            $jwks = $this->getJwks($params, $jwksUri, $serverID, true);

            if ($jwks === null) {
                return null;
            }

            $jwk = JwkConverter::find($jwks, $kid, $alg, $tokenIssuer, $tenantId);
        }

        if ($jwk === null) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'No matching JWKS key "' . $kid . '" on server ' . $serverID, Log::ERROR);

            return null;
        }

        $key = JwkConverter::toKey($jwk);

        if ($key === null) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Unsupported JWKS key on server ' . $serverID, Log::ERROR);

            return null;
        }

        $isValid = (new Validator())->validate(
            $token,
            new SignedWith($signer, $key),
            new IssuedBy((string) $discovery['issuer']),
            new PermittedFor((string) $params->get('client_id')),
            new LooseValidAt(SystemClock::fromUTC())
        );

        if (!$isValid) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'ID token failed validation on server ' . $serverID, Log::ERROR);

            return null;
        }

        $claims = $token->claims()->all();

        $claimsError = IdTokenClaimsValidator::validate($claims, (string) $params->get('client_id'), $nonce);

        if ($claimsError !== null) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', $claimsError . ' on server ' . $serverID, Log::ERROR);

            return null;
        }

        $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Successful ID token verification on server ' . $serverID, Log::INFO);

        return $claims;
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @param Registry $params
     * @param array<string, mixed> $discovery
     * @param int|string $serverID
     *
     * @return array<string, mixed>|null
     */
    private function exchangeCode($params, array $discovery, string $code, string $verifier, string $redirectUri, $serverID): ?array
    {
        try {
            $http = $this->getHttp();
            $timeout = (int) $params->get('timeout', 5);

            $data = [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => (string) $params->get('client_id'),
                'client_secret' => (string) $params->get('client_secret'),
                'code_verifier' => $verifier,
            ];

            $response = $http->post(
                (string) $discovery['token_endpoint'],
                $data,
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                $timeout
            );

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected HTTP status ' . $response->getStatusCode());
            }

            $tokens = json_decode((string) $response->getBody(), true);

            if (!is_array($tokens) || empty($tokens['id_token'])) {
                throw new RuntimeException('Malformed token response');
            }
        } catch (Throwable $e) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Token exchange failed on server ' . $serverID . ': ' . $e->getMessage(), Log::WARNING);

            return null;
        }

        $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Successful token exchange on server ' . $serverID, Log::INFO);

        return $tokens;
    }

    /**
     * Call the UserInfo endpoint.
     *
     * @param Registry $params
     * @param array<string, mixed> $discovery
     * @param int|string $serverID
     *
     * @return array<string, mixed>|null
     */
    private function fetchUserInfo($params, array $discovery, string $accessToken, $serverID): ?array
    {
        if (empty($discovery['userinfo_endpoint']) || $accessToken === '') {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'No UserInfo endpoint or access token on server ' . $serverID, Log::ERROR);

            return null;
        }

        try {
            $http = $this->getHttp();
            $timeout = (int) $params->get('timeout', 5);
            $response = $http->get(
                (string) $discovery['userinfo_endpoint'],
                ['Authorization' => 'Bearer ' . $accessToken],
                $timeout
            );

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected HTTP status ' . $response->getStatusCode());
            }

            $claims = json_decode((string) $response->getBody(), true);

            if (!is_array($claims) || empty($claims['sub'])) {
                throw new RuntimeException('Malformed UserInfo response');
            }
        } catch (Throwable $e) {
            $this->log($params, 'log_verify', 'system-oidclogin-verify', 'UserInfo request failed on server ' . $serverID . ': ' . $e->getMessage(), Log::WARNING);

            return null;
        }

        $this->log($params, 'log_verify', 'system-oidclogin-verify', 'Successful UserInfo request on server ' . $serverID, Log::INFO);

        return $claims;
    }

    /**
     * Get a cache controller for discovery/JWKS caching, TTL taken from
     * Joomla's global "cachetime" configuration.
     */
    private function getCacheController(): CacheController
    {
        /** @var CacheControllerFactoryInterface $factory */
        $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);

        return $factory->createCacheController('callback', [
            'defaultgroup' => 'plg_system_oidclogin',
            'caching' => true,
        ]);
    }

    /**
     * Resolve the Lcobucci\JWT signer for a JWS "alg" header value.
     */
    private function getSigner(string $alg): ?Signer
    {
        return match ($alg) {
            'RS256' => new Sha256(),
            'RS384' => new Sha384(),
            'RS512' => new Sha512(),
            default => null,
        };
    }

    /**
     * Log a message when the given server parameter toggle is enabled
     * (per-server log_* flags such as log_autologin, log_login, …).
     *
     * @param Registry $params
     */
    private function log($params, string $toggle, string $category, string $message, int $priority): void
    {
        if ($params->get($toggle, 0)) {
            Log::add(new ExternalloginLogEntry($message, $priority, $category));
        }
    }

    /**
     * The callback's "error" parameter as it may be written to the logs. Anyone can send a
     * callback request, so only a short error code is kept (the registered codes are lower-case
     * words such as login_required) and anything else is replaced, not stored.
     * Public for unit tests — not an extension API.
     */
    public static function errorCodeForLog(string $error): string
    {
        if ($error === '' || preg_match('/\\A[A-Za-z0-9_.-]{1,64}\\z/', $error) === 1) {
            return $error;
        }

        return 'unrecognised error code';
    }

    /**
     * Drop a previous provider response from a URL about to become a redirect_uri. After a
     * failed login (a silent autologin's login_required, a cancel at the provider) the visitor
     * stays on the callback URL, and a retry from that page would send its error and state on:
     * the provider rejects the redirect_uri, and the returning error rejects the login (#331).
     * A URL without them is returned unchanged, so its encoding stays as the provider has it
     * registered. Public for unit tests — not an extension API.
     */
    public static function withoutCallbackParams(string $url): string
    {
        $uri = new Uri($url);
        $found = false;

        foreach (self::CALLBACK_PARAMS as $var) {
            if ($uri->hasVar($var)) {
                $uri->delVar($var);
                $found = true;
            }
        }

        return $found ? $uri->toString() : $url;
    }

    /**
     * JSON-encode claims for debugging logs, redacting credential-shaped keys if present.
     * Public for unit tests — not an extension API.
     *
     * @param array<string, mixed> $claims
     *
     * @since 5.2.0
     */
    public static function formatClaimsForLog(array $claims): string
    {
        $encoded = json_encode(
            self::redactSensitiveClaimKeys($claims),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
        );

        return is_string($encoded) ? $encoded : '{}';
    }

    private static function redactSensitiveClaimKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $redacted = [];

        foreach ($value as $key => $child) {
            if (is_string($key) && self::isSensitiveClaimKey($key)) {
                $redacted[$key] = '[redacted]';
                continue;
            }

            $redacted[$key] = self::redactSensitiveClaimKeys($child);
        }

        return $redacted;
    }

    private static function isSensitiveClaimKey(string $key): bool
    {
        $normalized = strtolower($key);

        return in_array($normalized, [
            'access_token',
            'refresh_token',
            'id_token',
            'client_secret',
            'code_verifier',
            'authorization',
        ], true);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
