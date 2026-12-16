<?php
// Formularze strony (#433, Backend 2, 2026-11-28): konfig formularzy i powiadomienie o zgłoszeniu tą samą drogą co maile bonów.
// Woła je public/api/zgloszenie-staz.php i public/api/staz-dofinansowanie.php (drugi krok, 16.12). Katalog lib/ jest zablokowany dla przeglądarki (.htaccess produkcji).
//
// Konfig: <katalog domowy>/konfig/formularze.php (Bartek 28.11), a do końca okresu przejściowego także stara nazwa
// konfig/staz.php. Wzór: plan/konfig-formularze.przyklad.php. Testy podają ścieżkę zmienną STAZ_KONFIG.
//
// Powiadomienie (dawniej goły mail() OVH):
//  - Mailjet (klucze z konfig/bony.php – tylko klucze wysyłki, nie cały konfig bonów), nadawca z konfigu formularzy;
//  - DZIENNY LIMIT Mailjeta dla formularzy (limit_mailjet_dzien, domyślnie 20 wysyłek): konto Mailjeta (Free, 200/dobę) jest
//    wspólne z mailami bonów – formularz nie może zjeść przydziału PDF-om z bonami (przegląd #436, blokujące). Ponad limit – od
//    razu SMTP OVH, które przydziału nie dotyka;
//  - zapas SMTP OVH (skrzynka bonów) przy jawnym błędzie Mailjeta (połączenie albo HTTP); SMTP zerwany po treści = bez ponawiania;
//  - ostatni ratunek: mail() hostingu (działał przed zmianą), gdy padną i Mailjet, i SMTP;
//  - bez kontroli statusu w żądaniu (przegląd #436: 60 s procesu FPM na zgłoszenie i dubel przy braku statusu);
//  - wynik w dzienniku zdarzeń bonów (log.php → „formularz-wysylka”): droga, HTTP, MessageID – bez danych zgłaszającego i adresów;
//  - bez konfig/bony.php albo biblioteki bonów: dawny mail() hostingu.
// Mail NIGDY nie blokuje zapisu: zgloszenie-staz.php najpierw zapisuje do bazy albo CSV, dopiero potem woła wysyłkę.

declare(strict_types=1);

const FORMULARZE_KONFIG = 'formularze.php';
const FORMULARZE_KONFIG_STARY = 'staz.php';
const FORMULARZE_NAZWA_NADAWCY = 'Formularze - Gabinet Podologiczny EWA';
// klucze konfigu bonów potrzebne do wysyłki (przegląd #436 pkt 5: nie cały konfig bonów w publicznym formularzu); zaczepy testów
// (mailjet_test_*, smtp_test_blad, _test_mail) istnieją tylko w konfigu testów
const FORMULARZE_KLUCZE_WYSYLKI = ['_katalog', 'srodowisko', 'mail_tryb', 'mail_nadawca', 'mail_odpowiedz', 'mail_powiadomienie',
    'mail_powiadomienie_szablon_plik', 'mail_zapas', 'mail_zapas_test_do', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_user',
    'mail_smtp_haslo', 'mail_ponow_przerwy_s', 'mailjet_api_key', 'mailjet_api_secret', 'mailjet_test_blad', 'smtp_test_blad', '_test_mail'];

/**
 * Plik konfiguracji formularzy: STAZ_KONFIG (testy) albo <katalog domowy>/konfig/formularze.php, a gdy go nie ma – staz.php.
 * → ['plik' => ścieżka albo null, 'szukano' => lista sprawdzonych ścieżek (do komunikatu w logu)].
 */
function formularze_konfig_plik(?string $zmienna, string $katalogDomowy): array {
    if ($zmienna !== null && $zmienna !== '') return ['plik' => is_file($zmienna) ? $zmienna : null, 'szukano' => [$zmienna]];
    $szukano = [];
    foreach ([FORMULARZE_KONFIG, FORMULARZE_KONFIG_STARY] as $nazwa) {
        $p = rtrim($katalogDomowy, '/\\') . '/konfig/' . $nazwa;
        $szukano[] = $p;
        if (is_file($p)) return ['plik' => $p, 'szukano' => $szukano];
    }
    return ['plik' => null, 'szukano' => $szukano];
}

/** Tekst do logu, gdy konfiguracji brak: które pliki sprawdzono (ścieżka katalogu domowego skrócona do ~/). */
function formularze_brak_konfigu_tekst(array $szukano): string {
    $krotko = array_map(static fn($p) => (string)preg_replace('#^.*/(konfig/[^/]+)$#', '~/$1', str_replace('\\', '/', $p)), $szukano);
    return 'formularz: brak konfiguracji – szukano ' . implode(', potem ', $krotko);
}

/**
 * Biblioteka bonów i z konfig/bony.php TYLKO klucze wysyłki (+ '_sol' do skrótu IP, wyprowadzona z sekretu, bez samego sekretu)
 * albo null – nigdy wyjątek (mail nie może zepsuć formularza).
 */
function formularze_konfig_bonow(): ?array {
    foreach (['bon.php', 'mail.php', 'smtp.php'] as $plik) if (!is_file(__DIR__ . '/' . $plik)) return null;
    try {
        require_once __DIR__ . '/bon.php';
        require_once __DIR__ . '/mail.php';
        require_once __DIR__ . '/smtp.php';
        $pelny = bon_konfig();
        $kb = array_intersect_key($pelny, array_flip(FORMULARZE_KLUCZE_WYSYLKI));
        $kb['_sol'] = hash('sha256', 'formularze|' . (string)($pelny['easytools_webhook_sekret'] ?? '') . '|' . (string)($pelny['log_token'] ?? ''));
        return $kb;
    } catch (Throwable $e) {
        error_log('formularz: konfig bonów niedostępny – ' . $e->getMessage());
        return null;
    }
}

