<?php
// Drugi krok po zgłoszeniu na staż: odpowiedzi o dofinansowanie (formularz na /szkolenia-pabianice/staz-dofinansowanie).
// Decyzja koordynatora (Maszynista, 16.12.2026 01:24; Bartek oddał decyzję zespołowi). Wzór: api/zgloszenie-staz.php.
// Działa TYLKO na produkcji (OVH, PHP); Netlify PHP nie uruchamia, paczka środowiska testowego usuwa PHP spoza api/bon.
//
// 1. zapis do MySQL (ta sama baza co zgłoszenia na staż, tabela staz_dofinansowanie – plan/staz-dofinansowanie.sql),
// 2. gdy tabeli albo bazy nie ma: zapis awaryjny CSV obok konfiguracji (staz-dofinansowanie-awaryjne.csv),
// 3. przekierowanie 303 na /szkolenia-pabianice/dziekujemy-dofinansowanie (bez JS) albo JSON (motion.ts),
// 4. potem mail do gabinetu (mail_do z konfigu formularzy) drogą maili bonów – lib/formularze.php; na końcu maila blok YAML
//    dla silnika dofinansowań (bez danych osobowych). BEZ potwierdzenia do kandydatki, bez werdyktu i kwot.
// Konfig, limity (na IP, łączny, dzienny Mailjeta) i dziennik log.php wspólne z formularzem stażu.
// Pola i wartości: src/data/staz-dofinansowanie.ts = FORMULARZE_DOF_POLA w lib/formularze.php = dofinansowania/pytania.yaml.

declare(strict_types=1);

const DOF_DZIEKUJEMY = '/szkolenia-pabianice/dziekujemy-dofinansowanie';
const DOF_FORMULARZ = '/szkolenia-pabianice/staz-dofinansowanie';
// numer na stronie błędu: telefon szkoleń (dzialy.szkolenia = „podologia” w src/data/kontakt.yaml; PHP nie zna Astro) – jak w zgloszenie-staz.php; przy zmianie poprawić też tu
const DOF_TELEFON = '603 129 364';
const DOF_TELEFON_HREF = 'tel:+48603129364';

$json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;

function dof_json(int $kod, array $dane, bool $koniec = true): void {
    http_response_code($kod);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo json_encode($dane, JSON_UNESCAPED_UNICODE);
    if ($koniec) exit;
}
function dof_sukces(bool $koniec = true): void {
    global $json;
    if ($json) {
        dof_json(200, ['ok' => true, 'dalej' => DOF_DZIEKUJEMY], $koniec);
        return;
    }
    header('Location: ' . DOF_DZIEKUJEMY, true, 303);
    if ($koniec) exit;
}
// strona błędu bez JS (kolory jak w src/styles/tokens.css); „Wróć” = Wstecz przeglądarki, który zwykle zachowuje zaznaczenia
function dof_blad(int $kod, string $tekst, array $bledy = []): void {
    global $json;
    if ($json) dof_json($kod, ['ok' => false, 'komunikat' => $tekst, 'bledy' => (object)$bledy]);
    http_response_code($kod);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $n = count($bledy);
    $pytan = $n === 1 ? 'pytanie oznaczone' : (in_array($n % 10, [2, 3, 4], true) && !in_array($n % 100, [12, 13, 14], true) ? 'pytania oznaczone' : 'pytań oznaczonych');
    $lista = $bledy ? "<p>Brakuje odpowiedzi na {$n} {$pytan} jako obowiązkowe.</p>" : '';
    echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Odpowiedzi o dofinansowanie – Gabinet EWA</title><style>'
        . 'body{margin:0;background:#EAF2EE;color:#17504B;font:18px/1.6 Lato,system-ui,sans-serif}'
        . 'main{max-width:640px;margin:48px auto;padding:32px 24px;background:#fff;border-radius:24px}'
        . 'h1{font-weight:300;font-size:30px;line-height:1.2;margin:0 0 16px}'
        . '.przycisk{display:inline-flex;align-items:center;min-height:52px;padding:0 28px;border-radius:999px;background:#236E66;color:#fff;font-weight:700;text-decoration:none}'
        . 'a{color:inherit}</style></head><body><main><h1>Nie udało się wysłać odpowiedzi</h1><p>' . $e($tekst) . '</p>' . $lista
        . '<p><a class="przycisk" href="' . DOF_FORMULARZ . '" onclick="if(history.length>1){history.back();return false}">Wróć do formularza</a></p>'
        . '<p>Albo zadzwoń: <a href="' . DOF_TELEFON_HREF . '">' . DOF_TELEFON . '</a>.</p></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . DOF_FORMULARZ, true, 303);
    exit;
}

