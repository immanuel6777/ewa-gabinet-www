<?php
// Zgłoszenie na staż podologiczny (formularz na /szkolenia-pabianice/staz-podologiczny) – Bartek 2026-11-18.
// Działa TYLKO na produkcji (OVH, PHP). Netlify (wersja testowa) PHP nie uruchamia.
//
// 1. zapis do MySQL na hostingu OVH (osobna baza, tabela zgloszenia_staz – plan/staz-zgloszenia.sql),
// 2. gdy baza nie odpowiada: zapis awaryjny do CSV obok konfiguracji (zgłoszenie nie przepada),
// 3. przekierowanie 303 na /szkolenia-pabianice/dziekujemy (działa bez JavaScriptu),
// 4. DOPIERO POTEM mail o zgłoszeniu do adresów z konfiguracji – tą samą drogą co maile bonów (Mailjet + zapas SMTP OVH,
//    wynik w dzienniku log.php; #433, lib: api/bon/lib/formularze.php). Gdy zgłoszenie jest już zapisane, odpowiedź idzie do
//    przeglądarki przed wysyłką (fastcgi_finish_request), więc mail nie wydłuża czekania i nie może zepsuć zapisu.
// 5. #579: potwierdzenie do zgłaszającej (z linkiem wypisu z informacji o kolejnych terminach → api/wypisz-staz.php).
//
// Hasła i adresy NIE są w repo (kod trafia do publicznego ewa-gabinet-www): plik konfiguracji leży POZA katalogiem
// strony – na OVH obok astro-www: <katalog domowy>/konfig/formularze.php (Bartek 28.11; do końca okresu przejściowego
// także stara nazwa konfig/staz.php; wzór: plan/konfig-formularze.przyklad.php). Klucze Mailjeta i SMTP są w konfig/bony.php.
// Git OVH zarządza tylko astro-www, więc plik wgrany raz po FTP zostaje przy każdej wrzucie.

declare(strict_types=1);

const STRONA_DZIEKUJEMY = '/szkolenia-pabianice/dziekujemy';
const STRONA_FORMULARZA = '/szkolenia-pabianice/staz-podologiczny#zgloszenie';

// formularz z JS (motion.ts) wysyła w tle i prosi o JSON – błędy wracają pod pola, wpisane dane zostają (2026-11-19)
$json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;

function odpowiedzJson(int $kod, array $dane, bool $koniec = true): void {
    http_response_code($kod);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo json_encode($dane, JSON_UNESCAPED_UNICODE);
    if ($koniec) exit;
}
// $koniec = false: odpowiedź wysłana, skrypt działa dalej (wysyłka maila po fastcgi_finish_request)
function sukces(bool $koniec = true): void {
    global $json;
    if ($json) {
        odpowiedzJson(200, ['ok' => true, 'dalej' => STRONA_DZIEKUJEMY], $koniec);
        return;
    }
    header('Location: ' . STRONA_DZIEKUJEMY, true, 303);
    if ($koniec) exit;
}

