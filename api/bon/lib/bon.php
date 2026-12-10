<?php
// Wspólne funkcje backendu bonów (plan/BONY-PLAN-TECHNICZNY.md; etap 1: 2026-11-21).
// Plik tylko definiuje funkcje – nic nie wypisuje. Na produkcji katalog /api/bon/lib/ jest zablokowany w .htaccess
// (scripts/produkcja.mjs, sprawdza scripts/sprawdz.mjs). Na Netlify (wersja testowa) PHP się nie wykonuje.
//
// Konfiguracja POZA repo: na OVH <katalog domowy>/konfig/bony.php (wzór plan/konfig-bony.przyklad.php).
// Testy lokalne podają inną ścieżkę zmienną środowiskową BONY_KONFIG (tests/php/).
//
// Zasady: kwoty liczone w groszach (int), do bazy jako tekst „123.45” (DECIMAL(10,2)); nigdy float w bazie.
// Daty w czasie polskim liczone w PHP. „Wygasły” liczony przy odczycie z expires_at.

declare(strict_types=1);

const BON_ALFABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // 32 znaki, bez 0/O/1/I
const BON_STREFA = 'Europe/Warsaw';
// marka (Bartek 27.11 – jak firma.marka w src/data/kontakt.yaml): podpisy, tematy maili, PDF, panel. NAP (firma.nazwa) zostaje w stopce
const BON_MARKA = ['mian' => 'Gabinet Podologiczny EWA', 'dop' => 'Gabinetu Podologicznego EWA', 'miejsc' => 'Gabinecie Podologicznym EWA'];

// --- środowisko testowe (#262, Backend 2, 2026-11-28) ---
// Katalog strony na OVH (ten, do którego Git OVH pobiera paczkę) o nazwie kończącej się na „-test” (np. astro-test) = środowisko
// testowe: konfig z <katalog domowy>/konfig-test/bony.php (osobny katalog = osobne dzienniki, znaczniki i pliki trybu „plik”),
// a ten plik MUSI mieć 'srodowisko' => 'test'. Inny katalog (astro-www) = konfig/bony.php jak dotąd. Wybór po katalogu, nie po
// nagłówku Host (ten ustawia klient; cron nie ma go wcale). W środowisku testowym kod WYMUSZA wyłączniki z BON_TEST_WYMUSZONE
// (po scaleniu ustawień, więc lib/ustawienia.php ani konfig ich nie włączą), a bon_siec_zablokuj() pilnuje każdego wyjścia na
// zewnątrz (Easytools, Mailjet, SMTP, mail()) – poza sondą sieci log.php?siec=1 (DNS/TCP/HTTPS bez kluczy, celowo: #363).
// Baza w trybie testowym musi mieć „test” w nazwie. Instrukcja: plan/BONY-SRODOWISKO-TESTOWE.md.
const BON_TEST_WYMUSZONE = [
    'mail_tryb' => 'plik',            // maile i powiadomienia tylko do plików w konfig-test/ (podgląd treści bez wysyłki)
    'mail_zapas' => false,
    'mail_zapas_test_do' => null,
    'sync_tryb' => 'wylaczony',       // bez synchronizacji z Easytools
    'webhook_tryb' => 'log',          // dzwonek nie tworzy bonów
    'straznik' => false,
    'easytools_odbieraj_dostep' => false,
    'tabele_przedrostek' => 'test_',  // tylko tabele test_* (próba przywrócenia kopii z #260 – w osobnej bazie, nie tutaj)
    // klucze puste nawet wtedy, gdy ktoś wklei je do konfigu testowego – klucze Easytools i Mailjeta są te same co na produkcji
    'easytools_api_key' => '',
    'mailjet_api_key' => '',
    'mailjet_api_secret' => '',
    'mail_smtp_haslo' => '',
    'test_token' => '',               // test-ovh.php (CREATE/DROP test_*) w środowisku testowym nie działa
];

/** 'test' dla katalogu strony z końcówką „-test”, inaczej 'produkcja'. */
function bon_srodowisko_katalogu(string $katalogStrony): string {
    return preg_match('/-test$/i', bon_katalog_nazwa($katalogStrony)) ? 'test' : 'produkcja';
}

/** Sama nazwa katalogu (ukośniki Windows i końcowy „/” bez znaczenia). */
function bon_katalog_nazwa(string $katalog): string {
    return basename(rtrim(str_replace('\\', '/', $katalog), '/'));
}

/** Ścieżka konfigu: BONY_KONFIG (testy, podgląd) albo z katalogu strony; [plik, czy katalog wymaga trybu test]. */
function bon_konfig_sciezka(?string $zmienna, string $katalogStrony): array {
    if ($zmienna !== null && $zmienna !== '') return [$zmienna, false];
    $test = bon_srodowisko_katalogu($katalogStrony) === 'test';
    return [dirname($katalogStrony) . ($test ? '/konfig-test/bony.php' : '/konfig/bony.php'), $test];
}

/** dbname z DSN-a MySQL („…;dbname=X;…”); SQLite – nazwa pliku bazy. Pusty tekst, gdy nie da się ustalić. */
// Przegląd #397 (runda 2): tylko klucz `dbname` po „mysql:” albo „;”, z wielkością liter jak w PDO; dwa `dbname` = błąd
// (nie zgadujemy, którą bazę PDO wybierze – mogłaby to być produkcyjna).
function bon_baza_nazwa(string $dsn): string {
    if (str_starts_with($dsn, 'sqlite:')) return basename(substr($dsn, 7));
    if (!str_starts_with($dsn, 'mysql:')) return '';
    // „;;” to w DSN-ie PDO średnik WEWNĄTRZ wartości – nie rozkładamy tego, tylko odmawiamy (nazwa bazy nie ma średników)
    if (str_contains($dsn, ';;')) throw new RuntimeException('db_dsn: średnik w wartości („;;”) – nieobsługiwane');
    $nazwy = [];
    foreach (explode(';', substr($dsn, 6)) as $para) {
        [$klucz, $wartosc] = array_pad(explode('=', $para, 2), 2, null);
        // PDO pomija białe znaki przed kluczem („; dbname=…”, tab) – inaczej „dbname=bonytest; dbname=ewaprod” przeszłoby jako test
        if (ltrim($klucz, " \t\r\n") === 'dbname' && $wartosc !== null) $nazwy[] = $wartosc;
    }
    if (count($nazwy) > 1) throw new RuntimeException('db_dsn: dbname podane więcej niż raz');
    return $nazwy[0] ?? '';
}

function bon_srodowisko_testowe(array $k): bool {
    return ($k['srodowisko'] ?? '') === 'test';
}

/** Twarda blokada wyjścia na zewnątrz w środowisku testowym – przed wszystkimi zaczepami testów (easytools_http, _test_mail). */
function bon_siec_zablokuj(array $k, string $co): void {
    if (bon_srodowisko_testowe($k)) throw new RuntimeException("środowisko testowe: $co wyłączone");
}

function bon_konfig(): array {
    $zmienna = getenv('BONY_KONFIG') ?: null;
    [$plik, $katalogTest] = bon_konfig_sciezka($zmienna, dirname(__DIR__, 3));
    return bon_konfig_wczytaj($plik, $katalogTest, $zmienna ? null : dirname(__DIR__, 3));
}

/** Wczytanie i scalenie konfigu (osobno od bon_konfig, żeby testy sprawdziły katalog *-test bez prawdziwego katalogu). */
// $katalogStrony: gdy konfig ma 'tylko_katalog' (np. 'astro-www' w konfig/bony.php produkcji), wczytanie z innego katalogu strony
// = błąd – katalog testowy nazwany bez końcówki „-test” nie przejmie po cichu konfigu produkcji. null = bez sprawdzenia (BONY_KONFIG).
function bon_konfig_wczytaj(string $plik, bool $katalogTest, ?string $katalogStrony = null): array {
    if (!is_file($plik)) throw new RuntimeException($katalogTest ? 'brak konfiguracji środowiska testowego (konfig-test/bony.php)' : 'brak konfiguracji bonów');
    $k = require $plik;
    if (!is_array($k)) throw new RuntimeException('konfiguracja bonów nie zwraca tablicy');
    $srodowisko = $k['srodowisko'] ?? 'produkcja';
    if (!in_array($srodowisko, ['produkcja', 'test'], true)) throw new RuntimeException('zła wartość srodowisko w konfiguracji (produkcja albo test)');
    // katalog *-test z konfigiem bez 'srodowisko' => 'test' (np. skopiowany konfig produkcji) = błąd, nigdy cicha praca jak produkcja
    if ($katalogTest && $srodowisko !== 'test') throw new RuntimeException('konfig-test/bony.php bez srodowisko = test');
    // przegląd #397: tryb testowy tylko na bazie z „test” w nazwie – kopia konfigu produkcji z dopisanym srodowisko = test
    // nie ruszy prawdziwej bazy bonów (sekrety i tak kasuje BON_TEST_WYMUSZONE)
    if ($srodowisko === 'test' && !str_contains(mb_strtolower(bon_baza_nazwa((string)($k['db_dsn'] ?? ''))), 'test')) {
        throw new RuntimeException('środowisko testowe: nazwa bazy w db_dsn musi zawierać „test”');
    }
    $tylko = (string)($k['tylko_katalog'] ?? '');
    if ($tylko !== '' && $katalogStrony !== null && bon_katalog_nazwa($katalogStrony) !== $tylko) {
        throw new RuntimeException('konfig bonów przypięty do innego katalogu strony (tylko_katalog)');
    }
    // 2026-11-24 (wpis 11:30): domyślne w kodzie ← lib/ustawienia.php z repo ← konfig/bony.php na serwerze (serwer wygrywa)
    $k['_serwer_klucze'] = array_keys($k);
    $k['_katalog'] = dirname($plik);
    $k['srodowisko'] = $srodowisko;
    $k = bon_konfig_scal($k);
    return $srodowisko === 'test' ? array_replace($k, BON_TEST_WYMUSZONE) : $k;
}

function bon_konfig_scal(array $k): array {
    return $k + bon_ustawienia_repo() + [
        'webhook_tryb' => 'log',
        'tabele_przedrostek' => '',
        'kwota_jednostka' => 'pln',
        'prog_wstrzymania' => 0.8,
        'min_dowolna_pln' => 180,
        'kod_prefix' => 'EWA',
        'pole_dla' => ['bon-dla', 'bon_dla', 'dla kogo (imię na bonie)'], // Easytools zamienia „_” na „-” w nazwie pola (2026-11-21)
        'pole_od' => ['bon-od', 'bon_od', 'od kogo'],
        'ceny' => ['bon-200' => 200, 'bon-300' => 300, 'bon-500' => 500, 'bon-dowolna' => 'dowolna'],
        'verify_limit_na_minute' => 20,
        'mail_tryb' => 'mail',
        // synchronizacja z API Easytools (lib/easytools.php, 2026-11-23): nazwa wariantu z API → nominał. API przy pozycji zamówienia
        // NIE podaje price_id (sprawdzone 23.11 i 25.11 na zamówieniu), więc rozstrzyga nazwa; nazwa, kolor i ważność bonu i tak liczą się
        // z WARTOŚCI (mapa „kamienie”, wpis 21:47). Wpis „warianty” w konfigu ZASTĘPUJE tę mapę w całości (bez scalania).
        // Wpis czatu 22:39: nowe nazwy LIVE w Easytools od 25.11 22:39 – zamówienie utworzone przed „stare_przed” → „warianty_stare”,
        // od „nowe_od” → „warianty”, pomiędzy → bon wstrzymany. Kwota zapłacona NIE rozstrzyga (rabat: Szafirowy 300 zł za 270 zł = 300 zł).
        'warianty' => [
            'Bon 200 zł' => 200, 'Bon 300 zł' => 300, 'Bon 500 zł' => 500, 'Dowolna kwota (od 180 zł)' => 'dowolna', 'Dowolna kwota' => 'dowolna',
        'Twoja kwota' => 'dowolna', // Bartek 2026-11-26 17:59: nowa nazwa wariantu dowolnej kwoty w Easytools (stare zostają dla zamówień sprzed zmiany)
            'Bon Topazowy' => 200, 'Bon Szafirowy' => 300, 'Bon Szmaragdowy' => 500,
        ],
        // stare nazwy (live do 25.11 22:39) – tylko zapas: wszystkie zamówienia sprzed publikacji to testy do wyczyszczenia przed startem
        'warianty_stare' => [
            'Bon 200 zł' => 200, 'Bon 300 zł' => 300, 'Bon 500 zł' => 500, 'Dowolna kwota (od 180 zł)' => 'dowolna',
            'Bon Szmaragdowy' => 200, 'Bon Rubinowy' => 300, 'Bon Szafirowy' => 'dowolna', // stara nazwa 500 zł usunięta (Bartek 25.11) – taki bon czeka na sprawdzenie
        ],
        'warianty_zmiana' => ['stare_przed' => '2026-11-25 22:38:00', 'nowe_od' => '2026-11-25 22:40:00'], // czas polski
        // kamień bonu (wpis 21:47): nazwa, kolor i ważność z WARTOŚCI POCZĄTKOWEJ (nie z wariantu, nie z kwoty po rabacie).
        // Progi = górne granice włącznie, rosnąco; ostatni bez granicy. Kolejne „staty” bonu = nowe pola tutaj, bez zmiany kodu.
        'kamienie' => [
            ['do_pln' => 200, 'nazwa' => 'Bon Topazowy', 'kolor' => 'zloty', 'waznosc_miesiecy' => 6],
            ['do_pln' => 300, 'nazwa' => 'Bon Szafirowy', 'kolor' => 'granat', 'waznosc_miesiecy' => 6],
            ['do_pln' => 500, 'nazwa' => 'Bon Szmaragdowy', 'kolor' => 'zielen', 'waznosc_miesiecy' => 12],
            ['do_pln' => null, 'nazwa' => 'Bon Rubinowy', 'kolor' => 'czerwony', 'waznosc_miesiecy' => 12],
        ],
        'sync_tryb' => 'raport',
        'sync_dni' => 7,
        'sync_odstep_s' => 20,
    ];
}

