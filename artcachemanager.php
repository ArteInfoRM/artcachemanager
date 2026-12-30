<?php
/**
 * Art Cache Manager
 *
 * Monitor and clear OPcache and Memcached directly from the PrestaShop back-office.
 * Compatible with PrestaShop 1.7 to 9.x
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2009-2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License (AFL) v. 3.0
 *
 * @version   1.1.0
 */

use ArtCacheManager\ModuleFiles;
use Symfony\Component\HttpFoundation\Request;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/ModuleFiles.php';

class Artcachemanager extends Module
{
    public const CFG_MODULE_REFRESH = 'ARTCM_MODULE_REFRESH';

    public const CFG_OPCACHE_WITH_PS = 'ARTCM_OPCACHE_WITH_PS';
    public const CFG_MEMCACHED_WITH_PS = 'ARTCM_MEMCACHED_WITH_PS';

    private static $refreshes = [];

    public function __construct()
    {
        $this->name = 'artcachemanager';
        $this->tab = 'administration';
        $this->version = '1.1.0';
        $this->author = 'Tecnoacquisti.com';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Art Cache Manager');
        $this->description = $this->l(
            'Monitor and clear OPcache and Memcached caches directly from the PrestaShop back-office.'
        );
        $this->ps_versions_compliancy = ['min' => '1.7.0', 'max' => _PS_VERSION_];
    }

    /* Lifecycle */

    public function install()
    {
        return parent::install()
            && $this->registerHook('actionClearCache')
            && $this->registerHook('actionAdminPerformanceSave')
            && $this->registerHook('actionModuleInstallAfter')
            && $this->registerHook('actionModuleUpgradeAfter')
            && $this->registerHook('actionModuleUninstallAfter')
            && $this->registerHook('actionBeforeUpgradeModule')
            && Configuration::updateValue(self::CFG_MODULE_REFRESH, 1)
            && Configuration::updateValue(self::CFG_OPCACHE_WITH_PS, 0)
            && Configuration::updateValue(self::CFG_MEMCACHED_WITH_PS, 0);
    }

    public function uninstall()
    {
        return parent::uninstall()
            && Configuration::deleteByName(self::CFG_MODULE_REFRESH)
            && Configuration::deleteByName(self::CFG_OPCACHE_WITH_PS)
            && Configuration::deleteByName(self::CFG_MEMCACHED_WITH_PS);
    }

    /* Hooks */

    /**
     * Fired by PS when cache is cleared programmatically (PS 1.7.7+).
     */
    public function hookActionClearCache($params)
    {
        $this->autoClear();
    }

    /**
     * Fired when the Performance admin page is saved (also triggers PS cache clearing).
     */
    public function hookActionAdminPerformanceSave($params)
    {
        $this->autoClear();
    }

    /**
     * Fired after a module is installed.
     */
    public function hookActionModuleInstallAfter($params)
    {
        $this->autoClearAfterModuleLifecycle($params);
    }

    /** Called after ZIP extraction and before the migration on modern module managers. */
    public function hookActionBeforeUpgradeModule($params)
    {
        $this->refreshUpgrade($params['moduleName'] ?? null);
    }

    /** Legacy hook fallback for integrations that dispatch it explicitly. */
    public function hookActionModuleUpgradeAfter($params)
    {
        $name = $params['moduleName'] ?? $params['module_name'] ?? $params['name']
            ?? $params['module']->name ?? $params['object']->name ?? null;
        $this->refreshUpgrade($name);
    }

    /** The hook and Symfony event may both run during one upgrade. */
    public function refreshUpgrade($name)
    {
        if (!ModuleFiles::validName($name) || $name === $this->name || isset(self::$refreshes[$name])) {
            return;
        }

        self::$refreshes[$name] = true;
        try {
            if (!(int) Configuration::get(self::CFG_MODULE_REFRESH)) {
                return;
            }
            $ok = ModuleFiles::refresh($name);
        } catch (Throwable $error) {
            $ok = false;
        }
        if (!empty($this->context->employee->id) && isset($this->context->cookie) && PHP_SAPI !== 'cli') {
            $this->rememberRefresh($name, $ok);
        }
    }

