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

namespace Joomla\Plugin\System\Caslogin\Extension;

defined('_JEXEC') or die;

use DOMDocument;
use DOMXPath;
use Exception;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Authentication\AuthenticationResponse;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Result\ResultAwareInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\Component\Externallogin\Administrator\Authentication\ExternalAuthenticationResponse;
use Joomla\Component\Externallogin\Administrator\Helper\ExternalloginHelper;
use Joomla\Component\Externallogin\Administrator\Model\ServersModel;
use Joomla\Component\Externallogin\Administrator\Service\Logger\ExternalloginLogEntry;
use Joomla\Component\Externallogin\Administrator\Table\ServerTable;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Http\HttpFactory;
use Joomla\Registry\Registry;

/**
 * External Login - CAS plugin.
 *
 * @since 2.0.0
 */
class Caslogin extends CMSPlugin
{
    /**
     * Query parameter that carries the session's login nonce in every service URL sent to a
     * CAS server. CAS has no state parameter, so a ticket is otherwise bound only to a service
     * URL anyone can choose; requiring the nonce ties the callback to the session that started
     * the login.
     */
    public const NONCE_PARAM = 'cas_nonce';

    /**
     * User state key holding the session's login nonce.
     */
    private const NONCE_STATE = 'system.caslogin.nonce';

    /**
     * @var ServerTable
     */
    protected $server;

    /**
     * @var DOMXPath The xpath object
     */
    protected $xpath;

