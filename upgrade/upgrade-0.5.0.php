<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.4.10 -> 0.5.0
 *
 * 1. Klauzula informacyjna pod formularzami: hooki `displayGDPRConsent`
 *    i `displayCustomerAccountForm`.
 * 2. Treść obowiązujących wersji zgód trafia na pola PrestaShopa i psgdpr
 *    (`Front\NativeTexts`), od razu, bez czekania na kolejne wydanie wersji.
 *
 * Hooki wpisujemy sami, bez `registerHook()`, z tego samego powodu co
 * w 0.4.7: w trakcie aktualizacji obiekt modułu to jeszcze stara klasa.
 */
function upgrade_module_0_5_0(Module $module): bool
{
    $db = Db::getInstance();

    foreach (['displayGDPRConsent', 'displayCustomerAccountForm'] as $nazwa) {
        $idHook = (int) Hook::getIdByName($nazwa, false);

        if ($idHook <= 0) {
            $hook = new Hook();
            $hook->name = $nazwa;
            $hook->title = $nazwa;

            if (!$hook->add()) {
                return false;
            }

            $idHook = (int) $hook->id;
        }

        foreach (Shop::getCompleteListOfShopsID() as $idShop) {
            $warunek = '`id_hook` = ' . $idHook . ' AND `id_shop` = ' . (int) $idShop;

            if ($db->getValue(
                'SELECT 1 FROM `' . _DB_PREFIX_ . 'hook_module`
                  WHERE ' . $warunek . ' AND `id_module` = ' . (int) $module->id
            )) {
                continue;
            }

            $pozycja = (int) $db->getValue(
                'SELECT MAX(`position`) FROM `' . _DB_PREFIX_ . 'hook_module` WHERE ' . $warunek
            );

            if (!$db->insert('hook_module', [
                'id_module' => (int) $module->id,
                'id_hook' => $idHook,
                'id_shop' => (int) $idShop,
                'position' => $pozycja + 1,
            ])) {
                return false;
            }
        }
    }

    Cache::clean('hook_module_list');

    (new Quince\Cmp\Front\NativeTexts())->syncAll();

    return true;
}
