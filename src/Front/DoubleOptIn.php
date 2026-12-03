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

use Context;
use Customer;
use Db;
use Hook;
use Quince\Cmp\Storage\ConsentLog;
use Quince\Cmp\Storage\ConsentTypes;
use Quince\Cmp\Storage\Schema;

/**
 * Zapis, który ważny jest dopiero po potwierdzeniu linkiem z maila (double opt-in).
 *
 * Klient zaznacza newsletter w sklepie, ale to jeszcze nie zgoda: zgodą jest
 * dopiero kliknięcie w link, który wysyła mu system mailingowy. Do tej chwili
 * nic w sklepie nie może pokazywać go jako zapisanego: ani flaga na koncie
 * klienta, ani lista modułu `ps_emailsubscription`, ani stan zgody w dzienniku.
 *
 * Moduł sam niczego nie wysyła. Czy dany kod wymaga potwierdzenia, mówi moduł,
 * który potwierdzenie obsługuje (hak `actionQuinceConsentNeedsConfirmation`).
 * Prośbę dostaje hakiem `actionQuinceConsentPending`, a wynik oddaje przez
 * `confirm()`, `expire()` albo `withdraw()` (publiczne metody modułu). Bez
 * takiego modułu wszystko działa jak dotąd: zaznaczenie od razu jest zgodą.
 *
 * Wstrzymujemy wyłącznie to, co zaznaczył sam klient na froncie sklepu.
 * Pracownik w panelu i system zewnętrzny (Webservice, Admin API) zapisują od
 * razu: odpowiadają za to, że zgodę już mają.
 */
final class DoubleOptIn
{
    /** Źródło wpisu potwierdzającego w dzienniku. */
    public const SOURCE_CONFIRMED = 'double_optin';

    /**
     * Kody wstrzymane w trwającym żądaniu, po adresie e-mail. Zapisane przed
     * zapisem konta, odczytane po nim, kiedy konto ma już numer.
     *
     * @var array<string,array<int,string>>
     */
    private static array $wstrzymane = [];

    /** @var array<string,bool> */
    private static array $wymaga = [];

    public function __construct(
        private readonly ConsentLog $log = new ConsentLog(),
        private readonly ConsentTypes $types = new ConsentTypes()
    ) {
    }

    /**
     * Czy zapis tego kodu w tym sklepie i języku czeka na potwierdzenie.
     * Język ma znaczenie: moduł wysyłający mail może obsługiwać zapis tylko
     * w części języków (np. lista newslettera wybrana tylko dla polskiego),
     * a w pozostałych zaznaczenie zostaje zwykłą zgodą.
     */
    public static function wymaga(string $code, int $idShop, int $idLang = 0): bool
    {
        $idLang = $idLang > 0 ? $idLang : (int) Context::getContext()->language->id;
        $klucz = $idShop . ':' . $idLang . ':' . $code;

        if (!isset(self::$wymaga[$klucz])) {
            $odpowiedzi = Hook::exec(
                'actionQuinceConsentNeedsConfirmation',
                ['code' => $code, 'id_shop' => $idShop, 'id_lang' => $idLang],
                null,
                true
            );

            self::$wymaga[$klucz] = is_array($odpowiedzi) && in_array(true, $odpowiedzi, true);
        }

        return self::$wymaga[$klucz];
    }

    /**
     * Przed zapisem konta: zaznaczenie przez klienta pola, które wymaga
     * potwierdzenia, zdejmujemy i zapamiętujemy jako prośbę.
     *
     * Rejestracja, konto gościa w kasie i ustawienia konta przechodzą przez ten
     * sam zapis obiektu, więc jedno miejsce obejmuje wszystkie trzy.
     */
    public function przedZapisemKlienta(Customer $klient): void
    {
        if (!self::odKlienta() || (string) $klient->email === '') {
            return;
        }

        $idShop = (int) ($klient->id_shop ?: Context::getContext()->shop->id);
        $idLang = (int) ($klient->id_lang ?: Context::getContext()->language->id);
        $dotad = $klient->id ? $this->zapisaneWartosci((int) $klient->id) : [];

        foreach ($this->types->coreFieldMap($idShop) as $pole => $kod) {
            if ((int) $klient->{$pole} !== 1 || (int) ($dotad[$pole] ?? 0) === 1 || !self::wymaga($kod, $idShop, $idLang)) {
                continue;
            }

            $klient->{$pole} = 0;

            if ($pole === 'newsletter') {
                $klient->newsletter_date_add = null;
            }

            self::$wstrzymane[strtolower((string) $klient->email)][] = $kod;
        }
    }