/** Ustawienia jawne z repo (lib/ustawienia.php); BONY_USTAWIENIA podmienia plik (testy), 'brak' = bez pliku. Zły plik = wyjątek. */
function bon_ustawienia_repo(): array {
    $plik = getenv('BONY_USTAWIENIA') ?: __DIR__ . '/ustawienia.php';
    if ($plik === 'brak' || !is_file($plik)) return [];
    $u = require $plik;
    if (!is_array($u)) throw new RuntimeException('lib/ustawienia.php nie zwraca tablicy');
    return $u;
}

/** Ustawienia jawne (wpis 11:30) – w log.php ze źródłem wartości: kod / repo / serwer. */
const BON_DOWOLNA_RABAT = 'Dowolna kwota z rabatem'; // wpis 18:20: początek uwagi i tematu alertu (do 25.11 „Szafirowy z rabatem”)

const BON_USTAWIENIA_JAWNE = [
    'sync_tryb', 'sync_od', 'sync_dni', 'sync_odstep_s', 'warianty', 'warianty_stare', 'warianty_zmiana', 'kamienie', 'ceny', 'prog_wstrzymania', 'min_dowolna_pln',
    'kod_prefix', 'verify_limit_na_minute', 'mail_nadawca', 'mail_odpowiedz', 'mail_powiadomienie',
    'telefon_pomoc_bony', 'telefon_pomoc_bony_godziny', 'mail_zapas', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_user',
    'webhook_tryb', 'kwota_jednostka', 'easytools_tryb', 'easytools_produkt_uuid', 'bon_adres_pelny_min', 'adres_limit_na_minute',
    'easytools_odbieraj_dostep', // #218
    'straznik', // #259
    'mail_zapas_test_do', // przełącznik testu zapasu – z repo zamiast FTP (wpis 11:35)
    'mail_obsluga',       // P-12: adres obsługi klientów (bony@)
    'mail_zdanie_rezygnacja', // wpis 17:47: zdanie o rezygnacji na /bon w mailu z bonem
    'mail_szablon_html',      // wpis 22:47: HTML maila z bonem z szablonu frontu (mail-bon.tpl)
    'konta_z_bazy',           // wpis 13:20 (25.11): konta panelu z bazy zamiast panel_konta
    'pomoc_imie',             // wpis 15:12 (25.11): kto pomaga z panelem (stopka po zalogowaniu)
];

/**
 * Skąd jest każde ustawienie jawne: ['zrodlo' => kod|repo|serwer, 'inne_niz_repo' => bool]. Bez wartości (adresy w mail_*).
 * „do_usuniecia” = klucze jawne w pliku na serwerze – po sprzątaniu lista ma być pusta (serwer trzyma tylko sekrety i konta).
 */
function bon_ustawienia_zrodla(array $k): array {
    $repo = bon_ustawienia_repo();
    $serwer = array_flip((array)($k['_serwer_klucze'] ?? []));
    $wynik = ['ustawienia' => [], 'do_usuniecia' => [], 'serwer_nadpisuje_inaczej' => []];
    foreach (BON_USTAWIENIA_JAWNE as $kl) {
        $zrodlo = isset($serwer[$kl]) ? 'serwer' : (array_key_exists($kl, $repo) ? 'repo' : 'kod');
        $inne = $zrodlo === 'serwer' && array_key_exists($kl, $repo) && $repo[$kl] != ($k[$kl] ?? null);
        $wynik['ustawienia'][$kl] = $zrodlo;
        if ($zrodlo === 'serwer') $wynik['do_usuniecia'][] = $kl;
        if ($inne) $wynik['serwer_nadpisuje_inaczej'][] = $kl;
    }
    return $wynik;
}

function bon_pdo(array $k): PDO {
    $pdo = new PDO($k['db_dsn'], $k['db_uzytkownik'] ?? null, $k['db_haslo'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec("SET NAMES utf8mb4");
    return $pdo;
}

// nazwa tabeli z przedrostkiem (test_ na testach OVH); tylko litery, cyfry i _
/** Instrukcja dla gabinetu (PDF) w katalogu konfigu na OVH, wgrana po FTP – ścieżka albo null, gdy pliku nie ma. */
function bon_instrukcja_plik(array $k): ?string {
    $kat = (string)($k['_katalog'] ?? '');
    $p = $kat !== '' ? $kat . '/instrukcja-gabinet.pdf' : '';
    return $p !== '' && is_file($p) ? $p : null;
}

function bon_tabela(array $k, string $nazwa): string {
    $p = (string)$k['tabele_przedrostek'];
    if (!preg_match('/^[a-z0-9_]*$/', $p)) throw new RuntimeException('zły przedrostek tabel');
    return $p . $nazwa;
}

// --- kwoty ---

// kwota z bazy lub z JSON-a → grosze; $jednostka 'pln' (50 = 50 zł) albo 'grosze' (5000 = 50 zł). Null przy złej wartości.
function bon_grosze($v, string $jednostka = 'pln'): ?int {
    if (is_int($v)) $n = $v;
    elseif (is_float($v) && is_finite($v)) $n = $v;
    elseif (is_string($v) && preg_match('/^\s*\d+([.,]\d{1,2})?\s*$/', $v)) $n = (float)str_replace(',', '.', trim($v));
    else return null;
    if ($n < 0) return null;
    return $jednostka === 'grosze' ? (int)round($n) : (int)round($n * 100);
}

// grosze → tekst do DECIMAL(10,2) i do JSON-a: 15000 → "150.00"
function bon_zl(int $grosze): string {
    return intdiv($grosze, 100) . '.' . str_pad((string)($grosze % 100), 2, '0', STR_PAD_LEFT);
}

// --- warianty i nazwy bonów ---

/** nazwa wariantu (Easytools) → nominał z mapy „warianty” (liczba zł | 'dowolna') albo null. Bez wielkości liter i twardych spacji. */
function bon_wariant_nominal(array $k, string $nazwa): int|float|string|null {
    $norm = static fn(string $s): string => mb_strtolower(trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $s) ?? ''), 'UTF-8');
    $szukana = $norm($nazwa);
    foreach ((array)($k['warianty'] ?? []) as $n => $w) if ($norm((string)$n) === $szukana) return $w;
    return null;
}

// awaryjny kamień, gdy w konfigu nie ma progów (nie powinno się zdarzyć – domyślne są w bon_konfig i ustawienia.php)
const BON_KAMIEN_ZAPAS = ['nazwa' => 'Bon podarunkowy', 'kolor' => 'czerwony', 'waznosc_miesiecy' => 6];

/**
 * Kamień bonu z wartości początkowej w groszach (wpis 21:47): pierwszy próg z „kamienie”, którego górna granica `do_pln` (włącznie)
 * nie jest mniejsza od wartości; próg bez granicy łapie resztę. Zwraca próg (nazwa, kolor, waznosc_miesiecy + przyszłe „staty”).
 * Nazwa wariantu z Easytools i price_id nie mają tu znaczenia – stara nazwa „Bon Rubinowy” (300 zł) krzyżuje się z nową.
 * Wartość poniżej najniższego progu (np. 0 albo brak) = najniższy kamień.
 */
function bon_kamien(array $k, int $grosze): array {
    $progi = array_values(array_filter((array)($k['kamienie'] ?? []), 'is_array'));
    usort($progi, static fn($a, $b) => ($a['do_pln'] ?? INF) <=> ($b['do_pln'] ?? INF));
    foreach ($progi as $p) {
        if (!isset($p['do_pln']) || $grosze <= (int)round((float)$p['do_pln'] * 100)) return $p + BON_KAMIEN_ZAPAS;
    }
    return $progi ? end($progi) + BON_KAMIEN_ZAPAS : BON_KAMIEN_ZAPAS;
}

/** Kamień bonu z wiersza (initial_pln – wartość początkowa, nie saldo i nie kwota po rabacie). */
function bon_kamien_bonu(array $k, array $bon): array {
    return bon_kamien($k, (int)bon_grosze($bon['initial_pln'] ?? null));
}

/** Nazwa bonu (mail, PDF, panel) – z kamienia wg wartości. Kwota zawsze z initial_pln. */
function bon_nazwa(array $k, array $bon): string {
    return (string)bon_kamien_bonu($k, $bon)['nazwa'];
}

/** Kolor bonu (wstążka, tło PDF, gem w panelu): zloty | granat | zielen | czerwony – z kamienia wg wartości. */
function bon_kolor(array $k, array $bon): string {
    return (string)bon_kamien_bonu($k, $bon)['kolor'];
}

// --- daty ---

function bon_teraz(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(BON_STREFA));
}

// data ważności: zakup + N miesięcy, ten sam dzień miesiąca; gdy go nie ma (29.02, 31.01 + 1 mies.) → ostatni dzień miesiąca
function bon_waznosc(DateTimeImmutable $zakup, int $miesiecy): string {
    $r = (int)$zakup->format('Y');
    $m = (int)$zakup->format('n') + $miesiecy;
    $r += intdiv($m - 1, 12);
    $m = ($m - 1) % 12 + 1;
    $dni = bon_dni_w_miesiacu($r, $m);
    $d = min((int)$zakup->format('j'), $dni);
    return sprintf('%04d-%02d-%02d', $r, $m, $d);
}

/**
 * R2-7 (#419, Bartek 9.12 23:30 „OK, zmieniaj”): czy data ważności bonu różni się od tej z kamienia i dnia zapłaty –
 * przedłużenie (panel, /bon) albo zmiana daty przez admina. Wtedy mail i PDF podają samą datę („Bon jest ważny do DD.MM.RRRR.”),
 * bo „ważny N miesięcy od dnia zakupu” byłoby nieprawdą. Bez czytelnej daty zakupu: false (zdanie jak dotąd).
 */
function bon_waznosc_zmieniona(array $k, array $bon): bool {
    if (!empty($bon['przedluzony_at'])) return true;
    $zakup = substr((string)($bon['created_at'] ?? ''), 0, 10);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $zakup, new DateTimeZone(BON_STREFA));
    if (!$d || $d->format('Y-m-d') !== $zakup) return false;
    return substr((string)($bon['expires_at'] ?? ''), 0, 10) !== bon_waznosc($d, (int)bon_kamien_bonu($k, $bon)['waznosc_miesiecy']);
}

function bon_dni_w_miesiacu(int $r, int $m): int {
    return (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $r, $m)))->format('t');
}

// status widoczny na zewnątrz: 'valid' po terminie → 'expired' (bez crona, admin może zmienić expires_at)
function bon_status_efektywny(array $bon, ?DateTimeImmutable $teraz = null): string {
    $dzis = ($teraz ?? bon_teraz())->format('Y-m-d');
    if ($bon['status'] === 'valid' && substr((string)$bon['expires_at'], 0, 10) < $dzis) return 'expired';
    return (string)$bon['status'];
}

// --- terminy z regulaminu (krok 4, 2026-11-23; te same funkcje użyją /bon w krokach 2 i 5) ---
// Daty w czasie polskim, liczone na dniach kalendarzowych (bez godzin). created_at bonu = chwila ZAPŁATY (bon_data_zaplaty),
// nie utworzenia wiersza – regulamin liczy 14 dni i 6 miesięcy „od dnia zapłaty”.

/**
 * Chwila zapłaty zamówienia (2026-11-23): od jej dnia liczą się 14 dni na rezygnację i 6 miesięcy ważności. Bon utworzony
 * przez synchronizację po północy nie może dostać dnia utworzenia zamiast dnia zapłaty.
 * $zrodlo: tekst daty z API (ISO 8601: „date” transakcji, awaryjnie created_at zamówienia) albo liczba sekund unix
 * (webhook: timestamp). Brak, nieczytelna albo spoza [teraz − 30 dni, teraz + 5 min] → $teraz.
 */
function bon_data_zaplaty(mixed $zrodlo, DateTimeImmutable $teraz): DateTimeImmutable {
    $strefa = new DateTimeZone(BON_STREFA);
    try {
        if (is_int($zrodlo) || (is_string($zrodlo) && ctype_digit($zrodlo))) $d = new DateTimeImmutable('@' . (int)$zrodlo);
        elseif (is_string($zrodlo) && trim($zrodlo) !== '') $d = new DateTimeImmutable($zrodlo, $strefa);
        else return $teraz;
    } catch (Throwable) {
        return $teraz;
    }
    $d = $d->setTimezone($strefa);
    if ($d > $teraz->modify('+5 minutes') || $d < $teraz->modify('-30 days')) return $teraz;
    return $d;
}

/**
 * Kwota zwrotu w groszach – JEDNO miejsce liczenia (wpis 18:00, decyzja Bartka 2026-11-24): proporcjonalnie do zapłaconej ceny,
 * żeby rabat nie wracał w gotówce. zwrot = floor(saldo × zapłacono / wartość), w dół do grosza; gdy zapłacono ≥ wartość – saldo.
 * Nigdy więcej niż zapłacono (limit Easytools remaining_refundable nakłada lib/zwroty.php). Dotyczy też bonu zatwierdzonego
 * mimo niedopłaty. Przykład: bon 200 zł kupiony za 180 zł, wykorzystane 100 zł → 90 zł (dawniej min(saldo, wpłata) = 100 zł).
 */
function bon_kwota_zwrotu(array $bon, ?int $saldoGr = null): int {
    $saldo = $saldoGr ?? (int)bon_grosze($bon['balance_pln']);
    $zaplacono = (int)bon_grosze($bon['paid_pln']);
    $wartosc = (int)bon_grosze($bon['initial_pln']);
    if ($saldo <= 0 || $zaplacono <= 0) return 0;
    if ($wartosc <= 0 || $zaplacono >= $wartosc) return min($saldo, $zaplacono);
    return min($zaplacono, intdiv($saldo * $zaplacono, $wartosc));
}

/** Ostatni dzień na rezygnację: dzień zapłaty + 14 (dzień zapłaty się nie liczy; 14. dzień jeszcze w terminie, 15. już nie). */
function bon_rezygnacja_termin(array $bon): string {
    $zaplata = new DateTimeImmutable(substr((string)$bon['created_at'], 0, 10), new DateTimeZone(BON_STREFA));
    return $zaplata->modify('+14 days')->format('Y-m-d');
}

