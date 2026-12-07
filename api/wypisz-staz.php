<?php
// Wypis z informacji o kolejnych terminach stażu i nowych szkoleniach (#579, Bartek 7.12: „mozliwosc rezygnacji z subskrypcji”).
// Link z maila potwierdzenia: /api/wypisz-staz.php?id=<nr zgłoszenia>&t=<HMAC(id|e-mail)> – bez adresu e-mail w URL.
// GET tylko pokazuje przycisk (podgląd linków w poczcie i skanery antywirusowe otwierają linki – nie mogą wypisać same),
// POST sprawdza token z adresem zapisanym przy zgłoszeniu i zeruje zgoda_terminy we wszystkich zgłoszeniach z tym adresem.
// Działa TYLKO na produkcji (OVH, PHP); konfig jak w zgloszenie-staz.php (konfig/formularze.php, sól z konfig/bony.php).

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer'); // token w adresie nie wycieka dalej

$id = (string)($_POST['id'] ?? $_GET['id'] ?? '');
$t = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
// telefon „podologia” i adres z src/data/kontakt.yaml (jak blad() w zgloszenie-staz.php) – przy zmianie poprawić też tu
$kontakt = '<p>W razie kłopotu zadzwoń: <a href="tel:+48603129364">603 129 364</a> albo napisz: <a href="mailto:kontakt@ewa-gabinet.pl">kontakt@ewa-gabinet.pl</a>.</p>';

function koniec(int $kod, string $tytul, string $html): never {
    http_response_code($kod);
    require_once __DIR__ . '/bon/lib/formularze.php';
    echo formularze_strona($tytul, $html);
    exit;
}

if (!preg_match('/^\d{1,18}$/', $id) || !preg_match('/^[0-9a-f]{32}$/', $t)) {
    koniec(400, 'Link jest niepełny', '<p>Ten link do wypisania się jest niepełny. Skopiuj go w całości z maila albo daj nam znać – wypiszemy Cię ręcznie.</p>' . $kontakt);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    koniec(200, 'Wypisać Cię z informacji o stażu?', '<p>Po kliknięciu przycisku nie będziemy już wysyłać Ci wiadomości o kolejnych terminach stażu i nowych szkoleniach. '
        . 'Twoje zgłoszenie na staż zostaje – w jego sprawie oddzwonimy jak zwykle.</p>'
        . '<form method="post" action="/api/wypisz-staz.php"><input type="hidden" name="id" value="' . $e($id) . '"><input type="hidden" name="t" value="' . $e($t) . '">'
        . '<p><button class="przycisk" type="submit">Wypisz mnie</button></p></form>');
}

$lib = __DIR__ . '/bon/lib/formularze.php';
require_once $lib;
$kb = formularze_konfig_bonow();
$wybor = formularze_konfig_plik(getenv('STAZ_KONFIG') ?: null, dirname(__DIR__, 2));
$k = null;
if ($wybor['plik'] !== null) {
    try { $k = require $wybor['plik']; } catch (Throwable) { $k = null; }
}
if ($kb === null || !is_array($k) || empty($k['db_dsn'])) {
    error_log('wypisz-staz: brak konfiguracji formularzy, bazy albo konfigu bonów');
    koniec(500, 'Nie udało się wypisać', '<p>Coś poszło nie tak po naszej stronie.</p>' . $kontakt);
}

try {
    $pdo = new PDO($k['db_dsn'], $k['db_uzytkownik'] ?? null, $k['db_haslo'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    $w = formularze_wypisz($pdo, $id, $t, (string)($kb['_sol'] ?? ''));
} catch (Throwable $ex) {
    error_log('wypisz-staz: ' . $ex->getMessage());
    try { bon_zdarzenie($kb, 'formularz-wypis', ['formularz' => 'staz', 'ok' => false] + bon_opis_bledu($ex)); } catch (Throwable) {}
    koniec(500, 'Nie udało się wypisać', '<p>Coś poszło nie tak po naszej stronie.</p>' . $kontakt);
}
// dziennik bez danych osobowych: tylko wynik i liczba zmienionych zgłoszeń
try { bon_zdarzenie($kb, 'formularz-wypis', ['formularz' => 'staz', 'ok' => $w['ok'], 'zmieniono' => $w['zmieniono'], 'uwaga' => $w['blad']]); } catch (Throwable) {}

if (!$w['ok']) {
    koniec(400, 'Link nie działa', '<p>Nie rozpoznaliśmy tego linku. Daj nam znać – wypiszemy Cię ręcznie.</p>' . $kontakt);
}
koniec(200, 'Gotowe – wypisaliśmy Cię', '<p>Nie będziemy już wysyłać Ci informacji o kolejnych terminach stażu i nowych szkoleniach. '
    . 'Jeśli zmienisz zdanie, zaznacz tę zgodę przy następnym zgłoszeniu.</p>'
    . '<p><a href="/szkolenia-pabianice">Wróć do szkoleń</a></p>');
