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

namespace Joomla\Component\Externallogin\Administrator\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\Helpers\Sidebar;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Menu\SiteMenu;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Externallogin\Administrator\Model\ServersModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;

/**
 * External Login component helper.
 *
 * Static helper methods for the External Login component.
 *
 * @since 5.0.0
 */
class ExternalloginHelper
{
    /**
     * Configure the Linkbar.
     *
     * @param string $submenu The name of the current submenu
     *
     * @since  5.0.0
     */
    public static function addSubmenu(string $submenu = 'servers'): void
    {
        // Add submenu entries
        Sidebar::addEntry(
            Text::_('COM_EXTERNALLOGIN_SUBMENU_SERVERS'),
            Route::_('index.php?option=com_externallogin', false),
            $submenu === 'servers'
        );
        Sidebar::addEntry(
            Text::_('COM_EXTERNALLOGIN_SUBMENU_USERS'),
            Route::_('index.php?option=com_externallogin&view=users', false),
            $submenu === 'users'
        );
        Sidebar::addEntry(
            Text::_('COM_EXTERNALLOGIN_SUBMENU_LOGS'),
            Route::_('index.php?option=com_externallogin&view=logs', false),
            $submenu === 'logs'
        );
        Sidebar::addEntry(
            Text::_('COM_EXTERNALLOGIN_SUBMENU_ABOUT'),
            Route::_('index.php?option=com_externallogin&view=about', false),
            $submenu === 'about'
        );

        /** @var CMSApplication $app */
        $app = Factory::getApplication();
        $document = $app->getDocument();
        // Set document title
        $document->setTitle(
            sprintf(
                Text::_('COM_EXTERNALLOGIN_PAGETITLE'),
                $app->get('sitename'),
                Text::_('COM_EXTERNALLOGIN_PAGETITLE_' . $submenu)
            )
        );
    }

    /**
     * Get a list of enabled plugins.
     *
     * @return array Array of plugins
     *
     * @since  5.0.0
     */
    public static function getPlugins(): array
    {
        $dispatcher = Factory::getContainer()->get(DispatcherInterface::class);

        $event = new ContentPrepareEvent(
            'onGetOption',
            [
                'context' => 'com_externallogin',
                'subject' => new \stdClass(),
            ]
        );

        $dispatcher->dispatch('onGetOption', $event);

        return (array) $event->getArgument('result', []);
    }

    /**
     * Get a list of servers.
     *
     * @param array $config Array of options
     *
     * @return array Array of servers
     *
     * @since  5.0.0
     */
    public static function getServers(array $config = []): array
    {
        $app = Factory::getApplication();

        /** @var MVCFactoryServiceInterface $component */
        $component = $app->bootComponent('com_externallogin');
        $mvcFactory = $component->getMVCFactory();

        /** @var ServersModel $model */
        $model = $mvcFactory->createModel('Servers', 'Administrator', $config);

        if (!$model) {
            return [];
        }

        $model->setState('list.ordering', 'a.ordering');
        $model->setState('list.direction', 'ASC');
        $items = $model->getItems();

        $options = [];
        foreach ($items as $item) {
            $options[] = ['value' => $item->id, 'text' => $item->title];
        }

        return $options;
    }

    /**
     * Get a list of priorities.
     *
     * @return array Array of priorities
     *
     * @since  5.0.0
     */
    public static function getPriorities(): array
    {
        $options = [];

        for ($i = 1; $i <= 128; $i *= 2) {
            $options[] = ['value' => $i, 'text' => 'COM_EXTERNALLOGIN_GRID_LOG_PRIORITY_' . $i];
        }

        return $options;
    }

    /**
     * Get a list of categories.
     *
     * @return array Array of categories
     *
     * @since  5.0.0
     */
    public static function getCategories(): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $categories = $db->setQuery(
            $db->getQuery(true)
                ->select('category')
                ->from('#__externallogin_logs')
                ->group('category')
        )->loadColumn();

        $options = [];
        foreach ($categories as $category) {
            $options[] = ['value' => $category, 'text' => $category];
        }

