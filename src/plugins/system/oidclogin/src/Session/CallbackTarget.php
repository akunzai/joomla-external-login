<?php

/**
 * @author      Charley Wu <akunzai@gmail.com>
 * @copyright   Copyright (C) 2008-2026 Christophe Demko, Ioannis Barounis, Alexandre Gandois, Charley Wu. All rights reserved.
 * @license     GNU General Public License, version 2. http://www.gnu.org/licenses/gpl-2.0.html
 *
 * @link        https://github.com/akunzai/joomla-external-login
 */

namespace Joomla\Plugin\System\Oidclogin\Session;

defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;

/**
 * The fixed callback of a client, and the validated local page a login returns to (#327).
 *
 * @since 5.4.0
 */
final class CallbackTarget
{
    public static function callback(string $root, bool $administrator, int $serverID): string
    {
        return $administrator ? $root . 'administrator/index.php?server=' . $serverID : $root;
    }

    public static function validate(string $target, string $root, bool $administrator): ?string
    {
        $parts = parse_url($target);
        $base = parse_url($root);

        if ($parts === false || $base === false || isset($parts['user']) || isset($parts['pass'])
            || str_contains(rawurldecode($target), '\\') || preg_match('/[\x00-\x20\x7f]/', $target)
            || preg_match('/[\x00-\x1f\x7f]/', rawurldecode($target))) {
            return null;
        }

        foreach (['scheme', 'host', 'port'] as $key) {
            if (($parts[$key] ?? null) !== ($base[$key] ?? null)) {
                return null;
            }
        }

        $path = rawurldecode($parts['path'] ?? '/');
        $basePath = $base['path'] ?? '/';

        // Reject encoded separators, traversal and ambiguous paths before client binding.
        if (preg_match('/%(?:2f|5c|25)/i', $parts['path'] ?? '/') || str_contains($path, '//')
            || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) || !str_starts_with($path, $basePath)) {
            return null;
        }

        $relative = substr($path, strlen($basePath));
        $isAdministrator = $relative === 'administrator' || str_starts_with($relative, 'administrator/');

        if ($administrator !== $isAdministrator) {
            return null;
        }

        $uri = new Uri($target);

        foreach (['code', 'state', 'error', 'error_description', 'session_state', 'iss', 'access_token', 'id_token', 'client_secret', 'password'] as $key) {
            $uri->delVar($key);
        }

        if ($administrator) {
            $uri->delVar('server');
        }

        // Route::_() may HTML-escape the administrator module's service URL.
        // Rebuild the parsed query with raw separators for the HTTP redirect.
        $query = http_build_query($uri->getQuery(true), '', '&', PHP_QUERY_RFC3986);

        return $uri->toString(['scheme', 'host', 'port', 'path']) . ($query !== '' ? '?' . $query : '');
    }
}
