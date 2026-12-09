<?php
// #264 (RODO, Backend 2, 2026-12-08): anonimizacja danych kupującego w bonie – decyzja Bartka 27.11 11:55 („A”): e-mail kupującego
// anonimizowany 1 rok po wygaśnięciu albo pełnym wykorzystaniu bonu; kwoty, daty, numer bonu i numer zamówienia zostają (raport #210,
// spór przez zamówienie w Easytools). Tekst w polityce prywatności: Bartek 27.11 12:05.
//
// STAN: sam kod i testy. Nikt tego jeszcze nie woła – ani cron, ani endpoint. Domyślnie przebieg NA SUCHO (lista bonów do zmiany,
// bez zapisu). Pierwsze prawdziwe uruchomienie na produkcji (kasowanie danych) jest zastrzeżone dla Bartka; wpięcie w cron osobną kartą.
//
// CAŁE ZAMÓWIENIE NARAZ (przegląd Maszynisty 8.12, B1): adres kupującego i wysyłka są per zamówienie – „Wyślij ponownie” bierze adres
// pierwszego bonu zamówienia (mail.php), „Zmień adres” zmienia wszystkie bony zamówienia (panel.php). Koszyk mieszany ma bony o różnej
// ważności (6 i 12 mies.), więc bon idzie do anonimizacji tylko razem z resztą swojego zamówienia, gdy KAŻDY bon zamówienia minął termin.
//
// Co zmienia: buyer_email → BON_ANONIM_EMAIL (kolumna NOT NULL, domena .invalid – nic tam nie wyjdzie), buyer_name, buyer_nip, dla, od → NULL;
// w historii bonu (voucher_admin_log.szczegoly: „adres: stary → nowy”, „na adres …”, mail-odbity, potwierdzenie) adresy e-mail → „***”.
// Kwot, dat, statusu, numeru bonu i zamówienia, realizacji ani rezygnacji nie rusza.
// Termin bonu: wygaśnięcie = expires_at (ostatni dzień ważności) + 1 rok; pełne wykorzystanie = status 'used' i used_at (awaryjnie ostatnia
// realizacja) + 1 rok. Zamówienie czeka („pominiete”), gdy któryś jego bon: nie minął terminu, ma otwarty zwrot (oczekuje / zlecony /
// nieudany) albo jest wstrzymany (held – późniejsze „zatwierdź” wysłałoby mail).
// POZA ZAKRESEM (wolny tekst bez „@”): „potwierdzono” przy zmianie adresu, powód akcji admina, redemptions.notatka; wpis historii ucięty
// do 255 znaków może zostawić początek drugiego adresu bez „@”.
// Wynik bez danych osobowych: id, numer bonu, status, powód, data terminu.

declare(strict_types=1);
require_once __DIR__ . '/bon.php';

const BON_ANONIM_EMAIL = 'usunieto@anonimizacja.invalid';
const BON_ANONIM_LIMIT = 500; // bonów na jeden przebieg (całe zamówienia; cron dokończy w kolejnych)
const BON_ANONIM_ZWROT_OTWARTY = ['oczekuje', 'zlecony', 'nieudany'];

/**
 * $wykonaj = false (domyślnie): tylko lista. true: anonimizacja w transakcji, zamówienie po zamówieniu (warunki sprawdzane jeszcze raz
 * pod blokadą; zamówienie, które w międzyczasie przestało się kwalifikować, trafia do „odpuszczone”).
 * Zwraca ['na_sucho' => bool, 'termin_wygasniecia' => data, 'do_zmiany' => [[id, kod, status, powod, od_kiedy]], 'pominiete' => [...],
 *         'odpuszczone' => [...], 'wiecej' => bool, 'zmieniono' => int, 'wpisow_historii' => int].
 */
