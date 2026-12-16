<?php
/**
 * Nu Rata Digitalizarea — primirea formularelor (contact și evaluare IA).
 *
 * Ce face:
 *  1. verifică datele trimise din formular;
 *  2. salvează o copie pe server, într-un folder privat (în afara site-ului public);
 *  3. trimite un e-mail către contact@nuratadigitalizarea.ro prin serverul SMTP Proton.
 *
 * Setările (adresa, tokenul SMTP) NU sunt în acest fișier, ci în ../private/config.php,
 * adică în folderul „private”, lângă public_html, unde nu poate fi deschis din browser.
 */

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

/**
 * Adresa IP reală a vizitatorului. Când site-ul e în spatele Cloudflare, REMOTE_ADDR e adresa
 * Cloudflare; atunci folosim antetul CF-Connecting-IP, dar DOAR dacă cererea vine chiar de la
 * Cloudflare (altfel oricine ar putea trimite antetul ca să ocolească limita de mesaje).
 * Listele: https://www.cloudflare.com/ips-v4 și /ips-v6 (verificate 16.12.2026).
 */
function nrd_client_ip(): string {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($cf === '' || !filter_var($cf, FILTER_VALIDATE_IP)) return $remote;
    $ranges = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    $bin = @inet_pton($remote);
    if ($bin === false) return $remote;
    foreach ($ranges as $r) {
        [$net, $bits] = explode('/', $r);
        $nb = inet_pton($net);
        if (strlen($nb) !== strlen($bin)) continue;
        $bits = (int)$bits; $bytes = intdiv($bits, 8); $rest = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) continue;
        if ($rest && ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rest)) & 0xFF)) continue;
        return $cf;
    }
    return $remote;
}

function respond(int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'method']);
}

$configFile = __DIR__ . '/../private/config.php';
if (!is_file($configFile)) {
    respond(500, ['ok' => false, 'error' => 'config']);
}
$config = require $configFile;
$dataDir = $config['data_dir'] ?? (__DIR__ . '/../private/mesaje');
if (!is_dir($dataDir)) { @mkdir($dataDir, 0700, true); }

// --- Citim corpul cererii păstrând câmpurile repetate (ex. „zone” bifate de mai multe ori)
$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 50000) { respond(413, ['ok' => false, 'error' => 'size']); }
// Limite pe server (nu ne bazăm pe browser): nume de câmp simple, cel mult 60 de câmpuri,
// lungime maximă pe câmp. Câmpurile lungi permise sunt doar mesajul și scorurile.
$maxLen = ['mesaj' => 5000, 'scor_dimensiuni' => 1000];
$fields = [];
$n = 0;
foreach (explode('&', $raw) as $pair) {
    if ($pair === '') continue;
    if (++$n > 60) { respond(422, ['ok' => false, 'error' => 'fields']); }
    $kv = explode('=', $pair, 2);
    $k = urldecode($kv[0]);
    $v = isset($kv[1]) ? urldecode($kv[1]) : '';
    $k = preg_replace('/\[\]$/', '', $k);
    if (!preg_match('/^[a-z0-9_-]{1,40}$/', $k)) { respond(422, ['ok' => false, 'error' => 'fields']); }
    if (!mb_check_encoding($v, 'UTF-8')) { respond(422, ['ok' => false, 'error' => 'encoding']); }
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v));
    if (mb_strlen($v) > ($maxLen[$k] ?? 300)) { respond(422, ['ok' => false, 'error' => 'too_long', 'fields' => [$k]]); }
    if (isset($fields[$k])) {
        $fields[$k] = (array)$fields[$k];
        $fields[$k][] = $v;
    } else {
        $fields[$k] = $v;
    }
}
$get = function (string $k) use ($fields): string {
    $v = $fields[$k] ?? '';
    return is_array($v) ? implode(', ', $v) : $v;
};

// --- Anti-spam: câmp capcană completat doar de roboți
if ($get('bot-field') !== '') { respond(200, ['ok' => true]); }

