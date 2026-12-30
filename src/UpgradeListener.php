<?php
/**
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2009-2026 Tecnoacquisti.com
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License (AFL) v. 3.0
 */

declare(strict_types=1);

namespace ArtCacheManager;

use PrestaShop\PrestaShop\Core\Addon\Module\ModuleManagerBuilder;
use PrestaShopBundle\Event\ModuleManagementEvent;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class UpgradeListener
{
    /** Older module managers dispatch this event without the pre-migration hook. */
    public function onUpgrade(ModuleManagementEvent $event): void
    {
        try {
            $name = $event->getModule()->get('name');
            if ($name !== 'artcachemanager' && ModuleManagerBuilder::getInstance()->build()->isEnabled('artcachemanager')) {
                $manager = \Module::getInstanceByName('artcachemanager');
                if ($manager instanceof \Artcachemanager && method_exists($manager, 'refreshUpgrade')) {
                    $manager->refreshUpgrade($name);
                }
            }
        } catch (\Throwable $error) {
            // Cache maintenance must never interrupt the core upgrade.
            error_log('Art Cache Manager could not process the module upgrade event.');
        }
    }
}
