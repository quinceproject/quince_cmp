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
 * Skrypt nie woła żadnej klasy modułu. W trakcie aktualizacji PrestaShop ma
 * jeszcze w pamięci stare klasy (moduł i jego `src/`), więc nowej metody albo
 * nowej kolumny w liście `Schema` by tam nie było. W 0.6.0 tak właśnie się
 * stało: aktualizacja przerwała się na wywołaniu nieistniejącej metody.
 */
function upgrade_module_0_6_0(Module $module): bool
{
    $db = Db::getInstance();
    $tabela = _DB_PREFIX_ . 'quince_cmp_log';

    $kolumny = $db->executeS('SHOW COLUMNS FROM `' . $tabela . '` LIKE "status"', true, false);

    if (is_array($kolumny) && $kolumny === []
        && !$db->execute('ALTER TABLE `' . $tabela . '` ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT "confirmed"')) {
        return false;
    }

    // Haki, którymi rozmawia z nami moduł wysyłający mail: tylko w bazie,
    // bez podpinania CMP.
    foreach (['actionQuinceConsentNeedsConfirmation', 'actionQuinceConsentPending'] as $nazwa) {
        if ((int) Hook::getIdByName($nazwa, false) > 0) {
            continue;
        }

        $hook = new Hook();
        $hook->name = $nazwa;
        $hook->title = $nazwa;

        if (!$hook->add()) {
            return false;
        }
    }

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
