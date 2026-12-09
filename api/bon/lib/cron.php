<?php
// Cron OVH (co godzinę – częściej hosting WWW nie pozwala): synchronizacja zamówień bonów z API Easytools + dokończenie wysyłek.
// Siatka bezpieczeństwa dla klientów, którzy zamknęli kartę przed powrotem na /bony/dziekujemy (lib/easytools.php).
// Panel OVH → Hosting → Zadania planowane (Cron): skrypt  astro-www/api/bon/lib/cron.php, język PHP 8.3, co godzinę.
// Tylko z wiersza poleceń (katalog lib/ i tak jest zablokowany w .htaccess produkcji).

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/easytools.php';

/**
 * #408: ping po przebiegu – nigdy nie przerywa crona ani nie zmienia kodu wyjścia (brak pliku biblioteki = bez pingu).
 * $opis: tekst albo (#440) ['bledy' => [nazwy kroków], 'pominieto' => ?powód] – treść składa bon_cron_ping_opis z lib/cron-ping.php.
 */
function bon_cron_ping_po(array $k, bool $ok, string|array $opis): void {
    try {
        if (!is_file(__DIR__ . '/cron-ping.php')) return;
        require_once __DIR__ . '/cron-ping.php';
        bon_cron_ping($k, $ok, is_array($opis) ? bon_cron_ping_opis($opis['bledy'] ?? [], $opis['pominieto'] ?? null) : $opis);
    } catch (Throwable $e) {
        // przegląd #408 R9: bez śladu alarm „cron nie działa” (choć działa) nie dałby się zdiagnozować w log.php
        try { bon_zdarzenie($k, 'cron-ping', ['wyslano' => false, 'blad' => 'wyjątek: ' . get_class($e)]); } catch (Throwable) {}
    }
}

$k = null;
try {
    $k = bon_konfig();
    // #262: w środowisku testowym cron nic nie robi (synchronizacja, kontrola maili, zwroty, dostęp i strażnik rozmawiają z Easytools
    // i Mailjetem) – ślad w dzienniku, kod 0, żeby wpis crona w OVH (gdyby ktoś go założył) nie wysyłał maili o błędzie
    if (bon_srodowisko_testowe($k)) {
        bon_zdarzenie($k, 'cron', ['pominieto' => 'środowisko testowe']);
        echo json_encode(['pominieto' => 'środowisko testowe'], JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    $pdo = bon_pdo($k);
    $bledyKrokow = []; // #440: nazwy kroków, które złapały własny błąd – idą w treści pingu „ok” (bez treści błędu)
    [$raport, $zadania] = bon_synchronizuj($k, $pdo, 'cron');
    // #259: znacznik „cron żyje” dla strażnika sprzedaży (api/bon/straznik.php) – także przy „pominięto”; wyjątek wyżej = bez znacznika
    try { require_once __DIR__ . '/straznik.php'; bon_straznik_znacznik($k); } catch (Throwable) {}
    bon_zdarzenie($k, 'synchronizacja', $raport);
    bon_synchronizuj_wyslij($k, $zadania, 'cron');
    // kontrola dostarczenia wysłanych maili po MessageID (lib/mail.php); błąd tu nie przerywa crona
    try {
        $kontrola = bon_mail_kontrola($k, 0, 600, $pdo);
        if ($kontrola['sprawdzono'] > 0) bon_zdarzenie($k, 'mail-kontrola', $kontrola);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (kontrola dostarczenia)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'kontrola-maili';
    }
    // P-11: potwierdzanie zwrotów zleconych z panelu (Easytools księguje je asynchronicznie)
    try {
        require_once __DIR__ . '/zwroty.php';
        $zwroty = bon_zwroty_potwierdz($k, $pdo);
        if ($zwroty['sprawdzono'] > 0) bon_zdarzenie($k, 'zwroty-kontrola', $zwroty);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (zwroty)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'zwroty';
    }
    // REVIEW nr 3 (A1): zwrot w Easytools spoza panelu przy działającym bonie → alert (bez blokowania)
    try {
        $a1 = bon_zwroty_a1($k, $pdo);
        if ($a1['sprawdzono'] > 0 || $a1['bledy'] > 0) bon_zdarzenie($k, 'a1-kontrola', $a1);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (A1)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'a1';
    }
    // #265: znacznik „od kiedy wisi test_token” (ostrzeżenie w log.php po dobie) – także gdy nikt nie otwiera log.php
    try { require_once __DIR__ . '/diagnostyka.php'; bon_test_token_stan($k); } catch (Throwable) {}
    // #218: zamówienie z samymi zwróconymi bonami → odebranie dostępu do produktu w Easytools (po potwierdzeniu zwrotów wyżej)
    try {
        $dostep = bon_zwroty_dostep($k, $pdo);
        if ($dostep['zamowien'] > 0) bon_zdarzenie($k, 'dostep-kontrola', $dostep);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (dostęp Easytools)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'dostep';
    }
    // #219 (Backend 2): numer zamówienia Easytools (#1604262) przy bonie – uzupełnienie z logu podpisanych webhooków (bon powstał
    // po dzwonku albo przed tą zmianą); przed migracją kolumny po cichu nic (dzwonek i tak zgłasza brak kolumny w zdarzeniu)
    try {
        require_once __DIR__ . '/numer-zamowienia.php';
        $numery = bon_numer_uzupelnij($k, $pdo);
        if ($numery['uzupelniono'] > 0) bon_zdarzenie($k, 'numer-zamowienia', $numery);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (numer zamówienia)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'numer-zamowienia';
    }
    // #264: dzienniki techniczne w konfig/ najwyżej 90 dni (polityka prywatności)
    try {
        require_once __DIR__ . '/straznik.php';
        $sprzatanie = bon_sprzatanie_dziennikow($k);
        if ($sprzatanie) bon_zdarzenie($k, 'sprzatanie', ['usunieto' => $sprzatanie]);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (sprzątanie dzienników)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'sprzatanie';
    }
    // #259 zapas (Bartek 27.11 „A”): strażnik sprzedaży z crona – mail na alerty@ w godzinach 7–22 (na końcu: po zwrotach i dostępie)
    try {
        require_once __DIR__ . '/straznik.php';
        bon_straznik_cron($k, $pdo);
    } catch (Throwable $e) {
        bon_zdarzenie($k, 'blad', ['plik' => 'cron (strażnik)'] + bon_opis_bledu($e));
        $bledyKrokow[] = 'straznik';
    }
    echo json_encode($raport, JSON_UNESCAPED_UNICODE), "\n";
    // #408: alarm martwego crona – ping do zewnętrznej usługi po udanym przebiegu (lib/cron-ping.php; brak cron_ping_url = bez pingu).
    // #440: „up” = cron doszedł do końca; nieudane kroki i „pominięto” synchronizacji w treści pingu (np. „ok; bledy: zwroty”)
    bon_cron_ping_po($k, true, ['bledy' => $bledyKrokow, 'pominieto' => $raport['pominieto'] ?? null]);
} catch (Throwable $e) {
    error_log('bony/cron: ' . $e->getMessage());
    if ($k) bon_zdarzenie($k, 'blad', ['plik' => 'cron'] + bon_opis_bledu($e));
    // #408: „/fail” – do usługi tylko klasa wyjątku (bez treści: mogłaby zawierać dane)
    if ($k) bon_cron_ping_po($k, false, 'blad: ' . get_class($e));
    echo 'błąd: ', $e->getMessage(), "\n";
    exit(1);
}
