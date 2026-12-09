<?php
// Panel realizacji bonów w gabinecie – logika (etap 3: 2026-11-21, plan/BONY-PLAN-TECHNICZNY.md sekcje 3–7).
// Wygląd panelu: strona Astro /panel-bonow (src/pages/panel-bonow.astro + src/scripts/panel-bonow.ts) woła cienkie
// pliki HTTP: sesja.php (logowanie), historia.php (bon + historia), redeem.php (realizacja), admin.php (tylko admin),
// szukaj.php (bon po numerze, e-mailu kupującego albo zamówieniu Easytools) i przedluz.php (przedłużenie o 3 mies.) – krok 4, 2026-11-23.
// Tu same funkcje, bez wypisywania – testowalne na SQLite (tests/php/) i na OVH (test-ovh.php).
//
// Bezpieczeństwo:
//  - konta w konfigu ('panel_konta': login → hash password_hash, imię, rola realizacja|admin), nigdy w repo;
//    hash: php scripts/haslo-panelu-bonow.php,
//  - sesja w bazie (voucher_sessions): w ciasteczku losowy token, w bazie jego SHA-256; przy każdym logowaniu NOWY token
//    (to samo, co daje session_regenerate_id – sesji PHP nie używamy, bo OVH czyści je po kilkudziesięciu minutach,
//    a „zapamiętaj to urządzenie” ma działać 90 dni),
//  - limit nieudanych prób: 5 na 15 min na login+IP i 20 na samo IP, 10 na sam login – a z ciasteczkiem zaufanego
//    urządzenia (#409) zamiast tego 10 na to urządzenie i 20 na wszystkie zaufane urządzenia loginu,
//  - POST tylko jako JSON z nagłówkiem X-CSRF (token z sesji) i z tej samej domeny (Origin) – lib/panel-http.php,
//  - realizacja: transakcja + SELECT … FOR UPDATE (MySQL) + UPDATE z warunkiem na stare saldo (oba silniki),
//    client_token UNIQUE (podwójne kliknięcie nie odejmuje 2×), ceny liczone z uslugi.json – nigdy z przeglądarki.

declare(strict_types=1);
require_once __DIR__ . '/bon.php';
require_once __DIR__ . '/konta.php'; // konta panelu w bazie (wpis 13:20), za przełącznikiem konta_z_bazy
require_once __DIR__ . '/numer-zamowienia.php'; // #219: szukanie po numerze zamówienia Easytools (#1604262)

const BON_PANEL_CIASTKO = 'bon_panel';
// hash nieistniejącego konta: przy nieznanym loginie password_verify i tak liczy (czas odpowiedzi nie zdradza, czy login jest)
const BON_PANEL_HASH_ATRAPA = '$2y$10$uZ0SZVujcy2qBerpKha4rudlFyODKcZusLHeCDFB5VGberB2NEA32';
const BON_PANEL_MAX_ZL = 5000; // górna granica jednej realizacji (literówka „20000” zamiast „200”)

function bon_panel_konfig(array $k): array {
    return $k + [
        'panel_konta' => [],
        'panel_sesja_godzin' => 12,
        'panel_zapamietaj_dni' => 90,
        'panel_limit_login_ip' => 5,
        'panel_limit_ip' => 20,
        'panel_limit_login' => 10, // Z3: nieudane próby na sam login (z dowolnych adresów) w oknie; do decyzji Bartka
        'panel_limit_urzadzenie' => 10, // #409 (REVIEW-2 nr 5): nieudane próby z zaufanego urządzenia (zamiast limitu na sam login)
        'panel_limit_urzadzenia_login' => 20, // #409: nieudane próby ze WSZYSTKICH zaufanych urządzeń jednego loginu (pułap)
        'panel_urzadzenie_dni' => 180, // #409: jak długo przeglądarka po udanym logowaniu jest „zaufanym urządzeniem” tego konta
        'panel_limit_fragment' => 30, // karta #201: wyszukiwania po fragmencie na konto w oknie panel_limit_okno_min

        'panel_limit_okno_min' => 15,
        'uslugi_plik' => dirname(__DIR__) . '/lib/uslugi.json',
    ];
}

function bon_panel_ip_klucz(array $k, string $co): string {
    return hash('sha256', $co . '|' . ($k['easytools_webhook_sekret'] ?? '') . '|panel');
}

// --- #409 (REVIEW-2 nr 5): zaufane urządzenie ---
// Limit 10 nieudanych prób na sam login (Z3) blokował też pracownika: obcy, który zna login, z 11 adresów zamykał logowanie
// na 15 min. Przeglądarka, która na to konto już się dobrze zalogowała, dostaje podpisane ciasteczko (osobne na każdy login:
// bon_panel_urzadzenie_nazwa – wspólny komputer w gabinecie ufa wszystkim kontom, które się na nim logowały; 180 dni,
// ponawiane przy każdym udanym logowaniu). Z nim zamiast licznika na sam login działają: licznik tego urządzenia (10)
// i wspólny licznik wszystkich urządzeń tego loginu (20) – obcy bez ciasteczka go nie rusza, a wykradzione albo stare
// ciasteczka mają razem twardy pułap. Limity login+IP i IP bez zmian.
// Podpis obejmuje login, wersję hasła i odcisk hasha hasła: zmiana hasła (też w konfigu), hasło tymczasowe i „Wyloguj ze
// wszystkich urządzeń” odbierają zaufanie do następnego udanego logowania. Klucz: sekret webhooka Easytools + hasło bazy
// (samo konto w Easytools nie wystarczy, żeby podrobić ciasteczko). Bez sekretu webhooka (albo z wartością WKLEJ…) – wyłączone.
const BON_PANEL_URZADZENIE = 'bon_panel_urz_';

function bon_panel_urzadzenie_klucz(array $k): ?string {
    $s = trim((string)($k['easytools_webhook_sekret'] ?? ''));
    if (strlen($s) < 16 || str_starts_with($s, 'WKLEJ')) return null;
    return hash('sha256', 'panel-urzadzenie|' . $s . '|' . (string)($k['db_haslo'] ?? ''), true);
}

/** Nazwa ciasteczka zaufanego urządzenia dla loginu (bez loginu jawnie w nazwie); null = funkcja wyłączona. */
function bon_panel_urzadzenie_nazwa(array $k, string $login): ?string {
    $klucz = bon_panel_urzadzenie_klucz($k);
    return $klucz === null ? null : BON_PANEL_URZADZENIE . substr(hash_hmac('sha256', 'nazwa|' . $login, $klucz), 0, 12);
}

function bon_panel_urzadzenie_odcisk(?array $konto): string {
    return substr(hash('sha256', (string)($konto['haslo'] ?? '')), 0, 16);
}

function bon_panel_urzadzenie_podpis(string $klucz, string $login, int $wydano, int $wersja, string $id, string $odcisk): string {
    return hash_hmac('sha256', "v1|$login|$wydano|$wersja|$id|$odcisk", $klucz);
}

/** Ciasteczko zaufanego urządzenia dla konta (po udanym logowaniu): ['nazwa', 'wartosc', 'wygasa']; null = funkcja wyłączona. */
function bon_panel_urzadzenie_wydaj(array $k, string $login, ?array $konto, DateTimeImmutable $teraz): ?array {
    $k = bon_panel_konfig($k);
    $klucz = bon_panel_urzadzenie_klucz($k);
    if ($klucz === null || !$konto) return null;
    $wydano = $teraz->getTimestamp();
    $wersja = (int)($konto['wersja'] ?? 0);
    $id = bin2hex(random_bytes(12));
    $wartosc = implode('.', ['v1', rtrim(strtr(base64_encode($login), '+/', '-_'), '='), $wydano, $wersja, $id,
        bon_panel_urzadzenie_podpis($klucz, $login, $wydano, $wersja, $id, bon_panel_urzadzenie_odcisk($konto))]);
    return ['nazwa' => (string)bon_panel_urzadzenie_nazwa($k, $login), 'wartosc' => $wartosc, 'wygasa' => $wydano + (int)$k['panel_urzadzenie_dni'] * 86400];
}

/**
 * Id zaufanego urządzenia, gdy ciasteczko jest ważne dla TEGO loginu (login, wiek, konto aktywne, wersja i odcisk hasła,
 * podpis); inaczej null. Konto i tak czyta potem logowanie, więc odczyt tutaj nie zdradza, czy login istnieje.
 */
function bon_panel_urzadzenie_id(array $k, PDO $pdo, ?string $wartosc, string $login, DateTimeImmutable $teraz): ?string {
    $k = bon_panel_konfig($k);
    $klucz = bon_panel_urzadzenie_klucz($k);
    if ($klucz === null || $wartosc === null || $wartosc === '' || strlen($wartosc) > 300) return null;
    $cz = explode('.', $wartosc);
    if (count($cz) !== 6 || $cz[0] !== 'v1' || !ctype_digit($cz[2]) || !ctype_digit($cz[3]) || !preg_match('/^[0-9a-f]{24}$/', $cz[4])
        || !preg_match('/^[0-9a-f]{64}$/', $cz[5])) return null;
    $loginC = (string)base64_decode(strtr($cz[1], '-_', '+/'), true);
    if (!hash_equals($login, $loginC)) return null; // ciasteczko konta „karolina” nie pomaga loginowi „bartek”
    [$wydano, $wersja, $id] = [(int)$cz[2], (int)$cz[3], $cz[4]];
    $wiek = $teraz->getTimestamp() - $wydano;
    if ($wiek < -300 || $wiek > (int)$k['panel_urzadzenie_dni'] * 86400) return null;
    $konto = bon_panel_konto($k, $pdo, $login);
    if (!$konto || !$konto['aktywne'] || (int)($konto['wersja'] ?? 0) !== $wersja) return null;
    if (!hash_equals(bon_panel_urzadzenie_podpis($klucz, $login, $wydano, $wersja, $id, bon_panel_urzadzenie_odcisk($konto)), $cz[5])) return null;
    return $id;
}

// --- logowanie ---

/**
 * Zwraca [kod HTTP, odpowiedź, ?ciasteczko]. Ciasteczko: ['wartosc' => token, 'wygasa' => unix albo 0 (do zamknięcia przeglądarki),
 * 'urzadzenie' => ?['nazwa', 'wartosc', 'wygasa'] – #409: ciasteczko zaufanego urządzenia]. $urzadzenie = wartość ciasteczka
 * zaufanego urządzenia TEGO loginu z żądania (nazwa: bon_panel_urzadzenie_nazwa).
 */