$formName = $get('form-name');
$forms = ['contact' => 'Mesaj nou din formularul de contact', 'evaluare-ia' => 'Evaluare IA nouă'];
if (!isset($forms[$formName])) { respond(400, ['ok' => false, 'error' => 'form']); }

// --- Validare
$email = $get('email');
$missing = [];
foreach (['nume', 'firma', 'email', 'acord'] as $req) {
    if ($get($req) === '') $missing[] = $req;
}
if ($formName === 'contact' && $get('mesaj') === '') $missing[] = 'mesaj';
if ($missing || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(422, ['ok' => false, 'error' => 'validation', 'fields' => $missing]);
}

// --- Limită simplă: max. 5 trimiteri pe oră de la aceeași adresă IP
$ip = nrd_client_ip();
$rateFile = $dataDir . '/.rate-' . hash('sha256', $ip . date('YmdH'));
$count = is_file($rateFile) ? (int)file_get_contents($rateFile) : 0;
if ($count >= 5) { respond(429, ['ok' => false, 'error' => 'rate']); }
@file_put_contents($rateFile, (string)($count + 1));
foreach (glob($dataDir . '/.rate-*') ?: [] as $f) { if (filemtime($f) < time() - 7200) @unlink($f); }

// --- Construim mesajul
$labels = [
    'nume' => 'Nume', 'firma' => 'Firma', 'email' => 'E-mail', 'telefon' => 'Telefon',
    'interes' => 'Interes', 'mesaj' => 'Mesaj', 'marime' => 'Număr angajați', 'domeniu' => 'Domeniu',
    'scor_total' => 'Scor total', 'nivel' => 'Nivel', 'scor_dimensiuni' => 'Scor pe dimensiuni',
    'zone' => 'Zone unde se pierde timp', 'acord' => 'A citit politica de confidențialitate',
    'newsletter' => 'Acord newsletter',
];
$skip = ['bot-field', 'form-name'];
$lines = [];
foreach ($labels as $k => $label) {
    if (array_key_exists($k, $fields) && $get($k) !== '') $lines[] = $label . ': ' . $get($k);
}
$answers = [];
foreach ($fields as $k => $v) {
    if (isset($labels[$k]) || in_array($k, $skip, true)) continue;
    $answers[] = $k . ': ' . (is_array($v) ? implode(', ', $v) : $v);
}
if ($answers) { $lines[] = ''; $lines[] = 'Răspunsuri chestionar (0 = cel mai slab, 3 = cel mai bun):'; $lines = array_merge($lines, $answers); }
$lines[] = '';
$lines[] = 'Trimis la: ' . date('Y-m-d H:i:s') . ' din pagina ' . ($formName === 'contact' ? 'Contact' : 'Evaluare IA');
$body = implode("\r\n", $lines);

$subject = $forms[$formName] . ': ' . mb_substr($get('nume'), 0, 60) . ' (' . mb_substr($get('firma'), 0, 60) . ')';

// --- 1) Salvăm o copie pe server (ca să nu se piardă nimic, chiar dacă e-mailul eșuează)
$record = ['data' => date('c'), 'formular' => $formName, 'campuri' => $fields];
@file_put_contents($dataDir . '/mesaje-' . date('Y-m') . '.jsonl', json_encode($record, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

// --- Păstrăm copiile cel mult 24 de luni (cum scrie în politica de confidențialitate)
$limita = date('Y-m', strtotime('first day of -24 months'));
foreach (glob($dataDir . '/mesaje-*.jsonl') ?: [] as $f) {
    if (preg_match('/mesaje-(\d{4}-\d{2})\.jsonl$/', $f, $m) && $m[1] < $limita) @unlink($f);
}

// --- 2) Trimitem e-mailul prin SMTP (Proton)
require_once __DIR__ . '/../private/smtp.php';
try {
    nrd_smtp_send($config, $subject, $body, $email, $get('nume'));
} catch (Throwable $e) {
    @file_put_contents($dataDir . '/erori.log', date('c') . ' ' . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
    // Mesajul e salvat pe server; îi spunem vizitatorului că a ajuns.
    respond(200, ['ok' => true, 'mail' => false]);
}
respond(200, ['ok' => true]);