    /**
     * Po zapisie konta: prośby wstrzymane przed zapisem trafiają do dziennika
     * jako `pending` i do modułu, który wyśle mail z linkiem.
     */
    public function poZapisieKlienta(Customer $klient, string $source): void
    {
        $email = strtolower((string) $klient->email);
        $kody = self::$wstrzymane[$email] ?? [];
        unset(self::$wstrzymane[$email]);

        foreach (array_unique($kody) as $kod) {
            $this->prosba(
                $kod,
                (string) $klient->email,
                (int) $klient->id,
                (int) ($klient->id_shop ?: Context::getContext()->shop->id),
                (int) ($klient->id_lang ?: Context::getContext()->language->id),
                $source
            );
        }
    }

    /**
     * Zapis w bloku newslettera (`ps_emailsubscription`), już przyjęty przez
     * moduł: wpis cofamy do stanu „nieaktywny” i składamy prośbę.
     *
     * Moduł zapisuje gościa do własnej tabeli, a klienta z kontem flagą na
     * koncie, w obu przypadkach zapytaniem SQL, bez obiektu, więc tu nie
     * działa `przedZapisemKlienta()`.
     *
     * @return bool czy zapis został wstrzymany (wtedy nie jest zgodą)
     */
    public function zapisZBloku(string $email, int $idShop, int $idLang): bool
    {
        if (!self::wymaga('newsletter', $idShop, $idLang) || !\Validate::isEmail($email)) {
            return false;
        }

        $db = Db::getInstance();
        $idCustomer = $this->kontoKlienta($email, $idShop);

        if ($idCustomer > 0) {
            $db->update('customer', ['newsletter' => 0, 'newsletter_date_add' => null], '`id_customer` = ' . $idCustomer, 0, true);
        }

        $db->update('emailsubscription', ['active' => 0], '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop);

        $this->prosba('newsletter', $email, $idCustomer, $idShop, $idLang, ConsentLog::SOURCE_NEWSLETTER);

        return true;
    }

    /**
     * Przed zapisem w bloku: gość, którego prośba nie została jeszcze
     * potwierdzona, ma w tabeli modułu nieaktywny wpis, a moduł odpowiedziałby
     * mu „ten adres jest już zapisany” i nie wysłał nic ponownie. Usuwamy ten
     * wpis, żeby zapis przeszedł od nowa i link przyszedł jeszcze raz.
     */
    public function przedZapisemZBloku(string $email, int $idShop): void
    {
        if (!self::wymaga('newsletter', $idShop) || !\Validate::isEmail($email)) {
            return;
        }

        Db::getInstance()->delete(
            'emailsubscription',
            '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop . ' AND `active` = 0'
        );
    }

    /**
     * Potwierdzenie linkiem z maila: dopiero teraz zgoda.
     *
     * @param string $kiedy chwila kliknięcia (`Y-m-d H:i:s`), nie chwila odczytu
     *
     * @return bool czy dopisano zgodę (false, gdy już była)
     */
    public function confirm(string $code, string $email, int $idShop, string $kiedy, string $source = self::SOURCE_CONFIRMED): bool
    {
        if (!\Validate::isEmail($email)) {
            return false;
        }

        $idCustomer = $this->kontoKlienta($email, $idShop);

        // Potwierdzić można tylko prośbę złożoną w tym sklepie: lista
        // w systemie mailingowym bywa wspólna dla kilku sklepów i zasilana
        // także spoza nich.
        if (!$this->bylaProsba($code, $email, $idShop) || $this->log->bezZmiany($code, true, $idShop, $email, $idCustomer)) {
            return false;
        }

        $this->log->record($code, true, $idShop, $this->jezykProsby($code, $email, $idShop), [
            'email' => $email,
            'id_customer' => $idCustomer,
            'source' => $source,
            'form_id' => 'double_optin',
            'ip' => '',
            'user_agent' => '',
            'date_add' => self::data($kiedy),
        ]);

        if ($code === 'newsletter') {
            if ($idCustomer > 0) {
                Db::getInstance()->update('customer', ['newsletter_date_add' => self::data($kiedy)], '`id_customer` = ' . $idCustomer);
            }

            $db = Db::getInstance();
            $wpis = '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop;

            if ($db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'emailsubscription` WHERE ' . $wpis)) {
                $db->update('emailsubscription', ['active' => 1, 'newsletter_date_add' => self::data($kiedy)], $wpis);
            } elseif ($idCustomer <= 0) {
                // Gość, którego wpis zniknął przy wygaśnięciu prośby, a kliknął później.
                $db->insert('emailsubscription', [
                    'id_shop' => $idShop,
                    'id_shop_group' => (int) \Shop::getGroupFromShop($idShop),
                    'email' => pSQL($email),
                    'newsletter_date_add' => self::data($kiedy),
                    'ip_registration_newsletter' => '',
                    'http_referer' => '',
                    'active' => 1,
                    'id_lang' => $this->jezykProsby($code, $email, $idShop),
                ]);
            }
        }

        return true;
    }

