<?php

namespace Torgash\Guard\Blocking;

/**
 * Addresses only a scanner asks for: `/.env`, `/wp-login.php`, `/backup.zip`.
 *
 * Narrower than core's `StrayAddress`, which only decides how a 404 is
 * DRAWN: that one also holds every missing picture and script, and a page with
 * ten broken pictures must not ban the customer looking at it. `index.php` is
 * out too — it is the address of half the shops that moved here, and what
 * search engines go on asking for a year later.
 *
 * Only an address that was NOT FOUND is ever asked about.
 */
class Probes
{
    protected const ENDINGS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'asp', 'aspx', 'ashx', 'jsp', 'jspx', 'cgi', 'sh',
        'env', 'ini', 'conf', 'cfg', 'yml', 'yaml', 'toml', 'log', 'sql', 'sqlite', 'bak', 'swp', 'pem', 'key',
        'zip', 'rar', 'tar', 'gz', 'tgz', '7z',
    ];

    protected const FOLDERS = ['cgi-bin', 'phpmyadmin', 'pma', 'wordpress', 'phpunit'];

    public static function matches(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', strtolower(rawurldecode($path))), fn (string $s) => $s !== ''));

        foreach ($segments as $segment) {
            if (($segment[0] === '.' && $segment !== '.well-known') || str_starts_with($segment, 'wp-') || in_array($segment, self::FOLDERS, true)) {
                return true;
            }
        }

        $last = (string) end($segments);

        return $last !== 'index.php' && str_contains($last, '.')
            && in_array(substr($last, strrpos($last, '.') + 1), self::ENDINGS, true);
    }
}
