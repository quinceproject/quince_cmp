<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\Cmp\Front;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Db;
use Language;
use Module;
use Quince\Cmp\Storage\ConsentTypes;
use Quince\Cmp\Storage\ConsentVersions;
use Quince\Cmp\Storage\Schema;
use Tools;

/**
 * Wpisuje treść obowiązujących wersji zgód w pola, które klient widzi
 * w formularzach PrestaShopa i jego modułów.
 *
 * Pola zgód pokazuje rdzeń i moduły (regulamin w kasie, psgdpr, newsletter,
 * oferty partnerów), a moduł zapisuje decyzje w dzienniku. Żeby dziennik
 * dowodził tego, co klient naprawdę przeczytał, napis przy polu musi być
 * treścią wydanej wersji. Ta klasa ustawia go w każdym z tych miejsc, więc
 * sklep zmienia treść w jednym miejscu: wydając wersję zgody w module.
 *
 * Miejsce, dla którego zgoda nie ma obowiązującej wersji (szkic, data
 * w przyszłości, rodzaj wyłączony), zostaje bez zmian.
 */
final class NativeTexts
{
    /**
     * Formularze, w które psgdpr wstawia swoje pole zgody (hook
     * `displayGDPRConsent`), i zgoda, której treść tam trafia.
     */
    public const PSGDPR_MODULY = [
        'contactform' => 'privacy_policy',
        'productcomments' => 'privacy_policy',
        'ps_emailalerts' => 'privacy_policy',
        'ps_emailsubscription' => 'newsletter',
    ];

    /** Napisy rdzenia i modułów nadpisywane tłumaczeniem: [klucz, domena]. */
    private const NAPIS_REGULAMINU = ['I agree to the [terms of service] and will adhere to them unconditionally.', 'ShopThemeCheckout'];
    private const NAPIS_OFERT = ['Receive offers from our partners', 'ShopThemeCustomeraccount'];
    private const NAPIS_NEWSLETTERA = ['Sign up for our newsletter[1][2]%conditions%[/2]', 'ModulesEmailsubscriptionShop'];

    public function __construct(
        private readonly ConsentVersions $versions = new ConsentVersions(),
        private readonly ConsentTypes $types = new ConsentTypes()
    ) {
    }

    /**
     * Uzgadnia wszystkie miejsca w jednym sklepie.
     *
     * @return array<int,string> opis tego, co zostało wpisane, do raportu i testów
     */
    public function sync(int $idShop): array
    {
        $zrobione = [];
        $jezyki = Language::getLanguages(false, $idShop, true);
        $zmienioneTlumaczenia = false;

        $prywatnosc = $this->tresci('privacy_policy', $idShop, $jezyki);
        $newsletter = $this->tresci('newsletter', $idShop, $jezyki);
        $regulamin = $this->tresci('terms_shop', $idShop, $jezyki);
        $oferty = $this->tresci('marketing_email', $idShop, $jezyki);

        // psgdpr: rejestracja, dane konta i formularze modułów.
        if ($this->psgdprGotowy()) {
            if ($prywatnosc !== []) {
                $html = $this->html($prywatnosc, 'privacy_policy', $idShop);
                Configuration::updateValue('PSGDPR_CREATION_FORM', $html, true, null, $idShop);
                Configuration::updateValue('PSGDPR_CUSTOMER_FORM', $html, true, null, $idShop);
                $zrobione[] = 'psgdpr:creation_form';
                $zrobione[] = 'psgdpr:customer_form';
            }

            foreach (self::PSGDPR_MODULY as $modul => $kod) {
                $tresc = $kod === 'newsletter' ? $newsletter : $prywatnosc;

                if ($tresc !== [] && $this->psgdprModul($modul, $this->html($tresc, $kod, $idShop), $idShop)) {
                    $zrobione[] = 'psgdpr:' . $modul;
                }
            }
        }

        // Regulamin w kasie: napis rdzenia. Nawias kwadratowy rdzeń zamienia
        // na odnośnik do strony z PS_CONDITIONS_CMS_ID.
        if ($regulamin !== []) {
            foreach ($regulamin as $idLang => $tekst) {
                $this->tlumaczenie(self::NAPIS_REGULAMINU, $idLang, htmlspecialchars($this->zNawiasem($tekst), ENT_QUOTES, 'UTF-8'));
            }

            $zmienioneTlumaczenia = true;
            $zrobione[] = 'core:terms';
        }

        // Newsletter w rejestracji i w kasie: napis modułu newslettera.
        // Opis pod polem (NW_CONDITIONS) czyścimy, bo treść zgody mówi już
        // wszystko, a w stopce stałby obok tej samej treści z psgdpr.
        if ($newsletter !== [] && Module::isInstalled('ps_emailsubscription')) {
            $puste = [];

            foreach ($newsletter as $idLang => $tekst) {
                $this->tlumaczenie(self::NAPIS_NEWSLETTERA, $idLang, ClauseText::toHtml($tekst, $idLang));
                $puste[$idLang] = '';
            }

            Configuration::updateValue('NW_CONDITIONS', $puste, true, null, $idShop);
            $zmienioneTlumaczenia = true;
            $zrobione[] = 'ps_emailsubscription:label';
        }

        // Oferty partnerów: pole istnieje tylko, gdy zgoda jest włączona.
        $typOfert = $this->typ('marketing_email', $idShop);

        if ($typOfert !== null) {
            Configuration::updateValue('PS_CUSTOMER_OPTIN', $typOfert['active'] ? 1 : 0, false, null, $idShop);
            $zrobione[] = 'core:optin=' . ($typOfert['active'] ? 1 : 0);

            foreach ($oferty as $idLang => $tekst) {
                $this->tlumaczenie(self::NAPIS_OFERT, $idLang, htmlspecialchars(ClauseText::toPlain($tekst), ENT_QUOTES, 'UTF-8'));
                $zmienioneTlumaczenia = true;
            }
        }

        if ($zmienioneTlumaczenia) {
            $this->wyczyscTlumaczenia();
        }

        return $zrobione;
    }