        return $options;
    }

    /**
     * Get a list of groups from a string.
     *
     * @param string $path Group path
     * @param string $separator Separator string
     *
     * @return array Array of groups
     *
     * @since  5.0.0
     */
    public static function getGroups(string $path, string $separator = '/'): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Split the path
        $path = empty($separator) ? [$path] : explode($separator, $path);

        $count = count($path);

        // Path is incorrect (last element must not be empty)
        if (empty($path[$count - 1])) {
            return [];
        }

        // Prepare query
        $query = $db->getQuery(true);
        $query->select('a' . ($count - 1) . '.id as id');
        $query->from('#__usergroups AS a' . ($count - 1));
        $query->where('a' . ($count - 1) . '.title = ' . $db->quote($path[$count - 1]));

        for ($i = $count - 2; $i >= 0; $i--) {
            if (empty($path[$i])) {
                if ($i === 0) {
                    // Path is absolute
                    $query->where('a1.parent_id = 0');
                } else {
                    // Path is incorrect
                    return [];
                }
            } else {
                $query->leftJoin('#__usergroups AS a' . $i . ' ON a' . $i . '.id = a' . ($i + 1) . '.parent_id');
                $query->where('a' . $i . '.title LIKE ' . $db->quote($path[$i]));
            }
        }

        $db->setQuery($query);

        return $db->loadColumn();
    }

    /**
     * Compute a redirect URL.
     *
     * @param string|int $redirect A menu item id or an urlencoded url
     *
     * @return string The url from the $redirect parameter
     *
     * @since  5.0.0
     */
    public static function url(string|int $redirect): string
    {
        // Non-numeric values come from request (e.g. ?redirect=https://…); menu Itemids are
        // admin-configured and may intentionally point at an external "url" menu type.
        $fromUntrustedString = !is_numeric($redirect);

        if ($fromUntrustedString) {
            $link = urldecode((string) $redirect);
        } else {
            // Get site menu
            $menu = Factory::getContainer()->get(SiteMenu::class);
            $item = $menu->getItem((int) $redirect);

            if ($item) {
                switch ($item->type) {
                    case 'url':
                        if ((strpos($item->link, 'index.php?') === 0) && (strpos($item->link, 'Itemid=') === false)) {
                            // If this is an internal Joomla link, ensure the Itemid is set.
                            $link = $item->link . '&Itemid=' . $item->id;
                        } else {
                            $link = $item->link;
                        }
                        break;

                    case 'alias':
                        $link = 'index.php?Itemid=' . $item->getParams()->get('aliasoptions');
                        break;

                    default:
                        $link = 'index.php?Itemid=' . $item->id;
                        break;
                }
            } else {
                $link = 'index.php';
            }

            $app = Factory::getApplication();
            $secure = ($app->get('force_ssl', 0) === 2) ? 1 : -1;

            if ($item) {
                $secure = $item->getParams()->get('secure', $secure) === 1 ? 1 : 2;
            }

            $link = Route::_($link, true, $secure);
        }

        // IdP service / redirect_uri parameters need an absolute URL. A bare relative
        // "index.php" (common in users.login.form.data.return after failed login) must
        // not be passed through unchanged.
        $link = trim((string) $link);

        if ($link === '') {
            return Uri::root();
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $link) || str_starts_with($link, '//')) {
            if (str_starts_with($link, '//')) {
                $scheme = Uri::getInstance(Uri::root())->getScheme() ?: 'https';
                $link = $scheme . ':' . $link;
            }

            // Untrusted absolute URLs (e.g. ?redirect=https://evil.example/) must not become
            // open redirects or IdP service/redirect_uri targets. Same bar as the HTTP_REFERER
            // fallback in Site\Model\ServerModel::getItem().
            // Uri::isInternal() alone also accepts an origin that is a string prefix of the site's
            // (https://example.co for https://example.com/), so the origin is compared as well.
            if ($fromUntrustedString && !(self::isSameOrigin($link, Uri::root()) && Uri::isInternal($link))) {
                return Uri::root();
            }

            return $link;
        }

        return rtrim(Uri::root(), '/') . '/' . ltrim($link, '/');
    }

    /**
     * Whether two absolute URLs have the same scheme, host and port.
     */
    public static function isSameOrigin(string $url, string $other): bool
    {
        $origin = static function (string $url): ?string {
            $parts = parse_url(str_replace('\\', '/', $url));

            if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                return null;
            }

            $scheme = strtolower($parts['scheme']);
            $port = $parts['port'] ?? ['http' => 80, 'https' => 443][$scheme] ?? null;

            return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
        };

        $origin1 = $origin($url);

        return $origin1 !== null && $origin1 === $origin($other);
    }

    /**
     * Neutralise a value for a CSV export so a spreadsheet does not evaluate it as a formula.
     *
     * A cell that starts with one of the formula-initiating characters gets a leading single
     * quote, which spreadsheets show as text. The exported names, emails and log messages come
     * from users and identity providers.
     *
     * @link https://community.owasp.org/attacks/CSV_Injection
     */
    public static function csvCell(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^[=+\-@\t\r\n＝＋－＠]/u', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Undo csvCell() on a value read back from an export: drop the single quote it put in front
     * of a formula-initiating character.
     */
    public static function csvValue(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^\'[=+\-@\t\r\n＝＋－＠]/u', $value) === 1) {
            return substr($value, 1);
        }

        return $value;
    }

    /**
     * Whether an identity provider answered the autologin probe, remembered for one minute.
     *
     * Autologin probes the provider before it redirects a new guest there. A guest request
     * without a session cookie is new every time, so without this every such request made a
     * blocking outbound call, and one per request for as long as the provider was down.
     *
     * @param string $key Identifies the server and the address probed
     * @param callable(): bool $probe The live check, run when no fresh answer is known
     */
    public static function isServerAlive(string $key, callable $probe): bool
    {
        $id = md5($key);

        // This runs on every guest page view, so a cache that cannot be used (a folder that is
        // not writable, a cache server that is down) must cost the saving, not the page.
        try {
            /** @var CacheControllerFactoryInterface $factory */
            $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
            $cache = $factory->createCacheController('output', [
                'defaultgroup' => 'com_externallogin.alive',
                'caching' => true,
                // Minutes. Short, so a provider that went down or came back is noticed soon.
                'lifetime' => 1,
            ])->cache;
            $cached = $cache->get($id);
        } catch (\Throwable) {
            return $probe();
        }

        if ($cached !== false) {
            return $cached === '1';
        }

        $alive = $probe();

        try {
            $cache->store($alive ? '1' : '0', $id);
        } catch (\Throwable) {
            // The answer is still good for this request.
        }

        return $alive;
    }
}