    /**
     * @var \DOMNode|\DOMNameSpaceNode|null The success node
     */
    protected $success;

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
            ['logger' => 'externallogin', 'db_table' => '#__externallogin_logs', 'plugin' => 'system-caslogin'],
            Log::ALL,
            [
                'system-caslogin-logout',
                'system-caslogin-login',
                'system-caslogin-verify',
                'system-caslogin-xml',
                'system-caslogin-autologin',
                'system-caslogin-groups',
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
                '.icon-caslogin {'
                    . 'width: 48px;'
                    . 'height: 48px;'
                    . 'background-image: url(../media/plg_system_caslogin/images/administrator/icon-48-caslogin.png);'
                    . 'background-position: center center;'
                    . '}'
            );
            $result   = $event->getArgument('result', []);
            $result[] = [
                [
                    'image'  => 'icon-caslogin',
                    'link'   => Route::_('index.php?option=com_externallogin&task=server.add&plugin=system.caslogin'),
                    'alt'    => Text::_('PLG_SYSTEM_CASLOGIN_ALT'),
                    'text'   => Text::_('PLG_SYSTEM_CASLOGIN_TEXT'),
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
            $result[] = ['value' => 'system.caslogin', 'text' => 'PLG_SYSTEM_CASLOGIN_OPTION'];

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

        if ($form->getName() != 'com_externallogin.server.system.caslogin') {
            return;
        }

        // Ensure language is loaded for form labels
        $this->loadLanguage();
        Form::addFormPath(dirname(__DIR__, 2) . '/forms');
        $form->loadFile('cas', false);
    }

    /**
     * After initialise event.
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

        $db  = Factory::getContainer()->get(DatabaseInterface::class);
        $input = $app->getInput();
        $service = Uri::getInstance();
        $ticket = $input->get('ticket');
        $serverID = $app->isClient('administrator') ? $input->get('server') : $app->getUserState('com_externallogin.server');
        /** @var MVCFactoryServiceInterface */
        $component = $app->bootComponent('com_externallogin');
        $mvcFactory = $component->getMVCFactory();

        if (!$ticket && !$serverID) {
            /** @var ServersModel $model */
            $model = $mvcFactory->createModel('Servers', 'Administrator', ['ignore_request' => true]);

            if (!$model) {
                $this->abandonLogin($app, $service);
                return;
            }

            $model->setState('filter.published', 1);
            $model->setState('filter.plugin', 'system.caslogin');
            $model->setState('list.start', 0);
            $model->setState('list.limit', 0);
            $model->setState('list.ordering', 'a.ordering');
            $model->setState('list.direction', 'ASC');
            $servers = $model->getItems();

            foreach ($servers as $server) {
                $params = new Registry($server->params);
                $serverID = $server->id;

                if (boolval($params->get('autologin')) && !$app->getUserState('system.caslogin.autologin.' . $server->id)) {
                    $alive = ExternalloginHelper::isServerAlive(
                        'cas.' . $server->id . '.' . $this->getUrl($params),
                        fn (): bool => $this->verifyServerIsAlive($params)
                    );

                    if (!$alive) {
                        if ($params->get('log_verify', 0)) {
                            Log::add(
                                new ExternalloginLogEntry(
                                    'Unsuccessful verification of server ' . $serverID,
                                    Log::WARNING,
                                    'system-caslogin-verify'
                                )
                            );
                        }

                        continue;
                    }

                    if ($params->get('log_verify', 0)) {
                        Log::add(
                            new ExternalloginLogEntry(
                                'Successful verification of server ' . $serverID,
                                Log::INFO,
                                'system-caslogin-verify'
                            )
                        );
                    }

                    if ($params->get('log_autologin', 0)) {
                        Log::add(
                            new ExternalloginLogEntry(
                                'Trying autologin on server ' . $serverID,
                                Log::INFO,
                                'system-caslogin-autologin'
                            )
                        );
                    }

                    $app->setUserState('com_externallogin.server', $server->id);
                    $app->setUserState('system.caslogin.autologin.' . $server->id, 1);
                    $gatewayService = self::withNonce((string) $service, self::sessionNonce($app));
                    $app->redirect($this->getUrl($params) . '/login?service=' . urlencode($gatewayService) . '&gateway=true', 302);
                    break;
                }
            }

            $this->abandonLogin($app, $service);
            return;
        }

        if (!$ticket && $serverID !== null) {
            /** @var ServerTable|bool $server */
            $server = $mvcFactory->createTable('Server', 'Administrator');

            if ($server && $server->load($serverID) && $server->plugin == 'system.caslogin') {
                if ($server->params->get('log_autologin', 0)) {
                    Log::add(
                        new ExternalloginLogEntry(
                            'Autologin failed on server ' . $serverID,
                            Log::INFO,
                            'system-caslogin-autologin'
                        )
                    );
                }
            }

            $this->abandonLogin($app, $service);
            return;
        }

        /** @var ServerTable|bool */
        $server = $mvcFactory->createTable('Server', 'Administrator');

        // A server that is not published accepts no logins: unpublishing is how an administrator
        // cuts off a retired or compromised IdP, and the server ID here comes from the request
        // (administrator) or from session state set while the server was still published (site).
        if (!$server || !$server->load($serverID) || $server->plugin != 'system.caslogin' || (int) $server->published !== 1) {
            $this->abandonLogin($app, $service);
            return;
        }

        $params = $server->params;

        // Refuse a ticket that comes back without this session's nonce: the login was not
        // started from this browser session.
        if (!self::nonceMatches($service->getVar(self::NONCE_PARAM), $app->getUserState(self::NONCE_STATE))) {
            if ($params->get('log_login', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'Unsuccessful login on server ' . $serverID . ', ticket not issued for this session',
                        Log::WARNING,
                        'system-caslogin-login'
                    )
                );
            }

            $this->abandonLogin($app, $service);
            return;
        }

