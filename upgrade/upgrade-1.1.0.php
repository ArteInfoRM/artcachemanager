<?php
/**
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2009-2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License (AFL) v. 3.0
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/** Preserve existing preferences for full resets. */
function upgrade_module_1_1_0(Module $module): bool
{
    return $module->registerHook('actionBeforeUpgradeModule')
        && (Configuration::hasKey('ARTCM_MODULE_REFRESH') || Configuration::updateValue('ARTCM_MODULE_REFRESH', 1));
}
