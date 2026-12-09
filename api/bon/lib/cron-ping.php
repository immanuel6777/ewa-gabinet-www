<?php
// Alarm martwego crona (#408, Backend 2, 2026-11-28): na końcu każdego przebiegu lib/cron.php pinguje zewnętrzną usługę
// (healthchecks.io albo podobną) – sukces na adres z konfigu, błąd na „<adres>/fail”. Usługa wysyła alarm, gdy ping nie przyjdzie
// w oczekiwanym czasie (cron w OVH wyłączony, PHP pada przed try, hosting nie uruchamia zadań) albo przyjdzie „/fail”.
// Instrukcja dla Bartka: plan/BONY-ALARM-CRONA.md.
//
// Konfig (konfig/bony.php na serwerze, NIE repo – adres pingu z UUID pozwala każdemu „ożywić” sprawdzenie):
//   'cron_ping_url' => 'https://hc-ping.com/<uuid>'   – pusty / brak = bez pingu (stan dzisiejszy)
// Do usługi idzie tylko krótki opis bez danych osobowych („ok” albo klasa wyjątku). Ping nigdy nie przerywa crona ani nie zmienia
// jego kodu wyjścia. W środowisku testowym (#262) cron kończy się przed pingiem, a bon_siec_zablokuj i tak go zatrzyma.
// Nieudany ping (sieć, HTTP ≠ 2xx, odpowiedź usługi z dopiskiem, np. „OK (not found)”) = zdarzenie „cron-ping” w dzienniku
// (log.php); udany – bez wpisu (co godzinę byłby tylko szum).

declare(strict_types=1);
require_once __DIR__ . '/bon.php';

/** Adres pingu z konfigu: tylko https:// (http:// wyłącznie dla 127.0.0.1 / localhost – testy). null = brak albo zły adres. */
function bon_cron_ping_adres(array $k): ?string {
    $url = trim((string)($k['cron_ping_url'] ?? ''));
    if ($url === '') return null;
    if (preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~%/-]*)?$#', $url)) return rtrim($url, '/');
    if (preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?(/[A-Za-z0-9._~%/-]*)?$#', $url)) return rtrim($url, '/');
    return null;
}

/**
 * #440: treść pingu po udanym przebiegu: „ok”, a gdy kroki złapały własne błędy albo synchronizacja była pominięta –
 * „ok; bledy: zwroty,straznik; pominieto: sync_tryb = wylaczony”. Tylko stałe nazwy kroków i powód z bon_synchronizuj
 * (napisy z kodu, bez danych). Nazwy bez powtórzeń, w kolejności kroków; całość i tak przycina bon_cron_ping (200 znaków).
 */
function bon_cron_ping_opis(array $bledy, ?string $pominieto = null): string {
    $opis = 'ok';
    $bledy = array_values(array_unique(array_filter(array_map(static fn($b) => preg_replace('/[^a-z0-9-]/', '', strtolower((string)$b)), $bledy))));
    if ($bledy) $opis .= '; bledy: ' . implode(',', $bledy);
    $pominieto = trim(preg_replace('/[\x00-\x1F\x7F;]/u', ' ', (string)$pominieto) ?? '');
    if ($pominieto !== '') $opis .= '; pominieto: ' . mb_substr($pominieto, 0, 60);
    return $opis;
}

/** Stan do log.php: ustawiony / zły / brak – bez samego adresu (UUID to sekret). */
function bon_cron_ping_stan(array $k): string {
    if (trim((string)($k['cron_ping_url'] ?? '')) === '') return 'brak';
    return bon_cron_ping_adres($k) === null ? 'zly adres (tylko https://)' : 'ustawiony';
}

/**
 * Ping po przebiegu crona: $ok = sukces → adres, porażka → adres/fail. $opis – krótki tekst bez danych osobowych (do 200 znaków).
 * Zwraca ['wyslano' => bool, 'http' => kod, 'proby' => n, 'blad' => ?string (+ 'odpowiedz' przy dopisku usługi)] albo
 * ['pominieto' => powód]. Błędy sieci i HTTP nie rzucają wyjątku; błędy środowiska PHP (np. brak curl) łapie bon_cron_ping_po w cron.php.
 */
