<?php
// Testy karty #262 (Backend 2, 2026-11-28): środowisko testowe panelu. Wybór konfigu po katalogu strony (astro-www → konfig/,
// *-test → konfig-test/ z wymaganym srodowisko = test), wyłączniki wymuszone w kodzie i blokada każdego wyjścia na zewnątrz
// (Easytools, Mailjet, SMTP, mail()) przed zaczepami testów. Woła je bon_testy() w lib/testy.php (lokalnie i w test-ovh.php).
// Konfigi testowe w katalogu tymczasowym systemu; prawdziwego konfigu i bazy nie dotyka.

declare(strict_types=1);
require_once __DIR__ . '/easytools.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/diagnostyka.php';

function bon_testy_srodowisko(array $k, PDO $pdo): array {
    $wyniki = [];
    $t = static function (string $nazwa, bool $ok, string $szczegol = '') use (&$wyniki) { $wyniki[] = [$nazwa, $ok, $szczegol]; };
    $blad = static function (callable $f): ?string {
        try { $f(); return null; } catch (Throwable $e) { return $e->getMessage(); }
    };

    // --- katalog strony → środowisko i ścieżka konfigu ---
    $t('#262 katalog: astro-www, gittest, nowa-strona, astro-testy → produkcja; astro-test, astro-test/, C:\\x\\astro-test → test',
        bon_srodowisko_katalogu('/homez.1/ewagab/astro-www') === 'produkcja' && bon_srodowisko_katalogu('/h/gittest') === 'produkcja'
        && bon_srodowisko_katalogu('/h/nowa-strona') === 'produkcja' && bon_srodowisko_katalogu('/h/astro-testy') === 'produkcja'
        && bon_srodowisko_katalogu('/h/astro-test') === 'test' && bon_srodowisko_katalogu('/h/astro-test/') === 'test'
        && bon_srodowisko_katalogu('C:\\x\\astro-test') === 'test' && bon_srodowisko_katalogu('/h/Astro-TEST') === 'test');
    $t('#262 ścieżka: astro-www → konfig/bony.php, astro-test → konfig-test/bony.php (wymaga trybu test), BONY_KONFIG wygrywa',
        bon_konfig_sciezka(null, '/h/astro-www') === ['/h/konfig/bony.php', false]
        && bon_konfig_sciezka(null, '/h/astro-test') === ['/h/konfig-test/bony.php', true]
        && bon_konfig_sciezka('/tmp/k.php', '/h/astro-test') === ['/tmp/k.php', false]
        && bon_konfig_sciezka('', '/h/astro-www') === ['/h/konfig/bony.php', false]);

    // --- wczytanie konfigu ---
    $kat = sys_get_temp_dir() . '/bony-srodowisko-' . bin2hex(random_bytes(4));
    mkdir($kat, 0700, true);
    try {
        $zapisz = static function (string $nazwa, array $tresc) use ($kat): string {
            $p = "$kat/$nazwa.php";
            file_put_contents($p, '<?php return ' . var_export($tresc, true) . ';');
            return $p;
        };
        $baza = ['db_dsn' => 'sqlite::memory:', 'mail_powiadomienie' => ['admin@example.com']];
        $bazaTest = ['db_dsn' => 'mysql:host=x.mysql.db;port=3306;dbname=ewabonytest;charset=utf8mb4'] + $baza;
        $wklejone = $bazaTest + [
            'srodowisko' => 'test', 'mail_tryb' => 'mail', 'mail_zapas' => true, 'sync_tryb' => 'bon', 'webhook_tryb' => 'dzwonek',
            'straznik' => true, 'easytools_odbieraj_dostep' => true, 'tabele_przedrostek' => '', 'test_token' => str_repeat('t', 32),
            'easytools_api_key' => 'klucz-prod', 'mailjet_api_key' => 'mj', 'mailjet_api_secret' => 'mjs', 'mail_smtp_haslo' => 'haslo',
            'mail_zapas_test_do' => '2099-01-01 00:00:00',
        ];
        $bez = $zapisz('bez-srodowiska', $baza);
        $e = $blad(static fn() => bon_konfig_wczytaj($bez, true));
        $t('#262 katalog *-test z konfigiem bez srodowisko = test (np. kopia produkcji) → błąd, nie praca jak produkcja',
            $e !== null && str_contains($e, 'srodowisko'), (string)$e);
        $e = $blad(static fn() => bon_konfig_wczytaj("$kat/nie-ma.php", true));
        $t('#262 katalog *-test bez pliku konfig-test/bony.php → błąd (bez cofania się do konfig/bony.php)',
            $e !== null && str_contains($e, 'konfig-test'), (string)$e);
        $e = $blad(static fn() => bon_konfig_wczytaj($zapisz('baza-prod', ['srodowisko' => 'test', 'db_dsn' => 'mysql:host=x;dbname=ewagabbony;charset=utf8mb4'] + $baza), true));
        $t('#262 test: baza bez „test” w nazwie (kopia konfigu produkcji z dopisanym srodowisko = test) → błąd',
            $e !== null && str_contains($e, 'test'), (string)$e);
        $t('#262 nazwa bazy z DSN: MySQL dbname, SQLite plik, brak = pusty',
            bon_baza_nazwa('mysql:host=a;port=3306;dbname=ewaTest1;charset=utf8mb4') === 'ewaTest1' && bon_baza_nazwa('sqlite:/x/test.sqlite') === 'test.sqlite'
            && bon_baza_nazwa('mysql:host=a') === '' && bon_baza_nazwa('mysql:host=a;DBNAME=ewatest;dbname=ewaprod') === 'ewaprod'
        && bon_baza_nazwa('mysql:host=a;xdbname=test;dbname=ewaprod') === 'ewaprod' && bon_baza_nazwa('pgsql:dbname=test') === ''
        && bon_baza_nazwa('mysql:dbname=bonytest') === 'bonytest');
    $t('#262 nazwa bazy jak PDO (runda 3): spacja/tab przed kluczem, dbname na początku, unix_socket, sqlite::memory:',
        bon_baza_nazwa("mysql:host=a; dbname=ewaprod") === 'ewaprod' && bon_baza_nazwa("mysql:host=a;\tdbname=ewaprod") === 'ewaprod'
        && bon_baza_nazwa('mysql:dbname=a;host=x') === 'a' && bon_baza_nazwa('mysql:unix_socket=/tmp/m.sock;dbname=bonytest') === 'bonytest'
        && bon_baza_nazwa('sqlite::memory:') === ':memory:');
    $e = $blad(static fn() => bon_baza_nazwa('mysql:host=a;dbname=bonytest; dbname=ewaprod'));
    $t('#262 „dbname=bonytest; dbname=ewaprod” (spacja, PDO weźmie ewaprod) → błąd duplikatu, nie przepuszczenie', $e !== null && str_contains($e, 'więcej niż raz'), (string)$e);
    $e = $blad(static fn() => bon_baza_nazwa('mysql:host=a;;dbname=bonytest'));
    $t('#262 „;;” w DSN → komunikat o średniku w wartości (nie „podane więcej niż raz”)', $e !== null && str_contains($e, 'średnik'), (string)$e);
    $kD = bon_diagnostyka(['db_dsn' => 'mysql:host=a;dbname=x;dbname=y', 'srodowisko' => 'produkcja'] + $k, 1, 1, 1, 1, $pdo);
    $t('#262 log.php: zły DSN → baza_skrot „? (…)”, bez wyjątku (monitoring i strażnik dalej działają)',
        str_starts_with((string)($kD['konfig']['baza_skrot'] ?? ''), '? ('), (string)($kD['konfig']['baza_skrot'] ?? ''));
    $e = $blad(static fn() => bon_baza_nazwa('mysql:host=a;dbname=bonytest;dbname=ewaprod'));
    $t('#262 db_dsn z dwoma dbname → błąd (bez zgadywania, którą bazę wybierze PDO)', $e !== null && str_contains($e, 'dbname'), (string)$e);
    $e = $blad(static fn() => bon_konfig_wczytaj($zapisz('dbname-myl', ['srodowisko' => 'test', 'db_dsn' => 'mysql:host=x;Dbname=test;dbname=ewagabbony'] + $baza), true));
    $t('#262 test: „Dbname=test;dbname=ewagabbony” (PDO bierze dbname) → błąd, nazwa bez „test”', $e !== null, (string)$e);
        $e = $blad(static fn() => bon_konfig_wczytaj($zapisz('zla-wartosc', $baza + ['srodowisko' => 'testowe']), false));
        $t('#262 srodowisko = „testowe” (literówka) → błąd', $e !== null && str_contains($e, 'srodowisko'), (string)$e);

        $przypiety = $zapisz('przypiety', $baza + ['tylko_katalog' => 'astro-www']);
        $e = $blad(static fn() => bon_konfig_wczytaj($przypiety, false, '/h/astro-tset'));
        $t('#262 tylko_katalog = astro-www: wczytanie z innego katalogu (np. literówka „astro-tset”) → błąd; z astro-www i z BONY_KONFIG (null) działa',
            $e !== null && str_contains($e, 'tylko_katalog')
            && bon_konfig_wczytaj($przypiety, false, '/h/astro-www/')['srodowisko'] === 'produkcja'
            && bon_konfig_wczytaj($przypiety, false, null)['srodowisko'] === 'produkcja', (string)$e);
        // produkcja (astro-www) bez zmian: ścieżka konfig/bony.php, każda wartość z pliku i z lib/ustawienia.php jak przed #262
        $plikProd = $zapisz('produkcja', $baza + ['sync_tryb' => 'raport', 'easytools_api_key' => 'klucz-prod', 'mail_tryb' => 'mail']);
        $kpp = bon_konfig_wczytaj($plikProd, bon_konfig_sciezka(null, '/h/astro-www')[1], '/h/astro-www');
        $repoU = bon_ustawienia_repo();
        $rozne = [];
        foreach (require $plikProd as $kl => $w) if (($kpp[$kl] ?? null) !== $w) $rozne[] = $kl;
        foreach ($repoU as $kl => $w) if (!array_key_exists($kl, $baza + ['sync_tryb' => 1, 'easytools_api_key' => 1, 'mail_tryb' => 1]) && ($kpp[$kl] ?? null) !== $w) $rozne[] = "repo:$kl";
        $t('#262 produkcja astro-www: konfig/bony.php, wartości z pliku (klucz Easytools, mail_tryb, sync_tryb) i z repo bez zmian, bez wymuszeń',
            bon_konfig_sciezka(null, '/h/astro-www')[0] === '/h/konfig/bony.php' && !$rozne && $kpp['srodowisko'] === 'produkcja'
            && $kpp['tabele_przedrostek'] === '' && bon_et_klucz_ok($kpp) && $kpp['_katalog'] === $kat, implode(',', $rozne));
        $kp = bon_konfig_wczytaj($bez, false);
        $repo = bon_ustawienia_repo();
        $t('#262 produkcja: srodowisko = produkcja, ustawienia z repo bez zmian (sync_tryb, webhook_tryb, przedrostek pusty)',
            $kp['srodowisko'] === 'produkcja' && $kp['sync_tryb'] === ($repo['sync_tryb'] ?? 'raport')
            && $kp['webhook_tryb'] === ($repo['webhook_tryb'] ?? 'log') && $kp['tabele_przedrostek'] === '' && !bon_srodowisko_testowe($kp));

        $kt = bon_konfig_wczytaj($zapisz('wklejone', $wklejone), true);
        $zle = [];
        foreach (BON_TEST_WYMUSZONE as $kl => $w) if (!array_key_exists($kl, $kt) || $kt[$kl] !== $w) $zle[] = $kl;
        $t('#262 test: wszystkie wyłączniki wymuszone mimo wklejonych kluczy i włączonych trybów (maile do pliku, bez sync, dzwonka, strażnika, zwrotu dostępu, test_*)',
            !$zle && bon_srodowisko_testowe($kt), implode(',', $zle));
        $t('#262 test: klucze Easytools, Mailjeta i SMTP puste; bon_et_klucz_ok = false; zapas SMTP wyłączony',
            !bon_et_klucz_ok($kt) && $kt['mailjet_api_key'] === '' && $kt['mail_smtp_haslo'] === '' && !bon_zapas_wlaczony($kt));
        $t('#262 test: tabele z przedrostkiem test_, pliki stanu w katalogu konfigu testowego',
            bon_tabela($kt, 'vouchers') === 'test_vouchers' && $kt['_katalog'] === $kat);
        $rap = [];
        $e = $blad(static function () use ($kt, $pdo, &$rap) { [$rap] = bon_synchronizuj($kt, $pdo, 'test'); });
        $t('#262 test: synchronizacja z Easytools pominięta', $e === null && ($rap['pominieto'] ?? '') === 'sync_tryb = wylaczony',
            $e ?? json_encode($rap, JSON_UNESCAPED_UNICODE));

        // --- blokada wyjścia na zewnątrz: przed zaczepami testów, nawet gdy ktoś przestawi tryb w tablicy ---
        $wolano = false;
        $zaczepa = static function () use (&$wolano) { $wolano = true; return [200, []]; };
        $e = $blad(static fn() => bon_et_api($kt + ['easytools_http' => $zaczepa], 'GET', '/orders'));
        $t('#262 test: API Easytools zablokowane przed zaczepą easytools_http (sync, zwroty POST, odebranie dostępu DELETE, strażnik)',
            $e !== null && str_contains($e, 'środowisko testowe') && !$wolano, (string)$e);
        $e = $blad(static fn() => bon_et_api(array_replace($kt, ['easytools_http' => $zaczepa]), 'POST', '/transactions/x/refunds', [], ['amount' => 1]));
        $t('#262 test: zwrot (POST) też zablokowany', $e !== null && !$wolano, (string)$e);

        $kMail = array_replace($kt, ['mail_tryb' => 'mail']); // gdyby wymuszenie trybu „plik” kiedyś zniknęło
        $wyslano = false;
        $e = $blad(static function () use ($kMail, &$wyslano) {
            bon_powiadom($kMail + ['_test_mail' => static function () use (&$wyslano) { $wyslano = true; return true; }], 'Test', 'treść');
        });
        $t('#262 test: mail() powiadomień zablokowany przed zaczepą _test_mail', $e !== null && !$wyslano, (string)$e);
        $e1 = $blad(static fn() => bon_mailjet_proba($kMail, 'kupujacy@example.com', 'T', 't', '<p>t</p>', []));
        $e2 = $blad(static fn() => bon_mailjet_status_proba($kMail, 123));
        $e3 = $blad(static fn() => bon_mailjet_nadawca($kMail));
        $e4 = $blad(static fn() => bon_mailjet_sonda($kMail));
        $e5 = $blad(static fn() => bon_smtp_wyslij($kMail, ['od' => 'bony@ewa-gabinet.pl', 'do' => 'x@example.com', 'temat' => 'T', 'zalaczniki' => []]));
        $t('#262 test: Mailjet (wysyłka, status, nadawca, sonda) i SMTP OVH zablokowane bez łączenia',
            $e1 !== null && $e2 !== null && $e3 !== null && $e4 !== null && $e5 !== null
            && str_contains($e1 . $e2 . $e3 . $e4 . $e5, 'środowisko testowe'), implode(' | ', array_map('strval', [$e1, $e2, $e3, $e4, $e5])));

        // tryb „plik” w środowisku testowym działa: treść powiadomienia do podglądu w konfig-test/, nic nie wychodzi
        $okP = bon_powiadom($kt, 'Test środowiska', 'treść testowa');
        $t('#262 test: powiadomienie zapisane do pliku w katalogu konfigu testowego',
            $okP && str_contains((string)@file_get_contents("$kat/bony-powiadomienia.txt"), 'Test środowiska'));
        $t('#262 produkcja: blokada nie działa poza środowiskiem testowym', $blad(static fn() => bon_siec_zablokuj($kp, 'x')) === null);

    } finally {
        // sprzątanie także po wyjątku w środku testów (przegląd #397)
        foreach (glob("$kat/*") ?: [] as $p) @unlink($p);
        @rmdir($kat);
    }
    return $wyniki;
}