/** Nadawca „Nazwa <adres>”; sam adres (konfig pisany pod mail()) dostaje nazwę formularzy. Zły – pusty tekst. */
function formularze_nadawca(string $nadawca): string {
    $nadawca = trim(str_replace(["\r", "\n"], '', $nadawca));
    if (preg_match('/^(.*\S)\s*<([^<>\s]+@[^<>\s]+)>$/u', $nadawca, $m)) return trim($m[1], " \"") . ' <' . $m[2] . '>';
    if (filter_var($nadawca, FILTER_VALIDATE_EMAIL)) return FORMULARZE_NAZWA_NADAWCY . ' <' . $nadawca . '>';
    return '';
}

/** Jeden odbiorca: zapas SMTP OVH – skrzynka bonów jako koperta I nagłówek From (OVH przyjmuje tylko własną skrzynkę), Reply-To zgłaszający. */
function formularze_smtp(array $kb, string $do, string $temat, string $tekst, string $html): array {
    $w = bon_mail_wiadomosc($kb, $do, $temat, $tekst, $html, []);
    if ($w === null) return ['droga' => 'smtp-ovh', 'blad' => 'zły mail_nadawca', 'mozliwe_wyslane' => false];
    $s = bon_smtp_wyslij($kb, $w);
    return ['droga' => 'smtp-ovh', 'blad' => $s['blad'] === null ? null : mb_substr((string)$s['blad'], 0, 110), 'smtp_kod' => $s['kod'],
        'mozliwe_wyslane' => !empty($s['mozliwe_wyslane'])];
}

/**
 * Ostatni ratunek: mail() hostingu (zwykły tekst, nadawca z konfigu formularzy zakodowany RFC 2047, Reply-To zgłaszający).
 * $zaczepa = $kb['_test_mail'] w testach. W środowisku testowym (#262, bon_siec_zablokuj) – zablokowany.
 */
function formularze_mail_hostingu(?array $kb, array $ks, string $do, string $temat, string $tekst, string $odpowiedz): array {
    if ($kb !== null && function_exists('bon_siec_zablokuj')) {
        try { bon_siec_zablokuj($kb, 'mail() formularza'); } catch (Throwable $e) { return ['droga' => 'mail-ovh', 'blad' => $e->getMessage()]; }
    }
    $nadawca = formularze_nadawca((string)($ks['mail_nadawca'] ?? ''));
    if (preg_match('/^(.*\S)\s*<([^>]+)>$/', $nadawca, $m)) $nadawca = '=?UTF-8?B?' . base64_encode($m[1]) . '?= <' . $m[2] . '>';
    $naglowki = array_filter([
        $nadawca !== '' ? 'From: ' . $nadawca : null,
        filter_var($odpowiedz, FILTER_VALIDATE_EMAIL) ? 'Reply-To: ' . $odpowiedz : null,
        'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit',
    ]);
    $arg = [$do, '=?UTF-8?B?' . base64_encode($temat) . '?=', $tekst, implode("\r\n", $naglowki)];
    $ok = is_callable($kb['_test_mail'] ?? null) ? (bool)($kb['_test_mail'])(...$arg) : @mail(...$arg);
    return ['droga' => 'mail-ovh', 'blad' => $ok ? null : 'mail() nie przyjął'];
}

/** Numer z formularza → adres tel: (+48 dla 9 cyfr, „+” zachowany, inaczej same cyfry). */
function formularze_tel(string $telefon): string {
    $cyfry = (string)preg_replace('/\D/', '', $telefon);
    if (strlen($cyfry) === 9) return 'tel:+48' . $cyfry;
    return 'tel:' . (str_starts_with(ltrim($telefon), '+') ? '+' : '') . $cyfry;
}

/** Słownik z buildu (lib/staz.json ← src/data/staz.ts): opcje (pole → wartość → tekst jak na stronie) i terminy (wartość → nazwa). */
function formularze_staz_slownik(?string $plik = null): array {
    $plik ??= __DIR__ . '/staz.json';
    $j = is_file($plik) ? json_decode((string)file_get_contents($plik), true) : null;
    return is_array($j) ? ['opcje' => (array)($j['opcje'] ?? []), 'terminy' => (array)($j['terminy'] ?? [])] : ['opcje' => [], 'terminy' => []];
}

/** „{{” / „}}” z tekstu kandydatki rozbite (szablon frontu uznałby je za niewypełnione pola i przeszedł na HTML zapasowy). */
function formularze_bez_klamer(string $s): string {
    return str_replace(['{{', '}}'], ["{\u{200B}{", "}\u{200B}}"], $s);
}

/**
 * Treść powiadomienia o zgłoszeniu na staż (#433, Bartek 28.11: „poproszę o style”; wygląd: Kinger Szarfa / Front 2):
 * dane do szablonu powiadomień gabinetu (bon_powiadom_html_dane → lib/mail-powiadomienie.tpl, bez szablonu – zapasowy
 * bon_mail_szablon w wariancie wewnętrznym) i ten sam tekst co bon_powiadom_tekst. Ustalenia Kingera:
 *  - temat „Zgłoszenie na staż – {imię}”, „co” = jedno zdanie (= preheader), „dalej” puste (bez wymyślonego terminu oddzwonienia);
 *  - pola w kolejności kto → kontakt → co wybrał: Imię i nazwisko, Telefon, E-mail, Termin, potem reszta formularza tymi samymi
 *    etykietami i odpowiedziami co na stronie (staz.json); puste pomijane;
 *  - przycisk „Zadzwoń: numer” (tel:), bez telefonu „Odpisz” (mailto:); drobny druk tylko techniczny: data, nr w bazie / CSV awaryjny.
 * $d = pola z zgloszenie-staz.php; $zapis: baza | csv | brak; $bezBazy = pusty db_dsn (CSV z wyboru, nie z awarii);
 * $nr = numer wiersza w bazie (lastInsertId); $kiedy = chwila zgłoszenia (czas polski).
 */
