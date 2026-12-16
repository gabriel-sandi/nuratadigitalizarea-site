<?php
/**
 * Copie de siguranță a bazei de date Moodle (academie).
 *
 * Rulează din Cronjob-ul konsoleH (PHP 8.2), de exemplu săptămânal:
 *   /usr/home/<cont>/public_html/nuratadigitalizarea.ro/private/backup-moodle.php
 *
 * - citește datele de conectare din ../academie/config.php (nu le ține în repo);
 * - scrie private/backup/moodle-AAAAMMZZ-HHMM.sql.gz (folderul private nu e accesibil din browser);
 * - păstrează doar ultimele 3 copii pe server;
 * - workflow-ul GitHub „Copie Moodle în R2” o ia lunar, o criptează și o urcă în Cloudflare R2.
 *
 * Folosește mysqldump dacă serverul îl permite, altfel exportă direct din PHP.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi' && PHP_SAPI !== 'cgi') {
    http_response_code(403);
    exit;
}

@set_time_limit(0);
@ini_set('memory_limit', '512M');

const PASTREAZA = 3;

$baza = __DIR__;
$dirBackup = $baza . '/backup';
$configMoodle = getenv('MOODLE_CONFIG') ?: dirname($baza) . '/academie/config.php';

function jurnal(string $mesaj): void
{
    global $dirBackup;
    $linie = date('Y-m-d H:i:s') . ' ' . $mesaj . "\n";
    echo $linie;
    @file_put_contents($dirBackup . '/jurnal.txt', $linie, FILE_APPEND | LOCK_EX);
}

function opreste(string $mesaj): never
{
    jurnal('EROARE: ' . $mesaj);
    exit(1);
}

if (!is_dir($dirBackup) && !mkdir($dirBackup, 0700, true)) {
    fwrite(STDERR, "Nu pot crea $dirBackup\n");
    exit(1);
}
if (!is_file($dirBackup . '/.htaccess')) {
    file_put_contents($dirBackup . '/.htaccess', "Require all denied\n");
}

// --- Datele de conectare, citite din config.php fără să pornim Moodle ---
if (!is_readable($configMoodle)) {
    opreste("nu găsesc config.php Moodle la $configMoodle");
}
$sursa = (string) file_get_contents($configMoodle);
$cfg = [];
foreach (['dbhost', 'dbname', 'dbuser', 'dbpass', 'prefix'] as $cheie) {
    if (preg_match('/\$CFG->' . $cheie . '\s*=\s*([\'"])((?:\\\\.|(?!\1).)*)\1\s*;/s', $sursa, $m)) {
        $val = $m[2];
        $cfg[$cheie] = $m[1] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $val) : stripcslashes($val);
    }
}
$port = null;
if (preg_match("/'dbport'\s*=>\s*'?(\d+)'?/", $sursa, $m)) {
    $port = (int) $m[1];
}
foreach (['dbhost', 'dbname', 'dbuser', 'dbpass'] as $cheie) {
    if (!isset($cfg[$cheie]) || $cfg[$cheie] === '') {
        opreste("lipsește \$CFG->$cheie în config.php");
    }
}

$stamp = date('Ymd-His');
$final = "$dirBackup/moodle-$stamp.sql.gz";
$temp = "$final.part";
umask(0077);

// --- Varianta 1: mysqldump (dacă e permis exec) ---
function execPermis(): bool
{
    if (!function_exists('exec')) {
        return false;
    }
    $dezactivate = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    return !in_array('exec', $dezactivate, true);
}

$metoda = null;
if (execPermis()) {
    $bin = trim((string) @shell_exec('command -v mysqldump 2>/dev/null || command -v mariadb-dump 2>/dev/null'));
    if ($bin !== '') {
        $defaults = tempnam($dirBackup, 'my');
        $ini = "[client]\nuser=\"" . addcslashes($cfg['dbuser'], "\"\\") . "\"\npassword=\"" . addcslashes($cfg['dbpass'], "\"\\") . "\"\nhost=\"" . addcslashes($cfg['dbhost'], "\"\\") . "\"\n";
        if ($port) {
            $ini .= "port=$port\n";
        }
        file_put_contents($defaults, $ini);
        chmod($defaults, 0600);
        $cmd = escapeshellarg($bin) . ' --defaults-extra-file=' . escapeshellarg($defaults)
            . ' --single-transaction --quick --routines --triggers --default-character-set=utf8mb4 --no-tablespaces '
            . escapeshellarg($cfg['dbname']) . ' 2>' . escapeshellarg("$dirBackup/mysqldump.err")
            . ' | gzip -6 > ' . escapeshellarg($temp) . '; echo ${PIPESTATUS[0]}';
        $iesire = [];
        exec('bash -c ' . escapeshellarg($cmd), $iesire);
        @unlink($defaults);
        $cod = (int) end($iesire);
        if ($cod === 0 && is_file($temp) && filesize($temp) > 1024) {
            $metoda = 'mysqldump';
            @unlink("$dirBackup/mysqldump.err");
        } else {
            jurnal('mysqldump a eșuat (cod ' . $cod . '), trec la exportul din PHP');
            @unlink($temp);
        }
    }
}

// --- Varianta 2: export din PHP (mysqli) ---
if ($metoda === null) {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $db = new mysqli($cfg['dbhost'], $cfg['dbuser'], $cfg['dbpass'], $cfg['dbname'], $port ?? 3306);
        $db->set_charset('utf8mb4');
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $gz = gzopen($temp, 'wb6');
        if ($gz === false) {
            opreste("nu pot scrie $temp");
        }
        gzwrite($gz, "-- Copie Moodle " . date('c') . " (export PHP)\n");
        gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tabele = [];
        $rez = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        while ($r = $rez->fetch_row()) {
            $tabele[] = $r[0];
        }
        $rez->free();

        foreach ($tabele as $t) {
            $tq = '`' . str_replace('`', '``', $t) . '`';
            $create = $db->query("SHOW CREATE TABLE $tq")->fetch_row()[1];
            gzwrite($gz, "DROP TABLE IF EXISTS $tq;\n$create;\n\n");

            $rez = $db->query("SELECT * FROM $tq", MYSQLI_USE_RESULT);
            $campuri = $rez->fetch_fields();
            $binar = [];
            foreach ($campuri as $i => $f) {
                $binar[$i] = ($f->flags & MYSQLI_BINARY_FLAG) && in_array($f->type, [MYSQLI_TYPE_BLOB, MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING], true);
            }
            $lot = [];
            $marime = 0;
            while ($rand = $rez->fetch_row()) {
                $valori = [];
                foreach ($rand as $i => $v) {
                    if ($v === null) {
                        $valori[] = 'NULL';
                    } elseif ($binar[$i]) {
                        $valori[] = $v === '' ? "''" : '0x' . bin2hex($v);
                    } else {
                        $valori[] = "'" . $db->real_escape_string($v) . "'";
                    }
                }
                $linie = '(' . implode(',', $valori) . ')';
                $lot[] = $linie;
                $marime += strlen($linie);
                if ($marime > 512 * 1024 || count($lot) >= 500) {
                    gzwrite($gz, "INSERT INTO $tq VALUES\n" . implode(",\n", $lot) . ";\n");
                    $lot = [];
                    $marime = 0;
                }
            }
            if ($lot) {
                gzwrite($gz, "INSERT INTO $tq VALUES\n" . implode(",\n", $lot) . ";\n");
            }
            $rez->free();
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n-- Sfârșit copie (" . count($tabele) . " tabele)\n");
        gzclose($gz);
        $db->query('COMMIT');
        $db->close();
        $metoda = 'php';
    } catch (Throwable $e) {
        @unlink($temp);
        opreste('export PHP: ' . $e->getMessage());
    }
}

// --- Verificare și finalizare ---
$gz = gzopen($temp, 'rb');
$cap = $gz ? gzread($gz, 4096) : '';
if ($gz) {
    gzclose($gz);
}
if (stripos($cap, 'CREATE TABLE') === false && stripos($cap, '-- ') === false) {
    @unlink($temp);
    opreste('fișierul rezultat nu arată a export SQL');
}
rename($temp, $final);
file_put_contents("$final.sha256", hash_file('sha256', $final) . '  ' . basename($final) . "\n");

// Păstrez doar ultimele PASTREAZA copii.
$copii = glob("$dirBackup/moodle-*.sql.gz") ?: [];
rsort($copii);
foreach (array_slice($copii, PASTREAZA) as $vechi) {
    @unlink($vechi);
    @unlink("$vechi.sha256");
}
foreach (glob("$dirBackup/*.part") ?: [] as $rest) {
    if (filemtime($rest) < time() - 86400) {
        @unlink($rest);
    }
}

jurnal(sprintf('OK %s (%s, %.1f MB)', basename($final), $metoda, filesize($final) / 1048576));
exit(0);