        if ($params->get('log_login', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Attempt to login using ticket "' . $ticket . '" on server ' . $serverID,
                    Log::INFO,
                    'system-caslogin-login'
                )
            );
        }

        $service->delVar('ticket');
        $response = $this->verifyServiceTicket($params, $ticket, $service);

        if (empty($response)) {
            if ($params->get('log_verify', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'Unsuccessful verification of server ' . $serverID,
                        Log::WARNING,
                        'system-caslogin-verify'
                    )
                );
            }

            $this->abandonLogin($app, $service);
            return;
        }

        if ($params->get('log_verify', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Successful verification of server ' . $serverID,
                    Log::INFO,
                    'system-caslogin-verify'
                )
            );
        }

        if ($params->get('log_xml', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Analyzing XML response on server ' . $serverID . "\n" . $response,
                    Log::INFO,
                    'system-caslogin-xml'
                )
            );
        }

        $dom = new DOMDocument();

        if (!$dom->loadXML($response)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Unsuccessful analysis of XML response on server ' . $serverID,
                    Log::WARNING,
                    'system-caslogin-xml'
                )
            );

            $this->abandonLogin($app, $service);
            return;
        }

        if ($params->get('log_xml', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Successful analysis of XML response on server ' . $serverID,
                    Log::INFO,
                    'system-caslogin-xml'
                )
            );
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('cas', 'http://www.yale.edu/tp/cas');
        $success = $xpath->query('/cas:serviceResponse/cas:authenticationSuccess[1]');

        if (!$success || $success->length == 0) {
            if ($params->get('log_xml', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'Unsuccessful login on server ' . $serverID,
                        Log::INFO,
                        'system-caslogin-xml'
                    )
                );
            }

            $this->abandonLogin($app, $service);
            return;
        }

        $this->xpath = $xpath;
        $this->success = $success->item(0);
        $this->server = $server;

        $userName = $this->xpath->evaluate('string(cas:user)', $this->success);

        if ($params->get('log_xml', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Successful login on server ' . $serverID . ' for CAS user "' .
                        $this->xpath->evaluate('string(cas:user)', $this->success) . '"',
                    Log::INFO,
                    'system-caslogin-xml'
                )
            );
        }

        $query = $db->getQuery(true);
        $query->select('id')
            ->from('#__users')
            ->where($db->quoteName('username') . ' = ' . $db->quote($userName));
        $db->setQuery($query);

        try {
            $userID = $db->loadResult();
        } catch (Exception $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
        }

        $access = false;

        if (empty($userID)) {
            $access = true;
        } else {
            $query = $db->getQuery(true);
            $query->select('server_id')
                ->from('#__externallogin_users')
                ->where('user_id = ' . (int) $userID);
            $db->setQuery($query);

            try {
                $servers = $db->loadColumn();

                if (empty($servers)) {
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_CASLOGIN_NO_ACTIVATED_SERVER'), 'error');
                    $access = false;
                } else {
                    foreach ($servers as $server) {
                        if ($server == $serverID) {
                            $access = true;
                            break;
                        }
                    }

                    if (!$access) {
                        $app->enqueueMessage(Text::_('PLG_SYSTEM_CASLOGIN_NO_ACTIVATION_ON_SERVER'), 'error');
                    }
                }
            } catch (Exception $e) {
                $app->enqueueMessage($e->getMessage(), 'error');
            }
        }

        if (!$access) {
            Log::add(
                new ExternalloginLogEntry(
                    'Unsuccessful login on server ' . $serverID . ', user not activated for this server',
                    Log::INFO,
                    'system-caslogin-xml'
                )
            );

            $this->abandonLogin($app, $service);
            return;
        }

        // Like the ticket, the nonce is removed from the current URI (later code reads it too), so
        // it does not reach the post-login return URL.
        $service->delVar(self::NONCE_PARAM);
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
        }

        $input->set('option', 'com_users');
        $input->set('task', 'user.login');
        $request->set('Itemid', 0);
        $input->post->set(Session::getFormToken(), 1);
        $request->set('return', base64_encode($return));
    }

    /**
     * Get Login URL.
     */
    public function onGetLoginUrl(Event $event): void
    {
        $server = $event->getArgument('subject');
        $service = $event->getArgument('service');

        if ($server && $server->plugin == 'system.caslogin') {
            if ($service instanceof Uri) {
                $service = (string) $service;
            }

            /** @var CMSApplication */
            $app = Factory::getApplication();
            $service = self::withNonce((string) $service, self::sessionNonce($app));
            $url = $this->getUrl($server->params) . '/login?service=' . urlencode($service);

            if ($server->params->get('locale')) {
                [$locale] = explode('-', Factory::getApplication()->getLanguage()->getTag());
                $url .= '&locale=' . $locale;
            }

            if ($event instanceof ResultAwareInterface) {
                $event->addResult($url);
            } else {
                $event->setArgument('result', $url);
            }
        }
    }

    /**
     * Adds (or replaces) the login nonce in a service URL. An HTML-escaped URL (&amp;, as
     * Route::_() returns it) comes back with raw separators.
     */
    public static function withNonce(string $service, string $nonce): string
    {
        $uri = new Uri($service);
        $uri->setVar(self::NONCE_PARAM, $nonce);

        return $uri->toString();
    }

    /**
     * Whether the nonce a callback carries is the session's nonce.
     */
    public static function nonceMatches(mixed $given, mixed $expected): bool
    {
        return is_string($given) && is_string($expected) && $expected !== '' && hash_equals($expected, $given);
    }

    /**
     * The URL without the login nonce and ticket, or null when it carries no nonce (nothing to
     * clean up, and no redirect loop: the cleaned URL has no nonce).
     */
    public static function withoutLoginParams(string $url): ?string
    {
        $uri = new Uri($url);

        if (!$uri->hasVar(self::NONCE_PARAM)) {
            return null;
        }

        $uri->delVar(self::NONCE_PARAM);
        $uri->delVar('ticket');

        return $uri->toString();
    }

    /**
     * Ends a request that carries the login nonce without completing a login from it (gateway
     * return without ticket, refused or failed ticket) by redirecting to the same URL without
     * the nonce and ticket, so the session's nonce does not stay in the address bar where it
     * could be copied and shared.
     */
    private function abandonLogin(CMSApplication $app, Uri $service): void
    {
        $url = self::withoutLoginParams($service->toString());

        if ($url !== null) {
            $app->redirect($url, 302);
        }
    }

    /**
     * Returns the session's login nonce, creating it on first need. It stays the same for the
     * session: the service ticket itself is single-use.
     */
    private static function sessionNonce(CMSApplication $app): string
    {
        $nonce = $app->getUserState(self::NONCE_STATE);

        if (!is_string($nonce) || $nonce === '') {
            $nonce = bin2hex(random_bytes(16));
            $app->setUserState(self::NONCE_STATE, $nonce);
        }

        return $nonce;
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
        $extResponse->type = 'system.caslogin';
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

        if (!$response || !isset($this->success)) {
            return;
        }

        $extResponse = ExternalAuthenticationResponse::fromResponse($response);

        $server = $this->server;
        $params = $server->params;
        $sid = $server->id;

        // email_verified_xpath is opt-in (default empty, no behavior change) because, unlike
        // OIDC's spec-standard email_verified claim, the CAS protocol defines no attribute set
        // at all - whatever "verified" looks like is entirely up to how the specific
        // CAS-emitting server is configured. Since username_xpath defaults to the identity's
        // email, an IdP that lets a user set an arbitrary/unverified email could otherwise let
        // them claim an existing Joomla account's username. Only refuse on an explicit boolean
        // false (or the literal string "false", for admins who copy the string(...) pattern used
        // by the other xpath fields); an absent attribute or a misconfigured expression leaves
        // the login unaffected rather than locking accounts out.
        $emailVerifiedXpath = (string) $params->get('email_verified_xpath', '');

        if ($emailVerifiedXpath !== '') {
            $emailVerified = $this->xpath->evaluate($emailVerifiedXpath, $this->success);
            $denied = $emailVerified === false
                || (is_string($emailVerified) && strcasecmp(trim($emailVerified), 'false') === 0);

            if ($denied) {
                if ($params->get('log_login', 0)) {
                    Log::add(
                        new ExternalloginLogEntry(
                            'Unverified email attribute (email_verified_xpath resolved to false) on server ' . $sid,
                            Log::WARNING,
                            'system-caslogin-login'
                        )
                    );
                }

                $this->deny($event, $response, $extResponse, Text::_('PLG_SYSTEM_CASLOGIN_EMAIL_NOT_VERIFIED'));

                return;
            }
        }

        // Joomla rejects these characters in a username. The CAS username chooses the account,
        // so removing them would make two identities the server keeps apart reach the same
        // account ("ad;min" and "admin"): such a login is denied.
        $username = $this->xpath->evaluate($params->get('username_xpath'), $this->success);

        if (is_string($username) && strpbrk($username, '<>"\'%;()&\\') !== false) {
            if ($params->get('log_login', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'Username with characters that Joomla does not accept on server ' . $sid,
                        Log::WARNING,
                        'system-caslogin-login'
                    )
                );
            }

            $this->deny($event, $response, $extResponse, Text::_('PLG_SYSTEM_CASLOGIN_USERNAME_NOT_ACCEPTED'));

            return;
        }

        // @phpstan-ignore assign.propertyType
        $extResponse->status = Authentication::STATUS_SUCCESS;
        $extResponse->server = $server;
        $extResponse->type = 'system.caslogin';
        $extResponse->message = '';

        $extResponse->username = $username;

        $extResponse->email = str_replace(
            ['<', '>', '"', "'", '%', ';', '(', ')', '&', '\\'],
            '',
            $this->xpath->evaluate($params->get('email_xpath'), $this->success)
        );

        $extResponse->fullname = $this->xpath->evaluate($params->get('name_xpath'), $this->success);

        if ($response !== $extResponse) {
            // @phpstan-ignore assign.propertyType
            $response->status = $extResponse->status;
            $response->type = $extResponse->type;
            $response->username = $extResponse->username;
            $response->email = $extResponse->email;
            $response->fullname = $extResponse->fullname;
        }

        // Set the modified response back to the event
        $event->setArgument('response', $extResponse);

        if (empty($params->get('group_xpath'))) {
            // Add result to the result array
            if ($event instanceof ResultAwareInterface) {
                $event->addResult(true);
            } else {
                $results = $event->getArgument('result', []);
                $results[] = true;
                $event->setArgument('result', $results);
            }
            return;
        }

        $groups = $this->xpath->query($params->get('group_xpath'), $this->success);

        if (empty($groups) || $groups->length === 0) {
            if ($params->get('log_groups', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'Unsuccessful detection of groups for user "' . $extResponse->username . '" on server ' . $sid,
                        Log::WARNING,
                        'system-caslogin-groups'
                    )
                );
            }

            // Group mapping is configured, so no matching node means "no groups":
            // the bridge plugin must then drop previously mapped groups, not keep them.
            $extResponse->groups = [];

            // Add result to the result array
            if ($event instanceof ResultAwareInterface) {
                $event->addResult(true);
            } else {
                $results = $event->getArgument('result', []);
                $results[] = true;
                $event->setArgument('result', $results);
            }
            return;
        }

        if ($params->get('log_groups', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Successful detection of groups for user "' . $extResponse->username . '" on server ' . $sid,
                    Log::INFO,
                    'system-caslogin-groups'
                )
            );
        }
        $extResponse->groups = [];

        for ($i = 0; $i < $groups->length; $i++) {
            $group = (string) $groups->item($i)->nodeValue;

            if (is_numeric($group) && $params->get('group_integer', 0)) {
                if ($params->get('log_groups', 0)) {
                    Log::add(
                        new ExternalloginLogEntry(
                            'Found integer group ' . $group . ' of groups for user "' . $extResponse->username . '" on server ' . $sid,
                            Log::INFO,
                            'system-caslogin-groups'
                        )
                    );
                }

                $dbo = Factory::getContainer()->get(DatabaseInterface::class);
                $query = $dbo->getQuery(true);
                $query->select('id')
                    ->from('#__usergroups')
                    ->where('id = ' . (int) $group);
                $dbo->setQuery($query);

                if ($dbo->loadResult()) {
                    if ($params->get('log_groups', 0)) {
                        Log::add(
                            new ExternalloginLogEntry(
                                'Added integer group ' . $group . ' of groups for user "' . $extResponse->username . '" on server ' . $sid,
                                Log::INFO,
                                'system-caslogin-groups'
                            )
                        );
                    }
                    $extResponse->groups[] = $group;
                }
            } else {
                if ($params->get('log_groups', 0)) {
                    Log::add(
                        new ExternalloginLogEntry(
                            'Found string group(s) "' . $group . '" for user "' . $extResponse->username . '" on server ' . $sid,
                            Log::INFO,
                            'system-caslogin-groups'
                        )
                    );
                }

                $newGroups = (array) ExternalloginHelper::getGroups($group, $params->get('group_separator', ''));
                $extResponse->groups = array_merge($extResponse->groups, $newGroups);

                if ($params->get('log_groups', 0)) {
                    $message = empty($newGroups)
                        ? 'No Joomla! groups found from "' . $group . '" on server ' . $sid
                        : 'Added groups (' . implode(',', $newGroups) . ') for user "' .  $extResponse->username . '" on server ' . $sid;
                    Log::add(
                        new ExternalloginLogEntry(
                            $message,
                            Log::INFO,
                            'system-caslogin-groups'
                        )
                    );
                }
            }
        }

        $event->setArgument('response', $extResponse);

        // Add result to the result array
        if ($event instanceof ResultAwareInterface) {
            $event->addResult(true);
        } else {
            $results = $event->getArgument('result', []);
            $results[] = true;
            $event->setArgument('result', $results);
        }
    }

    /**
     * Get server URL.
     *
     * @param Registry $params The server parameters
     */
    protected function getUrl($params)
    {
        $ssl = $params->get('ssl', 1);
        $url = $params->get('url');
        $dir = $params->get('dir');
        $port = (int) $params->get('port');

        return 'http' . ($ssl == 1 ? 's' : '') . '://' . $url . ($port && $port != 443 ? (':' . $port) : '') . ($dir ? ('/' . $dir) : '');
    }

    /**
     * Redirect to CAS logout URL when a user logs out.
     */
    public function onUserAfterLogout($options)
    {
        /** @var CMSApplication */
        $app = Factory::getApplication();
        $local = $app->getInput()->get('local');

        if (isset($local)) {
            return true;
        }

        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserByUsername($options['username']);
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);
        $query->select('*')
            ->from('#__externallogin_servers AS a')
            ->leftJoin('#__externallogin_users AS e ON e.server_id = a.id')
            ->where('a.plugin = ' . $db->quote('system.caslogin'))
            ->where('e.user_id = ' . (int) $user->get('id'));
        $db->setQuery($query);
        $server = $db->loadObject();

        if (is_null($server)) {
            return true;
        }

        $params = new Registry($server->params);

        if (!boolval($params->get('autologout'))) {
            return true;
        }

        if ($params->get('log_logout', 0)) {
            Log::add(
                new ExternalloginLogEntry(
                    'Logout of user "' . $options['username'] . '" on server ' . $server->id,
                    Log::INFO,
                    'system-caslogin-logout'
                )
            );
        }

        if ($params->get('locale')) {
            [$locale] = explode('-', Factory::getApplication()->getLanguage()->getTag());
            $locale = '&locale=' . $locale;
        } else {
            $locale = '';
        }

        if ($params->get('logouturl')) {
            $redirect = $this->getUrl($params) . '/logout?service=' . urlencode($params->get('logouturl')) . $locale;
        } elseif ($app->getInput()->get('return')) {
            // Always resolve through ExternalloginHelper::url so untrusted absolute
            // return values cannot become open-redirect CAS service targets (audit F-03).
            $return = base64_decode($app->getInput()->get('return', '', 'base64'), true);

            if ($return !== false && trim((string) $return) !== '') {
                $service = ExternalloginHelper::url($return);
                $redirect = $this->getUrl($params) . '/logout?service=' . urlencode($service) . $locale;
            } else {
                $redirect = $this->getUrl($params) . '/logout' . str_replace('&', '?', $locale);
            }
        } else {
            $redirect = $this->getUrl($params) . '/logout' . str_replace('&', '?', $locale);
        }

        $app->redirect($redirect, 302);

        return true;
    }

    /**
     * Verify server availability: whether the server answers at all, not whether the base URL
     * returns a page.
     *
     * @param Registry $params
     */
    private function verifyServerIsAlive($params): bool
    {
        $options = [];
        $certificateFile = $params->get('certificate_file', '');

        if (!empty($certificateFile)) {
            $options['curl.certpath'] = $certificateFile;
        }

        try {
            $http = (new HttpFactory())->getHttp($options);
            $timeout = (int) $params->get('timeout', 10);
            $response = $http->get($this->getUrl($params), [], $timeout);

            // Any answer below 500 means the server is up. Keycloak's CAS protocol answers its
            // base URL with 405 Method Not Allowed, which is not a sign of an outage (#334).
            if ($response->getStatusCode() < 500) {
                return true;
            }
        } catch (\Throwable $e) {
            if ($params->get('log_verify', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'HTTP error while verifying server is alive: ' . $e->getMessage(),
                        Log::WARNING,
                        'system-caslogin-verify'
                    )
                );
            }

            return false;
        }

        return false;
    }

    /**
     * Verify service ticket.
     *
     * @param Registry $params
     * @param string $ticket
     * @param string $service
     *
     * @return string|false
     */
    private function verifyServiceTicket($params, $ticket, $service)
    {
        $options = [];
        $certificateFile = $params->get('certificate_file', '');

        if (!empty($certificateFile)) {
            $options['curl.certpath'] = $certificateFile;
        }

        try {
            $http = (new HttpFactory())->getHttp($options);
            $url = $this->getUrl($params) . ($params->get('cas_v3') ? '/p3' : '') .
                '/serviceValidate?ticket=' . $ticket . '&service=' . urlencode($service);
            $timeout = (int) $params->get('timeout', 10);
            $response = $http->get($url, [], $timeout);

            if ($response->getStatusCode() === 200) {
                return (string) $response->getBody();
            }
        } catch (\Throwable $e) {
            if ($params->get('log_verify', 0)) {
                Log::add(
                    new ExternalloginLogEntry(
                        'HTTP error while verifying service ticket: ' . $e->getMessage(),
                        Log::WARNING,
                        'system-caslogin-verify'
                    )
                );
            }

            return false;
        }

        return false;
    }
}