function bon_panel_zaloguj(array $k, PDO $pdo, string $login, string $haslo, bool $zapamietaj, string $ip, ?DateTimeImmutable $teraz = null, ?string $urzadzenie = null): array {
    $k = bon_panel_konfig($k);
    $teraz ??= bon_teraz();
    $login = strtolower(trim($login));
    $tabProby = bon_tabela($k, 'voucher_login_attempts');
    $kluczLogin = bon_panel_ip_klucz($k, $login . '|' . $ip);

    // Z3 (REVIEW-SECURITY F1/F5, REVIEW 13): próba REZERWOWANA atomowo przed sprawdzeniem hasła (UPDATE licznik + 1, potem odczyt –
    // bon_limit_ok), więc równoległe żądania nie przejdą razem przez limit. Trzy liczniki w oknie 15 min: login+IP (5), IP (20)
    // i sam login niezależnie od IP (10, z alertem). IPv6 liczone sieciami /64. Udane logowanie oddaje swoją rezerwację.
    // Zapamiętane urządzenie (ciasteczko 90 dni) nie loguje się hasłem, więc limit na login go nie blokuje.
    // #409: z ważnym ciasteczkiem zaufanego urządzenia zamiast licznika samego loginu działają licznik TEGO urządzenia i wspólny
    // pułap urządzeń loginu (rezerwacja i oddanie na tych samych licznikach; licznik loginu i jego alert zostają nietknięte).
    $okno = (int)$k['panel_limit_okno_min'] * 60;
    $grupa = bon_ip_grupa($ip);
    $urzId = bon_panel_urzadzenie_id($k, $pdo, $urzadzenie, $login, $teraz);
    $licznikiKonta = $urzId !== null
        ? [['urzadzenie|' . $urzId, 'panel-urzadzenie', (int)$k['panel_limit_urzadzenie']],
           ['urzadzenia|' . $login, 'panel-urzadzenia-login', (int)$k['panel_limit_urzadzenia_login']]]
        : [['login|' . $login, 'panel-login', (int)$k['panel_limit_login']]];
    $liczniki = array_merge([
        ['login|' . $login . '|' . $grupa, 'panel-login-ip', (int)$k['panel_limit_login_ip']],
        [$grupa, 'panel-ip', (int)$k['panel_limit_ip']],
    ], $licznikiKonta);
    $przekroczony = null;
    foreach ($liczniki as [$klucz, $cel, $max]) {
        if (!bon_limit_ok($pdo, $k, $klucz, $cel, $max, $okno)) $przekroczony ??= $cel;
    }
    if ($przekroczony !== null) {
        // alert raz na okno: dokładnie jedno żądanie widzi licznik loginu = limit + 1 (zwiększanie atomowe)
        if ($urzId === null && bon_limit_licznik($pdo, $k, 'login|' . $login, 'panel-login', $okno) === (int)$k['panel_limit_login'] + 1) {
            // #220: imię właściciela konta obok loginu (login może być wpisany przez obcego – wtedy „takiego konta nie ma”)
            $kontoL = bon_panel_konto($k, $pdo, $login);
            $imieL = trim((string)($kontoL['imie'] ?? ''));
            bon_powiadom_dane($k, 'Bony: zablokowane logowanie do panelu – konto ' . $login, [
                'co' => 'Ponad ' . (int)$k['panel_limit_login'] . ' nieudanych prób logowania w ciągu ' . (int)$k['panel_limit_okno_min']
                    . ' minut (z różnych adresów). Logowanie hasłem na to konto jest wstrzymane do końca okna.',
                'pola' => [['Konto', $kontoL ? ($imieL !== '' && $imieL !== $login ? "$imieL (login: $login)" : $login) : "„{$login}” – takiego konta w panelu nie ma"]],
                // #409 (przegląd PR #442): nie radzić „Wyloguj wszędzie” – w czasie ataku zamknęłoby pracownikowi zaufane urządzenia
                'dalej' => 'Zalogowane urządzenia („zapamiętaj”) i przeglądarki, z których to konto już się logowało, działają dalej – '
                    . 'zwykle nic nie trzeba robić (ktoś zgaduje hasło, a blokada sama minie). '
                    . (bon_konta_z_bazy($k)
                        ? 'Hasło tymczasowe w panelu (Konta) nadaj tylko, jeśli podejrzewasz, że hasło wyciekło – wyloguje to też zaufane urządzenia.'
                        : 'Hasło w konfigu zmień tylko, jeśli podejrzewasz, że wyciekło – odbierze to zaufanie wszystkim urządzeniom.'),
            ]);
            bon_zdarzenie($k, 'logowanie-limit-konta', ['login' => $login, 'limit' => (int)$k['panel_limit_login']]);
        }
        return [429, ['ok' => false, 'blad' => 'Za dużo nieudanych prób. Spróbuj ponownie za ' . (int)$k['panel_limit_okno_min'] . ' minut.']];
    }

    if (isset($k['_test_przed_haslem']) && is_callable($k['_test_przed_haslem'])) ($k['_test_przed_haslem'])(); // testy Z3: równoległe żądanie
    // wpis 13:20: konto z konfigu albo z bazy (konta_z_bazy); wyłączone = jak nieznane (ten sam czas odpowiedzi – atrapa hasha)
    $konto = bon_panel_konto($k, $pdo, $login);
    if ($konto && !$konto['aktywne']) $konto = null;
    $hash = (string)($konto['haslo'] ?? '');
    $ok = password_verify($haslo, $hash !== '' ? $hash : BON_PANEL_HASH_ATRAPA) && $konto !== null && $hash !== '';
    if (!$ok) {
        // ślad do diagnostyki (log.php: nieudane logowania z 24 h); limitem są liczniki wyżej
        $pdo->prepare("INSERT INTO $tabProby (klucz, czas) VALUES (?, ?)")->execute([$kluczLogin, time()]);
        if (random_int(1, 50) === 1) $pdo->prepare("DELETE FROM $tabProby WHERE czas < ?")->execute([time() - 86400]);
        return [401, ['ok' => false, 'blad' => 'Zły login albo hasło.']];
    }
    // udane logowanie: login+IP od zera (pracownik się pomylił), IP i sam login – tylko ta jedna rezerwacja wraca
    bon_limit_oddaj($pdo, $k, 'login|' . $login . '|' . $grupa, 'panel-login-ip', $okno, true);
    bon_limit_oddaj($pdo, $k, $grupa, 'panel-ip', $okno);
    foreach ($licznikiKonta as [$klucz, $cel]) bon_limit_oddaj($pdo, $k, $klucz, $cel, $okno); // #409: te same liczniki, które zarezerwowały

    $token = bin2hex(random_bytes(32));
    $csrf = bin2hex(random_bytes(32));
    $wygasa = $zapamietaj ? $teraz->modify('+' . (int)$k['panel_zapamietaj_dni'] . ' days') : $teraz->modify('+' . (int)$k['panel_sesja_godzin'] . ' hours');
    $tabSesje = bon_tabela($k, 'voucher_sessions');
    if (bon_konta_z_bazy($k)) { // sesja z wersją hasła – zmiana/reset hasła unieważnia ją (kolumna z migracji konta.sql)
        $pdo->prepare("INSERT INTO $tabSesje (token_hash, login, csrf, created_at, expires_at, wersja_hasla) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([hash('sha256', $token), $login, $csrf, $teraz->format('Y-m-d H:i:s'), $wygasa->format('Y-m-d H:i:s'), (int)$konto['wersja']]);
    } else {
        $pdo->prepare("INSERT INTO $tabSesje (token_hash, login, csrf, created_at, expires_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([hash('sha256', $token), $login, $csrf, $teraz->format('Y-m-d H:i:s'), $wygasa->format('Y-m-d H:i:s')]);
    }
    if (random_int(1, 20) === 1) $pdo->prepare("DELETE FROM $tabSesje WHERE expires_at < ?")->execute([$teraz->format('Y-m-d H:i:s')]);

    return [200, ['ok' => true, 'zalogowany' => true, 'login' => $login, 'imie' => (string)($konto['imie'] ?? $login), 'rola' => bon_panel_rola($konto),
        'rezygnacje' => bon_panel_moze_rezygnacje($konto), 'csrf' => $csrf, // tryb kasy: przełącznik Kasa | Biuro dla admina i Ewy (jak GET sesja.php)
        'zmiana_hasla' => $konto['zmiana_hasla'], 'konta_z_bazy' => bon_konta_z_bazy($k), // wpis 13:20: hasło tymczasowe → najpierw własne hasło
        'pomoc' => bon_panel_pomoc($k)], // wpis 15:12
        ['wartosc' => $token, 'wygasa' => $zapamietaj ? $wygasa->getTimestamp() : 0,
            'urzadzenie' => bon_panel_urzadzenie_wydaj($k, $login, $konto, $teraz)]]; // #409
}

/** Wpis 15:12: pomoc z panelem (imię i telefon z ustawień) – tylko w odpowiedziach dla zalogowanych, stopka panelu frontu. */
function bon_panel_pomoc(array $k): array {
    return ['imie' => (string)($k['pomoc_imie'] ?? 'Bartek'), 'telefon' => (string)($k['telefon_pomoc_bony'] ?? '')];
}

function bon_panel_rola(?array $konto): string {
    return ($konto['rola'] ?? '') === 'admin' ? 'admin' : 'realizacja';
}

/**
 * Rejestracja rezygnacji, która przyszła mailem albo na papierze: admin albo konto z 'rezygnacje' => true w konfigu
 * (decyzja 1, 2026-11-23: Ewa tak, Karolina nie). Uprawnienie przy koncie, nie trzecia rola. Cofnięcie rezygnacji,
 * „Oznacz zwrot” i pozostałe zmiany zostają tylko dla admina.
 */
function bon_panel_moze_rezygnacje(?array $konto): bool {
    return bon_panel_rola($konto) === 'admin' || ($konto['rezygnacje'] ?? false) === true;
}

/** Sesja z ciasteczka → ['login','imie','rola','rezygnacje','csrf'] albo null (brak, wygasła, konto usunięte z konfigu). */
// --- bilet do instrukcji PDF (2026-11-26, uwagi Frontu 1 w #173 i po zgłoszeniu Bartka) ---
// Aplikacja „EWA Podologia” z ekranu iPhone'a (standalone, scope /panel-bonow) otwiera /api/bon/instrukcja.php w osobnym widoku
// Safari, który NIE ma ciasteczek aplikacji – sama sesja nie wystarczy. Dlatego sesja.php (GET, zalogowany) podaje link z biletem:
// t = <ważny do (unix)>.<sid>.<podpis>.<login>; sid = początek token_hash sesji, z której bilet wydano; podpis = HMAC(klucz z sekretu
// webhooka, ważny_do|sid|login|wersja hasła). Bilet działa najwyżej 10 min i TYLKO dopóki ta sesja istnieje: gaśnie po „Wyloguj”,
// wygaśnięciu sesji, zmianie/resecie hasła, „Wyloguj wszędzie” i wyłączeniu konta (zgłoszenie Bartka 26.11: skopiowany link działał
// po wylogowaniu). Bez sekretu – brak biletu (zostaje sam link z ciasteczkiem).
// 10 min (Front 1: link z biletem działa dla każdego, kto go ma – w widoku Safari bez ciasteczek inaczej się nie da): skopiowany
// link szybko gaśnie, a menu ☰ pobiera świeży bilet przy każdym otwarciu (stopka-panelu.ts → odswiezInstrukcje).
const BON_INSTRUKCJA_BILET_S = 600;

function bon_instrukcja_klucz(array $k): ?string {
    $s = (string)($k['easytools_webhook_sekret'] ?? '');
    return $s === '' ? null : hash_hmac('sha256', 'instrukcja-pdf-v2', $s);
}

function bon_instrukcja_podpis(string $klucz, int $do, string $sid, string $login, int $wersja): string {
    return substr(hash_hmac('sha256', $do . '|' . $sid . '|' . $login . '|' . $wersja, $klucz), 0, 32);
}

/** Bilet dla zalogowanej sesji (token z ciasteczka) albo null. */
function bon_instrukcja_bilet(array $k, PDO $pdo, string $token, ?int $teraz = null): ?string {
    $klucz = bon_instrukcja_klucz($k);
    $s = $klucz ? bon_panel_sesja($k, $pdo, $token) : null;
    if (!$s || !empty($s['zmiana_hasla'])) return null;
    $konto = bon_panel_konto(bon_panel_konfig($k), $pdo, (string)$s['login']);
    if (!$konto) return null;
    $do = ($teraz ?? time()) + BON_INSTRUKCJA_BILET_S;
    $sid = substr(hash('sha256', $token), 0, 24);
    return $do . '.' . $sid . '.' . bon_instrukcja_podpis($klucz, $do, $sid, (string)$s['login'], (int)$konto['wersja']) . '.' . $s['login'];
}

/** Login z ważnego biletu albo null (zły format, po terminie, zły podpis, sesja wylogowana/wygasła, konto wyłączone, zmienione hasło). */
function bon_instrukcja_bilet_login(array $k, PDO $pdo, string $t, ?int $teraz = null): ?string {
    $klucz = bon_instrukcja_klucz($k);
    if (!$klucz || !preg_match('/^(\d{10})\.([a-f0-9]{24})\.([a-f0-9]{32})\.([a-z0-9._-]{1,40})$/', $t, $m)) return null;
    [, $do, $sid, $podpis, $login] = $m;
    $t0 = $teraz ?? time();
    if ((int)$do < $t0 || (int)$do > $t0 + BON_INSTRUKCJA_BILET_S) return null;
    $k = bon_panel_konfig($k);
    $konto = bon_panel_konto($k, $pdo, $login);
    if (!$konto || !$konto['aktywne'] || $konto['zmiana_hasla']) return null;
    if (!hash_equals(bon_instrukcja_podpis($klucz, (int)$do, $sid, $login, (int)$konto['wersja']), $podpis)) return null;
    // sesja, z której wydano bilet, nadal istnieje, nie wygasła i ma bieżącą wersję hasła
    $zBazy = bon_konta_z_bazy($k);
    $st = $pdo->prepare('SELECT expires_at' . ($zBazy ? ', wersja_hasla' : '') . ' FROM ' . bon_tabela($k, 'voucher_sessions')
        . ' WHERE token_hash LIKE ? AND login = ?');
    $st->execute([$sid . '%', $login]);
    $teraz_s = (new DateTimeImmutable('@' . $t0))->setTimezone(bon_teraz()->getTimezone())->format('Y-m-d H:i:s');
    foreach ($st->fetchAll() as $r) {
        if ((string)$r['expires_at'] < $teraz_s) continue;
        if ($zBazy && (int)($r['wersja_hasla'] ?? 0) !== (int)$konto['wersja']) continue;
        return $login;
    }
    return null;
}

function bon_panel_sesja(array $k, PDO $pdo, string $token, ?DateTimeImmutable $teraz = null): ?array {
    $k = bon_panel_konfig($k);
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $zBazy = bon_konta_z_bazy($k);
    $st = $pdo->prepare('SELECT login, csrf, expires_at' . ($zBazy ? ', wersja_hasla' : '') . ' FROM ' . bon_tabela($k, 'voucher_sessions') . ' WHERE token_hash = ?');
    $st->execute([hash('sha256', $token)]);
    $s = $st->fetch();
    if (!$s || (string)$s['expires_at'] < ($teraz ?? bon_teraz())->format('Y-m-d H:i:s')) return null;
    $konto = bon_panel_konto($k, $pdo, (string)$s['login']);
    if (!$konto || !$konto['aktywne']) return null; // konto skreślone z konfigu / wyłączone w bazie = wylogowane wszędzie
    // wpis 13:20 (SEC F6): sesja z inną wersją hasła (zmiana, reset, „Wyloguj ze wszystkich urządzeń”) albo sprzed przełączenia na bazę
    if ($zBazy && (int)($s['wersja_hasla'] ?? 0) !== (int)$konto['wersja']) return null;
    if ($zBazy) $GLOBALS['bon_konta_imiona'] = bon_konta_imiona($k, $pdo); // historia bonów: imiona z bazy
    return ['login' => (string)$s['login'], 'imie' => $konto['imie'], 'rola' => bon_panel_rola($konto),
        'rezygnacje' => bon_panel_moze_rezygnacje($konto), 'csrf' => (string)$s['csrf'], 'zmiana_hasla' => $konto['zmiana_hasla'], 'konta_z_bazy' => $zBazy,
        'pomoc' => bon_panel_pomoc($k)]; // wpis 15:12: stopka panelu po zalogowaniu
}

function bon_panel_wyloguj(array $k, PDO $pdo, string $token): void {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return;
    $pdo->prepare('DELETE FROM ' . bon_tabela($k, 'voucher_sessions') . ' WHERE token_hash = ?')->execute([hash('sha256', $token)]);
}

// --- usługi (ceny z cennik.yaml, eksport przy buildzie: src/pages/api/bon/lib/uslugi.json.ts) ---

/** id → ['nazwa','cena' (grosze),'cena_do' (grosze|null),'od' (bool)] */
function bon_panel_uslugi(array $k): array {
    $k = bon_panel_konfig($k);
    $plik = (string)$k['uslugi_plik'];
    $d = is_file($plik) ? json_decode((string)file_get_contents($plik), true) : null;
    if (!is_array($d) || !is_array($d['grupy'] ?? null)) throw new RuntimeException('brak listy usług (uslugi.json)');
    $wynik = [];
    foreach ($d['grupy'] as $g) {
        foreach ((array)($g['pozycje'] ?? []) as $p) {
            $cena = bon_grosze($p['cena'] ?? null);
            if (!is_string($p['id'] ?? null) || $cena === null) continue;
            $wynik[$p['id']] = [
                'nazwa' => (string)$p['nazwa'],
                'cena' => $cena,
                'cena_do' => isset($p['cena_do']) ? bon_grosze($p['cena_do']) : null,
                'od' => !empty($p['od']),
            ];
        }
    }
    return $wynik;
}

// --- bon: szczegóły i historia (po zalogowaniu) ---

function bon_panel_znajdz(array $k, PDO $pdo, string $wpisany, bool $doZapisu = false): ?array {
    $kod = bon_normalizuj_kod($wpisany, (string)$k['kod_prefix']);
    if ($kod === null) return null;
    $zablokuj = $doZapisu && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $st = $pdo->prepare('SELECT * FROM ' . bon_tabela($k, 'vouchers') . ' WHERE code = ?' . $zablokuj);
    $st->execute([$kod]);
    return $st->fetch() ?: null;
}

/** [kod HTTP, odpowiedź] – saldo, ważność, historia; admin widzi też powód wstrzymania i dziennik zmian. */
function bon_panel_historia(array $k, PDO $pdo, array $sesja, string $wpisany, ?DateTimeImmutable $teraz = null): array {
    if (bon_normalizuj_kod($wpisany, (string)$k['kod_prefix']) === null) return [400, ['ok' => false, 'blad' => 'Numer bonu ma postać EWA-XXXX-XXXX.']];
    $bon = bon_panel_znajdz($k, $pdo, $wpisany);
    if (!$bon) return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']];
    $st = $pdo->prepare('SELECT id, amount_pln, doplata_pln, typ, pozycje, notatka, redeemed_at, redeemed_by FROM ' . bon_tabela($k, 'redemptions')
        . ' WHERE voucher_id = ? ORDER BY redeemed_at DESC, id DESC');
    $st->execute([$bon['id']]);
    $cofniete = bon_panel_cofniete_realizacje($k, $pdo, (int)$bon['id']);
    $historia = array_map(static fn($r) => [
        'id' => (int)$r['id'],
        'cofnieta' => in_array((int)$r['id'], $cofniete, true), // 2026-11-24: realizacja cofnięta (wiersz zostaje, saldo wróciło)
        'kiedy' => (string)$r['redeemed_at'],
        'zdjeto' => bon_zl((int)bon_grosze($r['amount_pln'])),
        'doplata' => bon_zl((int)bon_grosze($r['doplata_pln'])),
        'typ' => (string)$r['typ'],
        'pozycje' => $r['pozycje'] ? (json_decode((string)$r['pozycje'], true) ?: []) : [],
        'notatka' => $r['notatka'],
        'kto' => bon_panel_imie($k, (string)$r['redeemed_by']),
    ], $st->fetchAll());

    $admin = $sesja['rola'] === 'admin';
    // historia zdarzeń bonu (voucher_admin_log) dla każdej roli; szczegóły (wpisane powody, kwota zapłacona) tylko admin –
    // kasa widzi samą nazwę zdarzenia, a przy przedłużeniu także daty (krok 4, 2026-11-23)
    $st = $pdo->prepare('SELECT akcja, szczegoly, kto, kiedy FROM ' . bon_tabela($k, 'voucher_admin_log') . ' WHERE voucher_id = ? ORDER BY kiedy DESC, id DESC');
    $st->execute([$bon['id']]);
    $zdarzenia = array_map(static fn($r) => [
        'kiedy' => (string)$r['kiedy'],
        'akcja' => (string)$r['akcja'],
        'nazwa' => BON_PANEL_ZDARZENIA[$r['akcja']] ?? (string)$r['akcja'],
        'kto' => (string)$r['kto'],
        'kto_imie' => bon_panel_imie($k, (string)$r['kto']),
        'szczegoly' => $admin || $r['akcja'] === 'przedluzenie' ? $r['szczegoly'] : null,
    ], $st->fetchAll());

    $odp = [
        'ok' => true,
        'kod' => $bon['code'],
        // tryb kasy (wpis 01:24): nazwa kamienia i kolor bonu na karcie kasy – te same co w wynikach wyszukiwania
        'nazwa' => bon_nazwa($k, $bon),
        'kolor' => bon_kolor($k, $bon), // wpis 21:47: kamień z wartości
        'status' => bon_status_efektywny($bon, $teraz),
        'saldo' => bon_zl((int)bon_grosze($bon['balance_pln'])),
        'wartosc' => bon_zl((int)bon_grosze($bon['initial_pln'])),
        'wazny_do' => substr((string)$bon['expires_at'], 0, 10),
        'dla' => $bon['dla'],
        'przedluzony' => !empty($bon['przedluzony_at']) ? substr((string)$bon['przedluzony_at'], 0, 10) : null,
        'wazny_do_pierwotnie' => !empty($bon['expires_at_pierwotna']) ? substr((string)$bon['expires_at_pierwotna'], 0, 10) : null,
        'przedluzenie' => bon_przedluzenie_okno($bon, $teraz), // null = bon poza oknem przedłużenia
        // wpis 18:34 (decyzja Bartka): przycisk „Przedłuż” tylko admin i konto z uprawnieniem rezygnacji (Ewa); Karolina widzi informację
        'przedluz_wolno' => $sesja['rola'] === 'admin' || !empty($sesja['rezygnacje']),
        'rezygnacja' => bon_panel_rezygnacja($k, $pdo, (int)$bon['id']),
        'mail_odbity' => bon_panel_mail_odbity($zdarzenia), // znacznik „mail nie dotarł” (TA-11), zdejmuje go udana ponowna wysyłka
        // cofnięcie ostatniej realizacji (2026-11-24, wpisy 14:10 i 15:00): tylko admin i konto z uprawnieniem rezygnacji (Ewa)
        'cofnij_realizacje' => ($admin || !empty($sesja['rezygnacje'])) ? bon_panel_cofniecie_mozliwe($k, $pdo, $bon, $teraz) : null,
        'historia' => $historia,
        'zdarzenia' => $zdarzenia,
    ];
    if ($admin || !empty($sesja['rezygnacje'])) {
        // P-15 (wpis 16:51): rabat – „Zapłacono 8 zł · rabat 192 zł · kod XXX”, gdy zapłacono mniej niż nominał (Karolina nie widzi)
        $odp['rabat'] = bon_panel_rabat($bon);
        // #219: numer zamówienia z panelu Easytools („1604262”, bez „#”) albo null (bon bez webhooka, przed migracją) – admin i Gabinet
        $odp['zamowienie_nr'] = ($bon['easytools_order_nr'] ?? null) !== null && $bon['easytools_order_nr'] !== '' ? (string)$bon['easytools_order_nr'] : null;
        // wpisy 17:33/17:35: czy i kiedy wyszło potwierdzenie rezygnacji; wpis 18:00: „przeliczone do zapłaconej ceny”
        if ($odp['rezygnacja']) {
            $odp['rezygnacja']['potwierdzenie'] = function_exists('bon_rezygnacja_stan_potwierdzenia')
                ? bon_rezygnacja_stan_potwierdzenia($k, $pdo, (int)$bon['id'], $odp['rezygnacja']['zlozono'] . ' 00:00:00') : null;
            // wpis 18:00: „przeliczone do zapłaconej ceny”, gdy kwota zwrotu jest niższa niż saldo z chwili rezygnacji
            $odp['rezygnacja']['przeliczona'] = (int)bon_grosze($odp['rezygnacja']['kwota']) < (int)bon_grosze($odp['rezygnacja']['saldo']);
        }
        // P-11: „Zwróć pieniądze” (bon z rezygnacją czekającą na zwrot) i linia „Płatność w Easytools” (API, tylko te konta)
        $r = $odp['rezygnacja'];
        $odp['zwrot'] = $r && $bon['status'] === 'withdrawn' && in_array($r['stan'], ['oczekuje', 'nieudany'], true)
            ? ['kwota' => $r['kwota'], 'zamowienie' => $bon['easytools_order_id'], 'email' => $bon['buyer_email'], 'ponowienie' => $r['stan'] === 'nieudany',
               'transakcja' => !empty($bon['easytools_transaction_id']), 'blokada' => null, 'oznacz' => false, 'przyjety' => false]
            : null;
        // REVIEW nr 5: API Easytools w tym żądaniu tylko przy bonie z rezygnacją albo na „Sprawdź płatność” (historia.php?platnosc=1
        // → $k['_platnosc_z_api']), z timeoutem 4 s – otwarcie zwykłego bonu przy kasie nie czeka na Easytools
        $pRaw = null;
        $zApi = $bon['status'] === 'withdrawn' || !empty($k['_platnosc_z_api']);
        if ($zApi && function_exists('bon_et_platnosc') && !empty($bon['easytools_transaction_id'])) {
            $pRaw = bon_et_platnosc(array_replace($k, ['easytools_timeout' => 4]), (string)$bon['easytools_transaction_id']);
        }
        // REVIEW nr 1–2: przycisk pokazuje kwotę, która naprawdę wyjdzie; przy zwrocie spoza panelu albo zablokowanym ponowieniu –
        // bez przycisku, z powodem i „Oznacz zwrot” (ta sama ocena co w bon_panel_zwroc)
        if ($odp['zwrot'] && $pRaw && !isset($pRaw['blad'])) {
            $stW = $pdo->prepare('SELECT * FROM ' . bon_tabela($k, 'voucher_withdrawals') . ' WHERE voucher_id = ?');
            $stW->execute([$bon['id']]);
            if ($wiersz = $stW->fetch()) {
                $ocena = bon_zwrot_ocena($k, $pdo, $bon, $wiersz, $pRaw);
                $odp['zwrot']['kwota'] = bon_zl($ocena['kwota']);
                $odp['zwrot']['blokada'] = $ocena['blokada'];
                $odp['zwrot']['oznacz'] = $ocena['oznacz'];
                $odp['zwrot']['przyjety'] = $ocena['kod'] === 'przyjety';
            }
        }
        if (function_exists('bon_panel_platnosc')) {
            $odp['platnosc'] = !$zApi && !empty($bon['easytools_transaction_id']) ? ['na_zadanie' => true] : bon_panel_platnosc($k, $bon, $pRaw);
        }
        // obsługa kupującego (TA-11): obecny adres do potwierdzenia z kupującym, „Wyślij ponownie” i „Pobierz PDF”
        $odp['obsluga'] = ['email' => $bon['buyer_email'], 'wyslij' => $bon['status'] === 'valid', 'pdf' => in_array($bon['status'], ['valid', 'used'], true)];
        // formularz „Zarejestruj rezygnację”: tylko bon ważny w bazie z saldem (bon_panel_zarejestruj_rezygnacje sprawdza to samo)
        $saldo = (int)bon_grosze($bon['balance_pln']);
        $odp['rezygnacja_mozliwa'] = $bon['status'] === 'valid' && $saldo > 0;
        $odp['rezygnacja_do'] = bon_rezygnacja_termin($bon);
        $odp['rezygnacja_kwota'] = bon_zl(bon_kwota_zwrotu($bon, $saldo)); // wpis 18:00: proporcjonalnie do zapłaconej ceny
        $odp['rezygnacja_kwota_przeliczona'] = bon_kwota_zwrotu($bon, $saldo) < $saldo;
        // karta #195: flagi akcji wg stanu – panel pokazuje tylko to, co serwer przyjmie (te same funkcje co w bon_panel_admin)
        $odp['akcje'] = [
            'zmien_date' => $admin && bon_panel_zmiana_daty_wolno($bon),
            'oznacz_zwrot' => bon_panel_oznacz_zwrot_wolno($bon, $sesja, $teraz),
        ];
    }
    if ($admin) {
        $odp['status_bazy'] = $bon['status'];
        $odp['uwagi'] = $bon['status_uwagi'];
        $odp['zamowienie'] = $bon['easytools_order_id']; // id zamówienia Easytools (UUID) – do skopiowania
        $odp['email'] = $bon['buyer_email']; // po e-mailu Bartek znajduje zamówienie w panelu Easytools (UUID tam nie wyszukuje)
        $odp['kupiono'] = (string)$bon['created_at'];
        $odp['zaplacono'] = bon_zl((int)bon_grosze($bon['paid_pln']));
    }
    if (!$admin && empty($sesja['rezygnacje'])) $odp = bon_panel_dla_kasy($odp);
    return [200, $odp];
}

/**
 * Wpis 19:33 – ZASADA KWOT DLA KASY (Karolina): tylko kwoty do realizacji. Bon ważny: saldo i wartość jak dotąd. Bon nieaktywny:
 * bez kwot („Bon nieaktywny”). Nigdy: zapłacono, rabat, kwota i termin zwrotu, przeliczenia, zdarzenia zwrotu.
 */
function bon_panel_dla_kasy(array $odp): array {
    $odp['nieaktywny'] = ($odp['status'] ?? '') !== 'valid';
    if ($odp['nieaktywny']) { $odp['saldo'] = null; $odp['wartosc'] = null; }
    if (!empty($odp['rezygnacja'])) {
        $r = $odp['rezygnacja'];
        $odp['rezygnacja'] = ['kanal' => $r['kanal'], 'zlozono' => $r['zlozono'], 'otrzymano' => $r['otrzymano'], 'godzina' => $r['godzina']];
    }
    $odp['zdarzenia'] = array_values(array_filter((array)($odp['zdarzenia'] ?? []), static fn($z) => !str_starts_with((string)$z['akcja'], 'zwrot')));
    foreach (['rabat', 'zwrot', 'platnosc', 'zaplacono', 'rezygnacja_kwota', 'rezygnacja_kwota_przeliczona'] as $klucz) unset($odp[$klucz]);
    return $odp;
}

const BON_PANEL_ZDARZENIA = [
    'utworzenie' => 'Bon utworzony', 'mail' => 'Bon wysłany mailem', 'dla-od' => 'Uzupełnione „Dla” i „Od”',
    'waznosc' => 'Zmiana daty ważności', 'zatwierdz' => 'Bon zatwierdzony', 'zwrot' => 'Zwrot oznaczony',
    'rezygnacja' => 'Rezygnacja z bonu', 'rezygnacja-cofnieta' => 'Rezygnacja cofnięta', 'przedluzenie' => 'Ważność przedłużona',
    'przypomnienie' => 'Przypomnienie o końcu ważności', 'zwrot-zlecony' => 'Zwrot zlecony', 'zwrot-potwierdzony' => 'Zwrot potwierdzony',
    'zwrot-nieudany' => 'Zwrot nieudany',
    'mail-odbity' => 'Mail z bonem NIE dotarł', 'adres' => 'Zmieniony adres e-mail', 'mail-ponownie' => 'Wysyłka ponowna',
    'pdf' => 'PDF pobrany w panelu', 'realizacja-cofnieta' => 'Realizacja cofnięta', 'numer-potwierdzony' => 'Numer potwierdzony przez pacjenta', 'potwierdzenie' => 'Mail z potwierdzeniem rezygnacji',
    'dostep-odebrany' => 'Dostęp w Easytools odebrany',
];

// --- cofnięcie ostatniej realizacji (2026-11-24, wpisy 14:10 i 15:00) ---
// Bez migracji: wiersz realizacji zostaje (redemptions.typ to ENUM), cofnięcie = wpis „realizacja-cofnieta” w historii bonu
// z prefiksem „realizacja #ID:” i zwrot kwoty na saldo. Tylko OSTATNIA realizacja bonu, do 24 h, z powodem.
const BON_COFNIECIE_GODZIN = 24;

/** id realizacji cofniętych (z historii bonu). */
function bon_panel_cofniete_realizacje(array $k, PDO $pdo, int $voucherId): array {
    $st = $pdo->prepare('SELECT szczegoly FROM ' . bon_tabela($k, 'voucher_admin_log') . " WHERE voucher_id = ? AND akcja = 'realizacja-cofnieta'");
    $st->execute([$voucherId]);
    $ids = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) if (preg_match('/^realizacja #(\d+):/', (string)$s, $m)) $ids[] = (int)$m[1];
    return $ids;
}

/** Ostatnia realizacja bonu, jeśli można ją cofnąć: ['id','kwota','kiedy','zabiegi'] albo null. */
// --- akcje wg stanu bonu (karta #195, tabela zaakceptowana przez Bartka 2026-11-26 ok. 19:25) ---
// ważny – wszystko; wstrzymany – Zatwierdź, Zmień datę, Oznacz zwrot; po terminie – Przedłuż (okno 30 dni), Zmień datę;
// wykorzystany – tylko Historia i Mail z bonem; rezygnacja / zwrot w toku – Zwróć/Ponów, Oznacz zwrot, Cofnij rezygnację (admin),
// Historia; zwrócony – tylko Historia. Reszta reguł żyje przy swoich akcjach (przedłużenie, rezygnacja, zwrot, wysyłka, zatwierdzenie).

/** „Zmień datę” (admin): bon ważny (także po terminie) albo wstrzymany. Wykorzystany, z rezygnacją i zwrócony – nie. */
function bon_panel_zmiana_daty_wolno(array $bon): bool {
    return in_array((string)$bon['status'], ['valid', 'held'], true);
}

/** „Oznacz zwrot”: bon z rezygnacją – admin i Ewa; ważny (przed terminem) i wstrzymany – tylko admin; po terminie, wykorzystany, zwrócony – nikt. */
function bon_panel_oznacz_zwrot_wolno(array $bon, array $sesja, ?DateTimeImmutable $teraz = null): bool {
    $stan = bon_status_efektywny($bon, $teraz);
    if ($stan === 'withdrawn') return $sesja['rola'] === 'admin' || !empty($sesja['rezygnacje']);
    return $sesja['rola'] === 'admin' && in_array($stan, ['valid', 'held'], true);
}

function bon_panel_cofniecie_mozliwe(array $k, PDO $pdo, array $bon, ?DateTimeImmutable $teraz = null): ?array {
    if (!in_array($bon['status'], ['valid', 'used'], true)) return null; // wstrzymany, zwrócony, z rezygnacją – bez cofania
    $st = $pdo->prepare('SELECT id, amount_pln, pozycje, typ, redeemed_at FROM ' . bon_tabela($k, 'redemptions') . ' WHERE voucher_id = ? ORDER BY redeemed_at DESC, id DESC LIMIT 1');
    $st->execute([$bon['id']]);
    $r = $st->fetch();
    if (!$r || in_array((int)$r['id'], bon_panel_cofniete_realizacje($k, $pdo, (int)$bon['id']), true)) return null;
    $kiedy = new DateTimeImmutable((string)$r['redeemed_at'], new DateTimeZone(BON_STREFA));
    if ($kiedy < ($teraz ?? bon_teraz())->modify('-' . BON_COFNIECIE_GODZIN . ' hours')) return null;
    $nazwy = array_map(static fn($p) => (string)($p['nazwa'] ?? ''), $r['pozycje'] ? (json_decode((string)$r['pozycje'], true) ?: []) : []);
    return ['id' => (int)$r['id'], 'kwota' => bon_zl((int)bon_grosze($r['amount_pln'])), 'kiedy' => (string)$r['redeemed_at'],
        'zabiegi' => $r['typ'] === 'reczna' ? 'kwota ręczna' : implode(', ', array_filter($nazwy))];
}

/** Ostatnia wysyłka odbita: najnowsze z „mail” / „mail-odbity” to odbicie (zdarzenia od najnowszych). Znacznik w panelu (TA-11). */
function bon_panel_mail_odbity(array $zdarzenia): bool {
    foreach ($zdarzenia as $z) {
        if ($z['akcja'] === 'mail-odbity') return true;
        if ($z['akcja'] === 'mail') return false;
    }
    return false;
}

// --- obsługa kupującego (2026-11-24, TA-11): wyślij ponownie, zmiana adresu, PDF. Admin i konto z uprawnieniem rezygnacji
// (Bartek i Ewa, nie Karolina) – bon działa na okaziciela, więc PDF i zmiana adresu tylko dla nich. ---

/**
 * [kod HTTP, odpowiedź, ?id zamówienia do wysyłki]. Zmiana adresu: nowy adres przy WSZYSTKICH bonach zamówienia (wysyłka bierze
 * adres z pierwszego), wymagane „jak potwierdzono kupującego”, wpis w historii ze starym i nowym adresem (szczegóły widzi
 * tylko admin). Potem wszystkie ważne bony zamówienia do ponownej wysyłki (mail_wyslany_at = NULL) – wysyła wywołujący.
 */
function bon_panel_wyslij_ponownie(array $k, PDO $pdo, array $sesja, array $dane, ?DateTimeImmutable $teraz = null): array {
    // P-10 (2026-11-24): wysyłka ponowna NA TEN SAM adres kupującego – każda rola (pacjent bez bonu przy sobie, przycisk przy masce);
    // zmiana adresu nadal tylko Bartek i Ewa
    $uprawniony = $sesja['rola'] === 'admin' || !empty($sesja['rezygnacje']);
    if (!$uprawniony && trim((string)($dane['email'] ?? '')) !== '') return [403, ['ok' => false, 'blad' => 'Zmianę adresu robią Bartek albo Ewa.']];
    $teraz ??= bon_teraz();
    $tabB = bon_tabela($k, 'vouchers');
    $pdo->beginTransaction();
    try {
        $bon = bon_panel_znajdz($k, $pdo, (string)($dane['kod'] ?? ''), true);
        if (!$bon) { $pdo->rollBack(); return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']]; }
        if ($bon['status'] !== 'valid') { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Wysłać ponownie można tylko bon ważny.']]; }
        $zam = (string)$bon['easytools_order_id'];
        $stary = trim((string)$bon['buyer_email']);
        $nowy = trim((string)($dane['email'] ?? ''));
        if ($nowy === '') $nowy = $stary;
        if (mb_strlen($nowy) > 190 || filter_var($nowy, FILTER_VALIDATE_EMAIL) === false) { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Wpisz poprawny adres e-mail.']]; }
        $zmiana = mb_strtolower($nowy) !== mb_strtolower($stary);
        $potw = bon_tekst((string)($dane['potwierdzenie'] ?? ''), 120);
        if ($zmiana && mb_strlen($potw) < 3) { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Przy zmianie adresu wpisz, jak potwierdzono kupującego (np. telefon, numer zamówienia).']]; }
        $st = $pdo->prepare("SELECT id, status FROM $tabB WHERE easytools_order_id = ?");
        $st->execute([$zam]);
        $bonyZam = $st->fetchAll();
        // Bartek 2026-11-24: dwa kroki – „Zmień adres” (bez_wysylki: sam zapis adresu), potem osobno „Wyślij ponownie”
        $bezWysylki = !empty($dane['bez_wysylki']);
        if ($bezWysylki && !$zmiana) { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'To jest ten sam adres – nie ma czego zmieniać.']]; }
        if ($zmiana) {
            $pdo->prepare("UPDATE $tabB SET buyer_email = ? WHERE easytools_order_id = ?")->execute([$nowy, $zam]);
            foreach ($bonyZam as $b) bon_historia($k, $pdo, (int)$b['id'], 'adres', "$stary → $nowy; potwierdzono: $potw", $sesja['login'], $teraz);
        }
        if ($bezWysylki) {
            $pdo->commit();
            return [200, ['ok' => true, 'adres' => $nowy, 'zmiana_adresu' => true, 'bonow' => count($bonyZam), 'wyslano' => false], null];
        }
        $pdo->prepare("UPDATE $tabB SET mail_wyslany_at = NULL WHERE easytools_order_id = ? AND status = 'valid'")->execute([$zam]);
        $ile = count(array_filter($bonyZam, static fn($b) => $b['status'] === 'valid'));
        bon_historia($k, $pdo, (int)$bon['id'], 'mail-ponownie', "na adres $nowy, bonów w mailu: $ile", $sesja['login'], $teraz);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // R2-4 (#419, SEC F4, REVIEW 8): Kasa (bez uprawnienia) wysyła na adres z zakupu, ale go nie widzi – w odpowiedzi null
    return [200, ['ok' => true, 'adres' => $uprawniony ? $nowy : null, 'zmiana_adresu' => $zmiana, 'bonow' => $ile], $zam];
}

/** Bon do pobrania PDF w panelu: [kod HTTP, ?wiersz bonu albo odpowiedź błędu]. Wpis „pdf” w historii (kto, kiedy). */
function bon_panel_pdf_bon(array $k, PDO $pdo, array $sesja, string $wpisany, ?DateTimeImmutable $teraz = null): array {
    if ($sesja['rola'] !== 'admin' && empty($sesja['rezygnacje'])) return [403, ['ok' => false, 'blad' => 'PDF bonu pobierają Bartek albo Ewa.']];
    $bon = bon_panel_znajdz($k, $pdo, $wpisany);
    if (!$bon) return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']];
    if (!in_array($bon['status'], ['valid', 'used'], true)) return [409, ['ok' => false, 'blad' => 'PDF można pobrać tylko dla bonu ważnego albo wykorzystanego.']];
    bon_historia($k, $pdo, (int)$bon['id'], 'pdf', 'PDF pobrany w panelu', $sesja['login'], $teraz);
    return [200, $bon];
}

/** Złożona (nieanulowana) rezygnacja bonu albo null. Przed migracją kroku 1 na OVH (brak tabeli) – null, panel działa dalej. */
function bon_panel_rezygnacja(array $k, PDO $pdo, int $voucherId): ?array {
    try {
        $st = $pdo->prepare('SELECT zlozono_at, potwierdzono_at, kanal, saldo_pln, kwota_pln, zwrot_stan, zwrot_ref FROM ' . bon_tabela($k, 'voucher_withdrawals') . " WHERE voucher_id = ? AND zwrot_stan <> 'anulowana'");
        $st->execute([$voucherId]);
        $w = $st->fetch();
    } catch (PDOException) {
        return null;
    }
    if (!$w) return null;
    $otrzymano = substr((string)$w['potwierdzono_at'], 0, 10);
    // zlozono = wysłanie / złożenie oświadczenia (termin 14 dni), otrzymano = dzień, w którym gabinet je dostał (od niego bon
    // zablokowany i od niego 14 dni na zwrot pieniędzy – decyzja 3, 2026-11-23)
    return ['zlozono' => substr((string)$w['zlozono_at'], 0, 10), 'otrzymano' => $otrzymano,
        'godzina' => $w['kanal'] === 'strona' ? substr((string)$w['zlozono_at'], 11, 5) : null, // P-12: zgłoszona na /bon – z godziną
        'zwrot_do' => (new DateTimeImmutable($otrzymano, new DateTimeZone(BON_STREFA)))->modify('+14 days')->format('Y-m-d'),
        'kanal' => (string)$w['kanal'], 'saldo' => bon_zl((int)bon_grosze($w['saldo_pln'])), 'kwota' => bon_zl((int)bon_grosze($w['kwota_pln'])),
        'stan' => bon_panel_zwrot_stan($w)];
}

/** Stan zwrotu rezygnacji dla panelu (historia.php i szukaj.php – #227: ten sam słownik na karcie i na liście wyników). */
function bon_panel_zwrot_stan(array $w): string {
    // #226: wpisy sprzed poprawki – „Oznacz zwrot” zapisywał 'zlecony' + 'recznie', którego cron nie potwierdza
    return $w['zwrot_stan'] === 'zlecony' && ($w['zwrot_ref'] ?? '') === 'recznie' ? 'potwierdzony' : (string)$w['zwrot_stan'];
}

// --- wyszukiwanie (krok 4): numer bonu, e-mail kupującego albo id zamówienia Easytools ---
// POST (nie GET): e-mail nie trafia do logów serwera ani historii przeglądarki. Porównanie bez wielkości liter.
const BON_PANEL_SZUKAJ_MAX = 20;

const BON_PANEL_FRAGMENT_MIN = 3;

/** [kod HTTP, odpowiedź]: {typ: kod, kod} albo {typ: email|zamowienie|fragment, bony: [...], wiecej}. */
function bon_panel_szukaj(array $k, PDO $pdo, string $q, ?DateTimeImmutable $teraz = null, ?array $sesja = null, bool $fragment = false, mixed $segment = null): array {
    $q = trim($q);
    $tab = bon_tabela($k, 'vouchers');
    $parametr = [];
    $kolumna = '';
    // Bartek 27.11 (przez Front 1): `segment` 1|2 = szukanie po 4 znakach numeru bonu NA ZADANEJ POZYCJI (pierwszy / drugi człon
    // po prefiksie) – tylko kolumna `code`, bez e-maila i zamówienia; tylko z `fragment` (te same uprawnienia i wspólny limit).
    if ($segment !== null && !$fragment) return [400, ['ok' => false, 'blad' => 'Szukanie po części numeru bonu tylko w trybie Gabinet.']];
    if ($fragment) {
        // karta #201 (Bartek 2026-11-26 18:04): kupujący pomylił się w adresie – szukanie po FRAGMENCIE e-maila albo id zamówienia
        // Easytools. Tylko admin i Gabinet (konto z uprawnieniem rezygnacji), nigdy tryb Bon (Karolina); min. 3 znaki, „zawiera”,
        // bez wielkości liter; limit na konto; ślad w dzienniku zdarzeń (szukaj.php, fragment ukryty w log.php).
        if ($sesja === null || ($sesja['rola'] !== 'admin' && empty($sesja['rezygnacje']))) {
            return [403, ['ok' => false, 'blad' => 'Szukanie po fragmencie adresu jest dla Bartka i Ewy.']];
        }
        $wartosc = mb_strtolower($q, 'UTF-8');
        if ($segment !== null) {
            $czlon = strtoupper($q);
            if ($segment !== 1 && $segment !== 2) return [400, ['ok' => false, 'blad' => 'Wybierz pierwszą albo drugą część numeru bonu.']];
            if (strlen($czlon) !== 4 || strspn($czlon, BON_ALFABET) !== 4) return [400, ['ok' => false, 'blad' => 'Wpisz 4 znaki z numeru bonu (bez 0, O, 1 i I).']];
        } else {
            if (mb_strlen($wartosc) < BON_PANEL_FRAGMENT_MIN) return [400, ['ok' => false, 'blad' => 'Wpisz co najmniej ' . BON_PANEL_FRAGMENT_MIN . ' znaki adresu albo numeru zamówienia.']];
            if (mb_strlen($wartosc) > 100) return [400, ['ok' => false, 'blad' => 'Za długi tekst – wpisz fragment adresu.']];
        }
        $k = bon_panel_konfig($k);
        if (!bon_limit_ok($pdo, $k, 'login|' . $sesja['login'], 'panel-fragment', (int)$k['panel_limit_fragment'], (int)$k['panel_limit_okno_min'] * 60)) {
            return [429, ['ok' => false, 'blad' => 'Za dużo wyszukiwań w krótkim czasie. Spróbuj za kwadrans.']];
        }
        $typ = 'fragment';
        if ($segment !== null) {
            // pozycyjnie: <prefix>-XXXX-____ albo <prefix>-____-XXXX (prefiks z konfigu, dosłownie – ESCAPE jak niżej)
            $p = strtr((string)$k['kod_prefix'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $warunek = "code LIKE ? ESCAPE '!'";
            $parametr = [$segment === 1 ? "$p-$czlon-____" : "$p-____-$czlon"];
        } else {
            $wzor = '%' . strtr($wartosc, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            // Bartek 27.11 00:40: także fragment numeru bonu (np. 4 ostatnie znaki „9PHZ”) – tylko tu, czyli Gabinet i admin;
            // w trybie Bon 4 ostatnie znaki to dowód od pacjenta (P-10), więc tam szukania po nich nie ma
            $warunek = "(LOWER(buyer_email) LIKE ? ESCAPE '!' OR LOWER(easytools_order_id) LIKE ? ESCAPE '!' OR LOWER(code) LIKE ? ESCAPE '!')";
            $parametr = [$wzor, $wzor, $wzor];
            // #219: w trybie Gabinet panel wysyła tu każdy wpis, więc „#1604262” / „1604262” = dokładny numer zamówienia Easytools
            // (przed migracją kolumny – bez tego warunku, szukanie jak dotąd)
            if (($nr = bon_numer_z_wpisu($q)) !== null && bon_numer_kolumna_jest($k, $pdo)) {
                $warunek = '(' . $warunek . ' OR easytools_order_nr = ?)';
                $parametr[] = $nr;
            }
        }
    } elseif (($kod = bon_normalizuj_kod($q, (string)$k['kod_prefix'])) !== null) {
        return [200, ['ok' => true, 'typ' => 'kod', 'kod' => $kod]];
    } elseif (str_contains($q, '@')) {
        $wartosc = mb_strtolower($q, 'UTF-8');
        if (!filter_var($wartosc, FILTER_VALIDATE_EMAIL)) return [400, ['ok' => false, 'blad' => 'Wpisz cały adres e-mail kupującego.']];
        $typ = 'email';
        $kolumna = 'buyer_email';
    } elseif (($nr = bon_numer_z_wpisu($q)) !== null) {
        // #219: numer zamówienia z panelu Easytools („#1604262”) – dokładnie; typ „zamowienie”, więc panel pokazuje „Nie ma bonów
        // z tego zamówienia” bez zmian we froncie. Także easytools_order_id: bony z dawnego trybu webhooka bez UUID mają tam samą
        // liczbę (szukanie jak przed #219). Backend 27.11 ok. 01:35: TYLKO admin i Gabinet, pod limitem fragmentu na konto
        // (numery idą po kolei – da się je zgadywać); tryb Bon dostaje komunikat jak przy nieznanym wpisie, bez listy.
        if ($sesja !== null && $sesja['rola'] !== 'admin' && empty($sesja['rezygnacje'])) {
            return [400, ['ok' => false, 'blad' => 'Wpisz numer bonu (EWA-XXXX-XXXX), e-mail kupującego albo numer zamówienia Easytools.']];
        }
        if ($sesja !== null) {
            $k = bon_panel_konfig($k);
            if (!bon_limit_ok($pdo, $k, 'login|' . $sesja['login'], 'panel-fragment', (int)$k['panel_limit_fragment'], (int)$k['panel_limit_okno_min'] * 60)) {
                return [429, ['ok' => false, 'blad' => 'Za dużo wyszukiwań w krótkim czasie. Spróbuj za kwadrans.']];
            }
        }
        $typ = 'zamowienie';
        if (bon_numer_kolumna_jest($k, $pdo)) {
            $wartosc = $nr;
            $warunekNr = '(easytools_order_nr = ? OR LOWER(easytools_order_id) = ?)';
        } elseif (preg_match('/^[0-9]{8,64}$/', $q)) {
            $wartosc = $q; // przed migracją: jak dotąd, tylko id zamówienia
            $kolumna = 'easytools_order_id';
        } else {
            return [400, ['ok' => false, 'blad' => 'Szukanie po numerze zamówienia (#…) zacznie działać po aktualizacji bazy. Wpisz e-mail kupującego.']];
        }
    } elseif (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $q)) {
        $wartosc = strtolower($q);
        $typ = 'zamowienie';
        $kolumna = 'easytools_order_id';
    } else {
        return [400, ['ok' => false, 'blad' => 'Wpisz numer bonu (EWA-XXXX-XXXX), e-mail kupującego albo numer zamówienia Easytools.']];
    }
    // Gmail ignoruje kropki w nazwie skrzynki (bartosz.kalwinski = bartoszkalwinski) – szukamy bez kropek (2026-11-24)
    $gmail = $typ === 'email' && preg_match('/@(gmail|googlemail)\.com$/', $wartosc) === 1;
    if (isset($warunekNr)) {
        $warunek = $warunekNr;
        $parametr = [$wartosc, $wartosc];
    } elseif (!$fragment) {
        $warunek = $gmail ? "REPLACE(LOWER(buyer_email), '.', '') = ? AND (LOWER(buyer_email) LIKE '%@gmail.com' OR LOWER(buyer_email) LIKE '%@googlemail.com')"
            : "LOWER($kolumna) = ?";
        $parametr = [$gmail ? str_replace('.', '', $wartosc) : $wartosc];
    }
    $st = $pdo->prepare("SELECT * FROM $tab WHERE $warunek ORDER BY created_at DESC, id DESC LIMIT " . (BON_PANEL_SZUKAJ_MAX + 1));
    $st->execute($parametr);
    $wiersze = $st->fetchAll();
    $wiersze20 = array_slice($wiersze, 0, BON_PANEL_SZUKAJ_MAX);
    $dodatki = bon_panel_karty_dodatki($k, $pdo, array_map(static fn($b) => (int)$b['id'], $wiersze20));
    $teraz ??= bon_teraz();
    // P-10 (2026-11-24): poza adminem numer bonu znalezionego po e-mailu / zamówieniu jest zamaskowany – zamiast numeru uchwyt
    // związany z sesją; pełny numer dopiero po potwierdzeniu 4 ostatnich znaków przez pacjenta (bon_panel_potwierdz_numer)
    $maskuj = $sesja !== null && $sesja['rola'] !== 'admin';
    $kasa = $sesja !== null && $sesja['rola'] !== 'admin' && empty($sesja['rezygnacje']); // wpis 19:33: kasa bez kwot bonu nieaktywnego
    $bony = array_map(static function ($b) use ($k, $sesja, $maskuj, $kasa, $teraz, $dodatki, $fragment) {
        $status = bon_status_efektywny($b, $teraz);
        $bezKwot = $kasa && $status !== 'valid';
        $doKonca = (int)$teraz->setTime(0, 0)->diff(new DateTimeImmutable(substr((string)$b['expires_at'], 0, 10), new DateTimeZone(BON_STREFA)))->format('%r%a');
        $d = $dodatki[(int)$b['id']] ?? [];
        return ($maskuj
            ? ['kod' => null, 'kod_maska' => bon_panel_maska((string)$b['code']), 'uchwyt' => bon_panel_uchwyt($k, $sesja, (int)$b['id'])]
            : ['kod' => $b['code']]) + [
            'status' => $status,
            'saldo' => $bezKwot ? null : bon_zl((int)bon_grosze($b['balance_pln'])),
            'wartosc' => $bezKwot ? null : bon_zl((int)bon_grosze($b['initial_pln'])),
            'nieaktywny' => $status !== 'valid',
            'wazny_do' => substr((string)$b['expires_at'], 0, 10),
            'kupiono' => substr((string)$b['created_at'], 0, 16), // z godziną – nagłówek zamówienia (Bartek 2026-11-26)
            // karty wyników (Bartek 2026-11-24): nazwa i kolor bonu, „Dla”, ostatnia realizacja, kończąca się ważność, ostrzeżenia
            'nazwa' => bon_nazwa($k, $b),
            'kolor' => bon_kolor($k, $b), // wpis 21:47: kamień z wartości
            'dla' => $b['dla'] ?: null,
            'ostatnia_realizacja' => $d['realizacja'] ?? null,
            'konczy_sie' => $status === 'valid' && $doKonca >= 0 && $doKonca <= BON_PRZEDLUZENIE_OKNO_DNI,
            'mail_odbity' => $d['mail_odbity'] ?? false,
            // grupowanie bonów z jednego zamówienia (koszyk mieszany, ilość > 1) – skrót, nie numer zamówienia
            'grupa' => substr(hash('sha256', (string)$b['easytools_order_id']), 0, 10),
            // P-15: rabat na karcie – tylko Ewa i admin (kasa liczy saldo, nie cenę zakupu); bez sesji (testy, stare wywołania) też
            'rabat' => ($sesja === null || $sesja['rola'] === 'admin' || !empty($sesja['rezygnacje'])) ? bon_panel_rabat($b) : null,
            // #227: zwrot przy rezygnacji {kwota, stan, przeliczona} albo null (brak rezygnacji / anulowana) – jak `rezygnacja` w historia.php;
            // tylko admin i Gabinet (kasa – bez pola, niżej)
            'zwrot' => $d['zwrot'] ?? null,
        ] + ($fragment ? ['email' => (string)$b['buyer_email']] : []); // #201: widać, który adres pasuje (tylko admin i Ewa)
    }, $wiersze20);
    if ($kasa) $bony = array_map(static function ($c) { unset($c['rabat'], $c['zwrot']); return $c; }, $bony); // wpis 19:33: kasa bez rabatu; #227: bez zwrotu
    // kolejność: najpierw bony, którymi można płacić, potem pozostałe; w każdej grupie najnowsze pierwsze (zapytanie już tak sortuje)
    usort($bony, static fn($a, $b) => ($a['status'] === 'valid' ? 0 : 1) <=> ($b['status'] === 'valid' ? 0 : 1));
    return [200, ['ok' => true, 'typ' => $typ, 'bony' => $bony, 'wiecej' => count($wiersze) > BON_PANEL_SZUKAJ_MAX]];
}

/** P-15: rabat przy zakupie albo null (zapłacono pełną kwotę). Kwoty jako tekst „8.00”. */
function bon_panel_rabat(array $bon): ?array {
    $zaplacono = (int)bon_grosze($bon['paid_pln']);
    $nominal = (int)bon_grosze($bon['initial_pln']);
    if ($zaplacono >= $nominal) return null;
    // wpis 17:55: bon wstrzymany = niedopłata do wyjaśnienia, nie rabat – „Zapłacono 100 zł z 300 zł”, bez słowa rabat i bez kodu
    if (($bon['status'] ?? '') === 'held') return ['zaplacono' => bon_zl($zaplacono), 'wartosc' => bon_zl($nominal), 'niedoplata' => true];
    return ['zaplacono' => bon_zl($zaplacono), 'rabat' => bon_zl($nominal - $zaplacono), 'kod' => $bon['promo_code'] ?: null];
}

/** Dla kart wyników: ostatnia realizacja (data), znacznik „mail nie dotarł” i zwrot przy rezygnacji (#227) – jednym zapytaniem na tabelę. */
function bon_panel_karty_dodatki(array $k, PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $miejsca = implode(',', array_fill(0, count($ids), '?'));
    $wynik = [];
    $st = $pdo->prepare('SELECT voucher_id, MAX(redeemed_at) AS ost FROM ' . bon_tabela($k, 'redemptions') . " WHERE voucher_id IN ($miejsca) GROUP BY voucher_id");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) $wynik[(int)$r['voucher_id']]['realizacja'] = (string)$r['ost'];
    $st = $pdo->prepare('SELECT voucher_id, akcja FROM ' . bon_tabela($k, 'voucher_admin_log') . " WHERE voucher_id IN ($miejsca) AND akcja IN ('mail', 'mail-odbity') ORDER BY kiedy DESC, id DESC");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) {
        $id = (int)$r['voucher_id'];
        if (!isset($wynik[$id]['mail_odbity'])) $wynik[$id]['mail_odbity'] = $r['akcja'] === 'mail-odbity';
    }
    // #227: zwrot przy rezygnacji (jedna nieanulowana na bon – UNIQUE voucher_id); przed migracją kroku 1 (brak tabeli) – bez pola
    try {
        $st = $pdo->prepare('SELECT voucher_id, saldo_pln, kwota_pln, zwrot_stan, zwrot_ref FROM ' . bon_tabela($k, 'voucher_withdrawals')
            . " WHERE voucher_id IN ($miejsca) AND zwrot_stan <> 'anulowana'");
        $st->execute($ids);
        foreach ($st->fetchAll() as $w) {
            $kwota = (int)bon_grosze($w['kwota_pln']);
            $wynik[(int)$w['voucher_id']]['zwrot'] = ['kwota' => bon_zl($kwota), 'stan' => bon_panel_zwrot_stan($w),
                'przeliczona' => $kwota < (int)bon_grosze($w['saldo_pln'])]; // „przeliczone do zapłaconej ceny” – jak w historia.php
        }
    } catch (PDOException) {
    }
    return $wynik;
}

// --- P-10 (2026-11-24, wpis 14:35): bon znaleziony po e-mailu kupującego albo zamówieniu – numer zamaskowany do potwierdzenia ---
// Numer bonu jest tajny, adres kupującego nie: ktoś znający adres mógłby przyjść „z bonem”. Poza adminem wyszukiwanie po e-mailu /
// zamówieniu nie zwraca numeru, tylko uchwyt (id bonu + HMAC z csrf sesji – ważny tylko w tej sesji). Bez pełnego numeru nie ma
// realizacji (redeem.php wymaga numeru), PDF-u ani zmian. Pełny numer: po wpisaniu 4 ostatnich znaków podanych przez pacjenta.
const BON_P10_PROB_NA_GODZINE = 5;

function bon_panel_maska(string $kod): string {
    return explode('-', $kod)[0] . '-••••-••••';
}

function bon_panel_uchwyt(array $k, array $sesja, int $id): string {
    return $id . '.' . substr(hash_hmac('sha256', 'uchwyt|' . $id, (string)$sesja['csrf'] . '|' . (string)($k['easytools_webhook_sekret'] ?? '')), 0, 24);
}

/** Bon z uchwytu tej sesji albo null (zły, z innej sesji, nieistniejący bon). */
function bon_panel_z_uchwytu(array $k, PDO $pdo, array $sesja, string $uchwyt): ?array {
    if (!preg_match('/^(\d{1,10})\.[a-f0-9]{24}$/', $uchwyt, $m) || !hash_equals(bon_panel_uchwyt($k, $sesja, (int)$m[1]), $uchwyt)) return null;
    $st = $pdo->prepare('SELECT * FROM ' . bon_tabela($k, 'vouchers') . ' WHERE id = ?');
    $st->execute([(int)$m[1]]);
    return $st->fetch() ?: null;
}

/**
 * Bon otwarty z wyników wyszukiwania (uchwyt). Admin dostaje pełny bon jak po numerze. Pozostali: te same dane (saldo, ważność,
 * stan, historia), ale numer zamaskowany i bez czynności, które wymagają numeru albo go ujawniają (realizacja, PDF, przedłużenie,
 * cofnięcia, rezygnacja); zostaje „Wyślij bon ponownie na adres kupującego” (bez zmiany adresu).
 */
function bon_panel_historia_uchwyt(array $k, PDO $pdo, array $sesja, string $uchwyt, ?DateTimeImmutable $teraz = null): array {
    $bon = bon_panel_z_uchwytu($k, $pdo, $sesja, $uchwyt);
    if (!$bon) return [404, ['ok' => false, 'blad' => 'Nie udało się otworzyć bonu – wyszukaj go jeszcze raz.']];
    [$kod, $odp] = bon_panel_historia($k, $pdo, $sesja, (string)$bon['code'], $teraz);
    if ($kod !== 200 || $sesja['rola'] === 'admin') return [$kod, $odp];
    return [200, array_replace($odp, [
        'kod' => null, 'kod_maska' => bon_panel_maska((string)$bon['code']), 'zamaskowany' => true, 'uchwyt' => $uchwyt,
        'przedluzenie' => null, 'cofnij_realizacje' => null, 'rezygnacja_mozliwa' => false,
        'obsluga' => ['email' => null, 'wyslij' => $bon['status'] === 'valid', 'pdf' => false],
    ])];
}

/** Potwierdzenie numeru przez pacjenta: 4 ostatnie znaki. [kod HTTP, odpowiedź] – po sukcesie pełny numer. Limit 5 prób na bon na godzinę. */
function bon_panel_potwierdz_numer(array $k, PDO $pdo, array $sesja, string $uchwyt, string $koncowka, ?DateTimeImmutable $teraz = null): array {
    $bon = bon_panel_z_uchwytu($k, $pdo, $sesja, $uchwyt);
    if (!$bon) return [404, ['ok' => false, 'blad' => 'Nie udało się otworzyć bonu – wyszukaj go jeszcze raz.']];
    if (!bon_limit_ok($pdo, $k, 'bon|' . $bon['id'], 'p10', BON_P10_PROB_NA_GODZINE, 3600)) {
        return [429, ['ok' => false, 'blad' => 'Za dużo prób dla tego bonu. Spróbuj za godzinę albo wyślij bon ponownie na adres kupującego.']];
    }
    $wpisane = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $koncowka) ?? '');
    $prawdziwe = substr(str_replace('-', '', (string)$bon['code']), -4);
    if (strlen($wpisane) !== 4 || !hash_equals($prawdziwe, $wpisane)) {
        return [403, ['ok' => false, 'blad' => 'To nie ten numer. Poproś pacjenta o bon albo wyślij go ponownie na adres kupującego.']];
    }
    bon_historia($k, $pdo, (int)$bon['id'], 'numer-potwierdzony', 'numer potwierdzony przez pacjenta (4 ostatnie znaki)', $sesja['login'], $teraz);
    return [200, ['ok' => true, 'kod' => $bon['code']]];
}

// --- przedłużenie o 3 miesiące (krok 4); od wpisu 18:34 tylko admin i konto z 'rezygnacje' (Ewa); reguły w bon_przedluz (lib/bon.php) ---

function bon_panel_przedluz(array $k, PDO $pdo, array $sesja, string $wpisany, ?DateTimeImmutable $teraz = null): array {
    if ($sesja['rola'] !== 'admin' && empty($sesja['rezygnacje'])) return [403, ['ok' => false, 'blad' => 'Przedłużenia robi Ewa albo Bartek.']];
    if (bon_normalizuj_kod($wpisany, (string)$k['kod_prefix']) === null) return [400, ['ok' => false, 'blad' => 'Numer bonu ma postać EWA-XXXX-XXXX.']];
    $pdo->beginTransaction();
    try {
        $bon = bon_panel_znajdz($k, $pdo, $wpisany, true);
        if (!$bon) { $pdo->rollBack(); return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']]; }
        $wynik = bon_przedluz($k, $pdo, $bon, $sesja['login'], $teraz);
        if ($wynik[0] === 200) $pdo->commit(); else $pdo->rollBack();
        return $wynik;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function bon_panel_imie(array $k, string $login): string {
    if ($login === 'klient') return 'Klient (strona)';
    if ($login === 'system') return 'System';
    if (bon_konta_z_bazy($k) && isset($GLOBALS['bon_konta_imiona'][$login])) return (string)$GLOBALS['bon_konta_imiona'][$login];
    $konto = $k['panel_konta'][$login] ?? null;
    return is_array($konto) && !empty($konto['imie']) ? (string)$konto['imie'] : $login;
}

// --- realizacja ---

/**
 * $dane: kod, pozycje [{id, cena?}], kwota_reczna ("123,50" | ""), notatka, client_token.
 * Zwraca [kod HTTP, odpowiedź]. $poOdczycie – tylko testy: wołane po odczycie bonu, przed zapisem (symulacja drugiego urządzenia).
 */
function bon_panel_realizuj(array $k, PDO $pdo, array $sesja, array $dane, ?DateTimeImmutable $teraz = null, ?callable $poOdczycie = null): array {
    $teraz ??= bon_teraz();
    $token = (string)($dane['client_token'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) return [400, ['ok' => false, 'blad' => 'Brak identyfikatora realizacji – odśwież stronę.']];
    if (bon_normalizuj_kod((string)($dane['kod'] ?? ''), (string)$k['kod_prefix']) === null) return [400, ['ok' => false, 'blad' => 'Numer bonu ma postać EWA-XXXX-XXXX.']];

    // ten sam token = ta sama realizacja (podwójne kliknięcie, ponowione żądanie po zerwanym połączeniu)
    $powtorka = bon_panel_po_tokenie($k, $pdo, $token, (string)$dane['kod']);
    if ($powtorka) return $powtorka;

    // --- suma z cennika (ceny z przeglądarki tylko w dozwolonym zakresie pozycji „od” / „od–do”) ---
    $uslugi = bon_panel_uslugi($k);
    $pozycje = [];
    $suma = 0;
    foreach ((array)($dane['pozycje'] ?? []) as $p) {
        $id = is_array($p) ? (string)($p['id'] ?? '') : '';
        $u = $uslugi[$id] ?? null;
        if (!$u) return [400, ['ok' => false, 'blad' => 'Nieznany zabieg na liście – odśwież stronę.']];
        $cena = $u['cena'];
        if ($u['od'] || $u['cena_do'] !== null) {
            $surowa = $p['cena'] ?? null;
            if (is_string($surowa)) $surowa = trim($surowa);
            $podana = null;
            if ($surowa !== null && $surowa !== '') {
                // wpisana cena, której nie da się odczytać → błąd, nie cicha zamiana na cenę z cennika (podgląd w panelu pokazał inną kwotę)
                $podana = is_int($surowa) || is_float($surowa) || is_string($surowa) ? bon_grosze($surowa) : null;
                if ($podana === null) return [400, ['ok' => false, 'blad' => $u['nazwa'] . ': cena w złotych, np. 250 albo 250,50.']];
            }
            if ($podana !== null) {
                $max = $u['cena_do'] ?? BON_PANEL_MAX_ZL * 100;
                if ($podana < $u['cena'] || $podana > $max) {
                    return [400, ['ok' => false, 'blad' => $u['nazwa'] . ': cena musi być od ' . bon_zl($u['cena']) . ($u['cena_do'] !== null ? ' do ' . bon_zl($u['cena_do']) : '') . ' zł.']];
                }
                $cena = $podana;
            }
        }
        $pozycje[] = ['id' => $id, 'nazwa' => $u['nazwa'], 'cena_pln' => bon_zl($cena)];
        $suma += $cena;
    }
    $reczna = trim((string)($dane['kwota_reczna'] ?? ''));
    if ($reczna !== '') {
        $g = bon_grosze($reczna);
        if ($g === null || $g <= 0) return [400, ['ok' => false, 'blad' => 'Kwota ręczna: wpisz liczbę, np. 120 albo 120,50.']];
        $pozycje[] = ['id' => 'reczna', 'nazwa' => 'Kwota ręczna', 'cena_pln' => bon_zl($g)];
        $suma += $g;
    }
    if ($suma <= 0) return [400, ['ok' => false, 'blad' => 'Wybierz zabieg albo wpisz kwotę.']];
    if ($suma > BON_PANEL_MAX_ZL * 100) return [400, ['ok' => false, 'blad' => 'Suma ponad ' . BON_PANEL_MAX_ZL . ' zł – sprawdź kwoty.']];
    $typ = count($pozycje) === 1 && $pozycje[0]['id'] === 'reczna' ? 'reczna' : 'zabieg';
    $notatka = bon_tekst((string)($dane['notatka'] ?? ''), 255);

    $tabB = bon_tabela($k, 'vouchers');
    $tabR = bon_tabela($k, 'redemptions');
    try {
        $pdo->beginTransaction();
        $bon = bon_panel_znajdz($k, $pdo, (string)$dane['kod'], true);
        if (!$bon) { $pdo->rollBack(); return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']]; }
        $status = bon_status_efektywny($bon, $teraz);
        if ($status !== 'valid') {
            $pdo->rollBack();
            return [409, ['ok' => false, 'status' => $status, 'blad' => bon_panel_powod_odmowy($status)]];
        }
        if ($poOdczycie) $poOdczycie($pdo, $bon);

        $saldo = (int)bon_grosze($bon['balance_pln']);
        $zdjeto = min($suma, $saldo);
        $doplata = $suma - $zdjeto;
        $nowe = $saldo - $zdjeto;
        $nowyStatus = $nowe === 0 ? 'used' : 'valid';
        // warunek na stare saldo i status: gdyby ktoś zmienił bon między odczytem a zapisem – 0 wierszy, nic nie schodzi
        $up = $pdo->prepare("UPDATE $tabB SET balance_pln = :nowe, status = :st, used_at = :u WHERE id = :id AND balance_pln = :stare AND status = 'valid'");
        $up->execute([
            ':nowe' => bon_zl($nowe), ':st' => $nowyStatus, ':u' => $nowe === 0 ? $teraz->format('Y-m-d H:i:s') : null,
            ':id' => $bon['id'], ':stare' => bon_zl($saldo),
        ]);
        if ($up->rowCount() !== 1) {
            $pdo->rollBack();
            return [409, ['ok' => false, 'blad' => 'Bon zmienił się w trakcie (inne urządzenie?). Otwórz go ponownie i sprawdź saldo.']];
        }
        $pdo->prepare("INSERT INTO $tabR (voucher_id, amount_pln, doplata_pln, typ, pozycje, notatka, redeemed_at, redeemed_by, client_token)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$bon['id'], bon_zl($zdjeto), bon_zl($doplata), $typ, json_encode($pozycje, JSON_UNESCAPED_UNICODE),
                $notatka === '' ? null : $notatka, $teraz->format('Y-m-d H:i:s'), $sesja['login'], $token]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // ten sam token z drugiego żądania w tej samej chwili – zwracamy wynik tamtego
        if (($e->errorInfo[0] ?? '') === '23000') {
            $powtorka = bon_panel_po_tokenie($k, $pdo, $token, (string)$dane['kod']);
            if ($powtorka) return $powtorka;
        }
        throw $e;
    }

    return [200, [
        'ok' => true,
        'kod' => $bon['code'],
        'do_kasy' => bon_zl($suma),       // wartość zabiegów do nabicia na kasę fiskalną (panel paragonu nie wystawia)
        'zdjeto' => bon_zl($zdjeto),
        'doplata' => bon_zl($doplata),
        'saldo_przed' => bon_zl($saldo),
        'saldo' => bon_zl($nowe),
        'status' => $nowyStatus,
        'pozycje' => $pozycje,
    ]];
}

function bon_panel_powod_odmowy(string $status): string {
    return [
        'used' => 'Saldo bonu jest wykorzystane.',
        'expired' => 'Bon stracił ważność.',
        'refunded' => 'Bon został zwrócony – nie można go realizować.',
        'held' => 'Bon czeka na zatwierdzenie (sprawdza Bartek). Na razie nie realizujemy.',
        'withdrawn' => 'Kupujący zrezygnował z bonu (czeka na zwrot pieniędzy) – nie można go realizować.',
    ][$status] ?? 'Tego bonu nie można teraz realizować.';
}

/** Realizacja o tym tokenie już jest → [200, jej wynik z „powtorzona”] albo [409] przy innym bonie; brak → null. */
function bon_panel_po_tokenie(array $k, PDO $pdo, string $token, string $wpisanyKod): ?array {
    $st = $pdo->prepare('SELECT r.amount_pln, r.doplata_pln, r.pozycje, v.code, v.balance_pln, v.status FROM ' . bon_tabela($k, 'redemptions') . ' r JOIN '
        . bon_tabela($k, 'vouchers') . ' v ON v.id = r.voucher_id WHERE r.client_token = ?');
    $st->execute([$token]);
    $r = $st->fetch();
    if (!$r) return null;
    if ($r['code'] !== bon_normalizuj_kod($wpisanyKod, (string)$k['kod_prefix'])) return [409, ['ok' => false, 'blad' => 'Identyfikator realizacji użyty przy innym bonie – odśwież stronę.']];
    $zdjeto = (int)bon_grosze($r['amount_pln']);
    $doplata = (int)bon_grosze($r['doplata_pln']);
    return [200, ['ok' => true, 'powtorzona' => true, 'kod' => $r['code'], 'do_kasy' => bon_zl($zdjeto + $doplata), 'zdjeto' => bon_zl($zdjeto),
        'doplata' => bon_zl($doplata), 'saldo' => bon_zl((int)bon_grosze($r['balance_pln'])), 'status' => $r['status'],
        'pozycje' => json_decode((string)$r['pozycje'], true) ?: []]];
}

// --- admin (rola admin – Bartek; rejestracja rezygnacji także konto z 'rezygnacje' => true – Ewa) ---

/**
 * $dane: kod, akcja (waznosc | zatwierdz | zwrot | rezygnacja | cofnij-rezygnacje), data (YYYY-MM-DD: przy waznosc nowa data,
 * przy rezygnacja dzień wysłania / złożenia oświadczenia), otrzymano (YYYY-MM-DD, przy rezygnacja; brak = dziś),
 * kanal (mail | gabinet, przy rezygnacja), powod (opcjonalnie; wymagany przy cofnięciu i przy rezygnacji po terminie).
 * Zwraca [kod HTTP, odpowiedź, ?zamówienie do wysłania maila (po zatwierdzeniu wstrzymanego)].
 */
function bon_panel_admin(array $k, PDO $pdo, array $sesja, array $dane, ?DateTimeImmutable $teraz = null): array {
    $akcja = (string)($dane['akcja'] ?? '');
    // rezygnacja i cofnięcie ostatniej realizacji: także konto z uprawnieniem rezygnacji (Ewa); reszta tylko admin
    // P-11: „Oznacz zwrot” także Ewa – ale tylko na bonie z rezygnacją (zwrot zrobiony w Easytools), sprawdzane niżej
    $wolno = $sesja['rola'] === 'admin' || (in_array($akcja, ['rezygnacja', 'cofnij-realizacje', 'zwrot'], true) && !empty($sesja['rezygnacje']));
    if (!$wolno) return [403, ['ok' => false, 'blad' => 'Ta zmiana jest tylko dla administratora.']];
    $teraz ??= bon_teraz();
    $powod = bon_tekst((string)($dane['powod'] ?? ''), 150);
    $tabB = bon_tabela($k, 'vouchers');
    $doMaila = null;

    $pdo->beginTransaction();
    try {
        $bon = bon_panel_znajdz($k, $pdo, (string)($dane['kod'] ?? ''), true);
        if (!$bon) { $pdo->rollBack(); return [404, ['ok' => false, 'blad' => 'Nie ma bonu o tym numerze.']]; }

        if ($akcja === 'waznosc') {
            if (!bon_panel_zmiana_daty_wolno($bon)) { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Datę ważności można zmienić tylko w bonie ważnym albo wstrzymanym.']]; }
            $data = (string)($dane['data'] ?? '');
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $data, new DateTimeZone(BON_STREFA));
            if (!$d || $d->format('Y-m-d') !== $data) { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Data w formacie RRRR-MM-DD.']]; }
            if ($data < $teraz->format('Y-m-d')) { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Nowa data nie może być w przeszłości.']]; }
            $stara = substr((string)$bon['expires_at'], 0, 10);
            // przedłużenie wygasłego bonu z saldem: status w bazie zostaje valid (wygasły liczony z daty), więc znów działa
            $pdo->prepare("UPDATE $tabB SET expires_at = ? WHERE id = ?")->execute([$data, $bon['id']]);
            // prefiks „RRRR-MM-DD → RRRR-MM-DD” czyta lib/raport.php (saldo na koniec okresu, #210) – nie zmieniać
            $opis = "$stara → $data";
        } elseif ($akcja === 'zatwierdz') {
            if ($bon['status'] !== 'held') { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Zatwierdzić można tylko bon wstrzymany.']]; }
            $pdo->prepare("UPDATE $tabB SET status = 'valid' WHERE id = ? AND status = 'held'")->execute([$bon['id']]);
            $opis = 'wstrzymany → ważny' . ($bon['status_uwagi'] ? ' (było: ' . mb_substr((string)$bon['status_uwagi'], 0, 120) . ')' : '');
            $doMaila = (string)$bon['easytools_order_id'];
        } elseif ($akcja === 'zwrot') {
            if ($bon['status'] === 'refunded') { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Bon jest już oznaczony jako zwrócony.']]; }
            if ($sesja['rola'] !== 'admin' && $bon['status'] !== 'withdrawn') { $pdo->rollBack(); return [403, ['ok' => false, 'blad' => 'Oznaczyć zwrot bonu bez rezygnacji może tylko Bartek.']]; }
            if (!bon_panel_oznacz_zwrot_wolno($bon, $sesja, $teraz)) { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Bonu wykorzystanego albo po terminie nie oznacza się jako zwrócony.']]; }
            $pdo->prepare("UPDATE $tabB SET status = 'refunded' WHERE id = ?")->execute([$bon['id']]);
            // do zwrotu: kwota z rezygnacji, a bez rezygnacji bon_kwota_zwrotu (wpis 18:00: proporcjonalnie do zapłaconej ceny)
            $saldoZ = (int)bon_grosze($bon['balance_pln']);
            $rezZ = $bon['status'] === 'withdrawn' ? bon_panel_rezygnacja($k, $pdo, (int)$bon['id']) : null;
            $kwotaZ = $rezZ ? (int)bon_grosze($rezZ['kwota']) : bon_kwota_zwrotu($bon, $saldoZ);
            // prefiks „<status> → zwrócony” czyta lib/raport.php (saldo na koniec okresu, #210) – nie zmieniać
            $opis = $bon['status'] . ' → zwrócony, saldo w chwili zwrotu ' . bon_zl($saldoZ) . ' zł, do zwrotu ' . bon_zl($kwotaZ) . ' zł'
                . ($kwotaZ < $saldoZ ? ' (przeliczone do zapłaconej ceny)' : '');
            if ($bon['status'] === 'withdrawn') {
                // karta #226 (zrzut Bartka 26.11): pieniądze już oddane ręcznie w Easytools → rezygnacja od razu 'potwierdzony' (wcześniej
                // 'zlecony', którego cron nie potwierdza – panel pokazywał „Zwrócony” i „Zwrot w toku” naraz); zwrot_ref = 'recznie', żeby lista
                // oczekujących w kroku 3 nie zleciła drugiego zwrotu przez API (krok 3 nie odpytuje transakcji dla 'recznie')
                $pdo->prepare('UPDATE ' . bon_tabela($k, 'voucher_withdrawals') . " SET zwrot_stan = 'potwierdzony', zwrot_zlecono_at = ?, zwrot_potwierdzono_at = ?, zwrot_kwota_pln = kwota_pln, zwrot_ref = 'recznie'
                               WHERE voucher_id = ? AND zwrot_stan IN ('oczekuje', 'nieudany')")->execute([$teraz->format('Y-m-d H:i:s'), $teraz->format('Y-m-d H:i:s'), $bon['id']]);
                // REVIEW nr 2: także po nieudanym zleceniu (kilka bonów po HTTP 0 → „Oznacz zwrot”), inaczej ten zwrot zostałby
                // nieznany panelowi i blokował zwrot przyciskiem pozostałych bonów zamówienia
                $opis .= '; rezygnacja zamknięta (zwrot ręczny w Easytools)';
            }
        } elseif ($akcja === 'rezygnacja') {
            [$blad, $opis] = bon_panel_zarejestruj_rezygnacje($k, $pdo, $sesja, $bon, $dane, $powod, $teraz);
            if ($blad) { $pdo->rollBack(); return $blad; }
            $powod = ''; // już w opisie
        } elseif ($akcja === 'cofnij-rezygnacje') {
            // pomyłka (rezygnacja na nie tym bonie) albo klient się wycofał – tylko zanim zlecono zwrot (krok 1, 2026-11-23).
            // Wiersz rezygnacji zostaje ze stanem 'anulowana' (ponowna rezygnacja w terminie nadpisze ten sam wiersz).
            if ($powod === '') { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Wpisz powód cofnięcia (pomyłka, klient się wycofał).']]; }
            $tabW = bon_tabela($k, 'voucher_withdrawals');
            $w = $pdo->prepare("SELECT zwrot_stan FROM $tabW WHERE voucher_id = ?");
            $w->execute([$bon['id']]);
            $stan = $w->fetchColumn();
            if ($bon['status'] !== 'withdrawn' || $stan === false) { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Ten bon nie ma złożonej rezygnacji.']]; }
            if ($stan !== 'oczekuje') { $pdo->rollBack(); return [409, ['ok' => false, 'blad' => 'Zwrot został już zlecony – rezygnacji nie można cofnąć.']]; }
            $pdo->prepare("UPDATE $tabW SET zwrot_stan = 'anulowana' WHERE voucher_id = ? AND zwrot_stan = 'oczekuje'")->execute([$bon['id']]);
            $pdo->prepare("UPDATE $tabB SET status = 'valid' WHERE id = ? AND status = 'withdrawn'")->execute([$bon['id']]);
            $akcja = 'rezygnacja-cofnieta';
            $opis = 'rezygnacja cofnięta, bon znów ważny';
        } elseif ($akcja === 'cofnij-realizacje') {
            // pomyłka przy realizacji (zła kwota, zły bon) – tylko ostatnia realizacja, do 24 h; wiersz realizacji zostaje
            if ($powod === '') { $pdo->rollBack(); return [400, ['ok' => false, 'blad' => 'Wpisz powód cofnięcia (np. pomyłka w kwocie, nie ten bon).']]; }
            $r = bon_panel_cofniecie_mozliwe($k, $pdo, $bon, $teraz);
            if (!$r || (int)($dane['realizacja'] ?? 0) !== $r['id']) {
                $pdo->rollBack();
                return [409, ['ok' => false, 'blad' => 'Cofnąć można tylko ostatnią realizację, do ' . BON_COFNIECIE_GODZIN . ' godzin od niej. Odśwież bon i sprawdź historię.']];
            }
            $stare = (int)bon_grosze($bon['balance_pln']);
            $nowe = $stare + (int)bon_grosze($r['kwota']);
            $pdo->prepare("UPDATE $tabB SET balance_pln = ?, status = CASE WHEN status = 'used' THEN 'valid' ELSE status END WHERE id = ?")
                ->execute([bon_zl($nowe), $bon['id']]);
            $akcja = 'realizacja-cofnieta';
            // prefiks „realizacja #ID:” czyta bon_panel_cofniete_realizacje – nie zmieniać
            $opis = 'realizacja #' . $r['id'] . ': −' . $r['kwota'] . ' zł (' . ($r['zabiegi'] ?: 'zabieg') . ', ' . substr($r['kiedy'], 0, 16) . '), saldo '
                . bon_zl($stare) . ' → ' . bon_zl($nowe) . ' zł';
        } else {
            $pdo->rollBack();
            return [400, ['ok' => false, 'blad' => 'Nieznana akcja.']];
        }
        if ($powod !== '') $opis .= '; ' . $powod;
        bon_historia($k, $pdo, (int)$bon['id'], $akcja, $opis, $sesja['login'], $teraz);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return [200, ['ok' => true, 'akcja' => $akcja, 'opis' => $opis], $doMaila];
}

/**
 * Rezygnacja, która przyszła mailem albo na papierze (krok 4, 2026-11-23). Wołana w transakcji bon_panel_admin, bon FOR UPDATE.
 * Dwie daty (decyzja 3, 2026-11-23): „data” = wysłanie maila / listu albo złożenie w gabinecie – tylko do oceny, czy klient
 * zmieścił się w 14 dniach (art. 30 ustawy o prawach konsumenta: wystarczy wysłać przed upływem terminu); „otrzymano” = dzień,
 * w którym gabinet dostał oświadczenie (domyślnie dziś) – od niego bon jest zablokowany i liczy się 14 dni na zwrot pieniędzy
 * (projekt § 14 ust. 18b i 19). Zapis: zlozono_at = wysłanie, potwierdzono_at = otrzymanie.
 * Tylko z bonu ważnego w bazie (held / used / refunded / withdrawn odmawia: cofnięcie rezygnacji przywraca 'valid', więc
 * rezygnacja z bonu wstrzymanego ominęłaby zatwierdzenie). Po terminie: tylko z wpisanym powodem (decyzja gabinetu), z adnotacją.
 * Kwota zwrotu = bon_kwota_zwrotu (wpis 18:00: saldo teraz przeliczone do zapłaconej ceny). Wiersz 'anulowana' (wcześniej cofnięta) nadpisywany – jeden wiersz na bon.
 * Zwraca [?[kod, odpowiedź] błędu, opis do historii].
 */
function bon_panel_zarejestruj_rezygnacje(array $k, PDO $pdo, array $sesja, array $bon, array $dane, string $powod, DateTimeImmutable $teraz): array {
    $blad = static fn(int $kod, string $tekst) => [[$kod, ['ok' => false, 'blad' => $tekst]], ''];
    $kanal = (string)($dane['kanal'] ?? '');
    if (!in_array($kanal, ['mail', 'gabinet'], true)) return $blad(400, 'Wybierz, jak przyszła rezygnacja: mailem albo na papierze w gabinecie.');
    $dzis = $teraz->format('Y-m-d');
    $data = (string)($dane['data'] ?? '');
    $otrzymano = (string)($dane['otrzymano'] ?? '');
    if ($otrzymano === '') $otrzymano = $dzis;
    foreach ([[$data, 'wysłania'], [$otrzymano, 'otrzymania']] as [$x, $nazwa]) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $x, new DateTimeZone(BON_STREFA));
        if (!$d || $d->format('Y-m-d') !== $x) return $blad(400, "Data $nazwa w formacie RRRR-MM-DD.");
        if ($x > $dzis) return $blad(400, "Data $nazwa nie może być z przyszłości.");
        if ($x < substr((string)$bon['created_at'], 0, 10)) return $blad(400, "Data $nazwa jest sprzed zakupu bonu.");
    }
    if ($otrzymano < $data) return $blad(400, 'Data otrzymania nie może być wcześniejsza niż data wysłania.');

    if ($bon['status'] !== 'valid') {
        return $blad(409, [
            'withdrawn' => 'Rezygnacja z tego bonu jest już zarejestrowana.',
            'held' => 'Bon jest wstrzymany (czeka na zatwierdzenie) – najpierw go zatwierdź albo oznacz zwrot.',
        ][$bon['status']] ?? bon_panel_powod_odmowy((string)$bon['status']));
    }
    $saldo = (int)bon_grosze($bon['balance_pln']);
    if ($saldo <= 0) return $blad(409, 'Saldo bonu jest wykorzystane – nie ma czego zwracać.');
    $wTerminie = bon_rezygnacja_w_terminie($bon, $data);
    $termin = bon_rezygnacja_termin($bon);
    if (!$wTerminie && $powod === '') {
        return $blad(400, 'Oświadczenie po terminie (14 dni minęło ' . $termin . '). Jeśli mimo to przyjmujesz rezygnację, wpisz powód.');
    }
    $kwota = bon_kwota_zwrotu($bon, $saldo); // wpis 18:00: proporcjonalnie do zapłaconej ceny

    $tabW = bon_tabela($k, 'voucher_withdrawals');
    $st = $pdo->prepare("SELECT zwrot_stan FROM $tabW WHERE voucher_id = ?");
    $st->execute([$bon['id']]);
    $stan = $st->fetchColumn();
    if ($stan !== false && $stan !== 'anulowana') return $blad(409, 'Rezygnacja z tego bonu jest już zarejestrowana.');
    // otrzymane dziś: dokładna chwila wpisu; wcześniej: sam dzień (godziny nie znamy)
    $potwierdzono = $otrzymano === $dzis ? $teraz->format('Y-m-d H:i:s') : $otrzymano . ' 00:00:00';
    $wartosci = [$data . ' 00:00:00', $potwierdzono, $kanal, $sesja['login'], bon_zl($saldo), bon_zl($kwota), $bon['id']];
    if ($stan === false) {
        $pdo->prepare("INSERT INTO $tabW (zlozono_at, potwierdzono_at, kanal, kto, saldo_pln, kwota_pln, voucher_id) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute($wartosci);
    } else {
        $pdo->prepare("UPDATE $tabW SET zlozono_at = ?, potwierdzono_at = ?, kanal = ?, kto = ?, saldo_pln = ?, kwota_pln = ?, zwrot_stan = 'oczekuje',
                       zwrot_zlecono_at = NULL, zwrot_kwota_pln = NULL, zwrot_potwierdzono_at = NULL, zwrot_ref = NULL, zwrot_blad = NULL
                       WHERE voucher_id = ? AND zwrot_stan = 'anulowana'")->execute($wartosci);
    }
    $pdo->prepare('UPDATE ' . bon_tabela($k, 'vouchers') . " SET status = 'withdrawn' WHERE id = ? AND status = 'valid'")->execute([$bon['id']]);
    $zwrotDo = (new DateTimeImmutable($otrzymano, new DateTimeZone(BON_STREFA)))->modify('+14 days')->format('Y-m-d');
    $opis = ($kanal === 'mail' ? 'mailem' : 'na papierze w gabinecie') . ", wysłane $data, otrzymane $otrzymano, saldo " . bon_zl($saldo)
        . ' zł, do zwrotu ' . bon_zl($kwota) . " zł (pieniądze do $zwrotDo)"
        . ($wTerminie ? '' : " – PO TERMINIE (do $termin)") . ($powod !== '' ? '; ' . $powod : '');
    return [null, $opis];
}