// pułapka na boty (jak w formularzu stażu): wypełnione ukryte pole = udajemy sukces, nic nie zapisujemy
if (trim((string)($_POST['strona_www'] ?? '')) !== '') dof_sukces();

$lib = __DIR__ . '/bon/lib/formularze.php';
if (!is_file($lib)) {
    error_log('staz-dofinansowanie: brak api/bon/lib/formularze.php w paczce');
    dof_blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: ' . DOF_TELEFON . '.');
}
require_once $lib;

// --- pola: e-mail (jedno wolne pole) + same wybory z listy ---
$email = (string)($_POST['email'] ?? '');
$email = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', preg_replace('/[\t\r\n]+/u', ' ', $email) ?? '');
$email = mb_substr(trim($email), 0, 120, 'UTF-8');
$d = ['email' => $email] + formularze_dofinansowanie_odpowiedzi($_POST) + ['zgoda' => isset($_POST['zgoda'])];

$bledy = [];
if ($d['email'] === '') $bledy['email'] = 'Wpisz adres e-mail podany w zgłoszeniu na staż.';
elseif (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $bledy['email'] = 'Sprawdź adres e-mail – np. imie@poczta.pl.';
$bledy += formularze_dofinansowanie_bledy($d);
if (!$d['zgoda']) $bledy['zgoda'] = 'Zaznacz zgodę – bez niej nie możemy sprawdzić dofinansowania.';
if ($bledy) dof_blad(422, 'Popraw zaznaczone pola.', $bledy);

// --- konfig formularzy (jak zgloszenie-staz.php; STAZ_KONFIG = testy) ---
$wybor = formularze_konfig_plik(getenv('STAZ_KONFIG') ?: null, dirname(__DIR__, 2));
if ($wybor['plik'] === null) {
    $opis = formularze_brak_konfigu_tekst($wybor['szukano']);
    error_log($opis);
    if ($kb = formularze_konfig_bonow()) bon_zdarzenie($kb, 'formularz-konfig', ['formularz' => 'staz-dofinansowanie', 'blad' => $opis]);
    dof_blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: ' . DOF_TELEFON . '.');
}
$konfigPlik = $wybor['plik'];
try {
    $k = require $konfigPlik;
    $bladKonfigu = is_array($k) ? null : 'nie zwraca tablicy';
} catch (Throwable $e) {
    $k = null;
    $bladKonfigu = 'błąd w pliku (' . get_class($e) . ', linia ' . $e->getLine() . ')';
}
if ($bladKonfigu !== null) {
    error_log('staz-dofinansowanie: ' . basename($konfigPlik) . ' – ' . $bladKonfigu);
    if ($kb = formularze_konfig_bonow()) bon_zdarzenie($kb, 'formularz-konfig', ['formularz' => 'staz-dofinansowanie', 'blad' => basename($konfigPlik) . ' – ' . $bladKonfigu]);
    dof_blad(500, 'Formularz nie jest jeszcze skonfigurowany. Zadzwoń: ' . DOF_TELEFON . '.');
}

// --- 1. baza (tabela staz_dofinansowanie; brak tabeli = wyjątek → CSV awaryjny) ---
$zapisanoWBazie = false;
$nrWBazie = null;
if (!empty($k['db_dsn'])) try {
    $pdo = new PDO($k['db_dsn'], $k['db_uzytkownik'], $k['db_haslo'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pola = $d + ['usluga' => FORMULARZE_DOF_USLUGA, 'zrodlo' => 'ewa-gabinet.pl/staz-dofinansowanie'];
    $kol = array_keys($pola);
    $st = $pdo->prepare('INSERT INTO staz_dofinansowanie (' . implode(', ', $kol) . ') VALUES (:' . implode(', :', $kol) . ')');
    foreach ($pola as $pole => $wartosc) {
        is_bool($wartosc) ? $st->bindValue(':' . $pole, (int)$wartosc, PDO::PARAM_INT) : $st->bindValue(':' . $pole, $wartosc, PDO::PARAM_STR);
    }
    $st->execute();
    $zapisanoWBazie = true;
    $nrWBazie = (string)$pdo->lastInsertId();
} catch (Throwable $e) {
    error_log('staz-dofinansowanie: baza niedostępna albo brak tabeli – ' . $e->getMessage());
}

// --- 2. zapis awaryjny (CSV obok konfiguracji, poza katalogiem strony; ochrona przed formułami jak w zgloszenie-staz.php) ---
$zapisanoWCsv = false;
if (!$zapisanoWBazie) {
    $csv = dirname($konfigPlik) . '/staz-dofinansowanie-awaryjne.csv';
    $nowy = !is_file($csv);
    $f = @fopen($csv, 'ab');
    if ($f) {
        $bezpieczne = array_map(static function ($v) {
            $v = is_bool($v) ? ($v ? 'tak' : 'nie') : (string)$v;
            return preg_match('/^[=+\-@\t\r|%]/', $v) ? "'" . $v : $v;
        }, $d);
        if ($nowy) fputcsv($f, array_merge(['data'], array_keys($d)), ';', '"', '');
        fputcsv($f, array_merge([date('c')], array_values($bezpieczne)), ';', '"', '');
        $zapisanoWCsv = fclose($f);
    }
}
$zapis = $zapisanoWBazie ? 'baza' : ($zapisanoWCsv ? 'csv' : 'brak');

/** Mail do gabinetu drogą maili bonów (bez konfigu bonów – mail() hostingu). $limit null = bez limitu (ścieżka „brak zapisu”). Nigdy wyjątek. */
function dof_powiadom(array $k, array $d, string $zapis, ?string $nr, string $katalog, ?array $limit): bool {
    $kb = formularze_konfig_bonow();
    $tresc = formularze_dofinansowanie_tresc($d, $zapis, empty($k['db_dsn']), null, $nr);
    if ($limit !== null && !$limit['ok']) {
        if ($limit['powiadom'] && $kb) {
            bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz-dofinansowanie', 'etap' => 'limit', 'zapis' => $zapis, 'ponad_w_oknie' => $limit['ponad']]);
            try {
                bon_powiadom($kb, 'Formularz dofinansowania stażu: limit powiadomień przekroczony',
                    "W ostatniej godzinie przyszło więcej odpowiedzi z formularzy, niż wynosi limit powiadomień.\n"
                    . "Odpowiedzi są zapisane (baza albo CSV), tylko bez maila – sprawdź je w bazie.\n"
                    . "Może to być zalew z bota. Kolejne takie powiadomienie najwcześniej za godzinę.\n");
            } catch (Throwable) {}
        } elseif ($limit['powiadom']) {
            error_log('staz-dofinansowanie: limit powiadomień przekroczony');
        }
        return false;
    }
    $do = array_values(array_filter((array)($k['mail_do'] ?? []), 'is_string'));
    if ($kb === null) {
        $ok = $do !== [];
        foreach ($do as $adres) $ok = formularze_mail_hostingu(null, $k, $adres, $tresc['temat'], $tresc['tekst'], (string)$d['email'])['blad'] === null && $ok;
        if (!$ok) error_log('staz-dofinansowanie: mail() nie wysłał powiadomienia (bez konfigu bonów)');
        return $ok;
    }
    try {
        $mailjet = formularze_mailjet_dzien_ok($katalog, (int)($k['limit_mailjet_dzien'] ?? 20), max(1, count($do)));
        $w = formularze_wyslij($kb, $k, $tresc['temat'], $tresc['tekst'], (string)$d['email'], $tresc['dane'], $mailjet);
        formularze_zapisz_wynik($kb, 'staz-dofinansowanie', $zapis, $w);
        return $w['wyslano'];
    } catch (Throwable $e) {
        error_log('staz-dofinansowanie: wysyłka powiadomienia – ' . $e->getMessage());
        try { bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => 'staz-dofinansowanie', 'zapis' => $zapis, 'wyslano' => false] + bon_opis_bledu($e)); } catch (Throwable) {}
        return false;
    }
}

$katalogKonfigu = dirname($konfigPlik);
if ($zapis !== 'brak') {
    $kbSol = formularze_konfig_bonow();
    $limit = formularze_limit($katalogKonfigu, (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($k['limit_sol'] ?? ($kbSol['_sol'] ?? 'formularze')),
        (int)($k['limit_na_ip'] ?? 5), (int)($k['limit_razem'] ?? 30));
    // odpowiedzi są bezpieczne: odpowiedź od razu, mail w tle (STAZ_TEST_W_TLE – tylko testy, jak w zgloszenie-staz.php)
    $fpm = function_exists('fastcgi_finish_request');
    if ($fpm || getenv('STAZ_TEST_W_TLE') === '1') {
        ignore_user_abort(true);
        @set_time_limit(150);
        dof_sukces(false);
        if ($fpm) fastcgi_finish_request(); else flush();
        dof_powiadom($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
        exit;
    }
    @set_time_limit(60);
    dof_powiadom($k, $d, $zapis, $nrWBazie, $katalogKonfigu, $limit);
    dof_sukces();
}

// nigdzie nie zapisane – mail jest jedynym śladem; bez niego lepiej powiedzieć wprost niż udawać sukces
@set_time_limit(60);
if (!dof_powiadom($k, $d, $zapis, null, $katalogKonfigu, null)) dof_blad(500, 'Wystąpił błąd serwera. Spróbuj jeszcze raz za chwilę albo zadzwoń: ' . DOF_TELEFON . '.');
dof_sukces();
