<?php
// Wspólna warstwa HTTP panelu realizacji (etap 3: 2026-11-21): konfiguracja, baza, ciasteczko sesji, JSON, CSRF, Origin.
// Używają jej sesja.php, historia.php, redeem.php i admin.php. Logika w lib/panel.php.

declare(strict_types=1);
require_once __DIR__ . '/panel.php';

/** Start żądania panelu: [konfig, PDO, token z ciasteczka]. Przy braku konfigu/bazy kończy 500 (JSON). */
function bon_http_start(array $metody): array {
    $metoda = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($metoda, $metody, true)) {
        header('Allow: ' . implode(', ', $metody));
        bon_json(405, ['ok' => false, 'blad' => 'zła metoda']);
        exit;
    }
    $k = null;
    try {
        $k = bon_panel_konfig(bon_konfig());
        $pdo = bon_pdo($k);
    } catch (Throwable $e) {
        error_log('bony/panel: ' . $e->getMessage());
        if ($k) bon_zdarzenie($k, 'blad', ['plik' => basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'etap' => 'baza'] + bon_opis_bledu($e));
        bon_json(500, ['ok' => false, 'blad' => 'Błąd serwera. Spróbuj za chwilę.']);
        exit;
    }
    return [$k, $pdo, (string)($_COOKIE[BON_PANEL_CIASTKO] ?? '')];
}

function bon_http_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function bon_http_ciastko(string $wartosc, int $wygasa, string $nazwa = BON_PANEL_CIASTKO): void { // #409: też ciasteczko zaufanego urządzenia (bon_panel_urzadzenie_nazwa)
    setcookie($nazwa, $wartosc, [
        'expires' => $wygasa,
        'path' => '/api/bon/',       // czyta je tylko API panelu
        'secure' => bon_http_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * POST: tylko JSON, z tej samej domeny (Origin, gdy jest) i – poza logowaniem – z nagłówkiem X-CSRF zgodnym z sesją.
 * Zwraca zdekodowane body. Przy błędzie kończy odpowiedzią.
 */
function bon_http_json_body(?array $sesja, bool $wymagajCsrf = true): array {
    $typ = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($typ, 'application/json')) { bon_json(415, ['ok' => false, 'blad' => 'oczekiwano JSON']); exit; }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && strtolower((string)parse_url($origin, PHP_URL_HOST)) !== strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0])) {
        bon_json(403, ['ok' => false, 'blad' => 'zła domena']);
        exit;
    }
    if ($wymagajCsrf && (!$sesja || !hash_equals($sesja['csrf'], (string)($_SERVER['HTTP_X_CSRF'] ?? '')))) {
        bon_json(403, ['ok' => false, 'blad' => 'Sesja wygasła – odśwież stronę.']);
        exit;
    }
    $d = json_decode((string)file_get_contents('php://input', false, null, 0, 64 * 1024), true);
    if (!is_array($d)) { bon_json(400, ['ok' => false, 'blad' => 'zły JSON']); exit; }
    return $d;
}

function bon_http_wymagaj_sesji(array $k, PDO $pdo, string $token, bool $takzeZmianaHasla = false): array {
    $sesja = bon_panel_sesja($k, $pdo, $token);
    if (!$sesja) { bon_json(401, ['ok' => false, 'zalogowany' => false, 'blad' => 'Zaloguj się.']); exit; }
    // wpis 13:20: po haśle tymczasowym sesja może tylko zmienić hasło (konta.php, akcja zmien-haslo)
    if (!empty($sesja['zmiana_hasla']) && !$takzeZmianaHasla) { bon_json(403, ['ok' => false, 'zmiana_hasla' => true, 'blad' => 'Najpierw ustaw własne hasło.']); exit; }
    return $sesja;
}

/**
 * #699 (Kreska, przegląd #694 pkt 5): blok @font-face Lato z gotowej strony (index.html obok api/ – ten sam build), żeby strona
 * HTML z PHP (komunikat instrukcji) miała font strony. Pliki fontów mają hash w nazwie, zmienny przy buildzie – dlatego bierzemy
 * je z buildu, nie wpisujemy na sztywno. Zwraca CSS z --font-lato; brak pliku albo bloku = '' (font systemowy, strona działa).
 */
function bon_css_lato(?string $index = null): string {
    $index ??= dirname(__DIR__, 3) . '/index.html';
    $html = is_file($index) ? (string)file_get_contents($index, false, null, 0, 300000) : '';
    return preg_match('/<style>(@font-face\{[^<]*?--font-lato:[^<]*?)<\/style>/', $html, $m) ? $m[1] : '';
}

/** Mała strona HTML z PHP w wyglądzie strony (Lato z buildu, kolory jak w mailach): $trescHtml = gotowy, zescape'owany HTML. */
function bon_strona_html(string $tytul, string $trescHtml, ?string $index = null): string {
    $e = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($tytul) . '</title><style>' . bon_css_lato($index)
        . 'body{margin:0;background:#EAF2EE;color:#17504B;font:18px/1.6 var(--font-lato,"Segoe UI",Helvetica,Arial,sans-serif)}'
        . 'main{max-width:36rem;margin:0 auto;padding:2.5rem 1.25rem}a{color:#17504B}'
        . '.przycisk{display:inline-block;margin-top:.5rem;padding:.8rem 1.5rem;border-radius:999px;background:#236E66;color:#FFFFFF;text-decoration:none;font-weight:700}'
        . '</style></head><body><main>' . $trescHtml . '</main></body></html>';
}