/** Czy oświadczenie z dnia $data (RRRR-MM-DD: wysłanie maila / listu, złożenie w gabinecie, formularz na /bon) mieści się w terminie. */
function bon_rezygnacja_w_terminie(array $bon, string $data): bool {
    return $data >= substr((string)$bon['created_at'], 0, 10) && $data <= bon_rezygnacja_termin($bon);
}

const BON_PRZEDLUZENIE_MIESIECY = 3;
const BON_PRZEDLUZENIE_OKNO_DNI = 30;

/**
 * Jedno bezpłatne przedłużenie o 3 miesiące: bon ważny w bazie (także „po terminie” liczony z daty), saldo > 0, jeszcze nieprzedłużany,
 * dziś w oknie od 30 dni przed końcem ważności do 30 dni po nim. Nowa data = obecny koniec + 3 mies. (arytmetyka bon_waznosc).
 * Zwraca ['od','do','nowa'] albo null (przedłużenie niemożliwe).
 */
function bon_przedluzenie_okno(array $bon, ?DateTimeImmutable $teraz = null): ?array {
    if (!array_key_exists('przedluzony_at', $bon)) return null; // przed migracją kroku 1 na OVH: bez przycisku (UPDATE by się wywalił)
    if ($bon['status'] !== 'valid' || !empty($bon['przedluzony_at']) || (int)bon_grosze($bon['balance_pln']) <= 0) return null;
    $koniec = new DateTimeImmutable(substr((string)$bon['expires_at'], 0, 10), new DateTimeZone(BON_STREFA));
    $od = $koniec->modify('-' . BON_PRZEDLUZENIE_OKNO_DNI . ' days')->format('Y-m-d');
    $do = $koniec->modify('+' . BON_PRZEDLUZENIE_OKNO_DNI . ' days')->format('Y-m-d');
    $dzis = ($teraz ?? bon_teraz())->format('Y-m-d');
    if ($dzis < $od || $dzis > $do) return null;
    return ['od' => $od, 'do' => $do, 'nowa' => bon_waznosc($koniec, BON_PRZEDLUZENIE_MIESIECY)];
}

/**
 * Przedłużenie (panel: każda rola; /bon w kroku 5: klient). Wołać w transakcji, z bonem odczytanym FOR UPDATE.
 * Zwraca [kod HTTP, odpowiedź]. UPDATE z warunkiem przedluzony_at IS NULL – drugie kliknięcie / drugie urządzenie nie przedłuży dwa razy.
 */
function bon_przedluz(array $k, PDO $pdo, array $bon, string $kto, ?DateTimeImmutable $teraz = null): array {
    $teraz ??= bon_teraz();
    $okno = bon_przedluzenie_okno($bon, $teraz);
    if (!$okno) {
        $powod = !empty($bon['przedluzony_at']) ? 'Bon był już przedłużany – drugie bezpłatne przedłużenie nie przysługuje.'
            : ($bon['status'] !== 'valid' || (int)bon_grosze($bon['balance_pln']) <= 0 ? 'Tego bonu nie można przedłużyć.'
            : 'Przedłużenie jest możliwe od 30 dni przed końcem ważności do 30 dni po nim.');
        return [409, ['ok' => false, 'blad' => $powod]];
    }
    $stara = substr((string)$bon['expires_at'], 0, 10);
    $up = $pdo->prepare('UPDATE ' . bon_tabela($k, 'vouchers') . ' SET expires_at = ?, expires_at_pierwotna = ?, przedluzony_at = ?
                         WHERE id = ? AND przedluzony_at IS NULL AND status = \'valid\'');
    $up->execute([$okno['nowa'], $stara, $teraz->format('Y-m-d H:i:s'), $bon['id']]);
    if ($up->rowCount() !== 1) return [409, ['ok' => false, 'blad' => 'Bon był już przedłużany – drugie bezpłatne przedłużenie nie przysługuje.']];
    // prefiks „RRRR-MM-DD → RRRR-MM-DD” czyta lib/raport.php (saldo na koniec okresu, #210) – nie zmieniać
    $opis = "$stara → {$okno['nowa']} (o " . BON_PRZEDLUZENIE_MIESIECY . ' mies.)';
    bon_historia($k, $pdo, (int)$bon['id'], 'przedluzenie', $opis, $kto, $teraz);
    return [200, ['ok' => true, 'akcja' => 'przedluzenie', 'opis' => 'ważność przedłużona: ' . $opis, 'wazny_do' => $okno['nowa']]];
}

// --- kody ---

function bon_nowy_kod(string $prefix = 'EWA'): string {
    $z = '';
    for ($i = 0; $i < 8; $i++) $z .= BON_ALFABET[random_int(0, strlen(BON_ALFABET) - 1)];
    return $prefix . '-' . substr($z, 0, 4) . '-' . substr($z, 4, 4);
}

// wpisany kod → postać kanoniczna EWA-XXXX-XXXX albo null (wielkość liter i spacje/myślniki bez znaczenia)
function bon_normalizuj_kod(string $wpisany, string $prefix = 'EWA'): ?string {
    $s = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $wpisany) ?? '');
    if (strlen($s) !== strlen($prefix) + 8 || strncmp($s, $prefix, strlen($prefix)) !== 0) return null;
    $z = substr($s, strlen($prefix));
    if (strspn($z, BON_ALFABET) !== 8) return null;
    return $prefix . '-' . substr($z, 0, 4) . '-' . substr($z, 4, 4);
}

// --- pola własne checkoutu (Dla / Od) ---
// Struktura custom_fields nie jest opisana w dokumentacji Easytools – obsługujemy {"Nazwa": "wartość"}
// i listę [{"name"/"label"/"key": …, "value": …}]. Nazwy pól w konfigu (pole_dla, pole_od), bez wielkości liter.
function bon_pole_wlasne($pola, array $nazwy): ?string {
    if (!is_array($pola)) return null;
    $nazwy = array_map(static fn($n) => mb_strtolower(trim((string)$n), 'UTF-8'), $nazwy);
    foreach ($pola as $klucz => $wartosc) {
        if (is_array($wartosc)) {
            $klucz = $wartosc['name'] ?? $wartosc['label'] ?? $wartosc['key'] ?? null;
            $wartosc = $wartosc['value'] ?? null;
        }
        if (!is_string($klucz) || !is_scalar($wartosc)) continue;
        if (in_array(mb_strtolower(trim($klucz), 'UTF-8'), $nazwy, true)) {
            $v = bon_tekst((string)$wartosc, 80);
            return $v === '' ? null : $v;
        }
    }
    return null;
}

function bon_tekst(?string $v, int $max): string {
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', trim((string)$v)) ?? '';
    return mb_substr(trim($v), 0, $max, 'UTF-8');
}

// --- wspólny szablon HTML maili bonów (wpis 19:26): ten sam wygląd co mail z bonem dla potwierdzeń, maili obsługi i alertów ---
// Kolory i typografia jak na stronie (--c-ink #17504B, --c-akcja #236E66, Lato). Wersja tekstowa zostaje osobno (text/plain).

/**
 * Cały dokument HTML maila: nagłówek, treść (gotowy HTML), przyciski [[tekst, adres], …] i stopka.
 * $wewnetrzny – mail do gabinetu (bony@, alerty@, formularze): stopka „Powiadomienie ze strony” (#433, Kinger 28.11), bez pozdrowień dla klienta.
 */
// 2026-11-25 (wpis 01:12 pkt 3, propozycja frontu 23:30 przyjęta 1:1): wygląd jak mail-bon.tpl – tło #EAF2EE, biała karta 600 px
// z promieniem 24 px (telefon: 100%, odstępy 22/18), głowa: logo 44 px + „EWA” / „Gabinet Podologiczny” (marka, Bartek 27.11), tytuł 30 px waga 300,
// tekst 17 px/1.6 #2E5C57, przycisk-pigułka #236E66, podpis, pod kartą adres gabinetu. Układ tabelami (Outlook).
const BON_MAIL_FONT = "Lato, 'Segoe UI', Helvetica, Arial, sans-serif";
const BON_MAIL_AKAPIT = 'margin:0 0 14px;font-size:17px;line-height:1.6;color:#2E5C57';

function bon_mail_szablon(string $naglowek, string $trescHtml, array $przyciski = [], bool $wewnetrzny = false): string {
    $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $f = BON_MAIL_FONT;
    $guziki = '';
    foreach ($przyciski as [$napis, $adres]) {
        $guziki .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 22px"><tr><td style="border-radius:999px;background:#236E66">'
            . '<a href="' . $e((string)$adres) . '" style="display:inline-block;padding:13px 24px;font-family:' . $e($f) . ';font-size:17px;font-weight:700;'
            . 'color:#FFFFFF;text-decoration:none;border-radius:999px">' . $e((string)$napis) . '</a></td></tr></table>';
    }
    $podpis = $wewnetrzny
        ? '<p style="margin:22px 0 0;font-size:14px;line-height:1.5;color:#3E6863">Powiadomienie ze strony · ewa-gabinet.pl</p>'
        : '<p style="margin:8px 0 0;font-size:17px;line-height:1.6;color:#17504B">Pozdrawiamy serdecznie<br>' . $e(BON_MARKA['mian']) . '<br>'
          . '<a href="https://www.ewa-gabinet.pl" style="color:#17504B;text-decoration:underline">www.ewa-gabinet.pl</a></p>';
    $podKarta = $wewnetrzny ? '' : '<p style="margin:14px 0 0;font-family:' . $e($f) . ';font-size:13px;line-height:1.5;color:#3E6863">'
        . 'EWA Gabinet Kosmetyczno-Podologiczny, ul. ks. Piotra Skargi 72, 95-200 Pabianice</p>';
    return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="x-apple-disable-message-reformatting"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<title>' . $e($naglowek) . '</title><style>@media (max-width: 620px) { .kontener { width: 100% !important; } .wnetrze { padding: 22px 18px !important; }'
        . ' .tytul { font-size: 26px !important; } } a { color: #17504B; }'
        // #694: autolinki Apple Mail i Gmaila (telefon, data, adres) bez systemowego niebieskiego; nasze linki mają kolor i podkreślenie w style=""
        . ' a[x-apple-data-detectors] { color: inherit !important; text-decoration: none !important; font-size: inherit !important; font-family: inherit !important; font-weight: inherit !important; line-height: inherit !important; } u + #body a { color: inherit; text-decoration: none; font-size: inherit; font-family: inherit; font-weight: inherit; line-height: inherit; }</style></head>'
        . '<body id="body" style="margin:0;padding:0;background:#EAF2EE;-webkit-text-size-adjust:100%">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#EAF2EE"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" class="kontener" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;background:#FFFFFF;border-radius:24px">'
        . '<tr><td class="wnetrze" style="padding:28px 32px;font-family:' . $e($f) . ';color:#17504B;font-size:17px;line-height:1.6">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 22px"><tr>'
        . '<td style="padding:0 12px 0 0;vertical-align:middle"><img src="https://www.ewa-gabinet.pl/img/gabinet/logo.png" width="44" height="44" alt="EWA" style="display:block;width:44px;height:44px;border:0"></td>'
        . '<td style="vertical-align:middle;font-family:' . $e($f) . ';color:#17504B"><span style="font-size:19px;font-weight:700;letter-spacing:.04em">EWA</span><br>'
        . '<span style="font-size:14px;color:#3E6863">Gabinet Podologiczny</span></td></tr></table>'
        . '<h1 class="tytul" style="margin:0 0 14px;font-size:30px;line-height:1.2;font-weight:300;color:#17504B">' . $e($naglowek) . '</h1>'
        . $trescHtml . $guziki . $podpis
        . '</td></tr></table>' . $podKarta
        . '</td></tr></table></body></html>';
}

/**
 * Tekst maila → HTML treści: akapity po pustych liniach, w akapicie <br>, adresy https klikalne. Podpis „Pozdrawiamy serdecznie…”
 * z końca tekstu pomijamy – w HTML daje go stopka szablonu.
 */
function bon_mail_tekst_na_html(string $tekst): string {
    $tekst = preg_replace('/\n+Pozdrawiamy serdecznie\n.*$/su', '', rtrim($tekst)) ?? $tekst;
    $akapity = preg_split('/\n\s*\n/', trim($tekst)) ?: [];
    $html = '';
    foreach ($akapity as $a) {
        $a = htmlspecialchars($a, ENT_QUOTES, 'UTF-8');
        $a = preg_replace('#https://[^\s<]+#', '<a href="$0" style="color:#17504B;text-decoration:underline">$0</a>', $a) ?? $a;
        // numer bonu w jednej linii (na telefonie łamał się na myślniku); poza adresami (tam numer jest w href i tekście linku)
        $a = preg_replace('#(?<![=?/])\b[A-Z]{2,10}-[A-Z0-9]{4}-[A-Z0-9]{4}\b(?![^<]*</a>)#', '<span style="white-space:nowrap">$0</span>', $a) ?? $a;
        $html .= '<p style="' . BON_MAIL_AKAPIT . '">' . nl2br($a, false) . '</p>';
    }
    return $html;
}

/** HTML alertu gabinetu: szablon wewnętrzny, przycisk „Otwórz bon w panelu”, gdy w treści jest numer bonu (pierwszy z treści). */
function bon_powiadom_html(string $temat, string $tresc): string {
    $przyciski = [];
    if (preg_match('/\bEWA-[A-Z0-9]{4}-[A-Z0-9]{4}\b/', $temat . "\n" . $tresc, $m)) {
        $przyciski[] = ['Otwórz bon w panelu', 'https://www.ewa-gabinet.pl/panel-bonow?nr=' . rawurlencode($m[0])];
    }
    return bon_mail_szablon($temat, bon_mail_tekst_na_html($tresc), $przyciski, true);
}

// --- #220 (2026-11-27): treść maili powiadomień z danych – kwoty po polsku, imię zamiast loginu, UUID skrócone ---
// Kolejność: co się stało → kwota → bon → pola → co dalej → drobny druk (pełne identyfikatory). Wygląd: szablon frontu
// api/bon/lib/mail-powiadomienie.tpl (Front 2, pola {{…}} jak niżej); bez szablonu – HTML zapasowy w bon_mail_szablon.

/** Kwota do maili: 580 → „5,80 zł”, 25000 → „250 zł”, 120050 → „1 200,50 zł” (twarde spacje). Jak bon_kwota_tekst w pdf.php. */
function bon_kwota_pl(int $grosze): string {
    $zl = number_format(intdiv($grosze, 100), 0, ',', "\u{00A0}");
    $gr = $grosze % 100;
    return $zl . ($gr ? ',' . str_pad((string)$gr, 2, '0', STR_PAD_LEFT) : '') . "\u{00A0}zł";
}

/** Gotowy tekst (np. powód wstrzymania z bazy): „450.00 zł” → „450 zł”, „5.80 zł” → „5,80 zł”. Liczby bez „zł” bez zmian. */
function bon_kwoty_pl_w_tekscie(string $s): string {
    return preg_replace_callback('/\b(\d+)\.(\d{2})\s?zł/u', static fn($m) => bon_kwota_pl((int)$m[1] * 100 + (int)$m[2]), $s) ?? $s;
}

/** UUID → pierwsze 8 znaków + „…” (pełny w drobnym druku); inne identyfikatory bez zmian. */
function bon_id_krotko(string $id): string {
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) ? substr($id, 0, 8) . '…' : $id;
}