function bon_cron_ping(array $k, bool $ok, string $opis = ''): array {
    $stan = bon_cron_ping_stan($k);
    if ($stan === 'brak') return ['pominieto' => 'brak cron_ping_url'];
    $url = bon_cron_ping_adres($k);
    if ($url === null) {
        bon_zdarzenie($k, 'cron-ping', ['wyslano' => false, 'blad' => 'zły cron_ping_url (tylko https://)']);
        return ['wyslano' => false, 'blad' => 'zły cron_ping_url'];
    }
    try {
        bon_siec_zablokuj($k, 'ping crona');
    } catch (Throwable $e) {
        return ['pominieto' => $e->getMessage()];
    }
    $cel = $ok ? $url : $url . '/fail';
    $tresc = mb_substr($opis !== '' ? $opis : ($ok ? 'ok' : 'blad'), 0, 200);
    $wynik = ['wyslano' => false, 'http' => 0, 'proby' => 0, 'blad' => null];
    // czasy w sekundach: połączenie 5, całe zapytanie 10, przerwa przed drugą próbą 2; 'cron_ping_czasy_s' nadpisuje je (testy –
    // jak mail_ponow_przerwy_s w lib/mail.php). Najgorszy przypadek: 5 + 2 + 10 = 17 s.
    $czasy = array_replace(['polaczenie' => 5, 'calosc' => 10, 'przerwa' => 2], array_map('intval', (array)($k['cron_ping_czasy_s'] ?? [])));
    // dwie próby tylko przy błędzie połączenia sprzed wysłania zapytania: cURL 6/7/35 albo timeout, zanim poszedł choć bajt zapytania
    // (przegląd #408 R9, runda 2 K1: CURLINFO_REQUEST_SIZE = bajty faktycznie wysłane; PRETRANSFER_TIME w nowym libcurl ≠ 0 także
    // przy timeoucie łączenia). Odpowiedź HTTP, inny błąd cURL albo timeout po wysłaniu – bez ponawiania (bez drugiego pingu).
    for ($proba = 1; $proba <= 2; $proba++) {
        $wynik['proby'] = $proba;
        $c = curl_init($cel);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $tresc, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max(1, $czasy['polaczenie']), CURLOPT_TIMEOUT => max(1, $czasy['calosc']),
            CURLOPT_HTTPHEADER => ['Content-Type: text/plain; charset=utf-8'], CURLOPT_USERAGENT => 'cron-bonow (ewa-gabinet.pl)']);
        $odp = curl_exec($c);
        $kod = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $nr = curl_errno($c);
        $przedWyslaniem = (int)curl_getinfo($c, CURLINFO_REQUEST_SIZE) === 0;
        $err = curl_error($c);
        curl_close($c);
        if ($odp !== false) {
            // przegląd #408 R1: healthchecks.io na zły / usunięty adres sprawdzenia odpowiada HTTP 200 „OK (not found)”, a przy limicie
            // zapytań 200 „OK (rate limited)” – ping nigdzie nie doszedł, a sprawdzenie bez pingów („new”) nigdy nie alarmuje.
            // Sukces = 2xx i treść bez takiego dopisku.
            $odpowiedz = trim((string)$odp);
            $wynik['http'] = $kod;
            $wynik['wyslano'] = $kod >= 200 && $kod < 300 && !str_starts_with($odpowiedz, 'OK (');
            if (!$wynik['wyslano'] && $kod >= 200 && $kod < 300) {
                // sam dopisek usługi („OK (not found)”), bez adresu; przy HTTP ≠ 2xx treści nie zapisujemy (strona błędu mogłaby go zawierać)
                $wynik['blad'] = 'odpowiedź usługi';
                $wynik['odpowiedz'] = mb_substr($odpowiedz, 0, 40);
            } elseif (!$wynik['wyslano']) {
                $wynik['blad'] = 'HTTP ' . $kod;
            }
            break;
        }
        $wynik['blad'] = 'połączenie: cURL ' . $nr . ' ' . mb_substr($err, 0, 100);
        $ponow = in_array($nr, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR], true)
            || ($nr === CURLE_OPERATION_TIMEDOUT && $przedWyslaniem);
        if (!$ponow) break;
        if ($proba < 2) sleep(max(0, $czasy['przerwa']));
    }
    if (!$wynik['wyslano']) bon_zdarzenie($k, 'cron-ping', ['ok' => $ok] + $wynik);
    return $wynik;
}