function formularze_staz_tresc(array $d, string $zapis, bool $bezBazy, ?array $slownik = null, ?string $nr = null, ?string $kiedy = null): array {
    $sl = $slownik ?? formularze_staz_slownik();
    $s = static fn(string $pole) => formularze_bez_klamer(trim((string)($d[$pole] ?? '')));
    $odp = static fn(string $pole) => (string)($sl['opcje'][$pole][trim((string)($d[$pole] ?? ''))] ?? $s($pole));
    $imie = $s('imie');
    $termin = trim((string)($d['termin'] ?? ''));
    $rezerwa = str_ends_with($termin, '-rezerwa');
    $wartoscTerminu = $rezerwa ? substr($termin, 0, -8) : $termin;
    $nazwaTerminu = $termin === 'kolejny' ? 'kolejny termin (bez wyboru daty)'
        : 'Staż ' . (string)preg_replace('/ r\.$/u', "\u{00A0}r.", formularze_bez_klamer((string)($sl['terminy'][$wartoscTerminu] ?? $wartoscTerminu))) . ($rezerwa ? ' – lista rezerwowa' : '');
    $pola = [
        ['Imię i nazwisko', $imie],
        ['Telefon', $s('telefon')],
        ['E-mail', $s('email')],
        ['Termin', $nazwaTerminu],
        ['Czy masz za sobą kurs podologiczny?', $odp('kurs')],
        ['Jaki kurs i kiedy?', $s('kurs_opis')],
        ['Czym się teraz zajmujesz?', $odp('zajecie')],
        ['Czy wykonujesz już zabiegi na stopach?', $odp('zabiegi')],
        ['Jak chcesz sfinansować staż?', $odp('dofinansowanie')],
        ['Miejscowość', $s('miejscowosc')],
        ['Chcesz coś dodać?', $s('wiadomosc')],
        ['Chce informacji o kolejnych terminach', !empty($d['zgoda_terminy']) ? 'tak' : ''],
        // #541: kanał – odpowiedź kandydatki i źródło wejścia z linku (utm: source/medium/campaign/content)
        ['Skąd wiesz o stażu?', $odp('skad')],
        ['Wejście z linku', $s('wejscie')],
    ];
    $pola = array_values(array_filter($pola, static fn($p) => $p[1] !== ''));
    $przycisk = $s('telefon') !== '' ? ['Zadzwoń: ' . $s('telefon'), formularze_tel($s('telefon'))]
        : (filter_var($s('email'), FILTER_VALIDATE_EMAIL) ? ['Odpisz', 'mailto:' . $s('email')] : null);
    $zapisTekst = match (true) {
        $zapis === 'baza' => 'baza' . ($nr !== null && $nr !== '' ? ', nr ' . $nr : ''),
        $zapis === 'csv' && $bezBazy => 'zapis CSV (baza niepodłączona)',
        $zapis === 'csv' => 'zapis awaryjny CSV (baza nie odpowiedziała)',
        default => 'brak zapisu – zgłoszenie jest tylko w tym mailu',
    };
    $dane = [
        'co' => 'Nowe zgłoszenie na staż podologiczny: ' . $imie . '.',
        'pola' => $pola,
        'dalej' => '',
        'przycisk' => $przycisk,
        'drobny' => [['Zgłoszono', $kiedy ?? (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->format('Y-m-d H:i')], ['Zapis', $zapisTekst]],
    ];
    $dane['preheader'] = $dane['co'];
    // w tekście przycisk bez numeru („Zadzwoń: tel:+48…”) – numer stoi już w wierszu „Telefon”
    $daneTekst = $dane;
    if (is_array($przycisk) && str_starts_with($przycisk[0], 'Zadzwoń')) $daneTekst['przycisk'] = ['Zadzwoń', $przycisk[1]];
    $tekst = function_exists('bon_powiadom_tekst') ? bon_powiadom_tekst($daneTekst)
        : $dane['co'] . "\n\n" . implode("\n", array_map(static fn($p) => $p[0] . ': ' . $p[1], $pola)) . "\n\n"
          . implode("\n", array_map(static fn($p) => $p[0] . ': ' . $p[1], $dane['drobny'])) . "\n";
    return ['temat' => 'Zgłoszenie na staż – ' . $imie, 'tekst' => $tekst, 'dane' => $dane];
}

/** Błąd Mailjeta do dziennika: z „Mailjet HTTP 400: {json}” tylko kod i ErrorMessage (log.php tnie napisy do 120 znaków). */
function formularze_blad_krotko(?string $blad): ?string {
    if ($blad === null) return null;
    if (preg_match('/^Mailjet HTTP (\d+)/', $blad, $m)) {
        $msg = preg_match('/"ErrorMessage"\s*:\s*"([^"]{0,90})/', $blad, $e) ? $e[1] : '';
        return 'Mailjet HTTP ' . $m[1] . ($msg !== '' ? ': ' . $msg : '');
    }
    return mb_substr($blad, 0, 110);
}

/** Ostatnie wyniki odbiorców: „wysłane” = bez błędu albo SMTP zerwany po treści (mail mógł dojść – bez ponawiania). */
function formularze_wyslano(array $wyniki): bool {
    return $wyniki !== [] && !array_filter($wyniki, static fn($w) => $w['blad'] !== null && empty($w['mozliwe_wyslane']));
}

/**
 * Dzienny limit wysyłek formularzy przez Mailjeta (przegląd #436, blokujące): rezerwuje $ile wysyłek w dniu (czas polski);
 * false = limit wyczerpany – wtedy od razu SMTP OVH. Licznik w pliku w katalogu konfigu formularzy.
 */
function formularze_mailjet_dzien_ok(string $katalog, int $max, int $ile, ?int $teraz = null): bool {
    if ($max <= 0) return false;
    $dzien = (new DateTimeImmutable('@' . ($teraz ?? time())))->setTimezone(new DateTimeZone('Europe/Warsaw'))->format('Y-m-d');
    $f = @fopen(rtrim($katalog, '/\\') . '/formularze-mailjet-dzien.json', 'c+');
    if (!$f) return false; // bez licznika – bezpieczniej nie ruszać przydziału bonów (SMTP)
    try {
        flock($f, LOCK_EX);
        $d = json_decode((string)stream_get_contents($f), true);
        $n = is_array($d) && ($d['dzien'] ?? '') === $dzien ? (int)($d['wyslano'] ?? 0) : 0;
        $ok = $n + $ile <= $max;
        if ($ok) $n += $ile;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode(['dzien' => $dzien, 'wyslano' => $n]));
        return $ok;
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

/**
 * Powiadomienie o zgłoszeniu do wszystkich adresów z konfigu formularzy ($ks['mail_do']), Reply-To = zgłaszający.
 * $kb = klucze wysyłki z konfigu bonów (formularze_konfig_bonow), $ks = konfig formularzy, $dane = dane do szablonu gabinetu
 * (formularze_staz_tresc; bez nich prosty HTML z tekstu), $mailjet = false (dzienny limit) → od razu SMTP.
 * Kolejność na odbiorcę: Mailjet → (jawny błąd) SMTP OVH → (błąd) mail() hostingu. Zwraca ['wyslano' => bool, 'wyniki' => […]].
 */
function formularze_wyslij(array $kb, array $ks, string $temat, string $tekst, string $odpowiedz, ?array $dane = null, bool $mailjet = true): array {
    $html = $dane !== null ? bon_powiadom_html_dane($kb, $temat, $dane)
        : bon_mail_szablon('Formularz na stronie', bon_mail_tekst_na_html($tekst), [], true);
    return formularze_wyslij_do($kb, $ks, (array)($ks['mail_do'] ?? []), $temat, $tekst, $html, $odpowiedz, $mailjet);
}

/**
 * Wysyłka gotowego maila (tekst + HTML) do podanych adresów tą samą drogą co powiadomienie: Mailjet (nadawca z konfigu formularzy)
 * → (jawny błąd) SMTP OVH → (błąd) mail() hostingu. $odpowiedz = Reply-To (powiadomienie: zgłaszający; potwierdzenie #579: gabinet).
 * $mailHostingu = false (potwierdzenie #579, przegląd PR #580): bez ostatniej deski mail() – na adres z publicznego formularza tylko Mailjet i SMTP.
 */
function formularze_wyslij_do(array $kb, array $ks, array $adresy, string $temat, string $tekst, string $html, string $odpowiedz, bool $mailjet = true, bool $mailHostingu = true): array {
    $odp = filter_var($odpowiedz, FILTER_VALIDATE_EMAIL) ? $odpowiedz : '';
    $nadawca = formularze_nadawca((string)($ks['mail_nadawca'] ?? '')) ?: (string)($kb['mail_nadawca'] ?? '');
    $kbM = array_replace($kb, ['mail_nadawca' => $nadawca, 'mail_odpowiedz' => $odp]);
    // SMTP: nadawca bonów (mail_nadawca = mail_smtp_user, sprawdzone na produkcji) – adres z konfigu formularzy tylko w Mailjecie
    $kbS = array_replace($kb, ['mail_odpowiedz' => $odp]);
    $wyniki = [];
    foreach (array_values(array_filter($adresy, 'is_string')) as $do) {
        if ($mailjet && !bon_zapas_wymuszony($kbM)) {
            $o = bon_mailjet_wyslij($kbM, $do, $temat, $tekst, $html, []);
            $w = ['droga' => 'mailjet', 'http' => (int)($o['http'] ?? 0), 'id' => array_values((array)($o['id'] ?? [])), 'proby' => (int)($o['proby'] ?? 0),
                'blad' => formularze_blad_krotko($o['blad'] === null ? null : (string)$o['blad'])];
        } else {
            $w = ['droga' => 'mailjet', 'blad' => $mailjet ? 'test zapasu (mail_zapas_test_do)' : 'dzienny limit Mailjeta dla formularzy', 'http' => 0];
        }
        if ($w['blad'] !== null && bon_zapas_wlaczony($kbS)) {
            $w = ['mj_blad' => $w['blad'], 'mj_http' => $w['http']] + formularze_smtp($kbS, $do, $temat, $tekst, $html);
        }
        if ($w['blad'] !== null && empty($w['mozliwe_wyslane']) && $mailHostingu) {
            // przegląd #436 pkt 2: ostatni ratunek – mail() hostingu (zwykły tekst), działał przed zmianą
            $w = ['wczesniej' => (string)$w['blad']] + formularze_mail_hostingu($kb, $ks, $do, $temat, $tekst, $odp);
        }
        $wyniki[] = $w;
    }
    return ['wyslano' => formularze_wyslano($wyniki), 'wyniki' => $wyniki];
}

/**
 * Limit powiadomień (formularz publiczny, bez logowania): najwyżej $naIp z jednego IP i $razem łącznie w oknie $oknoS.
 * Ponad limit zgłoszenie i tak się zapisuje (baza/CSV), tylko bez maila. IP jako HMAC z solą (bez soli skrót dałby się odwrócić).
 * → ['ok' => bool, 'ponad' => ile zgłoszeń ponad limit w oknie, 'powiadom' => true raz na okno (zbiorcze powiadomienie gabinetu)].
 */
function formularze_limit(string $katalog, string $ip, string $sol, int $naIp = 5, int $razem = 30, int $oknoS = 3600, ?int $teraz = null): array {
    $teraz ??= time();
    $f = @fopen(rtrim($katalog, '/\\') . '/formularze-limit.json', 'c+');
    if (!$f) return ['ok' => true, 'ponad' => 0, 'powiadom' => false]; // bez pliku – lepiej wysłać niż zgubić powiadomienie
    try {
        flock($f, LOCK_EX);
        $d = json_decode((string)stream_get_contents($f), true);
        $d = is_array($d) && isset($d['wpisy']) ? $d : ['wpisy' => [], 'ponad' => [], 'powiadomiono' => 0];
        $wpisy = array_values(array_filter((array)$d['wpisy'], static fn($w) => is_array($w) && (int)($w[0] ?? 0) > $teraz - $oknoS));
        $ponad = array_values(array_filter((array)($d['ponad'] ?? []), static fn($t) => (int)$t > $teraz - $oknoS));
        $klucz = substr(hash_hmac('sha256', $ip, 'formularze-limit|' . $sol), 0, 16);
        $ok = count(array_filter($wpisy, static fn($w) => ($w[1] ?? '') === $klucz)) < $naIp && count($wpisy) < $razem;
        $powiadom = false;
        if ($ok) $wpisy[] = [$teraz, $klucz];
        else {
            $ponad[] = $teraz;
            if ((int)($d['powiadomiono'] ?? 0) <= $teraz - $oknoS) { $powiadom = true; $d['powiadomiono'] = $teraz; }
        }
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode(['wpisy' => $wpisy, 'ponad' => $ponad, 'powiadomiono' => (int)($d['powiadomiono'] ?? 0)]));
        return ['ok' => $ok, 'ponad' => count($ponad), 'powiadom' => $powiadom];
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

// --- #579 (Bartek 7.12): potwierdzenie dla zgłaszającej i wypisanie się z informacji o kolejnych terminach ---
// Formularz jest publiczny, więc potwierdzenie może trafić na obcy adres (ktoś wpisze cudzy e-mail). Dlatego:
//  - treść stała; z formularza tylko imię (gdy wygląda jak imię – inaczej bez imienia) i termin ze słownika, nigdy wolny tekst ani link;
//  - temat bez imienia; najwyżej 1 potwierdzenie na adres na dobę, ten sam limit IP co powiadomienie i dzienny limit Mailjeta;
//  - link wypisu bez adresu e-mail w URL: id zgłoszenia + HMAC(id|e-mail) z solą formularzy (bez nowego sekretu w konfigu).

const FORMULARZE_STRONA = 'https://www.ewa-gabinet.pl';

/** Imię do powitania: pierwsze słowo, same litery (z ' i -), 2–30 znaków; inaczej null (powitanie bez imienia). */
function formularze_imie_powitania(string $imie): ?string {
    $pierwsze = (string)(preg_split('/\s+/u', trim($imie))[0] ?? '');
    return preg_match("/^\\p{L}[\\p{L}'\\-]{1,29}$/u", $pierwsze) ? $pierwsze : null;
}

/** Token wypisu: HMAC z id zgłoszenia i adresu (małe litery), 32 znaki hex. */
function formularze_wypis_token(string $id, string $email, string $sol): string {
    return substr(hash_hmac('sha256', $id . '|' . mb_strtolower(trim($email), 'UTF-8'), 'formularze-wypis|' . $sol), 0, 32);
}

function formularze_wypis_link(string $id, string $email, string $sol): string {
    return FORMULARZE_STRONA . '/api/wypisz-staz.php?id=' . rawurlencode($id) . '&t=' . formularze_wypis_token($id, $email, $sol);
}

/**
 * Treść potwierdzenia (#579): ['temat', 'tekst', 'html', 'odpowiedz' => adres gabinetu na Reply-To].
 * $link = link wypisu (zgłoszenie w bazie + zgoda na kolejne terminy); bez bazy przy zgodzie – „odpowiedz na tę wiadomość”.
 * Obietnica, telefon szkoleń i adres gabinetu ze słownika z buildu (staz.json ← staz.ts, kontakt.yaml).
 */
function formularze_staz_potwierdzenie(array $d, ?string $link, ?array $slownik = null): array {
    $sl = $slownik ?? formularze_staz_slownik_pelny();
    $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $imie = formularze_imie_powitania((string)($d['imie'] ?? ''));
    $termin = trim((string)($d['termin'] ?? ''));
    $rezerwa = str_ends_with($termin, '-rezerwa');
    $wartosc = $rezerwa ? substr($termin, 0, -8) : $termin;
    $nazwa = (string)($sl['terminy'][$wartosc] ?? '');
    $terminTekst = match (true) {
        $termin === 'kolejny' || $nazwa === '' => 'Termin: kolejny – odezwiemy się, gdy ustalimy datę następnego stażu.',
        $rezerwa => "Termin: {$nazwa} – lista rezerwowa (na ten termin jest już komplet).",
        default => "Termin: {$nazwa}",
    };
    $obietnica = trim((string)($sl['obietnica'] ?? '')) ?: 'Oddzwonimy w ciągu dwóch dni roboczych. Zgłoszenie do niczego nie zobowiązuje.';
    $telefon = trim((string)($sl['telefon'] ?? ''));
    $pytanie = $telefon !== '' ? "Masz pytanie wcześniej? Zadzwoń: {$telefon} albo odpowiedz na tę wiadomość." : 'Masz pytanie wcześniej? Odpowiedz na tę wiadomość.';
    $zgoda = !empty($d['zgoda_terminy']);
    $nieTy = 'Jeśli to zgłoszenie nie pochodzi od Ciebie, zignoruj tę wiadomość albo odpowiedz na nią – usuniemy dane.';

    // akapity: [tekst do wersji tekstowej, HTML]
    $akapity = [
        ['Dzień dobry' . ($imie !== null ? ", {$imie}" : '') . ',', null],
        ['Twoje zgłoszenie na staż podologiczny w ' . BON_MARKA['miejsc'] . ' w Pabianicach dotarło do nas.', null],
        [$terminTekst, null],
        [$obietnica . ' Porozmawiamy o Twoim doświadczeniu, terminie i dofinansowaniu.', null],
    ];
    // drugi krok (16.12): link do nieobowiązkowych pytań o dofinansowanie, BEZ adresu odbiorcy w linku (przegląd #728, decyzja
    // Maszynisty 16.12): adres odbiorcy w adresie strony to znany sygnał phishingu dla filtrów poczty, a ten mail to jedyny ślad
    // zgłoszenia u kandydatki. Kandydatka wpisuje e-mail sama (autouzupełnianie). Strona nadal rozumie #email= (motion.ts) – np. link w SMS-ie.
    $email = trim((string)($d['email'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $dof = FORMULARZE_STRONA . FORMULARZE_DOF_STRONA;
        $wstepDof = 'Jeśli chcesz, odpowiedz na kilka pytań o dofinansowanie (około 2 minut, nieobowiązkowo) – sprawdzimy, czy możesz dostać bon z urzędu pracy albo KFS przez pracodawcę: ';
        $akapity[] = [rtrim($wstepDof) . "\n{$dof}", $e($wstepDof) . '<a href="' . $e($dof) . '" style="color:#17504B;text-decoration:underline">sprawdź dofinansowanie</a>.'];
    }
    $akapity[] = [$pytanie, null];
    if ($zgoda && $link !== null) {
        $wstep = 'W zgłoszeniu jest też zgoda na wiadomości o kolejnych terminach stażu i nowych szkoleniach. Jeśli nie chcesz ich dostawać, ';
        $akapity[] = [$wstep . "wypisz się tutaj:\n{$link}",
            $e($wstep) . '<a href="' . $e($link) . '" style="color:#17504B;text-decoration:underline">wypisz się tutaj</a>.'];
    } elseif ($zgoda) {
        $akapity[] = ['W zgłoszeniu jest też zgoda na wiadomości o kolejnych terminach stażu i nowych szkoleniach. Jeśli nie chcesz ich dostawać, odpowiedz na tę wiadomość.', null];
    }
    $html = '';
    foreach ($akapity as [$t, $h]) $html .= '<p style="' . BON_MAIL_AKAPIT . '">' . ($h ?? $e($t)) . '</p>';
    $html .= '<p style="margin:0 0 14px;font-size:14px;line-height:1.5;color:#3E6863">' . $e($nieTy) . '</p>';
    $tekst = implode("\n\n", array_column($akapity, 0)) . "\n\n" . $nieTy . "\n\nPozdrawiamy serdecznie\n" . BON_MARKA['mian'] . "\nwww.ewa-gabinet.pl\n";
    $temat = 'Twoje zgłoszenie na staż podologiczny';
    $odp = (string)($sl['email'] ?? '');
    return ['temat' => $temat, 'tekst' => $tekst, 'html' => bon_mail_szablon('Dziękujemy za zgłoszenie', $html), 'odpowiedz' => filter_var($odp, FILTER_VALIDATE_EMAIL) ? $odp : ''];
}

/** Cały staz.json (opcje, terminy + #579: obietnica, telefon, email). */
function formularze_staz_slownik_pelny(?string $plik = null): array {
    $plik ??= __DIR__ . '/staz.json';
    $j = is_file($plik) ? json_decode((string)file_get_contents($plik), true) : null;
    return is_array($j) ? $j : [];
}

/**
 * Najwyżej 1 potwierdzenie na adres i $maxDzien łącznie na dobę (czas polski) – rezerwuje; false = już było albo sufit. Adres jako HMAC z solą (bez jawnych adresów
 * w pliku). Bez pliku licznika – false (bezpieczniej nie wysłać potwierdzenia niż otworzyć bramkę do wysyłania na obce adresy).
 */
function formularze_potwierdzenie_ok(string $katalog, string $email, string $sol, ?int $teraz = null, int $maxDzien = 30): bool {
    $dzien = (new DateTimeImmutable('@' . ($teraz ?? time())))->setTimezone(new DateTimeZone('Europe/Warsaw'))->format('Y-m-d');
    $f = @fopen(rtrim($katalog, '/\\') . '/formularze-potwierdzenia.json', 'c+');
    if (!$f) return false;
    try {
        flock($f, LOCK_EX);
        $d = json_decode((string)stream_get_contents($f), true);
        $klucze = is_array($d) && ($d['dzien'] ?? '') === $dzien ? array_values((array)($d['klucze'] ?? [])) : [];
        $klucz = substr(hash_hmac('sha256', mb_strtolower(trim($email), 'UTF-8'), 'formularze-potwierdzenie|' . $sol), 0, 16);
        // przegląd PR #580: limit na adres omijają warianty adresu (a+1@…), więc także sufit potwierdzeń na dobę
        $ok = !in_array($klucz, $klucze, true) && count($klucze) < $maxDzien;
        if ($ok) $klucze[] = $klucz;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode(['dzien' => $dzien, 'klucze' => $klucze]));
        return $ok;
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

/**
 * Wypis (#579): token z linku sprawdzony z adresem zapisanym przy zgłoszeniu $id → zgoda_terminy = 0 we WSZYSTKICH zgłoszeniach
 * z tym adresem (+ data wycofania, gdy kolumna już jest – plan/staz-zgloszenia-579.sql). Ponowne kliknięcie = ok, 0 zmian.
 * → ['ok' => bool, 'zmieniono' => int, 'blad' => null | 'zły link' | 'brak kolumny daty'].
 */
function formularze_wypisz(PDO $pdo, string $id, string $token, string $sol, ?string $kiedy = null): array {
    if (!preg_match('/^\d{1,18}$/', $id) || !preg_match('/^[0-9a-f]{32}$/', $token)) return ['ok' => false, 'zmieniono' => 0, 'blad' => 'zły link'];
    $st = $pdo->prepare('SELECT email FROM zgloszenia_staz WHERE id = :id');
    $st->execute([':id' => $id]);
    $email = $st->fetchColumn();
    if (!is_string($email) || !hash_equals(formularze_wypis_token($id, $email, $sol), $token)) return ['ok' => false, 'zmieniono' => 0, 'blad' => 'zły link'];
    $kiedy ??= (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->format('Y-m-d H:i:s');
    $gdzie = ' WHERE LOWER(email) = LOWER(:e) AND zgoda_terminy = 1';
    $uwaga = null;
    try {
        $up = $pdo->prepare('UPDATE zgloszenia_staz SET zgoda_terminy = 0, zgoda_terminy_wycofana_at = :k' . $gdzie);
        $up->execute([':k' => $kiedy, ':e' => $email]);
    } catch (PDOException $e) {
        // baza sprzed migracji #579 (MySQL „Unknown column”, SQLite „no such column”) – wypis i tak działa, bez daty
        if (!preg_match('/unknown column|no such column/i', $e->getMessage())) throw $e;
        $up = $pdo->prepare('UPDATE zgloszenia_staz SET zgoda_terminy = 0' . $gdzie);
        $up->execute([':e' => $email]);
        $uwaga = 'brak kolumny daty';
    }
    return ['ok' => true, 'zmieniono' => $up->rowCount(), 'blad' => $uwaga];
}

/** Prosta strona HTML formularzy (błąd, wypis) – kolory jak w src/styles/tokens.css; $trescHtml gotowy (escapowany przez wołającego). */
function formularze_strona(string $tytul, string $trescHtml): string {
    $t = htmlspecialchars($tytul, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $t . ' – Gabinet Podologiczny EWA</title><style>'
        . 'body{margin:0;background:#EAF2EE;color:#17504B;font:18px/1.6 Lato,system-ui,sans-serif}'
        . 'main{max-width:640px;margin:48px auto;padding:32px 24px;background:#fff;border-radius:24px}'
        . 'h1{font-weight:300;font-size:30px;line-height:1.2;margin:0 0 16px}'
        . '.przycisk{display:inline-flex;align-items:center;min-height:52px;padding:0 28px;border:0;border-radius:999px;background:#236E66;color:#fff;font:700 18px Lato,system-ui,sans-serif;text-decoration:none;cursor:pointer}'
        . 'a{color:inherit}</style></head><body><main><h1>' . $t . '</h1>' . $trescHtml . '</main></body></html>';
}

/** Dziennik zdarzeń bonów (log.php): wynik wysyłki bez danych osobowych i bez adresów odbiorców. */
function formularze_zapisz_wynik(array $kb, string $formularz, string $zapis, array $wynik, string $etap = 'wysylka'): void {
    bon_zdarzenie($kb, 'formularz-wysylka', ['formularz' => $formularz, 'etap' => $etap, 'zapis' => $zapis,
        'odbiorcow' => count((array)($wynik['wyniki'] ?? [])), 'wyslano' => (bool)($wynik['wyslano'] ?? false), 'wyniki' => (array)($wynik['wyniki'] ?? [])]);
}

// --- Drugi krok po zgłoszeniu na staż: pytania o dofinansowanie (decyzja koordynatora 16.12.2026; woła je api/staz-dofinansowanie.php) ---
// Formularz nieobowiązkowy, same wybory + adres e-mail (po nim gabinet łączy odpowiedzi ze zgłoszeniem). Bez potwierdzenia do kandydatki,
// bez werdyktu i kwot. Mail do gabinetu kończy blok YAML dla silnika dofinansowań (repo sesji dofinansowań: pytania.yaml, uslugi.yaml)
// – bez danych osobowych (bez e-maila), wartości dokładnie jak w pytania.yaml, pytania pominięte bez klucza.

// id usługi z dofinansowania/uslugi.yaml – silnik przy nieznanym id po cichu przyjmuje „brak usługi” i nie liczy kwoty.
// NOWY TERMIN STAŻU (src/data/staz.ts → termin.wartosc) = zmienić tu RAZEM z wpisem w uslugi.yaml (test PHP pilnuje końcówki RRRR-MM).
const FORMULARZE_DOF_USLUGA = 'staz-podologiczny-ewa-2027-02';
// pole → dozwolone wartości (pytania.yaml, wersja 1), w kolejności pytania.yaml (= kolejność bloku YAML); etykiety: src/data/staz-dofinansowanie.ts
const FORMULARZE_DOF_POLA = [
    'zwiazek_z_lodzkim' => ['tak', 'nie'],
    'powiat' => ['pabianicki', 'lodz', 'lodzki_wschodni', 'zgierski', 'laski', 'zdunskowolski', 'inny_lodzkie', 'poza_lodzkim'],
    'wiek' => ['ponizej_18', '18_49', '50_plus'],
    'urzad_pracy' => ['bezrobotny', 'poszukujacy', 'nie'],
    'zatrudnienie' => ['umowa_o_prace', 'inna_umowa', 'nie'],
    'wielkosc_pracodawcy' => ['mikro', 'wieksza', 'nie_wiem'],
    'pracodawca_zlozy_wniosek' => ['tak', 'nie', 'nie_wiem'],
    'dzialalnosc' => ['tak_ponad_6_mies', 'tak_krocej', 'nie'],
    'wsparcie_3_lata' => ['tak', 'nie', 'nie_wiem'],
    'plan_pracy' => ['tak', 'nie', 'nie_wiem'],
];
// `obowiazkowe: true` w pytania.yaml (bez `usluga`, której na stronie nie ma)
// bez `powiazanie_z_realizatorem` (Bartek 16.12: pytanie usunięte z formularza – fakt zna gabinet, linia do uzupełnienia w bloku YAML)
const FORMULARZE_DOF_OBOWIAZKOWE = ['zwiazek_z_lodzkim', 'wiek', 'urzad_pracy', 'zatrudnienie', 'dzialalnosc'];
// fakty, które zna gabinet, nie kandydatka (sesja dofinansowań 16.12): na końcu bloku YAML jako komentarze – silnik je pomija,
// Bartek wpisuje tak/nie i zdejmuje „# ” przed wklejeniem bloku sesji dofinansowań
const FORMULARZE_DOF_OD_GABINETU = [
    '# powiazanie_z_realizatorem: ?   # uzupełnia gabinet: praca u Ewy, rodzina, udziały (tak/nie)',
    '# praca_u_ewy_po_stazu: ?   # uzupełnia gabinet (tak/nie)',
];
// `pokaz_gdy` z pytania.yaml: odpowiedź liczy się tylko, gdy pole-warunek ma jedną z wartości (bez JS widać wszystkie pytania,
// a z JS można odpowiedzieć i potem zmienić zdanie) – inaczej pole jest puste i nie trafia do bloku YAML
const FORMULARZE_DOF_WARUNKI = [
    'wielkosc_pracodawcy' => ['zatrudnienie', ['umowa_o_prace', 'inna_umowa']],
    'pracodawca_zlozy_wniosek' => ['zatrudnienie', ['umowa_o_prace', 'inna_umowa']],
    'wsparcie_3_lata' => ['urzad_pracy', ['bezrobotny', 'poszukujacy']],
    'plan_pracy' => ['urzad_pracy', ['bezrobotny', 'poszukujacy']],
];
const FORMULARZE_DOF_STRONA = '/szkolenia-pabianice/staz-dofinansowanie';

/** Odpowiedzi z POST: pole → wartość z listy albo '' (spoza listy, brak, warunek `pokaz_gdy` niespełniony). Kolejność jak FORMULARZE_DOF_POLA. */
function formularze_dofinansowanie_odpowiedzi(array $post): array {
    $o = [];
    foreach (FORMULARZE_DOF_POLA as $pole => $dozwolone) {
        $v = $post[$pole] ?? '';
        $o[$pole] = is_string($v) && in_array($v, $dozwolone, true) ? $v : '';
    }
    foreach (FORMULARZE_DOF_WARUNKI as $pole => [$warunek, $wartosci]) {
        if (!in_array($o[$warunek], $wartosci, true)) $o[$pole] = '';
    }
    return $o;
}

/** Brakujące odpowiedzi obowiązkowe → [pole => komunikat] (te same teksty co motion.ts). */
function formularze_dofinansowanie_bledy(array $odpowiedzi): array {
    $b = [];
    foreach (FORMULARZE_DOF_OBOWIAZKOWE as $pole) if (($odpowiedzi[$pole] ?? '') === '') $b[$pole] = 'Zaznacz jedną odpowiedź.';
    return $b;
}

/** Blok YAML dla silnika dofinansowań: `usluga` + odpowiedzi `pole: wartosc` (bez cudzysłowów, jak w pytania.yaml); puste pomija; na końcu
 *  komentarze do uzupełnienia przez gabinet (FORMULARZE_DOF_OD_GABINETU). Bez e-maila. */
function formularze_dofinansowanie_yaml(array $odpowiedzi): string {
    $linie = ['usluga: ' . FORMULARZE_DOF_USLUGA];
    foreach (array_keys(FORMULARZE_DOF_POLA) as $pole) {
        $v = (string)($odpowiedzi[$pole] ?? '');
        if ($v !== '' && in_array($v, FORMULARZE_DOF_POLA[$pole], true)) $linie[] = $pole . ': ' . $v;
    }
    return implode("\n", [...$linie, ...FORMULARZE_DOF_OD_GABINETU]) . "\n";
}

/** Słownik z buildu (lib/staz.json → klucz `dofinansowanie` ← src/data/staz-dofinansowanie.ts): pole → ['pytanie', 'opcje' => [wartość → tekst]]. */
function formularze_dofinansowanie_slownik(?string $plik = null): array {
    return (array)(formularze_staz_slownik_pelny($plik)['dofinansowanie'] ?? []);
}

/**
 * Treść maila do gabinetu: temat stały, pola „pytanie – odpowiedź jak na stronie” (pierwsze: e-mail ze zgłoszenia), przycisk „Odpisz”,
 * drobny druk techniczny (data, zapis) i na końcu blok dla silnika. HTML: blok w „dalej” (szablon powiadomień gabinetu);
 * tekst: blok na samym końcu wiadomości. $d = ['email' => …] + odpowiedzi; $zapis: baza | csv | brak; $nr = id wiersza.
 */
function formularze_dofinansowanie_tresc(array $d, string $zapis, bool $bezBazy, ?array $slownik = null, ?string $nr = null, ?string $kiedy = null): array {
    $sl = $slownik ?? formularze_dofinansowanie_slownik();
    $email = formularze_bez_klamer(trim((string)($d['email'] ?? '')));
    $pola = [['E-mail ze zgłoszenia', $email]];
    foreach (array_keys(FORMULARZE_DOF_POLA) as $pole) {
        $v = (string)($d[$pole] ?? '');
        if ($v === '') continue;
        $pola[] = [(string)($sl[$pole]['pytanie'] ?? $pole), (string)($sl[$pole]['opcje'][$v] ?? $v)];
    }
    $zapisTekst = match (true) {
        $zapis === 'baza' => 'baza' . ($nr !== null && $nr !== '' ? ', nr ' . $nr : ''),
        $zapis === 'csv' && $bezBazy => 'zapis CSV (baza niepodłączona)',
        $zapis === 'csv' => 'zapis awaryjny CSV (baza nie odpowiedziała)',
        default => 'brak zapisu – odpowiedzi są tylko w tym mailu',
    };
    $yaml = formularze_dofinansowanie_yaml($d);
    $naglowekYaml = 'Dla silnika dofinansowań (bez danych osobowych):';
    $dane = [
        'co' => 'Odpowiedzi o dofinansowanie stażu (drugi krok po zgłoszeniu). Połącz je ze zgłoszeniem po adresie e-mail.',
        'pola' => $pola,
        'dalej' => $naglowekYaml . "\n" . rtrim($yaml),
        'przycisk' => filter_var($email, FILTER_VALIDATE_EMAIL) ? ['Odpisz', 'mailto:' . $email] : null,
        'drobny' => [['Wysłano', $kiedy ?? (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->format('Y-m-d H:i')], ['Zapis', $zapisTekst]],
    ];
    $dane['preheader'] = $dane['co'];
    $bezBloku = ['dalej' => ''] + $dane;
    $tekst = function_exists('bon_powiadom_tekst') ? bon_powiadom_tekst($bezBloku)
        : $dane['co'] . "\n\n" . implode("\n", array_map(static fn($p) => $p[0] . ': ' . $p[1], $pola)) . "\n\n"
          . implode("\n", array_map(static fn($p) => $p[0] . ': ' . $p[1], $dane['drobny'])) . "\n";
    $tekst .= "\n" . $naglowekYaml . "\n" . $yaml;
    return ['temat' => 'Staż: odpowiedzi o dofinansowanie', 'tekst' => $tekst, 'dane' => $dane];
}
