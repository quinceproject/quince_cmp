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
 * 0.5.1 -> 0.6.0
 *
 * Zapis czekający na potwierdzenie z maila (`Front\DoubleOptIn`):
 * 1. kolumna `status` w dzienniku; dotychczasowe wpisy to zgody (`confirmed`);
 * 2. haki `actionQuinceConsentNeedsConfirmation` i `actionQuinceConsentPending`
 *    w bazie, żeby moduł wysyłający mail mógł się do nich podpiąć;
 * 3. haki przed zapisem konta klienta.
 *
 * Hooki wpisujemy sami, bez `registerHook()`, z tego samego powodu co
 * w 0.4.7: w trakcie aktualizacji obiekt modułu to jeszcze stara klasa.
 */
function upgrade_module_0_6_0(Module $module): bool
{
    if (!(new Quince\Cmp\Storage\Schema())->uzupelnijKolumny()) {
        return false;
    }

    if (!Quince_Cmp::zalozHakiPotwierdzenia()) {
        return false;
    }

    $db = Db::getInstance();

    foreach (['actionObjectCustomerAddBefore', 'actionObjectCustomerUpdateBefore'] as $nazwa) {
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

    return true;
}
