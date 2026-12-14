<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

use PrestaShop\PrestaShop\Adapter\EntityTranslation\EntityTranslatorFactory;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;
use Symfony\Contracts\Translation\TranslatorInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 0.6.3 -> 0.6.4
 *
 * Zakładki modułu tłumaczą się na każdy język sklepu. Dotąd nazwy siedziały
 * tylko w `tab_lang`, wpisane przy instalacji po angielsku, więc menu i okruszki
 * w każdym języku były angielskie. Zakładki dostają `wording` i `wording_domain`:
 * z nich rdzeń tłumaczy nazwę (TabTranslator), także przy doinstalowaniu
 * kolejnego języka.
 *
 * Domyślne rodzaje zgód dostają nazwy w języku każdego wiersza. Instalacja
 * wpisywała je po angielsku we wszystkich językach. Zmieniane są tylko nazwy
 * nadal równe angielskiemu oryginałowi: nazwy poprawione przez sprzedawcę
 * zostają bez zmian.
 *
 * Skrypt nie woła żadnej klasy modułu: w trakcie aktualizacji PrestaShop ma
 * jeszcze w pamięci stare klasy (moduł i jego `src/`).
 */
function upgrade_module_0_6_4(Module $module): bool
{
    $zakladki = [
        'AdminQuinceCmp' => 'Consents and cookies',
        'AdminQuinceCmpOverview' => 'Overview',
        'AdminQuinceCmpTypes' => 'Consent types',
        'AdminQuinceCmpCookies' => 'Cookies',
        'AdminQuinceCmpScripts' => 'Scripts & blocking',
        'AdminQuinceCmpBanner' => 'Banner & preferences',
        'AdminQuinceCmpLog' => 'Consent log',
        'AdminQuinceCmpSync' => 'Sync',
        'AdminQuinceCmpSettings' => 'Settings',
        'AdminQuinceCmpApi' => 'API',
        'AdminQuinceCmpSupport' => 'Support',
    ];

    foreach ($zakladki as $klasa => $nazwa) {
        Db::getInstance()->update(
            'tab',
            ['wording' => pSQL($nazwa), 'wording_domain' => pSQL('Modules.Quincecmp.Admin')],
            "`class_name` = '" . pSQL($klasa) . "'"
        );
    }

    // Nazwy we wszystkich językach od nowa, z tłumaczeń modułów.
    $container = SymfonyContainer::getInstance();

    if ($container !== null) {
        $translator = $container->get(TranslatorInterface::class);
        $loader = $container->get('prestashop.translation.translator_language_loader');
        $loader->setIsAdminContext(true);

        foreach (Language::getLanguages(false) as $language) {
            try {
                $loader->loadLanguage($translator, $language['locale'], true, null);
                (new EntityTranslatorFactory($translator))->buildFromTableName('tab', $language['locale'])
                    ->translate((int) $language['id_lang'], (int) Context::getContext()->shop->id);
            } catch (Throwable $e) {
                // Nieudane odświeżenie nie może zatrzymać aktualizacji; nazwy zostają, jakie były.
            }
        }
    }

    upgrade_module_0_6_4_nazwy_zgod();

    return true;
}

/**
 * Nazwy domyślnych rodzajów zgód w języku każdego wiersza `quince_cmp_type_lang`.
 *
 * Lista kodów i angielskich nazw to kopia `DefaultConsentTypes::TYPES` z wersji
 * 0.6.4 (klasy modułu nie wolno tu wołać). Tłumaczenie z domeny
 * `Modules.Quincecmp.Shop`, jak przy instalacji. Wiersz zmienia się tylko wtedy,
 * gdy nazwa nadal brzmi jak angielski oryginał, a tłumaczenie jest inne
 * i niepuste: ponowne uruchomienie niczego już nie zmienia.
 */
function upgrade_module_0_6_4_nazwy_zgod(): void
{
    $zgody = [
        'cookies_necessary' => 'Necessary cookies',
        'cookies_analytics' => 'Analytics cookies',
        'cookies_marketing' => 'Marketing cookies',
        'cookies_preferences' => 'Preference cookies',
        'newsletter' => 'Newsletter subscription',
        'marketing_email' => 'Marketing messages by e-mail',
        'marketing_sms' => 'Marketing messages by SMS',
        'terms_shop' => 'Terms and conditions',
        'privacy_policy' => 'Privacy policy',
    ];

    $db = Db::getInstance();

    // Tłumacz z kontenera, do którego krok zakładek wczytał już katalogi
    // wszystkich języków (z plikami modułu w nowej wersji). Bez kontenera
    // zostaje tłumacz kontekstu.
    $container = SymfonyContainer::getInstance();
    $translator = $container !== null ? $container->get(TranslatorInterface::class) : Context::getContext()->getTranslator();

    foreach (Language::getLanguages(false) as $language) {
        $locale = (string) ($language['locale'] ?? '');

        if ($locale === '') {
            continue;
        }

        foreach ($zgody as $kod => $angielska) {
            try {
                $tlumaczenie = trim((string) $translator->trans($angielska, [], 'Modules.Quincecmp.Shop', $locale));
            } catch (Throwable $e) {
                continue;
            }

            if ($tlumaczenie === '' || $tlumaczenie === $angielska) {
                continue;
            }

            // Porównanie w bazie z BINARY: `Privacy Policy` wpisane przez
            // sprzedawcę to jego zmiana, nie oryginał.
            $db->execute(
                'UPDATE `' . _DB_PREFIX_ . 'quince_cmp_type_lang` tl
                   INNER JOIN `' . _DB_PREFIX_ . 'quince_cmp_type` t ON t.`id_cmp_type` = tl.`id_cmp_type`
                    SET tl.`name` = \'' . pSQL($tlumaczenie) . '\'
                  WHERE t.`code` = \'' . pSQL($kod) . '\'
                    AND tl.`id_lang` = ' . (int) $language['id_lang'] . '
                    AND BINARY tl.`name` = \'' . pSQL($angielska) . '\''
            );
        }
    }
}
