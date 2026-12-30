<?php
/**
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2009-2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License (AFL) v. 3.0
 */

declare(strict_types=1);

namespace ArtCacheManager;

use PrestaShop\PrestaShop\Core\Addon\Module\ModuleManagerBuilder;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class ModuleFiles
{
    private const MAX_ENTRIES = 30000;
    private const MAX_BYTES = 2097152;

    public static function validName($name): bool
    {
        return is_string($name) && preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $name) === 1;
    }

    /** Do not follow links to other shops or shared vendor directories. */
    private static function directory(string $name): string
    {
        if (!self::validName($name)) {
            return '';
        }
        $root = realpath(_PS_MODULE_DIR_);
        if (!$root) {
            return '';
        }
        $path = $root . DIRECTORY_SEPARATOR . $name;
        $entry = $path . DIRECTORY_SEPARATOR . $name . '.php';
        clearstatcache(true, $path);
        clearstatcache(true, $entry);
        if (is_link($path) || realpath($path) !== $path || is_link($entry) || !is_file($entry)) {
            return '';
        }

        return $path;
    }

    /** Invalidate only the selected module, even when status listing is restricted. */
    public static function refresh(string $name): bool
    {
        $path = self::directory($name);
        if (!$path || !function_exists('opcache_invalidate') || !ini_get('opcache.enable')
            || (PHP_SAPI === 'cli' && !ini_get('opcache.enable_cli'))) {
            return false;
        }

        try {
            $entry = $path . DIRECTORY_SEPARATOR . $name . '.php';
            $ok = @opcache_invalidate($entry, true);
            $entries = new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS);
            $iterator = new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::SELF_FIRST);
            $count = 0;
            foreach ($iterator as $file) {
                if (++$count > self::MAX_ENTRIES || $iterator->getDepth() > 40) {
                    return false;
                }
                if ($file->isLink()) {
                    $ok = false;
                    continue;
                }
                $filename = $file->getPathname();
                if ($filename === $entry || !preg_match('/\.(php|inc|phtml)\z/i', $filename)) {
                    continue;
                }
                clearstatcache(true, $filename);
                if (!$file->isFile() || realpath($filename) !== $filename || !@opcache_invalidate($filename, true)) {
                    $ok = false;
                }
            }

            return $ok;
        } catch (\Throwable $error) {
            return false;
        }
    }

    public static function version($value): string
    {
        return is_string($value) && strlen($value) <= 64
            && preg_match('/\A[0-9]+(?:\.[0-9]+){1,4}(?:[-+][a-zA-Z0-9.-]+)?\z/', $value) ? $value : '';
    }

    /** Only accept one literal assignment. Never evaluate module source as a version expression. */
    public static function literalVersion(string $source): string
    {
        if (!function_exists('token_get_all') || strlen($source) > self::MAX_BYTES) {
            return '';
        }
        $tokens = [];
        $versions = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = is_array($token) ? $token[1] : $token;
            if (count($tokens) > 6) {
                array_shift($tokens);
            }
            if (array_slice($tokens, 0, 4) === ['$this', '->', 'version', '='] && count($tokens) === 6) {
                if ($tokens[5] !== ';' || !preg_match('/\A([\'"])([^\'"]+)\1\z/', $tokens[4], $matches)) {
                    return '';
                }
                $versions[] = self::version($matches[2]);
            }
        }

        return count($versions) === 1 ? $versions[0] : '';
    }

    private static function read(string $path): string
    {
        if (is_link($path) || !is_file($path) || !is_readable($path) || realpath($path) !== $path) {
            return '';
        }
        $data = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);

        return is_string($data) && strlen($data) <= self::MAX_BYTES ? $data : '';
    }

    private static function xmlVersion(string $path, string $name): string
    {
        $data = self::read($path);
        if (!$data || stripos($data, '<!DOCTYPE') !== false || !function_exists('simplexml_load_string')) {
            return '';
        }
        $xml = @simplexml_load_string($data, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        if ($xml === false || $xml->getName() !== 'module' || (string) $xml->name !== $name) {
            return '';
        }

        return self::version((string) $xml->version);
    }

    /** Compare persisted and runtime data in a separate, explicitly requested check. */
    public static function inspect(string $name, string $database, string $iso): array
    {
        $path = self::directory($name);
        $values = ['database' => self::version($database), 'disk' => '', 'runtime' => '', 'xml' => []];
        if (!$path) {
            return $values;
        }
        $values['disk'] = self::literalVersion(self::read($path . '/' . $name . '.php'));
        $configs = ['config.xml'];
        if (preg_match('/\A[a-z]{2}\z/', $iso) && $iso !== 'en') {
            $configs[] = 'config_' . $iso . '.xml';
        }
        foreach ($configs as $file) {
            if (is_file($path . '/' . $file)) {
                $values['xml'][$file] = self::xmlVersion($path . '/' . $file, $name);
            }
        }
        try {
            if (ModuleManagerBuilder::getInstance()->build()->isEnabled($name)) {
                $module = \Module::getInstanceByName($name);
                if ($module instanceof \Module && $module->name === $name) {
                    $values['runtime'] = self::version($module->version);
                }
            }
        } catch (\Throwable $error) {
            // Keep the other sources available when the installed module cannot load.
        }

        return $values;
    }
}