    /**
     * Prośba bez potwierdzenia w czasie. Nie jest wycofaniem: nikt niczego nie
     * wycofał, zgody po prostu nie było.
     */
    public function expire(string $code, string $email, int $idShop): bool
    {
        if (!in_array($code, $this->log->oczekujace($idShop, 0, $email), true)) {
            return false;
        }

        $this->log->record($code, false, $idShop, $this->jezykProsby($code, $email, $idShop), [
            'email' => $email,
            'id_customer' => $this->kontoKlienta($email, $idShop),
            'source' => self::SOURCE_CONFIRMED,
            'form_id' => 'double_optin:expired',
            'ip' => '',
            'user_agent' => '',
            'status' => Schema::LOG_EXPIRED,
        ]);

        if ($code === 'newsletter') {
            Db::getInstance()->delete(
                'emailsubscription',
                '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop . ' AND `active` = 0'
            );
        }

        return true;
    }

    /**
     * Wycofanie zgłoszone przez system mailingowy (wypis z linku w mailu).
     *
     * @return bool czy dopisano wycofanie (false, gdy zgody nie było)
     */
    public function withdraw(string $code, string $email, int $idShop, string $source): bool
    {
        $idCustomer = $this->kontoKlienta($email, $idShop);

        if (!\Validate::isEmail($email) || $this->stan($code, $email, $idShop) !== true) {
            return false;
        }

        $this->log->record($code, false, $idShop, $this->jezykProsby($code, $email, $idShop), [
            'email' => $email,
            'id_customer' => $idCustomer,
            'source' => $source,
            'form_id' => 'external:unsubscribe',
            'ip' => '',
            'user_agent' => '',
        ]);

        if ($code === 'newsletter') {
            Db::getInstance()->delete('emailsubscription', '`email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop);
        }

        return true;
    }

    /** Bieżący stan zgody tej osoby: true, false albo null (nigdy nie decydowała). */
    public function stan(string $code, string $email, int $idShop): ?bool
    {
        $idCustomer = $this->kontoKlienta($email, $idShop);
        $osoba = '`email` = "' . pSQL($email) . '"' . ($idCustomer > 0 ? ' OR `id_customer` = ' . $idCustomer : '');

        // Osobno od `ConsentLog::ostatnieDlaOsoby()`: tamto szuka po koncie,
        // a tu osobą bywa gość, którego znamy tylko z adresu.
        $ostatnie = Db::getInstance()->getValue(
            'SELECT `granted` FROM `' . _DB_PREFIX_ . Schema::TABLE_LOG . '`
             WHERE `id_shop` = ' . $idShop . ' AND `code` = "' . pSQL($code) . '" AND (' . $osoba . ')
               AND `status` = "' . Schema::LOG_CONFIRMED . '"
             ORDER BY `date_add` DESC, `id_cmp_log` DESC'
        );

        if ($ostatnie === false) {
            // Konto sprzed dziennika: flaga na koncie jest jedynym śladem.
            if ($idCustomer > 0 && $code === 'newsletter') {
                return (bool) Db::getInstance()->getValue('SELECT `newsletter` FROM `' . _DB_PREFIX_ . 'customer` WHERE `id_customer` = ' . $idCustomer);
            }

            return null;
        }

        return (bool) $ostatnie;
    }

    /**
     * Kody czekające na potwierdzenie u zalogowanego klienta. Dla motywu:
     * pole na koncie jest wtedy puste, a klient powinien wiedzieć dlaczego.
     *
     * @return array<int,string>
     */
    public function oczekujaceKlienta(Customer $klient, int $idShop): array
    {
        if (!$klient->id) {
            return [];
        }

        return $this->log->oczekujace($idShop, (int) $klient->id, (string) $klient->email);
    }

    private function prosba(string $kod, string $email, int $idCustomer, int $idShop, int $idLang, string $source): void
    {
        $this->log->record($kod, true, $idShop, $idLang, [
            'email' => $email,
            'id_customer' => $idCustomer,
            'source' => $source,
            'form_id' => 'double_optin:request',
            'status' => Schema::LOG_PENDING,
        ]);

        Hook::exec('actionQuinceConsentPending', [
            'code' => $kod,
            'email' => $email,
            'id_customer' => $idCustomer,
            'id_shop' => $idShop,
            'id_lang' => $idLang,
            'source' => $source,
        ]);
    }

    private function bylaProsba(string $kod, string $email, int $idShop): bool
    {
        return (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . Schema::TABLE_LOG . '`
             WHERE `id_shop` = ' . $idShop . ' AND `code` = "' . pSQL($kod) . '" AND `email` = "' . pSQL($email) . '"
               AND `status` IN ("' . Schema::LOG_PENDING . '", "' . Schema::LOG_EXPIRED . '")'
        );
    }

    /** Język, w którym klient widział treść zgody: z jego prośby, a bez niej domyślny sklepu. */
    private function jezykProsby(string $kod, string $email, int $idShop): int
    {
        $idLang = (int) Db::getInstance()->getValue(
            'SELECT `id_lang` FROM `' . _DB_PREFIX_ . Schema::TABLE_LOG . '`
             WHERE `id_shop` = ' . $idShop . ' AND `code` = "' . pSQL($kod) . '" AND `email` = "' . pSQL($email) . '"
               AND `status` = "' . Schema::LOG_PENDING . '"
             ORDER BY `id_cmp_log` DESC'
        );

        return $idLang > 0 ? $idLang : (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
    }

    /** Konto klienta pod tym adresem w sklepie; konto pełne ma pierwszeństwo przed kontem gościa. */
    private function kontoKlienta(string $email, int $idShop): int
    {
        return (int) Db::getInstance()->getValue(
            'SELECT `id_customer` FROM `' . _DB_PREFIX_ . 'customer`
             WHERE `email` = "' . pSQL($email) . '" AND `id_shop` = ' . $idShop . ' AND `deleted` = 0
             ORDER BY `is_guest` ASC, `id_customer` DESC'
        );
    }

    /** @return array<string,mixed> */
    private function zapisaneWartosci(int $idCustomer): array
    {
        $wiersz = Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'customer` WHERE `id_customer` = ' . $idCustomer);

        return is_array($wiersz) ? $wiersz : [];
    }

    /** Czy zapis zleca klient na froncie sklepu (nie pracownik, nie system zewnętrzny). */
    private static function odKlienta(): bool
    {
        return Context::getContext()->controller instanceof \FrontController;
    }

    private static function data(string $kiedy): string
    {
        $czas = strtotime($kiedy);

        return date('Y-m-d H:i:s', $czas !== false ? $czas : time());
    }
}
