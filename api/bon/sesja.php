<?php
// Panel realizacji bonów – sesja (etap 3: 2026-11-21). Woła ją strona /panel-bonow.
//   GET    → {zalogowany, login, imie, rola, csrf, instrukcja}  (csrf idzie potem w nagłówku X-CSRF przy każdym POST; instrukcja = link z biletem: 10 min i tylko dopóki ta sesja żyje)
//   POST   {login, haslo, zapamietaj} → logowanie (limit prób), ciasteczko bon_panel (HttpOnly, Secure, SameSite=Lax)
//   DELETE → wylogowanie (wymaga X-CSRF)
// Logika: lib/panel.php.

declare(strict_types=1);
require __DIR__ . '/lib/panel-http.php';

[$k, $pdo, $token] = bon_http_start(['GET', 'POST', 'DELETE']);
$metoda = $_SERVER['REQUEST_METHOD'];

try {
    if ($metoda === 'GET') {
        $s = bon_panel_sesja($k, $pdo, $token);
        // link do instrukcji z biletem (działa też w widoku Safari otwartym z aplikacji na iPhonie – bez ciasteczek), null = zwykły link
        if ($s) $s['instrukcja'] = ($b = bon_instrukcja_bilet($k, $pdo, $token)) ? '/api/bon/instrukcja.php?t=' . $b : null;
        bon_json(200, $s ? ['ok' => true, 'zalogowany' => true] + $s : ['ok' => true, 'zalogowany' => false]);
    } elseif ($metoda === 'POST') {
        $d = bon_http_json_body(null, false);
        $login = strtolower(trim((string)($d['login'] ?? '')));
        $nazwaUrz = bon_panel_urzadzenie_nazwa($k, $login); // #409: ciasteczko zaufanego urządzenia TEGO loginu
        [$kod, $odp, $ciastko] = bon_panel_zaloguj($k, $pdo, (string)($d['login'] ?? ''), (string)($d['haslo'] ?? ''), !empty($d['zapamietaj']),
            (string)($_SERVER['REMOTE_ADDR'] ?? ''), null, $nazwaUrz !== null ? (string)($_COOKIE[$nazwaUrz] ?? '') : null) + [2 => null];
        bon_zdarzenie($k, 'logowanie', ['http' => $kod, 'login' => bon_panel_konto($k, $pdo, $login) ? $login : 'nieznany', 'zapamietaj' => !empty($d['zapamietaj'])]);
        if ($ciastko) {
            bon_panel_wyloguj($k, $pdo, $token); // stara sesja z tej przeglądarki przestaje działać
            bon_http_ciastko($ciastko['wartosc'], $ciastko['wygasa']);
            // #409: zaufane urządzenie tego konta (180 dni, ponawiane przy każdym logowaniu); wylogowanie go NIE usuwa
            if (!empty($ciastko['urzadzenie'])) bon_http_ciastko($ciastko['urzadzenie']['wartosc'], $ciastko['urzadzenie']['wygasa'], $ciastko['urzadzenie']['nazwa']);
        }
        bon_json($kod, $odp);
    } else {
        $s = bon_panel_sesja($k, $pdo, $token);
        if ($s) bon_http_json_body($s); // CSRF
        bon_panel_wyloguj($k, $pdo, $token);
        bon_http_ciastko('', time() - 3600);
        bon_json(200, ['ok' => true, 'zalogowany' => false]);
    }
} catch (Throwable $e) {
    error_log('bony/sesja: ' . $e->getMessage());
    bon_zdarzenie($k, 'blad', ['plik' => 'sesja'] + bon_opis_bledu($e));
    bon_json(500, ['ok' => false, 'blad' => 'Błąd serwera. Spróbuj za chwilę.']);
}
