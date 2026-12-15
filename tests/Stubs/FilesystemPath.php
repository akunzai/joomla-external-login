<?php

namespace Joomla\Filesystem;

/**
 * Joomla's LogEntry strips the site root from every message with Path::removeRoot(), from the
 * joomla/filesystem package that the CMS ships but the joomla/joomla-cms dev dependency does not
 * require. Enough of it for log entries to be built in unit tests.
 */
class Path
{
    public static function removeRoot(string $path): string
    {
        return $path;
    }
}