/**
 * Wersja tekstowa (text/plain i plik testowy) z danych $d: co (zdanie), kwota (grosze|null), bony [kody], pola [[etykieta, wartość]],
 * kwota_etykieta (domyślnie „Kwota”), dalej (akapit), drobny [[etykieta, wartość]] (pełne UUID), przycisk [tekst, adres] (domyślnie panel pierwszego bonu), klient (bool).
 */
function bon_powiadom_tekst(array $d): string {
    $linie = [];
    if (isset($d['kwota'])) $linie[] = ($d['kwota_etykieta'] ?? 'Kwota') . ': ' . bon_kwota_pl((int)$d['kwota']);
    $bony = array_values((array)($d['bony'] ?? []));
    if ($bony) $linie[] = (count($bony) > 1 ? 'Bony: ' : 'Bon: ') . implode(', ', $bony);
    foreach ((array)($d['pola'] ?? []) as [$e, $w]) $linie[] = "$e: $w";
    $czesci = [trim((string)($d['co'] ?? ''))];
    if ($linie) $czesci[] = implode("\n", $linie);
    if (trim((string)($d['dalej'] ?? '')) !== '') $czesci[] = trim((string)$d['dalej']);
    $przycisk = bon_powiadom_przycisk($d);
    if ($przycisk && empty($d['klient'])) $czesci[] = $przycisk[0] . ': ' . $przycisk[1];
    $drobny = bon_powiadom_drobny($d);
    if ($drobny) $czesci[] = "Szczegóły techniczne:\n" . implode("\n", array_map(static fn($p) => "{$p[0]}: {$p[1]}", $drobny));
    return implode("\n\n", array_filter($czesci, static fn($c) => $c !== '')) . "\n";
}

/** Drobny druk bez wpisów, których wartość stoi już bez zmian w polach (np. numer zamówienia, który nie jest UUID – nieskrócony). */
function bon_powiadom_drobny(array $d): array {
    $wPolach = array_map(static fn($p) => (string)($p[1] ?? ''), (array)($d['pola'] ?? []));
    return array_values(array_filter((array)($d['drobny'] ?? []), static fn($p) => !in_array((string)($p[1] ?? ''), $wPolach, true)));
}

/** Przycisk maila: podany w $d albo „Otwórz bon w panelu” dla pierwszego bonu (mail do gabinetu). */
function bon_powiadom_przycisk(array $d): ?array {
    if (array_key_exists('przycisk', $d)) return $d['przycisk'] ?: null;
    $bon = (string)(array_values((array)($d['bony'] ?? []))[0] ?? '');
    return $bon !== '' && empty($d['klient']) ? ['Otwórz bon w panelu', 'https://www.ewa-gabinet.pl/panel-bonow?nr=' . rawurlencode($bon)] : null;
}

/** HTML z danych: szablon frontu (mail_powiadomienie_szablon_plik, domyślnie mail-powiadomienie.tpl obok) albo zapasowy. */
function bon_powiadom_html_dane(array $k, string $temat, array $d): string {
    $e = static fn(string $x) => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
    $kwota = isset($d['kwota']) ? bon_kwota_pl((int)$d['kwota']) : '';
    $bony = array_values((array)($d['bony'] ?? []));
    $pola = (array)($d['pola'] ?? []);
    $drobny = bon_powiadom_drobny($d);
    $przycisk = bon_powiadom_przycisk($d);
    $klient = !empty($d['klient']);
    $plik = (string)($k['mail_powiadomienie_szablon_plik'] ?? (__DIR__ . '/mail-powiadomienie.tpl'));
    $tpl = is_file($plik) ? (string)file_get_contents($plik) : '';
    if ($tpl !== '') {
        $blok = static function (string $h, string $nazwa, array $wpisy, callable $wypelnij): string {
            return preg_replace_callback('/<!--' . $nazwa . '-->(.*?)<!--\/' . $nazwa . '-->/s',
                static fn($m) => implode('', array_map(static fn($w) => $wypelnij($m[1], $w), $wpisy)), $h) ?? $h;
        };
        // #433 (OK Maszynisty 28.11): nowe linie w wartości → <br> (najpierw escape, potem nl2br – jak w HTML zapasowym), np. „Wiadomość” zgłoszenia na staż
        $para = static fn(string $h, array $p) => strtr($h, ['{{ETYKIETA}}' => $e((string)$p[0]), '{{WARTOSC}}' => nl2br($e((string)$p[1]), false)]);
        // Front 2 (27.11): {{KWOTA_ETYKIETA}} – podpis kwoty („Zapłacono razem”, „Kwota do zwrotu”), jak w wersji tekstowej
        $etykietaKwoty = (string)($d['kwota_etykieta'] ?? 'Kwota');
        $h = $blok($tpl, 'KWOTA', $kwota !== '' ? [$kwota] : [], static fn($h, $w) => strtr($h, ['{{KWOTA}}' => $e($w), '{{KWOTA_ETYKIETA}}' => $e($etykietaKwoty)]));
        $h = $blok($h, 'BON', $bony, static fn($h, $w) => str_replace('{{BON}}', $e((string)$w), $h));
        $h = $blok($h, 'POLE', $pola, $para);
        $h = $blok($h, 'DROBNY', $drobny, $para);
        $h = $blok($h, 'PRZYCISK', $przycisk ? [$przycisk] : [], static fn($h, $p) => strtr($h, ['{{PRZYCISK_TEKST}}' => $e((string)$p[0]), '{{PRZYCISK_ADRES}}' => $e((string)$p[1])]));
        $h = $blok($h, $klient ? 'GABINET' : 'KLIENT', [], static fn($h) => '');
        $h = str_replace($klient ? ['<!--KLIENT-->', '<!--/KLIENT-->'] : ['<!--GABINET-->', '<!--/GABINET-->'], '', $h);
        // Front 2 (27.11, pkt 4): w CO i DALEJ twarda spacja po jednoliterowych słowach jak twarde() w mail-bon.tpl.ts; nowe linie → <br>
        $akapit = static fn(string $s) => nl2br(preg_replace('/(^|[\s(„])([aiouwzAIOUWZ]) /u', '$1$2&nbsp;', $e($s)) ?? $e($s), false);
        $h = strtr($h, ['{{TEMAT}}' => $e($temat), '{{PREHEADER}}' => $e((string)($d['preheader'] ?? $d['co'] ?? '')),
            '{{CO}}' => $akapit((string)($d['co'] ?? '')), '{{DALEJ}}' => $akapit((string)($d['dalej'] ?? ''))]);
        // Front 2 pkt 5: zostało pole {{…}} albo znacznik bloku (np. literówka w nazwie) → HTML zapasowy + zdarzenie
        if (!str_contains($h, '{{') && !preg_match('/<!--\/?[A-Z_]+-->/', $h)) return $h;
        bon_zdarzenie($k, 'mail-powiadomienie-szablon', ['blad' => 'zostały pola {{…}} albo znaczniki bloków']);
    }
    // zapasowy: ten sam szablon co dotąd, kwota wyróżniona, tabelka „etykieta – wartość”, drobny druk mniejszą czcionką
    $f = $e(BON_MAIL_FONT);
    $tresc = '<p style="' . BON_MAIL_AKAPIT . '">' . nl2br($e((string)($d['co'] ?? '')), false) . '</p>';
    if ($kwota !== '') $tresc .= '<p style="margin:0 0 2px;font-size:14px;line-height:1.4;color:#3E6863">' . $e((string)($d['kwota_etykieta'] ?? 'Kwota')) . '</p>'
        . '<p style="margin:0 0 14px;font-size:28px;line-height:1.2;font-weight:700;color:#17504B">' . $e($kwota) . '</p>';
    $wiersze = '';
    if ($bony) $wiersze .= '<tr><td style="padding:6px 16px 6px 0;color:#3E6863;vertical-align:top">' . (count($bony) > 1 ? 'Bony' : 'Bon') . '</td><td style="padding:6px 0;font-weight:700">'
        . implode('<br>', array_map(static fn($b) => '<span style="white-space:nowrap">' . $e((string)$b) . '</span>', $bony)) . '</td></tr>';
    foreach ($pola as [$et, $w]) $wiersze .= '<tr><td style="padding:6px 16px 6px 0;color:#3E6863;vertical-align:top">' . $e((string)$et) . '</td><td style="padding:6px 0">' . nl2br($e((string)$w), false) . '</td></tr>';
    if ($wiersze !== '') $tresc .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px;font-family:' . $f . ';font-size:17px;line-height:1.5;color:#17504B">' . $wiersze . '</table>';
    if (trim((string)($d['dalej'] ?? '')) !== '') $tresc .= '<p style="' . BON_MAIL_AKAPIT . '">' . nl2br($e((string)$d['dalej']), false) . '</p>';
    $html = bon_mail_szablon($temat, $tresc, $przycisk ? [$przycisk] : [], !$klient);
    if ($drobny) {
        $druk = '<p style="margin:18px 0 0;font-size:13px;line-height:1.5;color:#3E6863">' . implode('<br>', array_map(static fn($p) => $e((string)$p[0]) . ': ' . $e((string)$p[1]), $drobny)) . '</p>';
        $html = preg_replace('/(<p style="margin:2[2]px 0 0;font-size:14px|<p style="margin:8px 0 0;font-size:17px)/', $druk . '$1', $html, 1) ?? $html;
    }
    return $html;
}

/** Powiadomienie gabinetu (albo, z 'klient', tekst do klienta) z danych – tekst i HTML z tych samych pól. */
function bon_powiadom_dane(array $k, string $temat, array $d): bool {
    return bon_powiadom($k, $temat, bon_powiadom_tekst($d), $d);
}

// --- powiadomienia (etap 1: mail() z OVH; etap 2: Mailjet) ---
function bon_powiadom(array $k, string $temat, string $tresc, ?array $dane = null): bool {
    $do = (array)($k['mail_powiadomienie'] ?? []);
    if (!$do) return false;
    $html = $dane !== null ? bon_powiadom_html_dane($k, $temat, $dane) : bon_powiadom_html($temat, $tresc);
    if ($k['mail_tryb'] === 'plik') { // testy: zamiast wysyłki dopisanie do pliku obok konfiguracji (+ ostatni HTML do podglądu)
        @file_put_contents($k['_katalog'] . '/bony-powiadomienie-ostatnie.html', $html);
        return (bool)file_put_contents($k['_katalog'] . '/bony-powiadomienia.txt', "== $temat\n$tresc\n\n", FILE_APPEND);
    }
    // wpis 19:26: tekst + HTML w szablonie maili bonów (multipart/alternative); bez List-*/Precedence – to mail transakcyjny
    $granica = 'bony-' . bin2hex(random_bytes(8));
    $naglowki = [
        'From: ' . ($k['mail_nadawca'] ?? 'Bony ewa-gabinet.pl <bony@ewa-gabinet.pl>'),
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $granica . '"',
    ];
    $cialo = "--$granica\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($tresc))
        . "--$granica\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
        . "--$granica--\r\n";
    $argumenty = [implode(', ', $do), '=?UTF-8?B?' . base64_encode($temat) . '?=', $cialo, implode("\r\n", $naglowki)];
    bon_siec_zablokuj($k, 'mail() (powiadomienia)'); // #262: przed zaczepą testów
    // testy (#273): $k['_test_mail'] zamiast prawdziwego mail() – także w test-ovh.php nic nie wychodzi
    $ok = is_callable($k['_test_mail'] ?? null) ? (bool)($k['_test_mail'])(...$argumenty) : @mail(...$argumenty);
    if (!$ok) {
        error_log('bony: mail() nie wysłał powiadomienia: ' . $temat);
        // #273: error_log OVH jest dla nas nieczytelny – zdarzenie w dzienniku (log.php); numer bonu zamaskowany
        bon_zdarzenie($k, 'powiadomienie-blad', ['temat' => preg_replace_callback('/\b[A-Z]{2,10}-[A-Z0-9]{4}-[A-Z0-9]{4}\b/', static fn($m) => bon_kod_maska($m[0]), $temat) ?? '', 'odbiorcow' => count($do)]);
    }
    return $ok;
}