    private function rememberRefresh(string $name, bool $ok): void
    {
        try {
            $this->context->cookie->__set('artcm_last_upgrade', $name . ':' . (int) $ok);
        } catch (Throwable $error) {
            // An optional notification must never interrupt a module upgrade.
            return;
        }
    }

    /**
     * Fired after a module is uninstalled.
     */
    public function hookActionModuleUninstallAfter($params)
    {
        $this->autoClearAfterModuleLifecycle($params);
    }

    private function autoClearAfterModuleLifecycle($params)
    {
        if ($this->isCurrentModuleLifecycleEvent($params)) {
            return;
        }

        $this->autoClear();
    }

    private function autoClear()
    {
        if (!self::$refreshes && (int) Configuration::get(self::CFG_OPCACHE_WITH_PS)) {
            $this->clearOpcache();
        }
        if ((int) Configuration::get(self::CFG_MEMCACHED_WITH_PS)) {
            $this->clearMemcached();
        }
    }

    private function isCurrentModuleLifecycleEvent($params): bool
    {
        if (!is_array($params)) {
            return false;
        }

        foreach (['module', 'object'] as $key) {
            if (!isset($params[$key]) || !is_object($params[$key])) {
                continue;
            }

            if (isset($params[$key]->name) && (string) $params[$key]->name === $this->name) {
                return true;
            }
        }

        foreach (['module_name', 'name'] as $key) {
            if (isset($params[$key]) && (string) $params[$key] === $this->name) {
                return true;
            }
        }

        if (isset($params['id_module']) && (int) $params['id_module'] === (int) $this->id) {
            return true;
        }

        return false;
    }

    /* Admin configure page */

    /** Only modules already installed and configurable by this employee are selectable. */
    private function installedVersions(): array
    {
        $versions = [];
        if (empty($this->context->employee->id) || !$this->getPermission('configure')) {
            return $versions;
        }
        foreach (Module::getModulesInstalled() ?: [] as $row) {
            $id = (int) $row['id_module'];
            if ($id > 0 && ModuleFiles::validName($row['name']) && Module::getPermissionStatic($id, 'configure')) {
                $versions[$row['name']] = ModuleFiles::version($row['version']);
            }
        }
        ksort($versions);

        return $versions;
    }

    private function submittedAction(Request $request, array $post): string
    {
        $actions = array_intersect(['artcm_check', 'artcm_refresh', 'artcm_save_config',
            'artcm_clear_opcache', 'artcm_clear_memcached'], array_keys($post));
        if (!$actions) {
            return '';
        }
        $token = $post['artcm_token'] ?? null;
        if ($request->getRealMethod() !== 'POST' || count($actions) !== 1
            || !is_string($post[reset($actions)])
            || !is_string($token) || !hash_equals(Tools::getAdminTokenLite('AdminModules'), $token)
            || empty($this->context->employee->id) || !$this->getPermission('configure')) {
            return 'invalid';
        }

        return reset($actions);
    }

    private function versionMessage(array $values): array
    {
        $disk = $values['disk'];
        if (!$disk || !$values['database']) {
            return ['warning', $this->l('The file or database version could not be verified. Check the module package.')];
        }
        if ($disk !== $values['database']) {
            return version_compare($disk, $values['database'], '>')
                ? ['danger', $this->l('The files are newer. Check pending migrations before retrying the native upgrade.')]
                : ['danger', $this->l('The database is newer or uses a different version label. Verify the files before continuing.')];
        }
        if (!$values['runtime']) {
            return ['warning', $this->l('The runtime version is unavailable. Check whether the module is enabled for this shop.')];
        }
        if ($disk !== $values['runtime']) {
            return ['danger', $this->l('PHP loaded a different version. Refresh this module and check again in a new request.')];
        }
        foreach ($values['xml'] as $version) {
            if ($version !== $disk) {
                return ['warning', $this->l('The XML metadata is outdated or unreadable. Review the module metadata.')];
            }
        }

        return ['success', $this->l('File, runtime and database versions match. This check does not verify database migrations.')];
    }