    /**
     * Treść obowiązującej wersji jednej zgody jako HTML, z odnośnikiem do jej
     * strony CMS, w tej samej postaci, w jakiej trafia na pola psgdpr. Pusty
     * napis, gdy zgoda nie ma obowiązującej wersji.
     */
    public function htmlZgody(string $kod, int $idShop, int $idLang): string
    {
        $tresci = $this->tresci($kod, $idShop, [$idLang]);

        return $tresci === [] ? '' : (string) ($this->html($tresci, $kod, $idShop)[$idLang] ?? '');
    }

    /** Uzgadnia wszystkie sklepy, np. po aktualizacji modułu. */
    public function syncAll(): void
    {
        foreach (\Shop::getShops(false, null, true) as $idShop) {
            $this->sync((int) $idShop);
        }
    }

    /**
     * Treść obowiązującej wersji w każdym języku sklepu, bez pustych.
     *
     * @param array<int,mixed> $jezyki
     *
     * @return array<int,string> id_lang => treść
     */
    private function tresci(string $kod, int $idShop, array $jezyki): array
    {
        $out = [];

        foreach ($jezyki as $idLang) {
            $tresc = $this->versions->obowiazujacaTresc($kod, $idShop, (int) $idLang);

            if ($tresc !== null && trim($tresc['short_label']) !== '') {
                $out[(int) $idLang] = trim($tresc['short_label']);
            }
        }

        return $out;
    }

    /**
     * Treść jako HTML z odnośnikami. Zgoda spięta ze stroną CMS, a napisana bez
     * odnośnika, dostaje odnośnik do tej strony na całym zdaniu: przy zgodzie
     * na dokument klient musi móc go otworzyć.
     *
     * @param array<int,string> $tresci
     *
     * @return array<int,string>
     */
    private function html(array $tresci, string $kod, int $idShop): array
    {
        $idCms = $this->types->idCmsDla($kod, $idShop);

        // Strona usunięta albo nigdy nie istniała: odnośnik prowadziłby donikąd.
        if ($idCms > 0 && !\Validate::isLoadedObject(new \CMS($idCms))) {
            $idCms = 0;
        }
        $out = [];

        foreach ($tresci as $idLang => $tekst) {
            if ($idCms > 0 && !$this->maOdnosnik($tekst)) {
                $tekst = '[' . $tekst . '](cms:' . $idCms . ')';
            }

            $out[$idLang] = ClauseText::toHtml($tekst, $idLang);
        }

        return $out;
    }

    private function maOdnosnik(string $tekst): bool
    {
        return (bool) preg_match('/\[[^\]]+\]\([^)]+\)/u', $tekst);
    }