// --- log surowych webhooków (tryb log / log+bon) ---
// Zawiera dane osobowe → katalog obok konfiguracji (poza astro-www); po teście usunąć.
function bon_log_webhooka(array $k, string $raw, array $naglowki, ?bool $podpisOk): void {
    $katalog = $k['_katalog'] . '/bony-webhook-log';
    if (!is_dir($katalog) && !@mkdir($katalog, 0700, true)) { error_log('bony: nie mogę utworzyć ' . $katalog); return; }
    $plik = $katalog . '/' . bon_teraz()->format('Y-m-d') . '.log';
    if (is_file($plik) && filesize($plik) > 5 * 1024 * 1024) { error_log('bony: log webhooka > 5 MB, pomijam'); return; }
    // Z4 (REVIEW-SECURITY F2, 2026-11-24): bez nagłówków, bez IP, bez surowej treści. Żądanie BEZ poprawnego podpisu (każdy może
    // wysłać POST) = tylko metadane; z podpisem Easytools = wąska lista pól zdarzenia (bon_webhook_pola), bez danych kupującego.
    $d = $podpisOk === true ? json_decode($raw, true) : null;
    $wpis = json_encode([
        'czas' => bon_teraz()->format('c'),
        'podpis_ok' => $podpisOk,
        'podpis_w_naglowku' => ($naglowki['x-webhook-signature'] ?? '') !== '',
        'podpis_diagnoza' => $podpisOk === true ? null : bon_podpis_diagnoza($k, $raw, $naglowki), // wpis 23:52: bez treści i wartości
        'rozmiar' => strlen($raw),
        'sha256' => hash('sha256', $raw),
        'zdarzenie' => $podpisOk === true ? (is_array($d) ? bon_webhook_pola($d) : ['niejson' => true]) : null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    @file_put_contents($plik, $wpis . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Z4: wąska lista pól webhooka do logu – to, czego potrzeba do decyzji o webhook_tryb (order_uuid = id zamówienia z API?) i nr 12
 * (kod rabatowy). Napisy przycięte do 100 znaków; pola własne (Dla/Od) tylko z nazwą i „wpisane/puste”; nazwy kluczy przycięte.
 */
function bon_webhook_pola(array $d): array {
    $pola = ['event', 'success', 'timestamp', 'is_subscription', 'order_id', 'order_uuid', 'amount_paid', 'order_amount', 'currency',
        'quantity', 'price_id', 'price_custom_id', 'promo_code', 'product_name'];
    $wynik = [];
    foreach ($pola as $p) {
        if (!array_key_exists($p, $d)) continue;
        $v = $d[$p];
        $wynik[$p] = is_string($v) ? mb_substr($v, 0, 100) : (is_scalar($v) || $v === null ? $v : '[' . gettype($v) . ']');
    }
    $wlasne = [];
    foreach (array_slice(is_array($d['custom_fields'] ?? null) ? $d['custom_fields'] : [], 0, 20, true) as $kl => $w) {
        $nazwa = is_array($w) ? (string)($w['name'] ?? $w['label'] ?? $w['key'] ?? $kl) : (string)$kl;
        $wartosc = is_array($w) ? ($w['value'] ?? null) : $w;
        $wlasne[mb_substr($nazwa, 0, 40)] = is_string($wartosc) && trim($wartosc) !== '' ? 'wpisane' : 'puste';
    }
    if ($wlasne) $wynik['pola_wlasne'] = $wlasne;
    $wynik['klucze'] = array_map(static fn($kl) => mb_substr((string)$kl, 0, 40), array_slice(array_keys($d), 0, 40));
    return $wynik;
}

// --- dziennik zdarzeń (2026-11-22): co backend ZROBIŁ – wynik webhooka, wysyłka PDF, błędy, logowania, realizacje, zmiany admina.
// Bez danych osobowych (e-maile wycinane także z treści błędów). konfig/bony-zdarzenia/RRRR-MM-DD.log (JSONL), czyta api/bon/log.php.
// Pliki starsze niż 90 dni usuwane przy okazji. Błąd zapisu nigdy nie psuje obsługi żądania.
function bon_zdarzenie(array $k, string $typ, array $dane = []): void {
    try {
        if ((string)($k['_katalog'] ?? '') === '') return;
        $katalog = $k['_katalog'] . '/bony-zdarzenia';
        if (!is_dir($katalog) && !@mkdir($katalog, 0700, true)) return;
        $plik = $katalog . '/' . bon_teraz()->format('Y-m-d') . '.log';
        if (is_file($plik) && filesize($plik) > 5 * 1024 * 1024) return;
        $json = json_encode(['czas' => bon_teraz()->format('c'), 'typ' => $typ] + $dane, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $json = preg_replace('/[^\s@"]+@[^\s@"]+\.[^\s@"]+/', '***', (string)$json) ?? '';
        @file_put_contents($plik, $json . "\n", FILE_APPEND | LOCK_EX);
        if (random_int(1, 100) === 1) foreach (glob($katalog . '/*.log') ?: [] as $stary) if ((int)filemtime($stary) < time() - 90 * 86400) @unlink($stary);
    } catch (Throwable) {}
}

/** Wyjątek do dziennika: klasa, kod (przy bazie numer błędu MySQL, np. 1045 = złe hasło), treść bez 'użytkownik'@'host'. */
function bon_opis_bledu(Throwable $e): array {
    $opis = preg_replace("/'[^']*'@'[^']*'/", "'***'@'***'", $e->getMessage()) ?? '';
    return ['wyjatek' => get_class($e), 'kod' => $e instanceof PDOException ? ($e->errorInfo[1] ?? $e->getCode()) : $e->getCode(), 'opis' => mb_substr($opis, 0, 300)];
}

// --- #256 (przegląd Backendu 27.11): błędy krytyczne PHP. Serwerowy error_log OVH jest dla nas nieczytelny (log.php: blad_php
// niedostępny), więc fatal (np. wyjątek bez obsługi, brak funkcji, pamięć) zapisujemy sami: zdarzenie „blad_php” w dzienniku
// (log.php → bledy_krytyczne), a przy webhooku i cronie – gdzie nikt nie patrzy na ekran – mail na alerty@ najwyżej raz na godzinę.

/** Typ błędu, który kończy skrypt (ostrzeżenia i uwagi – nie). */
function bon_blad_krytyczny_typ(int $typ): bool {
    return in_array($typ, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
}

/** Tekst błędu bez danych osobowych i ścieżek serwera: e-maile → ***, 'użytkownik'@'host' → '***'@'***', „…/api/bon/” → „api/bon/”. */
function bon_blad_tekst(string $s): string {
    $s = preg_replace("/'[^']*'@'[^']*'/", "'***'@'***'", $s) ?? '';
    $s = preg_replace('/[^\s@"\'()<>]+@[^\s@"\'()<>]+\.[^\s@"\'()<>]+/', '***', $s) ?? '';
    $s = preg_replace('#(?:[A-Za-z]:)?[\\\\/][^\s:\'"()]*?[\\\\/](api[\\\\/]bon[\\\\/])#', '$1', $s) ?? '';
    $s = preg_replace('#/home[^/\s]*/[^/\s]+/#', '~/', $s) ?? ''; // katalog domowy OVH (z loginem konta) – np. ścieżka konfigu
    return str_replace('\\', '/', $s);
}

/**
 * Zapis błędu krytycznego ($blad jak z error_get_last()): zdarzenie „blad_php” {plik, linia, komunikat, adres (bez parametrów),
 * metoda}; webhook albo CLI (cron) → alert mailem, najwyżej raz na godzinę (znacznik konfig/bony-blad-php-alert.txt).
 * Nigdy nie rzuca wyjątku – działa w funkcji zamykającej skrypt, gdy reszta mogła już paść.
 */
function bon_blad_krytyczny(array $blad, ?array $k, string $metoda, string $adres): void {
    try {
        if (!$k || (string)($k['_katalog'] ?? '') === '') return;
        $plik = bon_blad_tekst((string)($blad['file'] ?? ''));
        $dane = ['plik' => $plik, 'linia' => (int)($blad['line'] ?? 0), 'komunikat' => mb_substr(bon_blad_tekst((string)($blad['message'] ?? '')), 0, 300),
            'adres' => (string)(parse_url($adres, PHP_URL_PATH) ?? ''), 'metoda' => $metoda];
        bon_zdarzenie($k, 'blad_php', $dane);
        if ($metoda !== 'CLI' && !str_contains($dane['adres'], 'webhook.php')) return;
        $znacznik = $k['_katalog'] . '/bony-blad-php-alert.txt';
        if (is_file($znacznik) && (int)filemtime($znacznik) > time() - 3600) return;
        @touch($znacznik);
        bon_powiadom($k, "Bony: błąd krytyczny PHP – {$dane['plik']}:{$dane['linia']}", "Skrypt bonów przerwał się błędem krytycznym.\n"
            . "Gdzie: {$dane['plik']}:{$dane['linia']}\nŻądanie: {$dane['metoda']} {$dane['adres']}\nBłąd: {$dane['komunikat']}\n\n"
            . "Kolejne takie błędy w ciągu godziny są tylko w log.php (bledy_krytyczne), bez maila.");
    } catch (Throwable) {}
}

/** Funkcja zamykająca każdy skrypt bonów (rejestracja niżej): fatal → bon_blad_krytyczny z konfiguracją wczytaną od nowa. */
function bon_po_skrypcie(): void {
    $e = error_get_last();
    if (!$e || !bon_blad_krytyczny_typ((int)$e['type'])) return;
    try { $k = bon_konfig(); } catch (Throwable) { $k = null; }
    bon_blad_krytyczny($e, $k, PHP_SAPI === 'cli' ? 'CLI' : (string)($_SERVER['REQUEST_METHOD'] ?? ''),
        PHP_SAPI === 'cli' ? bon_blad_tekst((string)($_SERVER['SCRIPT_NAME'] ?? '')) : (string)($_SERVER['REQUEST_URI'] ?? ''));
}
register_shutdown_function('bon_po_skrypcie');

// kod bonu w dzienniku: EWA-****-AB12 (pełny numer pozwala sprawdzić saldo)
function bon_kod_maska(string $kod): string {
    return $kod === '' ? '' : 'EWA-****-' . substr($kod, -4);
}

// --- historia bonu (krok 1, 2026-11-23): tabela voucher_admin_log = pełna historia z jednego miejsca ---
// kto: login panelu, 'klient' (strona /bon) albo 'system' (webhook, synchronizacja, cron). Realizacje są osobno w redemptions.
// Bez danych osobowych w szczegółach (panel pokazuje je kasie i adminowi).
const BON_HISTORIA_AKCJE = [
    'utworzenie', 'mail', 'dla-od',                                  // zakup: bon powstał, PDF wysłany, Dla/Od uzupełnione z webhooka
    'waznosc', 'zatwierdz', 'zwrot',                                 // admin w panelu (etap 3)
    'rezygnacja', 'rezygnacja-cofnieta', 'przedluzenie', 'przypomnienie', // krok 2, 5, 6 (cofnięcie: pomyłka albo klient się wycofał)
    'zwrot-zlecony', 'zwrot-potwierdzony', 'zwrot-nieudany',         // krok 3
    'mail-odbity', 'adres', 'mail-ponownie', 'pdf', 'realizacja-cofnieta', 'numer-potwierdzony', 'potwierdzenie', 'dostep-odebrany', // #218: dostęp w Easytools po zwrocie całego zamówienia
                     // 2026-11-24 (TA-11): odbicie, zmiana adresu, ponowna wysyłka, PDF z panelu
];

function bon_historia(array $k, PDO $pdo, int $voucherId, string $akcja, string $szczegoly, string $kto, ?DateTimeImmutable $teraz = null): void {
    if (!in_array($akcja, BON_HISTORIA_AKCJE, true)) throw new InvalidArgumentException('nieznana akcja historii bonu: ' . $akcja);
    $pdo->prepare('INSERT INTO ' . bon_tabela($k, 'voucher_admin_log') . ' (voucher_id, akcja, szczegoly, kto, kiedy) VALUES (?, ?, ?, ?, ?)')
        ->execute([$voucherId, $akcja, mb_substr($szczegoly, 0, 255), mb_substr($kto, 0, 40), ($teraz ?? bon_teraz())->format('Y-m-d H:i:s')]);
}

// --- webhook Easytools ---
// Dokumentacja (2026-11-21): nagłówek X-Webhook-Signature = hex HMAC-SHA256 surowego body kluczem podpisu
// (https://easy.tools/docs/generate-webhook-signing-key). Zdarzenie z kwotą: single_product_bought
// (product_assigned ma amount_paid = null; „Zakup dla kogoś innego” wyłączony w sklepie).
// Algorytm wg easy.tools/docs/generate-webhook-signing-key (sprawdzone 2026-11-25): nagłówek X-Webhook-Signature = HMAC-SHA256
// z SUROWEGO ciała (php://input) kluczem z panelu (Store settings → API & Webhooks), małe litery hex, bez znacznika czasu.
// Klucz z konfigu bez spacji i enterów na brzegach (wklejony z panelu Easytools).
function bon_podpis_ok(array $k, string $raw, string $podpis): bool {
    $sekret = trim((string)($k['easytools_webhook_sekret'] ?? ''));
    if ($sekret === '' || str_starts_with($sekret, 'WKLEJ')) return false;
    return hash_equals(hash_hmac('sha256', $raw, $sekret), strtolower(trim($podpis)));
}

/**
 * Wpis 23:52 (test 5): gdy podpis się nie zgadza – co by pasowało, BEZ treści i wartości nagłówków (Z4). Warianty: base64 zamiast
 * hex, przedrostek „sha256=”, podpis z przeserializowanego JSON (przykład Node w dokumentacji: JSON.stringify(req.body)),
 * zwykły SHA256 z klucza i treści. Znane nagłówki tylko jako tak/nie. Wynik trafia do logu webhooków i log.php.
 */
function bon_podpis_diagnoza(array $k, string $raw, array $naglowki): array {
    $sekret = trim((string)($k['easytools_webhook_sekret'] ?? ''));
    $podpis = trim((string)($naglowki['x-webhook-signature'] ?? ''));
    $wynik = ['sekret_ustawiony' => $sekret !== '' && !str_starts_with($sekret, 'WKLEJ'), 'sekret_dlugosc' => strlen($sekret),
        'podpis_dlugosc' => strlen($podpis), 'podpis_hex64' => preg_match('/^[0-9a-f]{64}$/i', $podpis) === 1, 'pasuje' => null, 'naglowki' => []];
    foreach (['x-webhook-signature', 'x-webhook-timestamp', 'x-signature', 'x-easytools-signature', 'x-easycart-signature', 'content-type', 'user-agent'] as $n) {
        $wynik['naglowki'][$n] = isset($naglowki[$n]) && $naglowki[$n] !== '';
    }
    $wynik['naglowkow'] = count($naglowki);
    if (!$wynik['sekret_ustawiony'] || $podpis === '') return $wynik;
    $d = json_decode($raw);
    $warianty = [
        'hex' => hash_hmac('sha256', $raw, $sekret),
        'base64' => base64_encode(hash_hmac('sha256', $raw, $sekret, true)),
        'prefiks-sha256' => 'sha256=' . hash_hmac('sha256', $raw, $sekret),
        'hex-json-ponownie' => $d !== null ? hash_hmac('sha256', (string)json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $sekret) : null,
        'hex-json-php' => $d !== null ? hash_hmac('sha256', (string)json_encode($d), $sekret) : null,
        'sha256-klucz-tresc' => hash('sha256', $sekret . $raw),
        'sha256-tresc-klucz' => hash('sha256', $raw . $sekret),
    ];
    foreach ($warianty as $nazwa => $oczekiwany) {
        if ($oczekiwany !== null && (hash_equals(strtolower($oczekiwany), strtolower($podpis)) || hash_equals($oczekiwany, $podpis))) { $wynik['pasuje'] = $nazwa; break; }
    }
    return $wynik;
}

/**
 * Obsługa webhooka. Zwraca [kod HTTP, odpowiedź JSON, ?callable zadanie po odpowiedzi (wysyłka PDF, lib/mail.php)].
 * Bez wyjścia na ekran – testowalne.
 * $naglowki: nazwy nagłówków małymi literami.
 */
function bon_obsluz_webhook(array $k, string $raw, array $naglowki, ?callable $pdoFabryka = null): array {
    $tryb = (string)$k['webhook_tryb'];
    $podpis = (string)($naglowki['x-webhook-signature'] ?? '');
    $podpisOk = bon_podpis_ok($k, $raw, $podpis);

    if ($tryb === 'log' || $tryb === 'log+bon' || $tryb === 'dzwonek') bon_log_webhooka($k, $raw, $naglowki, $podpisOk);
    // tryb log: nic nie tworzymy, zawsze 200 (żeby sklep nie ponawiał i nie wyłączył webhooka w trakcie testu)
    if ($tryb === 'log') return [200, ['ok' => true, 'tryb' => 'log', 'podpis_ok' => $podpisOk]];
    // tryb dzwonek (Bartek 24.11 23:52, wpis 01:12): podpisany zakup = sygnał „sprawdź teraz”. Po odpowiedzi 200 uruchamia
    // bon_synchronizuj (ta sama ścieżka co /bony/dziekujemy i cron: dane bonu z API, GET_LOCK, idempotentnie). Treści webhooka
    // NIE używamy do bonu. Bez podpisu, zły podpis, inne zdarzenie → tylko wpis w logu, 200 (sklep nie ponawia, nie wyłącza webhooka).
    if ($tryb === 'dzwonek') {
        $odp = ['ok' => true, 'tryb' => 'dzwonek', 'podpis_ok' => $podpisOk];
        if (!$podpisOk) return [200, $odp];
        $d = json_decode($raw, true);
        $zdarzenie = is_array($d) ? (string)($d['event'] ?? '') : '';
        if ($zdarzenie !== 'single_product_bought' || ($d['success'] ?? null) !== true) return [200, $odp + ['pominieto' => $zdarzenie ?: 'zły JSON']];
        $zam = is_string($d['order_uuid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $d['order_uuid']) ? strtolower($d['order_uuid']) : null;
        // #219: krótki numer zamówienia (order_id, liczba) – zapis po synchronizacji w bon_webhook_dzwonek; odpowiedź bez zmian
        require_once __DIR__ . '/numer-zamowienia.php';
        $nr = bon_numer_z_webhooka($d['order_id'] ?? null);
        $odcisk = hash('sha256', $raw); // #409 nr 9: ten sam podpisany webhook powtórzony → najwyżej raz na minutę
        return [200, $odp + ['dzwonek' => true], static fn() => bon_webhook_dzwonek($k, $pdoFabryka, $zam, $nr, $odcisk)];
    }
    if ($tryb !== 'log+bon' && $tryb !== 'bon') return [500, ['ok' => false, 'blad' => 'nieznany webhook_tryb']];

    if (!$podpisOk) return [401, ['ok' => false, 'blad' => 'zły podpis']];

    $d = json_decode($raw, true);
    if (!is_array($d)) return [400, ['ok' => false, 'blad' => 'zły JSON']];

    $zdarzenie = (string)($d['event'] ?? '');
    if ($zdarzenie !== 'single_product_bought') return [200, ['ok' => true, 'pominieto' => $zdarzenie]];
    if (($d['success'] ?? null) !== true) return [200, ['ok' => true, 'pominieto' => 'success != true']];

    // id zamówienia: order_uuid (ten sam UUID, który zwraca API Easytools i parametr ec_order_id powrotu z kasy) –
    // dzięki temu bon z synchronizacji (lib/easytools.php) i bon z webhooka trafiają na ten sam klucz unikalny i się nie dublują.
    // order_id (liczba) tylko awaryjnie, gdy webhook nie niesie UUID.
    $zamowienie = $d['order_uuid'] ?? null;
    if (!is_string($zamowienie) || !preg_match('/^[0-9a-f-]{36}$/i', $zamowienie) || $zamowienie === '00000000-0000-0000-0000-000000000000') {
        $zamowienie = $d['order_id'] ?? null;
    }
    if (!is_int($zamowienie) && !(is_string($zamowienie) && $zamowienie !== '')) return [400, ['ok' => false, 'blad' => 'brak order_id']];

    $email = bon_tekst((string)($d['customer_email'] ?? ''), 190);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [400, ['ok' => false, 'blad' => 'brak e-maila']];

    $priceId = bon_tekst((string)($d['price_id'] ?? ''), 100);
    $nip = is_array($d['invoice_data'] ?? null) ? bon_tekst((string)($d['invoice_data']['nip'] ?? ''), 20) : '';
    $pdo = $pdoFabryka ? $pdoFabryka($k) : bon_pdo($k);
    return bon_utworz_bony($k, $pdo, [
        'zrodlo' => 'webhook',
        'zamowienie' => (string)$zamowienie,
        'transakcja' => null,
        'email' => $email,
        'imie' => (string)($d['customer_name'] ?? ''),
        'nip' => $nip,
        'waluta' => (string)($d['currency'] ?? ''),
        'ilosc' => $d['quantity'] ?? 1,
        'zaplacono' => bon_grosze($d['amount_paid'] ?? null, (string)$k['kwota_jednostka']),
        'wariant' => $priceId,
        'nominal' => $k['ceny'][$priceId] ?? ($k['ceny'][(string)($d['price_custom_id'] ?? '')] ?? null),
        'promo' => is_scalar($d['promo_code'] ?? null) ? (string)$d['promo_code'] : '',
        'dla' => bon_pole_wlasne($d['custom_fields'] ?? null, (array)$k['pole_dla']),
        'od' => bon_pole_wlasne($d['custom_fields'] ?? null, (array)$k['pole_od']),
        'zaplacono_at' => $d['timestamp'] ?? null, // chwila zdarzenia w Easytools (webhook przychodzi zaraz po zapłacie)
    ]);
}

/**
 * Dzwonek (po odpowiedzi 200 dla sklepu): synchronizacja z API jak z crona, źródło 'webhook' (bez odstępu strony – podpis
 * wystarcza za ochronę). Zwraca podsumowanie do dziennika (zdarzenie „dzwonek”); maile loguje bon_synchronizuj_wyslij.
 * $zam: order_uuid z webhooka – tylko do sprawdzenia, czy po synchronizacji zamówienie ma bony (np. API jeszcze nie „completed”).
 * $odcisk: SHA-256 surowej treści webhooka (#409 nr 9).
 *
 * #409 (REVIEW-2 nr 8): dzwonek nie czekał. Gdy blokada synchronizacji była zajęta (cron, panel, strona podziękowania –
 * GET_LOCK(…, 0)), kończył się „synchronizacja w toku”, a trwająca synchronizacja mogła pobrać listę zamówień, zanim to
 * zamówienie się w niej pojawiło – mail z bonem przychodził dopiero z cronem (do godziny). Teraz: przy „w toku” albo gdy
 * po synchronizacji zamówienie nadal nie ma bonów (API jeszcze nie „completed”), JEDNO ponowienie po dzwonek_ponow_s
 * (domyślnie 20 s, najwyżej 60 s – set_time_limit nie liczy sleep, granicą jest zegar PHP-FPM hostingu), na świeżym
 * połączeniu z bazą (wait_timeout MySQL na OVH nieznany). Idempotencja bonów i GET_LOCK wysyłki bez zmian.
 * Uwaga: ponowienie „bez bonów” odpala się też dla podpisanych zakupów innych produktów sklepu (karnety, szkolenia) –
 * koszt to jedna dodatkowa synchronizacja po 20 s, bez wpływu na bony.
 * #409 (REVIEW-2 nr 9): ten sam podpisany webhook (np. przechwycony i powtórzony) uruchamiał N pełnych synchronizacji.
 * Teraz: ta sama treść najwyżej raz w minutowym oknie (stałe okna – na granicy minuty 2), a wszystkie dzwonki razem
 * najwyżej dzwonek_limit_na_minute (30). Powtórka odrzucona limitem treści nie zużywa limitu łącznego (||).
 */
function bon_webhook_dzwonek(array $k, ?callable $pdoFabryka, ?string $zam, ?string $nr = null, ?string $odcisk = null): array {
    require_once __DIR__ . '/easytools.php';
    $pdo = $pdoFabryka ? $pdoFabryka($k) : bon_pdo($k);
    if ($odcisk !== null && (!bon_limit_ok($pdo, $k, 'dzwonek|' . $odcisk, 'dzwonek-powtorka', 1, 60)
            || !bon_limit_ok($pdo, $k, 'dzwonek', 'dzwonek-wszystkie', (int)($k['dzwonek_limit_na_minute'] ?? 30), 60))) {
        return ['dzwonek' => true, 'zamowienie' => $zam, 'bonow_zamowienia' => null, 'nowe' => 0, 'do_wysylki' => 0,
            'pominieto' => 'powtórzony dzwonek (limit)', 'numer_zamowienia' => null, 'ponowiono' => null];
    }
    $sync = isset($k['_test_dzwonek_sync']) && is_callable($k['_test_dzwonek_sync'])
        ? $k['_test_dzwonek_sync'] // testy: zajęta blokada (na SQLite GET_LOCK zawsze się udaje)
        : static fn(array $k, PDO $pdo) => bon_synchronizuj($k, $pdo, 'webhook');
    $bonyZamowienia = static function () use ($k, &$pdo, $zam): ?int {
        if ($zam === null) return null;
        $st = $pdo->prepare('SELECT COUNT(*) FROM ' . bon_tabela($k, 'vouchers') . ' WHERE easytools_order_id = ?');
        $st->execute([$zam]);
        return (int)$st->fetchColumn();
    };
    $ponowiono = null;
    $nowe = 0;
    $doWysylki = 0;
    for ($proba = 1; $proba <= 2; $proba++) {
        [$raport, $zadania] = $sync($k, $pdo);
        bon_zdarzenie($k, 'synchronizacja', $raport + ($proba > 1 ? ['ponowienie' => $ponowiono] : []));
        bon_synchronizuj_wyslij($k, $zadania, 'webhook');
        $nowe += count((array)($raport['nowe'] ?? []));
        $doWysylki += count($zadania);
        if ($proba === 2) break;
        $wToku = ($raport['pominieto'] ?? '') === 'synchronizacja w toku';
        $bezBonow = !isset($raport['pominieto']) && $bonyZamowienia() === 0;
        if (!$wToku && !$bezBonow) break;
        $ponowiono = $wToku ? 'synchronizacja w toku' : 'zamówienie bez bonów';
        $czekaj = min(60, max(0, (int)($k['dzwonek_ponow_s'] ?? 20)));
        if (isset($k['_test_uspij']) && is_callable($k['_test_uspij'])) ($k['_test_uspij'])($czekaj); elseif ($czekaj > 0) sleep($czekaj);
        $pdo = $pdoFabryka ? $pdoFabryka($k) : bon_pdo($k); // przegląd #444: świeże połączenie po czekaniu
    }
    // #219 (Backend 2): numer zamówienia Easytools przy bonach tego zamówienia – po synchronizacji i wysyłce, własny try/catch
    // w bon_numer_po_dzwonku (błąd albo brak kolumny przed migracją → tylko informacja w zdarzeniu „dzwonek”)
    $numer = null;
    if ($zam !== null && $nr !== null) {
        require_once __DIR__ . '/numer-zamowienia.php';
        $numer = bon_numer_po_dzwonku($k, $pdo, $zam, $nr);
    }
    return ['dzwonek' => true, 'zamowienie' => $zam, 'bonow_zamowienia' => $bonyZamowienia(), 'nowe' => $nowe,
        'do_wysylki' => $doWysylki, 'pominieto' => $raport['pominieto'] ?? null, 'numer_zamowienia' => $numer, 'ponowiono' => $ponowiono];
}

/**
 * Bony z jednego opłaconego zamówienia – wspólne dla webhooka i synchronizacji z API Easytools (2026-11-23).
 * $z (już znormalizowane przez wołającego):
 *   zrodlo 'webhook'|'api', zamowienie (UUID), transakcja (?UUID transakcji Easytools), email, imie, nip, waluta,
 *   ilosc (surowa wartość), zaplacono (?int grosze za całe zamówienie), wariant (identyfikator do kolumny price_id),
 *   nominal (z mapy: liczba zł | 'dowolna' | null = nieznany wariant), promo, dla, od,
 *   zaplacono_at (opcjonalnie: chwila zapłaty, zob. bon_data_zaplaty – z niej created_at i expires_at).
 * Zwraca [200, odpowiedź, ?callable wysyłka PDF po odpowiedzi]. Powtórka (klucz unikalny zamówienie+nr) niczego nie dubluje,
 * a jej callable dokańcza nieudaną wcześniej wysyłkę.
 */
function bon_utworz_bony(array $k, PDO $pdo, array $z): array {
    $zamowienie = mb_substr((string)$z['zamowienie'], 0, 64);
    $email = bon_tekst((string)$z['email'], 190);
    $transakcja = is_string($z['transakcja'] ?? null) && $z['transakcja'] !== '' ? mb_substr($z['transakcja'], 0, 64) : null;
    $tab = bon_tabela($k, 'vouchers');

    if (strtolower((string)$z['waluta']) !== 'pln') {
        bon_powiadom_dane($k, 'Bon: zamówienie w innej walucie', [ // #272
            'co' => 'Zamówienie zapłacono w innej walucie niż złoty – bon NIE powstał.',
            'pola' => [['Waluta', mb_strtoupper((string)($z['waluta'] ?: '?'))], ['Zamówienie Easytools', bon_id_krotko((string)$zamowienie)]],
            'dalej' => 'Sprawdź zamówienie w Easytools. Bon można dodać ręcznie albo zwrócić pieniądze w Easytools.',
            'drobny' => [['Zamówienie Easytools', (string)$zamowienie]],
        ]);
        return [200, ['ok' => true, 'pominieto' => 'waluta']];
    }

    // koszyk mieszany (2026-11-24, wpis 17:30): każda pozycja zamówienia osobno, ze swoim wariantem, ilością i kwotą; numery
    // w zamówieniu kolejno przez wszystkie pozycje. Bez $z['pozycje'] (webhook, stare wywołania) – jedna pozycja z pól zamówienia.
    $pozycje = is_array($z['pozycje'] ?? null) && $z['pozycje']
        ? array_values($z['pozycje'])
        : [['wariant' => $z['wariant'] ?? '', 'nominal' => $z['nominal'] ?? null, 'ilosc' => $z['ilosc'] ?? 1, 'zaplacono' => $z['zaplacono'] ?? null,
            'nominal_okno_zmiany' => $z['nominal_okno_zmiany'] ?? false]];
    $wyliczone = array_map(static fn($p) => bon_pozycja_wylicz($k, $z, $p), $pozycje);
    if (count($wyliczone) > 1) {
        // pozycja z uwagą wstrzymuje tylko swoje bony; do uwag dopisz, że zamówienie miało kilka pozycji (łatwiej w Easytools)
        foreach ($wyliczone as &$w) if ($w['uwagi']) $w['uwagi'][] = 'zamówienie z ' . count($wyliczone) . ' pozycji';
        unset($w);
    }
    // REVIEW nr 10 (bezpiecznik): suma pozycji ≠ kwota zamówienia (np. rabat na koszyk niewidoczny w pozycjach) → „zapłacono”
    // przy bonach byłoby złe (zwrot proporcjonalny oddałby rabat), więc WSZYSTKIE bony zamówienia held z uwagą; alert niżej
    $kr = $z['kontrola_razem'] ?? null;
    if (is_array($kr) && (int)$kr['pozycje'] !== (int)$kr['zamowienie']) {
        foreach ($wyliczone as &$w) {
            $w['status'] = 'held';
            $w['uwagi'][] = 'suma pozycji ' . bon_zl((int)$kr['pozycje']) . ' zł ≠ kwota zamówienia ' . bon_zl((int)$kr['zamowienie']) . ' zł (rabat na koszyk?) – sprawdź „zapłacono” przy bonach';
        }
        unset($w);
    }
    $statusy = array_unique(array_column($wyliczone, 'status'));
    $status = count($statusy) === 1 ? $statusy[0] : 'czesciowo';
    $uwagi = array_merge(...array_map(static fn($w) => $w['uwagi'], $wyliczone));
    $ilosc = array_sum(array_column($wyliczone, 'ilosc'));
    $zaplaconoRazem = array_sum(array_column($wyliczone, 'zaplaconoRazem'));
    $wariantId = implode(' + ', array_unique(array_column($wyliczone, 'wariantId')));

    $teraz = bon_teraz(); // chwila utworzenia (historia); terminy bonu liczone od zapłaty
    $zaplata = bon_data_zaplaty($z['zaplacono_at'] ?? null, $teraz);
    $promo = bon_tekst((string)($z['promo'] ?? ''), 100);
    $nip = bon_tekst((string)($z['nip'] ?? ''), 20);
    $wspolne = [
        'promo_code' => $promo === '' ? null : $promo,
        'buyer_email' => $email,
        'buyer_name' => bon_tekst((string)($z['imie'] ?? ''), 120) ?: null,
        'buyer_nip' => $nip === '' ? null : $nip,
        'dla' => $z['dla'] ?? null,
        'od' => $z['od'] ?? null,
        'easytools_order_id' => $zamowienie,
        'easytools_transaction_id' => $transakcja,
        'created_at' => $zaplata->format('Y-m-d H:i:s'),
        // expires_at – w każdym wierszu osobno: ważność zależy od wartości bonu (wpis 21:47), a w koszyku bywają różne
    ];

    $sql = "INSERT INTO $tab (code, initial_pln, balance_pln, paid_pln, price_id, promo_code, buyer_email, buyer_name, buyer_nip, dla, od,
              status, status_uwagi, easytools_order_id, easytools_transaction_id, nr_w_zamowieniu, created_at, expires_at)
            VALUES (:code, :initial_pln, :balance_pln, :paid_pln, :price_id, :promo_code, :buyer_email, :buyer_name, :buyer_nip, :dla, :od,
              :status, :status_uwagi, :easytools_order_id, :easytools_transaction_id, :nr, :created_at, :expires_at)";

    // idempotencja: UNIQUE (easytools_order_id, nr_w_zamowieniu); powtórka (webhook, synchronizacja) → 23000 → nic nowego nie powstaje
    for ($proba = 1; $proba <= 3; $proba++) {
        $kody = [];
        $kodyHeld = []; // #220: wstrzymane pierwsze w alercie (przycisk panelu otwiera pierwszy numer)
        try {
            $pdo->beginTransaction();
            $st = $pdo->prepare($sql);
            $nr = 0;
            foreach ($wyliczone as $p) {
                for ($i = 1; $i <= $p['ilosc']; $i++) {
                    $nr++;
                    $kod = bon_nowy_kod((string)$k['kod_prefix']);
                    // ostatni bon pozycji dostaje resztę z dzielenia zapłaconej kwoty pozycji
                    $zaplacono = $i === $p['ilosc'] ? $p['zaplaconoRazem'] - $p['zaplaconoJedn'] * ($p['ilosc'] - 1) : $p['zaplaconoJedn'];
                    $wiersz = $wspolne + [
                        'initial_pln' => bon_zl($p['wartosc']), 'balance_pln' => bon_zl($p['wartosc']), 'price_id' => $p['wariantId'],
                        'expires_at' => bon_waznosc($zaplata, (int)bon_kamien($k, (int)$p['wartosc'])['waznosc_miesiecy']),
                        'status' => $p['status'], 'status_uwagi' => $p['uwagi'] ? mb_substr(implode('; ', $p['uwagi']), 0, 255) : null,
                    ];
                    foreach ($wiersz as $pole => $w) $st->bindValue(':' . $pole, $w, $w === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                    $st->bindValue(':code', $kod);
                    $st->bindValue(':paid_pln', bon_zl($zaplacono));
                    $st->bindValue(':nr', $nr, PDO::PARAM_INT);
                    $st->execute();
                    $kody[] = $kod;
                    if ($p['status'] === 'held') $kodyHeld[] = $kod;
                    bon_historia($k, $pdo, (int)$pdo->lastInsertId(), 'utworzenie', 'źródło: ' . $z['zrodlo'] . ', status: ' . $p['status']
                        . ', zapłacono ' . bon_zl($zaplacono) . ' zł' . ($nr > 1 || $ilosc > 1 ? ", sztuka $nr z $ilosc" : '')
                        . (count($wyliczone) > 1 ? ', pozycja: ' . ($p['wariantId'] ?: '?') : ''), 'system', $teraz);
                }
            }
            $pdo->commit();
            break;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (($e->errorInfo[0] ?? $e->getCode()) !== '23000') throw $e;
            $ile = $pdo->prepare("SELECT COUNT(*) FROM $tab WHERE easytools_order_id = ?");
            $ile->execute([$zamowienie]);
            if ((int)$ile->fetchColumn() > 0) {
                // bony już są; uzupełnij id transakcji (webhook go nie niesie) i dokończ ewentualną nieudaną wysyłkę (po odpowiedzi)
                if ($transakcja !== null) {
                    $pdo->prepare("UPDATE $tab SET easytools_transaction_id = ? WHERE easytools_order_id = ? AND easytools_transaction_id IS NULL")
                        ->execute([$transakcja, $zamowienie]);
                }
                // webhook po synchronizacji: bon z API nie ma Dla/Od – uzupełnij puste (Bartek 2026-11-23). Maila NIE wysyłamy ponownie:
                // zadanie niżej wysyła tylko bony z mail_wyslany_at = NULL. Wpisanych wartości nie nadpisujemy.
                foreach (['dla', 'od'] as $pole) {
                    $w = $z[$pole] ?? null;
                    if (is_string($w) && trim($w) !== '') {
                        $ids = $pdo->prepare("SELECT id FROM $tab WHERE easytools_order_id = ? AND ($pole IS NULL OR $pole = '')");
                        $ids->execute([$zamowienie]);
                        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
                            $pdo->prepare("UPDATE $tab SET $pole = ? WHERE id = ?")->execute([$w, $id]);
                            bon_historia($k, $pdo, (int)$id, 'dla-od', "„" . ($pole === 'dla' ? 'Dla' : 'Od') . "” uzupełnione z webhooka", 'system');
                        }
                    }
                }
                return [200, ['ok' => true, 'powtorzony' => true], static fn() => bon_wyslij_zamowienie($k, $pdo, $zamowienie)];
            }
            if ($proba === 3) throw $e; // trzy kolizje kodu z rzędu – nie powinno się zdarzyć
        }
    }

    if ($status !== 'valid') {
        $dowolnaRabat = (bool)array_filter($uwagi, static fn($u) => str_starts_with((string)$u, BON_DOWOLNA_RABAT));
        // #220: co się stało → kwota → bony → powód i szczegóły → co dalej; kwoty po polsku (też w powodzie), UUID skrócone
        bon_powiadom_dane($k, 'Bon WSTRZYMANY' . ($dowolnaRabat ? ' – ' . BON_DOWOLNA_RABAT . ', sprawdź' : '') . ' – zamówienie ' . bon_id_krotko((string)$zamowienie), [
            'co' => $status === 'czesciowo' ? 'Część bonów z tego zamówienia czeka na ręczne zatwierdzenie (status held); pozostałe poszły mailem.'
                : (count($kody) > 1 ? 'Bony z tego zamówienia czekają' : 'Bon czeka') . ' na ręczne zatwierdzenie (status held).',
            'kwota' => $zaplaconoRazem,
            'kwota_etykieta' => 'Zapłacono razem',
            'bony' => array_values(array_unique([...$kodyHeld, ...$kody])),
            'pola' => [
                ['Powód', bon_kwoty_pl_w_tekscie(implode('; ', array_unique($uwagi)))],
                ['Zamówienie Easytools', bon_id_krotko((string)$zamowienie)],
                ['Wariant', $wariantId ?: 'brak'],
                ['Kod rabatowy', $promo ?: ($z['zrodlo'] === 'api' ? 'nieznany (API go nie podaje)' : 'brak')],
                ['Sztuk', (string)$ilosc],
                ['Źródło', (string)$z['zrodlo']],
                ...(count($wyliczone) > 1 ? array_map(static fn($p) => [$p['wariantId'] ?: '?', $p['ilosc'] . ' szt., '
                    . bon_kwota_pl((int)$p['zaplaconoRazem']) . ', ' . ($p['status'] === 'valid' ? 'ważne' : 'wstrzymane')], $wyliczone) : []),
            ],
            'dalej' => 'Sprawdź zamówienie w Easytools. Gdy wszystko się zgadza, zatwierdź bon w panelu (konto admina) – kupujący dostanie wtedy PDF. Do tego czasu bonu nie realizujemy.',
            'drobny' => [['Zamówienie Easytools', (string)$zamowienie]],
        ]);
    }
    // trzeci element: zadanie PO odpowiedzi (PDF + mail) – woła je po fastcgi_finish_request; mail idzie tylko z bonami ważnymi
    $poOdpowiedzi = $status !== 'held' ? static fn() => bon_wyslij_zamowienie($k, $pdo, $zamowienie) : null;
    return [200, ['ok' => true, 'bonow' => count($kody), 'status' => $status], $poOdpowiedzi];
}

/**
 * Jedna pozycja zamówienia → ilość, kwoty, wartość bonu, uwagi i status (wydzielone 2026-11-24 dla koszyka mieszanego).
 * $p: wariant (identyfikator do price_id), nominal (z mapy: liczba zł | 'dowolna' | null), ilosc, zaplacono (grosze za pozycję).
 */
function bon_pozycja_wylicz(array $k, array $z, array $p): array {
    // ilość: pieniądze już wpłynęły, więc nic nie odrzucamy – dziwna ilość = bon wstrzymany do sprawdzenia
    $uwagi = [];
    $ilosc = $p['ilosc'] ?? 1;
    if (is_string($ilosc) && ctype_digit($ilosc)) $ilosc = (int)$ilosc;
    if (!is_int($ilosc) || $ilosc < 1) {
        $uwagi[] = 'zła ilość (quantity: ' . json_encode($p['ilosc'] ?? null) . ') – utworzono 1 bon, sprawdź zamówienie';
        $ilosc = 1;
    } elseif ($ilosc > 50) {
        $uwagi[] = "ilość $ilosc > 50 – utworzono 50 bonów, resztę dodaj ręcznie";
        $ilosc = 50;
    }

    // --- wartość bonu: nominał wariantu z konfigu; „dowolna” = kwota zapłacona ---
    $zaplaconoRazem = $p['zaplacono'] ?? null;
    if (!is_int($zaplaconoRazem) || $zaplaconoRazem < 0) { $uwagi[] = 'brak lub zła kwota zapłacona'; $zaplaconoRazem = 0; }
    $zaplaconoJedn = intdiv($zaplaconoRazem, $ilosc);

    $wariantId = bon_tekst((string)($p['wariant'] ?? ''), 100);
    $wariant = $p['nominal'] ?? null;
    if ($wariant === 'dowolna') {
        $wartosc = $zaplaconoJedn;
        // wpis 18:20 (decyzja Bartka): kody rabatowe nie obejmują dowolnej kwoty (dowolna kwota = wartość bonu, rabat by „znikał”).
        // Kod w zamówieniu (webhook; API kodu nie podaje) albo kwota poniżej minimum wariantu → bon wstrzymany + alert
        $promoZ = trim((string)($z['promo'] ?? ''));
        if ($promoZ !== '') $uwagi[] = BON_DOWOLNA_RABAT . " (kod $promoZ) – kody nie obejmują dowolnej kwoty, sprawdź";
        if ($wartosc < (int)$k['min_dowolna_pln'] * 100) {
            $uwagi[] = BON_DOWOLNA_RABAT . '? Zapłacono ' . bon_zl($wartosc) . ' zł, poniżej minimum dowolnej kwoty ' . $k['min_dowolna_pln'] . ' zł – sprawdź';
        }
    } elseif (is_int($wariant) || is_float($wariant) || (is_string($wariant) && is_numeric($wariant))) {
        $wartosc = (int)round((float)$wariant * 100);
        if ($zaplaconoJedn < (int)round($wartosc * (float)$k['prog_wstrzymania'])) {
            $uwagi[] = 'zapłacono ' . bon_zl($zaplaconoJedn) . ' zł przy nominale ' . bon_zl($wartosc) . ' zł (próg ' . ((float)$k['prog_wstrzymania'] * 100) . '%)';
        } elseif ($zaplaconoJedn > $wartosc) {
            // np. ilość nie doszła albo kwota to coś innego niż suma pozycji – mogło przepaść kilka bonów
            $uwagi[] = 'zapłacono ' . bon_zl($zaplaconoJedn) . ' zł za bon przy nominale ' . bon_zl($wartosc) . ' zł – więcej niż nominał, sprawdź ilość';
        }
    } elseif (!empty($p['nominal_okno_zmiany'])) {
        // wpis czatu 22:39: zamówienie z okna publikacji nowych nazw wariantów – nie wiadomo, którą nazwę widział kupujący
        $wartosc = $zaplaconoJedn;
        $uwagi[] = 'zamówienie z okna zmiany nazw wariantów w Easytools (25.11 22:38–22:40), wariant „' . $wariantId
            . '” – sprawdź w Easytools, który to bon, i popraw wartość';
    } else {
        $wartosc = $zaplaconoJedn;
        $uwagi[] = ($z['zrodlo'] ?? '') === 'api'
            ? 'nieznany wariant ceny („' . ($wariantId ?: 'brak') . '”) – dopisz nazwę wariantu w konfigu w „warianty”'
            : 'nieznany wariant ceny (price_id: ' . ($wariantId ?: 'brak') . ') – dopisz go w konfigu w „ceny”';
    }
    if ($wartosc <= 0) $uwagi[] = 'wartość bonu 0 zł';
    return ['ilosc' => $ilosc, 'zaplaconoRazem' => $zaplaconoRazem, 'zaplaconoJedn' => $zaplaconoJedn, 'wartosc' => $wartosc,
        'wariantId' => $wariantId, 'uwagi' => $uwagi, 'status' => $uwagi ? 'held' : 'valid'];
}

// --- verify (publiczny) ---

/** #296: chwila dla okien limitów. Testy (bon_testy) przypinają ją w `_test_limit_czas`, żeby próby nie rozjeżdżały się
 *  na granicy okna (:00, :15…) – wynik testu nie zależy od zegara. Stałe okna zostają: na granicy da się zrobić do 2 × limit. */
function bon_limit_czas(array $k): int {
    return isset($k['_test_limit_czas']) ? (int)$k['_test_limit_czas'] : time();
}

// limit zapytań na IP i minutę; true = można. $cel rozdziela liczniki (verify / adres na stronie podziękowania).
/** Licznik w bieżącym oknie bez zwiększania (np. limit liczący tylko nieudane próby – bon_rezygnacja_ze_strony). */
function bon_limit_licznik(PDO $pdo, array $k, string $ip, string $cel, int $oknoS = 60): int {
    $klucz = hash('sha256', $ip . '|' . ($k['easytools_webhook_sekret'] ?? '') . '|' . $cel);
    $st = $pdo->prepare('SELECT licznik FROM ' . bon_tabela($k, 'voucher_verify_limit') . ' WHERE klucz = ? AND okno = ?');
    $st->execute([$klucz, intdiv(bon_limit_czas($k), $oknoS) * intdiv($oknoS, 60)]);
    return (int)$st->fetchColumn();
}

// $oknoS: długość okna w sekundach (60 = minuta; 3600 = godzina dla limitu prób rezygnacji na bon). Okno zapisane jako numer
// minuty jego początku, więc sprzątanie (okna starsze niż 60 min) działa tak samo dla obu długości.
function bon_limit_ok(PDO $pdo, array $k, string $ip, string $cel = 'limit', ?int $max = null, int $oknoS = 60): bool {
    $tab = bon_tabela($k, 'voucher_verify_limit');
    $klucz = hash('sha256', $ip . '|' . ($k['easytools_webhook_sekret'] ?? '') . '|' . $cel);
    $okno = intdiv(bon_limit_czas($k), $oknoS) * intdiv($oknoS, 60);
    $up = $pdo->prepare("UPDATE $tab SET licznik = licznik + 1 WHERE klucz = ? AND okno = ?");
    $up->execute([$klucz, $okno]);
    if ($up->rowCount() === 0) {
        try {
            $pdo->prepare("INSERT INTO $tab (klucz, okno, licznik) VALUES (?, ?, 1)")->execute([$klucz, $okno]);
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '23000') throw $e;
            $up->execute([$klucz, $okno]);
        }
        if (random_int(1, 50) === 1) $pdo->prepare("DELETE FROM $tab WHERE okno < ?")->execute([$okno - 60]);
    }
    $st = $pdo->prepare("SELECT licznik FROM $tab WHERE klucz = ? AND okno = ?");
    $st->execute([$klucz, $okno]);
    return (int)$st->fetchColumn() <= ($max ?? (int)$k['verify_limit_na_minute']);
}

/** Z3 (2026-11-24): oddanie zarezerwowanej próby (np. udane logowanie) – licznik okna −1, nie poniżej zera. */
function bon_limit_oddaj(PDO $pdo, array $k, string $ip, string $cel, int $oknoS = 60, bool $wyzeruj = false): void {
    $klucz = hash('sha256', $ip . '|' . ($k['easytools_webhook_sekret'] ?? '') . '|' . $cel);
    $okno = intdiv(bon_limit_czas($k), $oknoS) * intdiv($oknoS, 60);
    $pdo->prepare('UPDATE ' . bon_tabela($k, 'voucher_verify_limit') . ' SET licznik = ' . ($wyzeruj ? '0' : 'licznik - 1') . ' WHERE klucz = ? AND okno = ? AND licznik > 0')
        ->execute([$klucz, $okno]);
}

/**
 * Z3 (F5): adres do limitów – IPv6 skrócony do sieci /64 (jeden host ma ich zwykle całe mnóstwo), IPv4 bez zmian.
 * IPv4 zapisany jako IPv6 (::ffff:a.b.c.d, przegląd #597 8.12) → sam IPv4; inaczej wszystkie takie adresy wpadłyby do jednej sieci /64.
 */
function bon_ip_grupa(string $ip): string {
    if (!str_contains($ip, ':')) return $ip;
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) !== 16) return $ip;
    if (substr($bin, 0, 12) === hex2bin('00000000000000000000ffff')) return (string)inet_ntop(substr($bin, 12));
    return bin2hex(substr($bin, 0, 8)) . '::/64';
}

// --- stan zamówienia dla /bony/dziekujemy (Bartek 2026-11-24, wpisy 10:00 i 10:30; TA-10) ---

/**
 * REVIEW 6 (#419): ten sam adres kupującego – bez wielkości liter i spacji na brzegach; w Gmailu (gmail.com, googlemail.com)
 * bez kropek przed @ (Gmail je pomija). Tak samo jak szukanie w panelu (bon_panel_szukaj, REPLACE kropek tylko dla tych domen).
 * Pusty adres nigdy nie jest równy.
 */
function bon_email_rowny(string $a, string $b): bool {
    $norm = static function (string $e): string {
        $e = mb_strtolower(trim($e));
        if (preg_match('/^(.+)@(gmail|googlemail)\.com$/', $e, $m)) return str_replace('.', '', $m[1]) . '@' . $m[2] . '.com';
        return $e;
    };
    $na = $norm($a);
    return $na !== '' && $na === $norm($b);
}

/** „kasia.nowak@gmail.com” → „k…k@gmail.com”; jedna litera przed @ → „k…@gmail.com”. Domena w całości. */
function bon_adres_maska(string $adres): string {
    $i = strrpos($adres, '@');
    if ($i === false || $i === 0) return '…';
    $lok = mb_substr($adres, 0, $i);
    $n = mb_strlen($lok);
    return mb_substr($lok, 0, 1) . '…' . ($n > 1 ? mb_substr($lok, -1) : '') . substr($adres, $i);
}

/**
 * Stan bonów zamówienia z adresem, na który poszedł bon: pełnym do bon_adres_pelny_min (60) minut od zapłaty, potem zamaskowanym.
 * Identyfikator zamówienia służy WYŁĄCZNIE do odczytu (bony tworzy tylko synchronizacja z API). Tylko UUID, tylko zamówienia
 * z ostatnich 7 dni, osobny limit na IP. Adres nigdy nie trafia do dziennika ani do log.php – zwracany jest tylko kupującemu.
 * Zwraca: null (zły format albo limit – endpoint odpowiada wtedy samym {ok:true}) albo
 * ['stan' => wyslany|w_toku|wstrzymany|nieznane, + adres, adres_pelny, bonow przy wyslany / w_toku].
 */
function bon_stan_zamowienia(array $k, PDO $pdo, string $zamowienie, string $ip, ?DateTimeImmutable $teraz = null): ?array {
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $zamowienie)) return null;
    if (!bon_limit_ok($pdo, $k, bon_ip_grupa($ip), 'adres', (int)($k['adres_limit_na_minute'] ?? 30))) return null; // R2-10: IPv6 sieciami /64
    $teraz ??= bon_teraz();
    $st = $pdo->prepare('SELECT status, buyer_email, mail_wyslany_at, created_at FROM ' . bon_tabela($k, 'vouchers')
        . ' WHERE easytools_order_id = ? ORDER BY id');
    $st->execute([$zamowienie]);
    $bony = $st->fetchAll();
    $zaplata = $bony ? new DateTimeImmutable((string)$bony[0]['created_at'], new DateTimeZone(BON_STREFA)) : null;
    if (!$bony || $zaplata < $teraz->modify('-7 days')) return ['stan' => 'nieznane'];
    if (array_filter($bony, static fn($b) => $b['status'] === 'held')) return ['stan' => 'wstrzymany'];
    $adres = trim((string)$bony[0]['buyer_email']);
    if ($adres === '') return ['stan' => 'nieznane'];
    $wyslane = !array_filter($bony, static fn($b) => $b['mail_wyslany_at'] === null);
    $pelny = $teraz->getTimestamp() - $zaplata->getTimestamp() <= 60 * (int)($k['bon_adres_pelny_min'] ?? 60);
    return ['stan' => $wyslane ? 'wyslany' : 'w_toku', 'adres' => $pelny ? $adres : bon_adres_maska($adres), 'adres_pelny' => $pelny, 'bonow' => count($bony)];
}

/** Zwraca [kod HTTP, odpowiedź]. Bez danych osobowych: tylko status, saldo, wartość i ważność. */
function bon_obsluz_verify(array $k, string $wpisany, string $ip, ?callable $pdoFabryka = null, ?DateTimeImmutable $teraz = null): array {
    $kod = bon_normalizuj_kod($wpisany, (string)$k['kod_prefix']);
    if ($kod === null) return [400, ['ok' => false, 'blad' => 'zły format kodu']];
    $pdo = $pdoFabryka ? $pdoFabryka($k) : bon_pdo($k);
    if (!bon_limit_ok($pdo, $k, bon_ip_grupa($ip))) return [429, ['ok' => false, 'blad' => 'za dużo zapytań – spróbuj za minutę']]; // R2-10: IPv6 sieciami /64
    $st = $pdo->prepare('SELECT status, initial_pln, balance_pln, expires_at, created_at FROM ' . bon_tabela($k, 'vouchers') . ' WHERE code = ?');
    $st->execute([$kod]);
    $bon = $st->fetch();
    if (!$bon) return [404, ['ok' => false, 'znaleziono' => false]];
    $status = bon_status_efektywny($bon, $teraz);
    $odp = ['ok' => true, 'znaleziono' => true, 'kod' => $kod, 'status' => $status, 'wazny_do' => substr((string)$bon['expires_at'], 0, 10),
        // P-12 (2026-11-24, wpis 16:50): czy /bon ma pokazać „Zgłoś rezygnację z bonu” – ważny, saldo > 0, 14 dni od zapłaty (daty nie zwracamy)
        'rezygnacja_mozliwa' => $status === 'valid' && (int)bon_grosze($bon['balance_pln']) > 0
            && bon_rezygnacja_w_terminie($bon, ($teraz ?? bon_teraz())->format('Y-m-d'))];
    // saldo tylko dla bonu, którym można płacić albo który się zużył; wartość (nominał) zawsze – karta na /bon pokazuje właściwą
    // kwotę także przy bonie wygasłym, z rezygnacją i zwróconym (wpis 17:26 pkt 3)
    $odp['wartosc'] = bon_zl((int)bon_grosze($bon['initial_pln']));
    // wpis 21:47: kamień z wartości – /bon pokazuje tę samą nazwę i kolor co mail, PDF i panel (jedno źródło prawdy)
    $odp['nazwa'] = bon_nazwa($k, $bon);
    $odp['kolor'] = bon_kolor($k, $bon);
    if ($status === 'valid' || $status === 'used') $odp['saldo'] = bon_zl((int)bon_grosze($bon['balance_pln']));
    return [200, $odp];
}

// --- odpowiedź HTTP ---
function bon_json(int $kod, array $dane): void {
    http_response_code($kod);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($dane, JSON_UNESCAPED_UNICODE);
}