    public function getContent()
    {
        $messages = [];
        $versions = $this->installedVersions();
        $selected = '';
        $values = [];
        $last = explode(':', (string) $this->context->cookie->__get('artcm_last_upgrade'));
        $request = Request::createFromGlobals();
        $post = $request->request->all();
        $action = $this->submittedAction($request, $post);
        if ($action === '' && count($last) === 2 && isset($versions[$last[0]])) {
            $selected = $last[0];
            $messages[] = ['type' => 'info', 'text' => $last[1] === '1'
                ? $this->l('The last upgrade requested a module refresh. Check the selected module versions.')
                : $this->l('The last automatic refresh was unavailable or incomplete. Check the selected module versions.')];
            $this->context->cookie->__unset('artcm_last_upgrade');
        }

        if ($action === 'artcm_check' || $action === 'artcm_refresh') {
            $name = $post['artcm_module'] ?? null;
            if (!ModuleFiles::validName($name) || !isset($versions[$name])) {
                $action = 'invalid';
            } else {
                $selected = $name;
                if ($action === 'artcm_check') {
                    $values = ModuleFiles::inspect($name, $versions[$name], (string) $this->context->language->iso_code);
                    [$type, $text] = $this->versionMessage($values);
                    $messages[] = ['type' => $type, 'text' => $text];
                } else {
                    $ok = ModuleFiles::refresh($name);
                    $messages[] = $ok
                        ? ['type' => 'info', 'text' => $this->l('Refresh requested. If the check does not start, click Check versions.')]
                        : ['type' => 'warning', 'text' => $this->l('Refresh unavailable or incomplete. Check OPcache permissions and linked files.')];
                }
            }
        }
        if ($action === 'invalid') {
            $messages[] = ['type' => 'danger', 'text' => $this->l('Invalid request. Reload the page and try again.')];
        }
        if ($action === 'artcm_save_config') {
            $messages[] = $this->saveConfig($post)
                ? ['type' => 'success', 'text' => $this->l('Configuration saved.')]
                : ['type' => 'danger', 'text' => $this->l('Could not save all settings. Check the submitted values.')];
        }

        if ($action === 'artcm_clear_opcache') {
            $ok = $this->clearOpcache();
            $messages[] = $ok
                ? ['type' => 'success', 'text' => $this->l('OPcache cleared successfully.')]
                : ['type' => 'danger',  'text' => $this->l('OPcache clear failed or OPcache not available.')];
        }

        if ($action === 'artcm_clear_memcached') {
            $ok = $this->clearMemcached();
            $messages[] = $ok
                ? ['type' => 'success', 'text' => $this->l('Memcached cleared successfully.')]
                : ['type' => 'danger',  'text' => $this->l('Memcached clear failed or Memcached not active.')];
        }

        $opcache = $this->getOpcacheStatus();
        $memcached = $this->getMemcachedInfo();

        // Pre-format byte values and compute CSS color classes in PHP so the
        // template never needs to put dynamic values inside style="" attributes.
        if ($opcache['available'] && $opcache['enabled']) {
            $opcache['memory_total_fmt'] = $this->formatBytes($opcache['memory_total']);
            $opcache['memory_used_fmt'] = $this->formatBytes($opcache['memory_used']);
            $opcache['memory_free_fmt'] = $this->formatBytes($opcache['memory_free']);
            $opcache['memory_wasted_fmt'] = $this->formatBytes($opcache['memory_wasted']);
            $opcache['bar_color_class'] = $this->pctColorClass($opcache['used_pct'], false);
            $opcache['hit_color_class'] = $this->pctColorClass($opcache['hit_rate'], true);
        }

        if (!empty($memcached['stats']['servers'])) {
            foreach ($memcached['stats']['servers'] as &$srv) {
                $srv['bytes_fmt'] = $this->formatBytes((int) $srv['bytes']);
                $srv['max_bytes_fmt'] = $this->formatBytes((int) $srv['max_bytes']);
                $srv['uptime_fmt'] = $this->formatUptime((int) $srv['uptime']);
            }
            unset($srv);
            $memcached['stats']['totals']['bytes_fmt'] = $this->formatBytes(
                (int) $memcached['stats']['totals']['bytes']
            );
            $memcached['stats']['totals']['hit_color_class'] = $this->pctColorClass(
                $memcached['stats']['totals']['hit_rate'],
                true
            );
        }

        $this->context->controller->addCSS($this->_path . 'views/css/artcachemanager_admin.css');
        $this->context->controller->addJS($this->_path . 'views/js/artcachemanager_admin.js');

        $this->context->smarty->assign([
            'artcm_token' => Tools::getAdminTokenLite('AdminModules'),
            'artcm_modules' => array_keys($versions),
            'artcm_selected' => $selected,
            'artcm_versions' => $values,
            'artcm_cfg_module_refresh' => (int) Configuration::get(self::CFG_MODULE_REFRESH),
            'artcm_messages' => $messages,
            'artcm_recheck' => $action === 'artcm_refresh' && !empty($ok),
            'artcm_opcache' => $opcache,
            'artcm_memcached' => $memcached,
            'artcm_cfg_opcache_ps' => (int) Configuration::get(self::CFG_OPCACHE_WITH_PS),
            'artcm_cfg_memcached_ps' => (int) Configuration::get(self::CFG_MEMCACHED_WITH_PS),
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    private function saveConfig(array $post): bool
    {
        $fields = [
            'artcm_module_refresh' => self::CFG_MODULE_REFRESH,
            'artcm_opcache_with_ps' => self::CFG_OPCACHE_WITH_PS,
            'artcm_memcached_with_ps' => self::CFG_MEMCACHED_WITH_PS,
        ];
        foreach ($fields as $field => $key) {
            if (isset($post[$field]) && $post[$field] !== '1') {
                return false;
            }
        }
        foreach ($fields as $field => $key) {
            if (!Configuration::updateValue($key, (int) isset($post[$field]))) {
                return false;
            }
        }

        return true;
    }

    /* OPcache */

    public function getOpcacheStatus(): array
    {
        if (!function_exists('opcache_get_status')) {
            // Distinguish: truly absent vs. blocked by disable_functions / restrict_api
            if (!extension_loaded('Zend OPcache')) {
                return ['available' => false, 'reason' => 'extension_not_loaded'];
            }
            // Extension is loaded, but the function is blocked at ini level.
            $restrictApi = ini_get('opcache.restrict_api');
            if ($restrictApi !== '' && $restrictApi !== false) {
                return [
                    'available' => false,
                    'reason' => 'restrict_api',
                    'restrict_api' => $restrictApi,
                ];
            }

            return [
                'available' => false,
                'reason' => 'disable_functions',
                'can_clear' => function_exists('opcache_reset'),
            ];
        }

        $status = @opcache_get_status(false);
        if (!$status && ini_get('opcache.restrict_api')) {
            return ['available' => false, 'reason' => 'restrict_api', 'restrict_api' => ini_get('opcache.restrict_api')];
        }
        if (empty($status['opcache_enabled']) || !isset($status['memory_usage'], $status['opcache_statistics'])) {
            return ['available' => false, 'reason' => 'disabled'];
        }

        $mem = $status['memory_usage'];
        $total = $mem['used_memory'] + $mem['free_memory'] + $mem['wasted_memory'];
        $stats = $status['opcache_statistics'];
        $hits = (int) $stats['hits'];
        $misses = (int) $stats['misses'];

        return [
            'available' => true,
            'can_clear' => function_exists('opcache_reset'),
            'enabled' => (bool) $status['opcache_enabled'],
            'memory_total' => $total,
            'memory_used' => (int) $mem['used_memory'],
            'memory_free' => (int) $mem['free_memory'],
            'memory_wasted' => (int) $mem['wasted_memory'],
            'used_pct' => (int) $total > 0 ? round($mem['used_memory'] / $total * 100, 1) : 0,
            'wasted_pct' => round((float) ($mem['current_wasted_percentage'] ?? 0), 2),
            'cached_scripts' => (int) $stats['num_cached_scripts'],
            'max_cached_keys' => (int) $stats['max_cached_keys'],
            'hits' => $hits,
            'misses' => $misses,
            'hit_rate' => ($hits + $misses) > 0
                ? round($hits / ($hits + $misses) * 100, 2) : 0,
            'restart_pending' => (bool) ($status['restart_pending'] ?? false),
            'restart_in_progress' => (bool) ($status['restart_in_progress'] ?? false),
            'validate_timestamps' => (bool) ini_get('opcache.validate_timestamps'),
            'memory_consumption' => ini_get('opcache.memory_consumption'),
            'max_accelerated_files' => ini_get('opcache.max_accelerated_files'),
            'revalidate_freq' => ini_get('opcache.revalidate_freq'),
        ];
    }

    public function clearOpcache(): bool
    {
        if (!function_exists('opcache_reset')) {
            return false;
        }

        return (bool) @opcache_reset();
    }

    /* Memcached */

    public function getMemcachedInfo(): array
    {
        $params = $this->readParametersPhp();
        $psEnabled = isset($params['ps_cache_enable']) ? (bool) $params['ps_cache_enable'] : false;

        if (!$psEnabled) {
            return ['active' => false, 'reason' => 'ps_cache_disabled'];
        }

        $system = isset($params['ps_caching']) ? (string) $params['ps_caching'] : '';
        if (!in_array($system, ['CacheMemcache', 'CacheMemcached'], true)) {
            return ['active' => false, 'reason' => 'not_memcached', 'system' => $system ?: 'none'];
        }

        $servers = $this->getMemcachedServers();
        $useNewExt = ($system === 'CacheMemcached');
        $stats = $this->fetchMemcachedStats($servers, $useNewExt);

        return [
            'active' => true,
            'system' => $system,
            'servers' => $servers,
            'server_count' => count($servers),
            'stats' => $stats,
        ];
    }

    private function getMemcachedServers(): array
    {
        // PS 1.7+ stores Memcached servers in ps_memcached_servers table
        try {
            $rows = Db::getInstance()->executeS(
                'SELECT `ip`, `port`, `weight`
                   FROM `' . _DB_PREFIX_ . 'memcached_servers`
                  LIMIT 50'
            );
            if (is_array($rows) && count($rows) > 0) {
                return $rows;
            }
        } catch (Exception $e) {
            // table may not exist in this PS version
        }

        return [['ip' => '127.0.0.1', 'port' => 11211, 'weight' => 1]];
    }

    private function fetchMemcachedStats(array $servers, bool $useNewExt): array
    {
        // Prefer PHP Memcached extension (CacheMemcached)
        if ($useNewExt && class_exists('Memcached')) {
            try {
                $m = new Memcached();
                foreach ($servers as $s) {
                    $m->addServer((string) $s['ip'], (int) $s['port'], (int) ($s['weight'] ?? 1));
                }
                $raw = $m->getStats();
                if (is_array($raw) && count($raw) > 0) {
                    return $this->aggregateStats($raw);
                }
            } catch (Exception $e) {
                // fall through
            }
        }

        // Fallback to PHP Memcache extension (CacheMemcache)
        if (class_exists('Memcache')) {
            try {
                $m = new Memcache();
                foreach ($servers as $s) {
                    @$m->addServer((string) $s['ip'], (int) $s['port']);
                }
                $raw = @$m->getExtendedStats();
                if (is_array($raw) && count($raw) > 0) {
                    return $this->aggregateStats($raw);
                }
            } catch (Exception $e) {
                // fall through
            }
        }

        return ['error' => $this->l('Cannot connect to Memcached/Memcache server(s).')];
    }

    private function aggregateStats(array $perHostStats): array
    {
        $servers = [];
        $totals = [
            'items' => 0, 'bytes' => 0,
            'hits' => 0, 'misses' => 0, 'evictions' => 0,
        ];

        foreach ($perHostStats as $host => $s) {
            if (!is_array($s)) {
                continue;
            }
            $servers[] = [
                'host' => $host,
                'version' => $s['version'] ?? '?',
                'uptime' => (int) ($s['uptime'] ?? 0),
                'items' => (int) ($s['curr_items'] ?? 0),
                'bytes' => (int) ($s['bytes'] ?? 0),
                'max_bytes' => (int) ($s['limit_maxbytes'] ?? 0),
                'hits' => (int) ($s['get_hits'] ?? 0),
                'misses' => (int) ($s['get_misses'] ?? 0),
                'conns' => (int) ($s['curr_connections'] ?? 0),
            ];
            $totals['items'] += (int) ($s['curr_items'] ?? 0);
            $totals['bytes'] += (int) ($s['bytes'] ?? 0);
            $totals['hits'] += (int) ($s['get_hits'] ?? 0);
            $totals['misses'] += (int) ($s['get_misses'] ?? 0);
            $totals['evictions'] += (int) ($s['evictions'] ?? 0);
        }

        $totalOps = $totals['hits'] + $totals['misses'];
        $totals['hit_rate'] = $totalOps > 0 ? round($totals['hits'] / $totalOps * 100, 2) : 0;

        return ['servers' => $servers, 'totals' => $totals];
    }

    public function clearMemcached(): bool
    {
        $params = $this->readParametersPhp();
        $psEnabled = isset($params['ps_cache_enable']) ? (bool) $params['ps_cache_enable'] : false;
        $system = isset($params['ps_caching']) ? (string) $params['ps_caching'] : '';

        if (!$psEnabled || !in_array($system, ['CacheMemcache', 'CacheMemcached'], true)) {
            return false;
        }

        // Prefer PS Cache facade because it uses the already-configured connection.
        try {
            if (class_exists('Cache') && method_exists('Cache', 'getInstance')) {
                $cache = Cache::getInstance();
                if (method_exists($cache, 'flush')) {
                    $cache->flush();

                    return true;
                }
            }
        } catch (Exception $e) {
            // fall through to direct connection
        }

        // Direct connection fallback
        $servers = $this->getMemcachedServers();

        if ($system === 'CacheMemcached' && class_exists('Memcached')) {
            try {
                $m = new Memcached();
                foreach ($servers as $s) {
                    $m->addServer((string) $s['ip'], (int) $s['port']);
                }

                return $m->flush();
            } catch (Exception $e) {
                // fall through
            }
        }

        if (class_exists('Memcache')) {
            try {
                $m = new Memcache();
                foreach ($servers as $s) {
                    if (@$m->connect((string) $s['ip'], (int) $s['port'])) {
                        return (bool) $m->flush();
                    }
                }
            } catch (Exception $e) {
                // fall through
            }
        }

        return false;
    }

    /* Helpers */

    /**
     * Returns the Symfony parameters array from app/config/parameters.php.
     *
     * In PS 1.7+ cache state is stored here (ps_cache_enable, ps_caching) by
     * PhpParameters::saveConfiguration(). ps_configuration is never updated.
     * The file is required for Symfony to boot, so it is always present.
     *
     * @return array<string, mixed>
     */
    private function readParametersPhp(): array
    {
        $file = _PS_ROOT_DIR_ . '/app/config/parameters.php';
        if (!is_readable($file)) {
            return [];
        }
        $data = @include $file;
        if (!is_array($data) || !isset($data['parameters'])) {
            return [];
        }

        return $data['parameters'];
    }

    /**
     * Returns a CSS class name (green / amber / red) for a progress bar.
     */
    private function pctColorClass(float $pct, bool $highGood): string
    {
        if ($highGood) {
            if ($pct >= 80) {
                return 'green';
            }
            if ($pct >= 50) {
                return 'amber';
            }

            return 'red';
        }
        if ($pct > 80) {
            return 'red';
        }
        if ($pct > 60) {
            return 'amber';
        }

        return 'green';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }

        return $bytes . ' B';
    }

    private function formatUptime(int $seconds): string
    {
        $parts = [];
        $days = (int) floor($seconds / 86400);
        $hours = (int) floor(($seconds % 86400) / 3600);
        $mins = (int) floor(($seconds % 3600) / 60);
        if ($days) {
            $parts[] = $days . 'd';
        }
        if ($hours) {
            $parts[] = $hours . 'h';
        }
        $parts[] = $mins . 'm';

        return implode(' ', $parts);
    }
}
