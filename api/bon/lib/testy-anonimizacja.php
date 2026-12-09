<?php
// Testy #264 (Backend 2, 2026-12-08): anonimizacja danych kupującego rok po wygaśnięciu albo pełnym wykorzystaniu bonu
// (lib/anonimizacja.php). Woła je bon_testy() w lib/testy.php – SQLite (npm run test:bony) i OVH (test-ovh.php, tabele test_*).
// Sprawdzamy tylko własne bony (po id): w tabelach testowych leżą też bony innych testów.

declare(strict_types=1);
require_once __DIR__ . '/anonimizacja.php';
require_once __DIR__ . '/raport.php';

function bon_testy_anonimizacja(array $k, PDO $pdo): array {
    $wyniki = [];
    $t = static function (string $nazwa, bool $ok, string $szczegol = '') use (&$wyniki) { $wyniki[] = [$nazwa, $ok, $szczegol]; };
    $tabB = bon_tabela($k, 'vouchers');
    $tabR = bon_tabela($k, 'redemptions');
    $tabH = bon_tabela($k, 'voucher_admin_log');
    $teraz = bon_teraz();
    $rokTemu = $teraz->modify('-1 year');
    $nowy = static function (string $email) use ($k, $pdo): array {
        $p = bon_test_payload(['price_custom_id' => 'bon-200', 'amount_paid' => 200, 'customer_email' => $email,
            'customer_name' => 'Anna Anonimowa', 'custom_fields' => ['bon-dla' => 'Mama', 'bon-od' => 'Ania']]);
        bon_test_webhook($k, $pdo, $p);
        return bon_test_bony($k, $pdo, $p['order_id'])[0] ?? [];
    };
    $ustaw = static function (int $id, array $pola) use ($pdo, $tabB): void {
        $sety = implode(', ', array_map(static fn($p) => "$p = ?", array_keys($pola)));
        $pdo->prepare("UPDATE $tabB SET $sety WHERE id = ?")->execute([...array_values($pola), $id]);
    };
    $wiersz = static function (int $id) use ($pdo, $tabB): array {
        $st = $pdo->prepare("SELECT * FROM $tabB WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch() ?: [];
    };
    $historia = static function (int $id) use ($pdo, $tabH): array {
        $st = $pdo->prepare("SELECT akcja, szczegoly FROM $tabH WHERE voucher_id = ? ORDER BY id");
        $st->execute([$id]);
        return $st->fetchAll();
    };
    $los = static fn(string $p) => $p . '-' . random_int(100000, 999999) . '@example.com';

    // A: wygasł rok i dzień temu (do zmiany); historia z adresami e-mail
    $a = $nowy($emailA = $los('anon-a'));
    $ustaw((int)$a['id'], ['expires_at' => $rokTemu->modify('-1 day')->format('Y-m-d'), 'buyer_nip' => '1234567890']);
    bon_historia($k, $pdo, (int)$a['id'], 'adres', "adres: $emailA → nowy.adres@example.com", 'bartek');
    bon_historia($k, $pdo, (int)$a['id'], 'mail-ponownie', 'bon wysłany ponownie na adres nowy.adres@example.com', 'bartek');
    bon_historia($k, $pdo, (int)$a['id'], 'waznosc', 'ważność 2025-01-01 → 2025-02-01', 'bartek');
    // B: ważność skończyła się dokładnie rok temu (ostatni dzień ważności = dziś − 1 rok) – jeszcze nie
    $b = $nowy($los('anon-b'));
    $ustaw((int)$b['id'], ['expires_at' => $rokTemu->format('Y-m-d')]);
    // C: wykorzystany rok i godzinę temu, ważny jeszcze długo (przedłużony) – do zmiany
    $c = $nowy($los('anon-c'));
    $ustaw((int)$c['id'], ['status' => 'used', 'balance_pln' => '0.00', 'used_at' => $rokTemu->modify('-1 hour')->format('Y-m-d H:i:s'),
        'expires_at' => $teraz->modify('+1 month')->format('Y-m-d')]);
    // D: wykorzystany 11 miesięcy temu – jeszcze nie
    $d = $nowy($los('anon-d'));
    $ustaw((int)$d['id'], ['status' => 'used', 'balance_pln' => '0.00', 'used_at' => $teraz->modify('-11 months')->format('Y-m-d H:i:s')]);
    // E: wygasł dawno, ale ma otwarty zwrot – pominięty
    $e = $nowy($los('anon-e'));
    $ustaw((int)$e['id'], ['expires_at' => $rokTemu->modify('-30 days')->format('Y-m-d'), 'status' => 'withdrawn']);
    $pdo->prepare('INSERT INTO ' . bon_tabela($k, 'voucher_withdrawals') . " (voucher_id, zlozono_at, potwierdzono_at, kanal, kto, saldo_pln, kwota_pln, zwrot_stan)
                   VALUES (?, ?, ?, 'mail', 'bartek', '200.00', '200.00', 'nieudany')")->execute([$e['id'], $rokTemu->format('Y-m-d H:i:s'), $rokTemu->format('Y-m-d H:i:s')]);
    // F: wykorzystany bez used_at (stary wiersz) – data z ostatniej realizacji sprzed ponad roku
    $f = $nowy($los('anon-f'));
    $kiedyF = $rokTemu->modify('-2 days')->format('Y-m-d H:i:s');
    $ustaw((int)$f['id'], ['status' => 'used', 'balance_pln' => '0.00', 'used_at' => null]);
    $pdo->prepare("INSERT INTO $tabR (voucher_id, amount_pln, doplata_pln, typ, pozycje, notatka, redeemed_at, redeemed_by, client_token)
                   VALUES (?, '200.00', '0.00', 'reczna', '[]', NULL, ?, 'test-anonimizacja', ?)")->execute([$f['id'], $kiedyF, bin2hex(random_bytes(12))]);
    // G: ważny, zwykły – nigdy
    $g = $nowy($los('anon-g'));
    $moje = array_map(static fn($x) => (int)$x['id'], [$a, $b, $c, $d, $e, $f, $g]);
    $t('anonimizacja: bony testowe powstały', count(array_filter($moje)) === 7);

    // przegląd Maszynisty 8.12: zwroty „oczekuje” i „zlecony”, granica used_at, wstrzymany bon, koszyki (całe zamówienie naraz)
    $wygaslyDawno = $rokTemu->modify('-30 days')->format('Y-m-d');
    $zwrot = static function (int $id, string $stan) use ($pdo, $k, $rokTemu): void {
        $pdo->prepare('INSERT INTO ' . bon_tabela($k, 'voucher_withdrawals') . " (voucher_id, zlozono_at, potwierdzono_at, kanal, kto, saldo_pln, kwota_pln, zwrot_stan)
                       VALUES (?, ?, ?, 'mail', 'bartek', '200.00', '200.00', ?)")->execute([$id, $rokTemu->format('Y-m-d H:i:s'), $rokTemu->format('Y-m-d H:i:s'), $stan]);
    };
    $doKoszyka = static function (array $pierwszy, array $drugi) use ($ustaw): void {
        $ustaw((int)$drugi['id'], ['easytools_order_id' => $pierwszy['easytools_order_id'], 'nr_w_zamowieniu' => 2]);
    };
    $e2 = $nowy($los('anon-e2'));
    $ustaw((int)$e2['id'], ['expires_at' => $wygaslyDawno, 'status' => 'withdrawn']);
    $zwrot((int)$e2['id'], 'oczekuje');
    $e3 = $nowy($los('anon-e3'));
    $ustaw((int)$e3['id'], ['expires_at' => $wygaslyDawno, 'status' => 'withdrawn']);
    $zwrot((int)$e3['id'], 'zlecony');
    // C2: wykorzystany dokładnie rok temu – już tak; D2: rok temu minus sekunda – jeszcze nie
    $c2 = $nowy($los('anon-c2'));
    $ustaw((int)$c2['id'], ['status' => 'used', 'balance_pln' => '0.00', 'used_at' => $rokTemu->format('Y-m-d H:i:s')]);
    $d2 = $nowy($los('anon-d2'));
    $ustaw((int)$d2['id'], ['status' => 'used', 'balance_pln' => '0.00', 'used_at' => $rokTemu->modify('+1 second')->format('Y-m-d H:i:s')]);
    // koszyk K (200 na 6 mies. + 500 na 12 mies., dzień 18 mies. + 1): 200 wygasł ponad rok temu, 500 dopiero pół roku temu → całe czeka
    $k1 = $nowy($los('anon-k'));
    $k2 = $nowy($los('anon-k'));
    $doKoszyka($k1, $k2);
    $ustaw((int)$k1['id'], ['expires_at' => $rokTemu->modify('-1 day')->format('Y-m-d')]);
    $ustaw((int)$k2['id'], ['expires_at' => $teraz->modify('-6 months')->format('Y-m-d'), 'initial_pln' => '500.00', 'balance_pln' => '500.00']);
    // koszyk L: oba bony ponad rok po terminie → oba
    $l1 = $nowy($los('anon-l'));
    $l2 = $nowy($los('anon-l'));
    $doKoszyka($l1, $l2);
    $ustaw((int)$l1['id'], ['expires_at' => $wygaslyDawno]);
    $ustaw((int)$l2['id'], ['expires_at' => $rokTemu->modify('-2 days')->format('Y-m-d')]);
    // H: wstrzymany (nigdy niezatwierdzony), dawno po terminie – czeka (późniejsze „zatwierdź” wysłałoby mail)
    $hw = $nowy($los('anon-hw'));
    $ustaw((int)$hw['id'], ['expires_at' => $wygaslyDawno, 'status' => 'held']);
    $inne = array_map(static fn($x) => (int)$x['id'], [$e2, $e3, $c2, $d2, $k1, $k2, $l1, $l2, $hw]);
    $idyInne = static fn(array $lista) => array_values(array_intersect(array_map(static fn($w) => $w['id'], $lista), $inne));
    $przedInne = array_combine($inne, array_map($wiersz, $inne));

    $idy = static fn(array $lista) => array_values(array_intersect(array_map(static fn($w) => $w['id'], $lista), $moje));
    $przed = array_map($wiersz, $moje);
    $histPrzed = $historia((int)$a['id']);
    $odR = $rokTemu->modify('-1 month')->format('Y-m-d');
    $doR = $teraz->format('Y-m-d');
    $raportPrzed = [bon_raport_zrealizowano($k, $pdo, $odR, $doR), bon_raport_saldo($k, $pdo, $doR, $teraz),
        array_map(static fn($w) => [$w['id'], $w['kod'], $w['zdjeto']], bon_raport_lista($k, $pdo, $odR, $doR)['lista'])];

    // przebieg na sucho (domyślny): lista bez zmian w bazie
    $sucho = bon_anonimizacja($k, $pdo, teraz: $teraz);
    $t('anonimizacja na sucho: do zmiany A (wygasł), C (wykorzystany), F (realizacja sprzed roku); bez B, D, G',
        $idy($sucho['do_zmiany']) === [(int)$a['id'], (int)$c['id'], (int)$f['id']] && $sucho['na_sucho'] === true && $sucho['zmieniono'] === 0,
        json_encode($idy($sucho['do_zmiany'])));
    $pow = array_column(array_filter($sucho['do_zmiany'], static fn($w) => in_array($w['id'], $moje, true)), 'powod', 'id');
    $t('anonimizacja na sucho: powody wygasl / wykorzystany', $pow === [(int)$a['id'] => 'wygasl', (int)$c['id'] => 'wykorzystany', (int)$f['id'] => 'wykorzystany'], json_encode($pow));
    $t('anonimizacja na sucho: E pominięty (otwarty zwrot)', $idy($sucho['pominiete']) === [(int)$e['id']]);
    $t('anonimizacja na sucho: w bazie nic się nie zmieniło', array_map($wiersz, $moje) === $przed && $historia((int)$a['id']) === $histPrzed);
    $t('anonimizacja na sucho: wynik bez adresów e-mail i nazwisk', !preg_match('/@|Anonimowa/', json_encode($sucho, JSON_UNESCAPED_UNICODE)));
    $t('anonimizacja na sucho: do zmiany C2 (wykorzystany dokładnie rok temu) i cały koszyk L; bez D2 (rok minus sekunda)',
        $idyInne($sucho['do_zmiany']) === [(int)$c2['id'], (int)$l1['id'], (int)$l2['id']], json_encode($idyInne($sucho['do_zmiany'])));
    $pomInne = array_column(array_filter($sucho['pominiete'], static fn($w) => in_array($w['id'], $inne, true)), 'dlaczego', 'id');
    $t('anonimizacja na sucho: czekają zwrot „oczekuje” i „zlecony”, bon 200 z koszyka K (500 jeszcze przed terminem) i bon wstrzymany',
        array_keys($pomInne) === [(int)$e2['id'], (int)$e3['id'], (int)$k1['id'], (int)$hw['id']]
        && str_contains($pomInne[$e2['id']], 'oczekuje') && str_contains($pomInne[$e3['id']], 'zlecony')
        && str_contains($pomInne[$k1['id']], 'przed terminem') && str_contains($pomInne[$hw['id']], 'wstrzymany'), json_encode($pomInne, JSON_UNESCAPED_UNICODE));

    // właściwy przebieg
    $wyn = bon_anonimizacja($k, $pdo, true, $teraz);
    $po = array_combine($moje, array_map($wiersz, $moje));
    $anonim = static fn(array $w) => $w['buyer_email'] === BON_ANONIM_EMAIL && $w['buyer_name'] === null && $w['buyer_nip'] === null && $w['dla'] === null && $w['od'] === null;
    $t('anonimizacja: A, C, F bez e-maila, nazwiska, NIP, Dla i Od', $anonim($po[$a['id']]) && $anonim($po[$c['id']]) && $anonim($po[$f['id']]) && $wyn['zmieniono'] >= 3,
        json_encode([$po[$a['id']]['buyer_email'], $po[$a['id']]['buyer_nip'], $po[$c['id']]['dla']]));
    $nietkniete = array_filter([1 => $b, 3 => $d, 4 => $e, 6 => $g], static fn($x, $i) => $po[$x['id']] !== $przed[$i], ARRAY_FILTER_USE_BOTH);
    $t('anonimizacja: B, D, E, G bez zmian', $nietkniete === [], json_encode(array_keys($nietkniete)));
    $zostaje = ['id', 'code', 'initial_pln', 'balance_pln', 'paid_pln', 'status', 'created_at', 'expires_at', 'used_at', 'easytools_order_id', 'easytools_order_nr'];
    $t('anonimizacja: kwoty, daty, status, numer bonu i zamówienia zostają',
        array_intersect_key($po[$a['id']], array_flip($zostaje)) === array_intersect_key($przed[0], array_flip($zostaje))
        && array_intersect_key($po[$f['id']], array_flip($zostaje)) === array_intersect_key($przed[5], array_flip($zostaje)));
    $poInne = array_combine($inne, array_map($wiersz, $inne));
    $t('anonimizacja: koszyk L i C2 zanonimizowane; koszyk K (oba bony), D2, zwroty i wstrzymany bez zmian',
        $anonim($poInne[$c2['id']]) && $anonim($poInne[$l1['id']]) && $anonim($poInne[$l2['id']])
        && array_diff_key($poInne, array_flip([(int)$c2['id'], (int)$l1['id'], (int)$l2['id']])) === array_diff_key($przedInne, array_flip([(int)$c2['id'], (int)$l1['id'], (int)$l2['id']]))
        && $wyn['odpuszczone'] === []);
    $histPo = $historia((int)$a['id']);
    $t('anonimizacja: adresy w historii bonu → ***, reszta wpisów bez zmian',
        count($histPo) === count($histPrzed) && !str_contains(json_encode($histPo), '@')
        && in_array(['akcja' => 'adres', 'szczegoly' => 'adres: *** → ***'], $histPo, true)
        && in_array(['akcja' => 'waznosc', 'szczegoly' => 'ważność 2025-01-01 → 2025-02-01'], $histPo, true)
        && $wyn['wpisow_historii'] >= 2, json_encode($histPo, JSON_UNESCAPED_UNICODE));
    $raportPo = [bon_raport_zrealizowano($k, $pdo, $odR, $doR), bon_raport_saldo($k, $pdo, $doR, $teraz),
        array_map(static fn($w) => [$w['id'], $w['kod'], $w['zdjeto']], bon_raport_lista($k, $pdo, $odR, $doR)['lista'])];
    $t('anonimizacja: raport #210 (zrealizowano, saldo na koniec okresu, lista) bez zmian', $raportPo === $raportPrzed);

    // drugi przebieg: nic do zrobienia (A, C, F już zanonimizowane)
    $drugi = bon_anonimizacja($k, $pdo, true, $teraz);
    $t('anonimizacja: drugi przebieg nie wraca do zanonimizowanych bonów', $idy($drugi['do_zmiany']) === [] && $idy($drugi['pominiete']) === [(int)$e['id']]
        && array_map($wiersz, $moje) === array_values($po));

    // limit jednego przebiegu (cron dokończy w kolejnych): dwa nowe bony do zmiany, limit 1 → jeden na liście i „wiecej”
    foreach (['anon-h', 'anon-h2'] as $p) {
        $h = $nowy($los($p));
        $ustaw((int)$h['id'], ['expires_at' => $rokTemu->modify('-5 days')->format('Y-m-d')]);
    }
    $limit1 = bon_anonimizacja($k, $pdo, teraz: $teraz, limit: 1);
    $wszystkie = bon_anonimizacja($k, $pdo, teraz: $teraz);
    $t('anonimizacja: limit przebiegu – jeden bon i „wiecej” = true; bez limitu co najmniej dwa i „wiecej” = false',
        count($limit1['do_zmiany']) === 1 && $limit1['wiecej'] === true && count($wszystkie['do_zmiany']) >= 2 && $wszystkie['wiecej'] === false,
        json_encode([count($limit1['do_zmiany']), $limit1['wiecej'], count($wszystkie['do_zmiany'])]));
    return $wyniki;
}