function bon_anonimizacja(array $k, PDO $pdo, bool $wykonaj = false, ?DateTimeImmutable $teraz = null, int $limit = BON_ANONIM_LIMIT): array {
    $teraz ??= bon_teraz();
    $tabB = bon_tabela($k, 'vouchers');
    $tabH = bon_tabela($k, 'voucher_admin_log');
    $rokTemu = $teraz->modify('-1 year');
    $granicaDnia = $rokTemu->format('Y-m-d');        // expires_at < tej daty = minął rok od końca ważności
    $granicaChwili = $rokTemu->format('Y-m-d H:i:s'); // used_at <= tej chwili = minął rok od pełnego wykorzystania

    // kandydaci: bony z danymi kupującego, które same minęły termin (pełna kontrola – całe zamówienie – niżej)
    $st = $pdo->prepare("SELECT b.easytools_order_id AS zam, MIN(b.id) AS pierwszy FROM $tabB b
            WHERE (b.buyer_email <> ? OR b.buyer_name IS NOT NULL OR b.buyer_nip IS NOT NULL OR b.dla IS NOT NULL OR b.od IS NOT NULL)
              AND (b.expires_at < ? OR b.status = 'used')
            GROUP BY b.easytools_order_id ORDER BY pierwszy");
    $st->execute([BON_ANONIM_EMAIL, $granicaDnia]);
    $wynik = ['na_sucho' => !$wykonaj, 'termin_wygasniecia' => $granicaDnia, 'do_zmiany' => [], 'pominiete' => [], 'odpuszczone' => [],
        'wiecej' => false, 'zmieniono' => 0, 'wpisow_historii' => 0];
    $doZmiany = []; // zamówienie => bony do zmiany
    foreach ($st->fetchAll() as $z) {
        [$bony, $blokada] = bon_anonimizacja_zamowienie($k, $pdo, (string)$z['zam'], $granicaDnia, $granicaChwili);
        if (!$bony) continue; // w zamówieniu nic do zmiany (np. bon wykorzystany przed rokiem)
        if ($blokada !== null) {
            foreach ($bony as $w) $wynik['pominiete'][] = $w + ['dlaczego' => $blokada];
            continue;
        }
        if (count($wynik['do_zmiany']) >= $limit) { $wynik['wiecej'] = true; break; }
        $doZmiany[(string)$z['zam']] = $bony;
        array_push($wynik['do_zmiany'], ...$bony);
    }
    if (!$wykonaj) return $wynik;

    $zmien = $pdo->prepare("UPDATE $tabB SET buyer_email = ?, buyer_name = NULL, buyer_nip = NULL, dla = NULL, od = NULL WHERE id = ?");
    $historia = $pdo->prepare("SELECT id, szczegoly FROM $tabH WHERE voucher_id = ? AND szczegoly LIKE '%@%'");
    $popraw = $pdo->prepare("UPDATE $tabH SET szczegoly = ? WHERE id = ?");
    foreach ($doZmiany as $zam => $lista) {
        $pdo->beginTransaction();
        try {
            // stan mógł się zmienić od listy (przedłużenie, cofnięta realizacja, nowa rezygnacja, nowy bon) – wtedy bez zmian
            [$bony, $blokada] = bon_anonimizacja_zamowienie($k, $pdo, (string)$zam, $granicaDnia, $granicaChwili, true);
            if ($blokada !== null || !$bony) {
                $pdo->rollBack();
                foreach ($lista as $w) $wynik['odpuszczone'][] = $w + ['dlaczego' => $blokada ?? 'już bez danych'];
                continue;
            }
            foreach ($bony as $w) {
                $zmien->execute([BON_ANONIM_EMAIL, $w['id']]);
                $historia->execute([$w['id']]);
                foreach ($historia->fetchAll() as $h) {
                    $nowy = preg_replace('/[^\s@"]+@[^\s@"]+/u', '***', (string)$h['szczegoly']) ?? '***';
                    if ($nowy !== $h['szczegoly']) { $popraw->execute([$nowy, $h['id']]); $wynik['wpisow_historii']++; }
                }
                $wynik['zmieniono']++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    return $wynik;
}

/**
 * Wszystkie bony jednego zamówienia (przy $zablokuj: FOR UPDATE w MySQL). → [bony do zmiany (wiersze wyniku), ?powód blokady].
 * Blokada = któryś bon zamówienia nie minął terminu, ma otwarty zwrot albo jest wstrzymany. Bony już zanonimizowane nie wracają na listę.
 */
function bon_anonimizacja_zamowienie(array $k, PDO $pdo, string $zam, string $granicaDnia, string $granicaChwili, bool $zablokuj = false): array {
    $tabB = bon_tabela($k, 'vouchers');
    $tabR = bon_tabela($k, 'redemptions');
    $tabW = bon_tabela($k, 'voucher_withdrawals');
    $blok = $zablokuj && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $st = $pdo->prepare("SELECT b.id, b.code, b.status, b.expires_at, b.used_at,
                                (b.buyer_email <> ? OR b.buyer_name IS NOT NULL OR b.buyer_nip IS NOT NULL OR b.dla IS NOT NULL OR b.od IS NOT NULL) AS ma_dane,
                                (SELECT MAX(r.redeemed_at) FROM $tabR r WHERE r.voucher_id = b.id) AS ostatnia_realizacja,
                                (SELECT w.zwrot_stan FROM $tabW w WHERE w.voucher_id = b.id) AS zwrot_stan
                         FROM $tabB b WHERE b.easytools_order_id = ? ORDER BY b.nr_w_zamowieniu, b.id$blok");
    $st->execute([BON_ANONIM_EMAIL, $zam]);
    $bony = [];
    $blokada = null;
    foreach ($st->fetchAll() as $b) {
        $powod = bon_anonimizacja_powod($b, $granicaDnia, $granicaChwili);
        $wiersz = ['id' => (int)$b['id'], 'kod' => (string)$b['code'], 'status' => (string)$b['status']] + ($powod ?? ['powod' => null, 'od_kiedy' => null]);
        if ($blokada === null) {
            if ($b['status'] === 'held') $blokada = 'wstrzymany bon w zamówieniu';
            elseif (in_array($b['zwrot_stan'], BON_ANONIM_ZWROT_OTWARTY, true)) $blokada = 'otwarty zwrot w zamówieniu (' . $b['zwrot_stan'] . ')';
            elseif ($powod === null) $blokada = 'bon w zamówieniu jeszcze przed terminem';
        }
        if ((int)$b['ma_dane'] === 1 && $powod !== null) $bony[] = $wiersz;
    }
    return [$bony, $blokada];
}

/** ['powod' => wygasl|wykorzystany, 'od_kiedy' => data] gdy minął rok, inaczej null. Wygaśnięcie ma pierwszeństwo (bez realizacji). */
function bon_anonimizacja_powod(array $b, string $granicaDnia, string $granicaChwili): ?array {
    if ((string)$b['expires_at'] < $granicaDnia) return ['powod' => 'wygasl', 'od_kiedy' => substr((string)$b['expires_at'], 0, 10)];
    if ($b['status'] !== 'used') return null;
    $kiedy = (string)($b['used_at'] ?? '') !== '' ? (string)$b['used_at'] : (string)($b['ostatnia_realizacja'] ?? '');
    if ($kiedy === '' || $kiedy > $granicaChwili) return null; // bez daty wykorzystania – czeka na termin ważności
    return ['powod' => 'wykorzystany', 'od_kiedy' => substr($kiedy, 0, 10)];
}