// strona błędu bez JS (PHP nie zna Astro ani kontakt.yaml): kolory jak w src/styles/tokens.css, numer = telefon „podologia”
// z src/data/kontakt.yaml – przy zmianie poprawić też tu. „Wróć” = przycisk Wstecz przeglądarki, który zwykle zachowuje wpisane dane.
function blad(int $kod, string $tekst, array $bledy = []): void {
    global $json;
    if ($json) odpowiedzJson($kod, ['ok' => false, 'komunikat' => $tekst, 'bledy' => (object)$bledy]);
    http_response_code($kod);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    $t = htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8');
    $lista = $bledy ? '<ul>' . implode('', array_map(static fn($b) => '<li>' . htmlspecialchars($b, ENT_QUOTES, 'UTF-8') . '</li>', $bledy)) . '</ul>' : '';
    echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Zgłoszenie na staż – Gabinet EWA</title><style>'
        . 'body{margin:0;background:#EAF2EE;color:#17504B;font:18px/1.6 Lato,system-ui,sans-serif}'
        . 'main{max-width:640px;margin:48px auto;padding:32px 24px;background:#fff;border-radius:24px}'
        . 'h1{font-weight:300;font-size:30px;line-height:1.2;margin:0 0 16px}ul{padding-left:1.2em}'
        . '.przycisk{display:inline-flex;align-items:center;min-height:52px;padding:0 28px;border-radius:999px;background:#236E66;color:#fff;font-weight:700;text-decoration:none}'
        . 'a{color:inherit}</style></head><body><main><h1>Nie udało się wysłać zgłoszenia</h1><p>' . $t . '</p>' . $lista
        . '<p><a class="przycisk" href="' . STRONA_FORMULARZA . '" onclick="if(history.length>1){history.back();return false}">Wróć do formularza</a></p>'
        . '<p>Albo zadzwoń: <a href="tel:+48603129364">603 129 364</a>.</p></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . STRONA_FORMULARZA, true, 303);
    exit;
}

// pułapka na boty: pole ukryte przed ludźmi; wypełnione = udajemy sukces, nic nie zapisujemy
if (trim((string)($_POST['strona_www'] ?? '')) !== '') sukces();

// --- pola (nazwy jak w FormularzStaz.astro i src/data/staz.ts → opcje) ---
// SEC F7 (#419): najpierw znaki sterujące, potem trim („\x01\t=1+1” nie zostawi tabulatora na początku); pola jednowierszowe bez \t\r\n
function pole(string $nazwa, int $max, bool $jednaLinia = false): string {
    $v = (string)($_POST[$nazwa] ?? '');
    // przegląd #597 (8.12): w polu jednowierszowym tab i enter to odstęp między słowami („Anna<tab>Kowalska” → „Anna Kowalska”), nie do usunięcia
    if ($jednaLinia) $v = preg_replace('/[\t\r\n]+/u', ' ', $v) ?? '';
    $v = preg_replace($jednaLinia ? '/[\x00-\x1F\x7F]/u' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max, 'UTF-8');
}
function wybor(string $nazwa, array $dozwolone): string {
    $v = (string)($_POST[$nazwa] ?? '');
    return in_array($v, $dozwolone, true) ? $v : '';
}

$d = [
    'imie' => pole('imie', 80, true),
    'telefon' => pole('telefon', 30, true),
    'email' => pole('email', 120, true),
    'miejscowosc' => pole('miejscowosc', 80, true),
    'kurs' => wybor('kurs', ['tak', 'w-trakcie', 'nie']),
    'kurs_opis' => pole('kurs_opis', 300),
    'zajecie' => wybor('zajecie', ['kosmetyczka', 'gabinet-podologiczny', 'pedicure', 'zmiana-zawodu', 'inne']),
    'zabiegi' => wybor('zabiegi', ['tak', 'czasem', 'nie']),
    'dofinansowanie' => wybor('dofinansowanie', ['kfs', 'bur-region', 'sama', 'nie-wiem']),
    // termin: wartość z src/data/staz.ts (RRRR-MM) albo „kolejny”; checkbox – może go nie być (sam zapis na powiadomienia)
    // „-rezerwa” = lista rezerwowa przy komplecie (src/data/staz.ts → komplet(), Bartek 2026-11-20)
  'termin' => preg_match('/^(\d{4}-\d{2}(-rezerwa)?|kolejny)$/', (string)($_POST['termin'] ?? '')) ? (string)$_POST['termin'] : '',
    'wiadomosc' => pole('wiadomosc', 1000),
    'zgoda_kontakt' => isset($_POST['zgoda_kontakt']),
    'zgoda_terminy' => isset($_POST['zgoda_terminy']),
    // #541: skąd wie o stażu (opcje.skad w src/data/staz.ts) i źródło wejścia „source/medium/campaign/content” (motion.ts)
    'skad' => wybor('skad', ['facebook', 'instagram', 'google', 'bur', 'polecenie', 'hurtownia', 'gabinet', 'inne']),
    'wejscie' => preg_match('#^[a-z0-9._\-]{1,40}(/[a-z0-9._\-]{0,40}){0,3}$#', (string)($_POST['wejscie'] ?? '')) ? (string)$_POST['wejscie'] : '',
];