    /**
     * Treść w składni napisu rdzenia: jeden fragment w nawiasie kwadratowym
     * jako odnośnik, bez adresu. Bez odnośnika w treści nawias obejmuje całość.
     */
    private function zNawiasem(string $tekst): string
    {
        if ($this->maOdnosnik($tekst)) {
            return (string) preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '[$1]', $tekst);
        }

        return '[' . $tekst . ']';
    }

    /**
     * @return array{active:bool}|null
     */
    private function typ(string $kod, int $idShop): ?array
    {
        $aktywny = Db::getInstance()->getValue(
            'SELECT `active` FROM `' . _DB_PREFIX_ . Schema::TABLE_TYPE . '`
             WHERE `code` = "' . pSQL($kod) . '" AND `id_shop` = ' . $idShop
        );

        return $aktywny === false ? null : ['active' => (bool) $aktywny];
    }

    private function psgdprGotowy(): bool
    {
        return Module::isInstalled('psgdpr')
            // `getValue()` dokleja `LIMIT 1`, którego `SHOW TABLES` nie przyjmuje.
            && (bool) Db::getInstance()->executeS('SHOW TABLES LIKE "' . _DB_PREFIX_ . 'psgdpr_consent_lang"');
    }

    /**
     * Treść pola psgdpr w formularzu jednego modułu. Wiersz modułu zakłada
     * dopiero zapis ekranu psgdpr; bez niego pole się nie pokazuje, więc
     * zakładamy go tutaj, włączony. Istniejącego wiersza nie włączamy ani
     * nie wyłączamy: to decyzja sklepu na ekranie psgdpr.
     *
     * @param array<int,string> $html
     */
    private function psgdprModul(string $modul, array $html, int $idShop): bool
    {
        $idModul = (int) Module::getModuleIdByName($modul);

        if ($idModul <= 0) {
            return false;
        }

        $db = Db::getInstance();
        $teraz = date('Y-m-d H:i:s');
        $idZgody = (int) $db->getValue(
            'SELECT `id_gdpr_consent` FROM `' . _DB_PREFIX_ . 'psgdpr_consent` WHERE `id_module` = ' . $idModul
        );

        if ($idZgody <= 0) {
            $db->insert('psgdpr_consent', [
                'id_module' => $idModul,
                'active' => 1,
                'error' => 0,
                'error_message' => '',
                'date_add' => $teraz,
                'date_upd' => $teraz,
            ]);
            $idZgody = (int) $db->Insert_ID();
        }

        foreach ($html as $idLang => $tresc) {
            $db->delete('psgdpr_consent_lang', '`id_gdpr_consent` = ' . $idZgody . ' AND `id_lang` = ' . (int) $idLang . ' AND `id_shop` = ' . $idShop);
            $db->insert('psgdpr_consent_lang', [
                'id_gdpr_consent' => $idZgody,
                'id_lang' => (int) $idLang,
                'id_shop' => $idShop,
                'message' => pSQL($tresc, true),
            ]);
        }

        return true;
    }

    /**
     * Tłumaczenie napisu zapisane tak, jak zapisuje je ekran tłumaczeń
     * w panelu (bez motywu, więc obowiązuje w każdym).
     *
     * @param array{0:string,1:string} $napis
     */
    private function tlumaczenie(array $napis, int $idLang, string $tresc): void
    {
        [$klucz, $domena] = $napis;
        $db = Db::getInstance();

        $db->delete('translation', '`id_lang` = ' . $idLang . ' AND `key` = "' . pSQL($klucz) . '" AND `domain` = "' . pSQL($domena) . '" AND `theme` IS NULL');
        $db->insert('translation', [
            'id_lang' => $idLang,
            'key' => pSQL($klucz),
            'translation' => pSQL($tresc, true),
            'domain' => pSQL($domena),
        ]);
    }

    /**
     * Katalog tłumaczeń jest składany raz i trzymany w pamięci podręcznej,
     * więc nowe napisy zobaczyłby dopiero ktoś, kto ją wyczyści.
     */
    private function wyczyscTlumaczenia(): void
    {
        foreach (['prod', 'dev'] as $srodowisko) {
            $katalog = _PS_ROOT_DIR_ . '/var/cache/' . $srodowisko . '/translations';

            if (is_dir($katalog)) {
                Tools::deleteDirectory($katalog, false);
            }
        }
    }
}