// numer wklejony ze strony albo z Worda ma twarde lub wąskie spacje: przeglądarka je przepuszcza (\s w JS), a \s w PHP bez /u nie –
// zamieniamy na zwykłe, żeby w bazie i w mailu był czysty numer
$d['telefon'] = trim(preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $d['telefon']) ?? $d['telefon']);

// te same reguły i teksty co w motion.ts (formularz stażu); telefon: 9–15 cyfr, poza cyframi tylko spacje + - ( )
$cyfry = strlen(preg_replace('/\D/', '', $d['telefon']) ?? '');
$bledy = [];
if ($d['imie'] === '') $bledy['imie'] = 'Wpisz imię.';
if ($d['telefon'] === '') $bledy['telefon'] = 'Wpisz numer telefonu – oddzwonimy.';
elseif ($cyfry < 9 || $cyfry > 15 || preg_match('/[^\d\s+()\-]/', $d['telefon'])) $bledy['telefon'] = 'Sprawdź numer – potrzebujemy co najmniej 9 cyfr, np. 600 123 456.';
if ($d['email'] === '') $bledy['email'] = 'Wpisz adres e-mail.';
elseif (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $bledy['email'] = 'Sprawdź adres e-mail – np. imie@poczta.pl.';
if ($d['kurs'] === '') $bledy['kurs'] = 'Zaznacz jedną odpowiedź.';
if ($d['termin'] === '' && !$d['zgoda_terminy']) $bledy['termin'] = 'Zaznacz termin albo powiadomienia o kolejnych terminach.';
if ($d['termin'] === '') $d['termin'] = 'kolejny';
if (!$d['zgoda_kontakt']) $bledy['zgoda_kontakt'] = 'Zaznacz zgodę – bez niej nie możemy się odezwać.';
if ($bledy) blad(422, 'Popraw zaznaczone pola.', $bledy);

// konfig: konfig/formularze.php, w okresie przejściowym konfig/staz.php (#433); STAZ_KONFIG = testy
$lib = __DIR__ . '/bon/lib/formularze.php';
if (!is_file($lib)) {
    error_log('zgloszenie-staz: brak api/bon/lib/formularze.php w paczce');
    blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: 603 129 364.');
}
require_once $lib;
$wybor = formularze_konfig_plik(getenv('STAZ_KONFIG') ?: null, dirname(__DIR__, 2));
if ($wybor['plik'] === null) {
    $opis = formularze_brak_konfigu_tekst($wybor['szukano']);
    error_log($opis);
    // ślad także w dzienniku log.php (jeśli konfig bonów jest) – którego pliku szukał formularz
    if ($kb = formularze_konfig_bonow()) bon_zdarzenie($kb, 'formularz-konfig', ['formularz' => 'staz', 'blad' => $opis]);
    blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: 603 129 364.');
}
$konfigPlik = $wybor['plik'];
// plik bez „return [...]”, z błędem składni albo rzucający wyjątek – jak brak konfigu, ZANIM cokolwiek zapiszemy (przegląd #436 pkt 3)
try {
    $k = require $konfigPlik;
    $bladKonfigu = is_array($k) ? null : 'nie zwraca tablicy';
} catch (Throwable $e) {
    $k = null;
    $bladKonfigu = 'błąd w pliku (' . get_class($e) . ', linia ' . $e->getLine() . ')';
}
if ($bladKonfigu !== null) {
    error_log('zgloszenie-staz: ' . basename($konfigPlik) . ' – ' . $bladKonfigu);
    if ($kb = formularze_konfig_bonow()) bon_zdarzenie($kb, 'formularz-konfig', ['formularz' => 'staz', 'blad' => basename($konfigPlik) . ' – ' . $bladKonfigu]);
    blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: 603 129 364.');
}

// --- 1. baza ---
$zapisanoWBazie = false;
$nrWBazie = null; // numer wiersza – drobny druk powiadomienia (#433)
// pusty db_dsn = bez bazy (Bartek 2026-11-18: start na mailu + CSV, baza dopięta później) – bez czekania na nieudane połączenie
if (!empty($k['db_dsn'])) try {
    $pdo = new PDO($k['db_dsn'], $k['db_uzytkownik'], $k['db_haslo'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    // kolumny = klucze $d + zrodlo; #541: skad i wejscie dochodzą migracją (plan/staz-zgloszenia-541.sql). Dopóki jej nie ma na OVH,
    // zapis idzie bez nich (odpowiedź i źródło są wtedy w mailu i w dzienniku), zamiast spadać do CSV awaryjnego.
    $wstaw = static function (array $pola) use ($pdo): void {
        $kol = array_merge(array_keys($pola), ['zrodlo']);
        $st = $pdo->prepare('INSERT INTO zgloszenia_staz (' . implode(', ', $kol) . ') VALUES (:' . implode(', :', $kol) . ')');
        foreach ($pola as $pole => $wartosc) {
            // zgody jako 0/1 (TINYINT w MySQL)
            is_bool($wartosc) ? $st->bindValue(':' . $pole, (int)$wartosc, PDO::PARAM_INT) : $st->bindValue(':' . $pole, $wartosc, PDO::PARAM_STR);
        }
        $st->bindValue(':zrodlo', 'ewa-gabinet.pl/staz');
        $st->execute();
    };
    try {
        $wstaw($d);
    } catch (PDOException $e) {
        // MySQL: 42S22 „Unknown column”; SQLite (testy): „has no column named”
        if (!preg_match('/unknown column|no column named/i', $e->getMessage())) throw $e;
        $wstaw(array_diff_key($d, ['skad' => 1, 'wejscie' => 1]));
        error_log('zgloszenie-staz: brak kolumn skad/wejscie w zgloszenia_staz – uruchom plan/staz-zgloszenia-541.sql');
        $brakKolumn541 = true;
    }
    $zapisanoWBazie = true;
    $nrWBazie = (string)$pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('zgloszenie-staz: baza niedostępna – ' . $e->getMessage());
}
// #541: ślad w dzienniku log.php, że migracja kolumn czeka (bez danych kandydatki)
if (!empty($brakKolumn541) && ($kb541 = formularze_konfig_bonow())) {
    try { bon_zdarzenie($kb541, 'formularz-konfig', ['formularz' => 'staz', 'blad' => 'brak kolumn skad/wejscie – plan/staz-zgloszenia-541.sql']); } catch (Throwable) {}
}

// --- 3. zapis awaryjny (CSV obok konfiguracji, poza katalogiem strony) ---
$zapisanoWCsv = false;
if (!$zapisanoWBazie) {
    $csv = dirname($konfigPlik) . '/zgloszenia-staz-awaryjne.csv';
    $nowy = !is_file($csv);
    $f = @fopen($csv, 'ab');
    if ($f) {
        // ochrona przed formułami w Excelu (SEC F7, #419): wartość zaczynająca się od = + - @ tab CR | % dostaje apostrof;
        // fputcsv BEZ znaku ucieczki („\” przed cudzysłowem rozbijało komórkę w Excelu, który „\” nie zna)
        $bezpieczne = array_map(static function ($v) {
            $v = is_bool($v) ? ($v ? 'tak' : 'nie') : (string)$v;
            return preg_match('/^[=+\-@\t\r|%]/', $v) ? "'" . $v : $v;
        }, $d);
        if ($nowy) fputcsv($f, array_merge(['data'], array_keys($d)), ';', '"', '');
        fputcsv($f, array_merge([date('c')], array_values($bezpieczne)), ';', '"', '');
        $zapisanoWCsv = fclose($f);
    }
}

// --- 4. mail (po zapisie) ---
$zapis = $zapisanoWBazie ? 'baza' : ($zapisanoWCsv ? 'csv' : 'brak');

/**
 * Powiadomienie drogą maili bonów (lib/formularze.php); bez konfigu bonów – dawny mail() hostingu. Nigdy wyjątek.
 * Treść (formularze_staz_tresc, ustalenia Kingera) powstaje dopiero po wczytaniu biblioteki bonów – tekst jak bon_powiadom_tekst.
 * $limit = wynik formularze_limit (null = bez limitu: ścieżka „brak zapisu”, gdzie mail jest jedynym śladem).
 */
function powiadom(array $k, array $d, string $zapis, ?string $nr, string $katalog, ?array $limit): bool {
    $kb = formularze_konfig_bonow();
    $tresc = formularze_staz_tresc($d, $zapis, empty($k['db_dsn']), null, $nr);
    if ($limit !== null && !$limit['ok']) {
        // przegląd #436 pkt 6: gabinet dowiaduje się raz na okno (zbiorcze powiadomienie + jeden wpis w dzienniku), nie przy każdym
        if ($limit['powiadom'] && $kb) {
            bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz', 'etap' => 'limit', 'zapis' => $zapis, 'ponad_w_oknie' => $limit['ponad']]);
            try {
                bon_powiadom($kb, 'Formularz stażu: limit powiadomień przekroczony',
                    "W ostatniej godzinie przyszło więcej zgłoszeń na staż, niż wynosi limit powiadomień.\n"
                    . "Zgłoszenia są zapisane (baza albo CSV), tylko bez maila – sprawdź je w bazie.\n"
                    . "Może to być zalew z bota. Kolejne takie powiadomienie najwcześniej za godzinę.\n");
            } catch (Throwable) {}
        } elseif ($limit['powiadom']) {
            error_log('zgloszenie-staz: limit powiadomień przekroczony');
        }
        return false;
    }
    $do = array_values(array_filter((array)($k['mail_do'] ?? []), 'is_string'));
    if ($kb === null) {
        $ok = $do !== [];
        foreach ($do as $adres) $ok = formularze_mail_hostingu(null, $k, $adres, $tresc['temat'], $tresc['tekst'], (string)$d['email'])['blad'] === null && $ok;
        if (!$ok) error_log('zgloszenie-staz: mail() nie wysłał powiadomienia (bez konfigu bonów)');
        return $ok;
    }
    try {
        // przegląd #436 (blokujące): dzienny limit Mailjeta dla formularzy – przydział Free (200/dobę) jest wspólny z mailami bonów
        $mailjet = formularze_mailjet_dzien_ok($katalog, (int)($k['limit_mailjet_dzien'] ?? 20), max(1, count($do)));
        $w = formularze_wyslij($kb, $k, $tresc['temat'], $tresc['tekst'], (string)$d['email'], $tresc['dane'], $mailjet);
        formularze_zapisz_wynik($kb, 'staz', $zapis, $w);
        return $w['wyslano'];
    } catch (Throwable $e) {
        error_log('zgloszenie-staz: wysyłka powiadomienia – ' . $e->getMessage());
        try { bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz', 'zapis' => $zapis, 'wyslano' => false] + bon_opis_bledu($e)); } catch (Throwable) {}
        return false;
    }
}

/**
 * #579 (Bartek 7.12): potwierdzenie dla zgłaszającej – tylko gdy zgłoszenie jest zapisane, jest droga maili bonów (bez niej nie
 * wysyłamy: mail() hostingu na obce adresy to zła bramka), limit IP przepuścił powiadomienie i to pierwsze potwierdzenie na ten adres
 * dziś (i w dziennym limicie potwierdzeń, limit_potwierdzen_dzien, domyślnie 30). Bez mail() hostingu – tylko Mailjet i SMTP OVH. Link wypisu tylko przy zgodzie na kolejne terminy i zapisie w bazie (id). Nigdy wyjątek; wynik w log.php (etap „potwierdzenie”).
 */
function potwierdz(array $k, array $d, string $zapis, ?string $nr, string $katalog, array $limit): void {
    if ($zapis === 'brak' || !$limit['ok'] || !filter_var((string)$d['email'], FILTER_VALIDATE_EMAIL)) return;
    $kb = formularze_konfig_bonow();
    if ($kb === null) return;
    try {
        $sol = (string)($kb['_sol'] ?? '');
        if (!formularze_potwierdzenie_ok($katalog, (string)$d['email'], $sol, null, (int)($k['limit_potwierdzen_dzien'] ?? 30))) {
            bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz', 'etap' => 'potwierdzenie-pominiete', 'zapis' => $zapis, 'powod' => 'adres już dziś potwierdzony albo dzienny limit potwierdzeń']);
            return;
        }
        $link = ($d['zgoda_terminy'] && $zapis === 'baza' && $nr !== null && $nr !== '') ? formularze_wypis_link($nr, (string)$d['email'], $sol) : null;
        $p = formularze_staz_potwierdzenie($d, $link);
        $mailjet = formularze_mailjet_dzien_ok($katalog, (int)($k['limit_mailjet_dzien'] ?? 20), 1);
        $w = formularze_wyslij_do($kb, $k, [(string)$d['email']], $p['temat'], $p['tekst'], $p['html'], $p['odpowiedz'], $mailjet, false);
        formularze_zapisz_wynik($kb, 'staz', $zapis, $w, 'potwierdzenie');
    } catch (Throwable $e) {
        error_log('zgloszenie-staz: potwierdzenie – ' . $e->getMessage());
        try { bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz', 'etap' => 'potwierdzenie', 'zapis' => $zapis, 'wyslano' => false] + bon_opis_bledu($e)); } catch (Throwable) {}
    }
}

$katalogKonfigu = dirname($konfigPlik);
if ($zapis !== 'brak') {
    $kbSol = formularze_konfig_bonow();
    $limit = formularze_limit($katalogKonfigu, (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($k['limit_sol'] ?? ($kbSol['_sol'] ?? 'formularze')),
        (int)($k['limit_na_ip'] ?? 5), (int)($k['limit_razem'] ?? 30));
    // zgłoszenie jest bezpieczne: odpowiedź od razu, mail w tle (bez czekania na Mailjeta, zapas SMTP i mail()).
    // STAZ_TEST_W_TLE (tylko testy, jak BONY_KONFIG – zmiennej nie ustawi klient HTTP): ta sama gałąź bez FPM (flush zamiast finish)
    $fpm = function_exists('fastcgi_finish_request');
    if ($fpm || getenv('STAZ_TEST_W_TLE') === '1') {
        ignore_user_abort(true);
        @set_time_limit(150);
        sukces(false);
        if ($fpm) fastcgi_finish_request(); else flush();
        powiadom($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
        potwierdz($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
        exit;
    }
    @set_time_limit(60);
    powiadom($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
    potwierdz($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
    sukces();
}

// nigdzie nie zapisane – mail jest jedynym śladem zgłoszenia; bez niego lepiej powiedzieć wprost niż udawać sukces
@set_time_limit(60);
if (!powiadom($k, $d, $zapis, null, $katalogKonfigu, null)) blad(500, 'Wystąpił błąd serwera. Spróbuj jeszcze raz za chwilę albo zadzwoń: 603 129 364.');
sukces();
