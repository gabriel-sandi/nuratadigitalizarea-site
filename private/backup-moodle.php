<?php
/**
 * Copie de siguranță a bazei de date Moodle (academie).
 *
 * Pachetul Hetzner permite un singur Cronjob, folosit de Moodle. De aceea copia pornește din
 * private/cron.php (cronul unic, la 5 minute), o dată pe zi, după ora 03:00.
 * Se poate rula și direct: php82 private/backup-moodle.php
 *
 * - citește datele de conectare din ../academie/config.php (nu le ține în repo);
 * - scrie private/backup/moodle-AAAAMMZZ-HHMM.sql.gz (folderul private nu e accesibil din browser);
 * - păstrează doar ultimele 3 copii pe server;
 * - workflow-ul GitHub „Copie Moodle în R2” o ia lunar, o criptează și o urcă în Cloudflare R2.
 *
 * Folosește mysqldump dacă serverul îl permite, altfel exportă direct din PHP.
 */

declare(strict_types=1);

const NRD_BACKUP_PASTREAZA = 3;

final class NrdBackupEroare extends RuntimeException
{
}

function nrd_backup_jurnal(string $dirBackup, string $mesaj): void
{
    $linie = date('Y-m-d H:i:s') . ' ' . $mesaj . "\n";
    if (PHP_SAPI === 'cli') {
        echo $linie;
    }
    @file_put_contents($dirBackup . '/jurnal.txt', $linie, FILE_APPEND | LOCK_EX);
}

function nrd_backup_exec_permis(): bool
{
    if (!function_exists('exec') || !function_exists('shell_exec')) {
        return false;
    }
    $dezactivate = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    return !in_array('exec', $dezactivate, true) && !in_array('shell_exec', $dezactivate, true);
}

/**
 * Face o copie a bazei Moodle. Întoarce true dacă a reușit; erorile ajung în backup/jurnal.txt.
 */
function nrd_backup_moodle(?string $configMoodle = null): bool
{
    $baza = __DIR__;
    $dirBackup = $baza . '/backup';
    $configMoodle = $configMoodle ?: (getenv('MOODLE_CONFIG') ?: dirname($baza) . '/academie/config.php');
    $umaskVechi = umask(0077);
    $limitaVeche = ini_get('memory_limit');
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    $temp = null;

    try {
        if (!is_dir($dirBackup) && !mkdir($dirBackup, 0700, true)) {
            throw new NrdBackupEroare("nu pot crea $dirBackup");
        }
        if (!is_file($dirBackup . '/.htaccess')) {
            file_put_contents($dirBackup . '/.htaccess', "Require all denied\n");
        }

        // Datele de conectare, citite din config.php fără să pornim Moodle.
        if (!is_readable($configMoodle)) {
            throw new NrdBackupEroare("nu găsesc config.php Moodle la $configMoodle");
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
                throw new NrdBackupEroare("lipsește \$CFG->$cheie în config.php");
            }
        }

        $final = "$dirBackup/moodle-" . date('Ymd-His') . '.sql.gz';
        $temp = "$final.part";

        // Varianta 1: mysqldump (dacă serverul permite exec).
        $metoda = null;
        if (nrd_backup_exec_permis()) {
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
                    nrd_backup_jurnal($dirBackup, 'mysqldump a eșuat (cod ' . $cod . '), trec la exportul din PHP');
                    @unlink($temp);
                }
            }
        }

        // Varianta 2: export din PHP (mysqli).
        if ($metoda === null) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $db = new mysqli($cfg['dbhost'], $cfg['dbuser'], $cfg['dbpass'], $cfg['dbname'], $port ?? 3306);
            $db->set_charset('utf8mb4');
            $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');

            $gz = gzopen($temp, 'wb6');
            if ($gz === false) {
                throw new NrdBackupEroare("nu pot scrie $temp");
            }
            gzwrite($gz, "-- Copie Moodle " . date('c') . " (export PHP)\n");
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

            $tabele = [];
            $rez = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            while ($r = $rez->fetch_row()) {
                $tabele[] = $r[0];
            }
            $rez->free();

            $tipuriBinare = [MYSQLI_TYPE_BLOB, MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING];
            foreach ($tabele as $t) {
                $tq = '`' . str_replace('`', '``', $t) . '`';
                $create = $db->query("SHOW CREATE TABLE $tq")->fetch_row()[1];
                gzwrite($gz, "DROP TABLE IF EXISTS $tq;\n$create;\n\n");

                $rez = $db->query("SELECT * FROM $tq", MYSQLI_USE_RESULT);
                $binar = [];
                foreach ($rez->fetch_fields() as $i => $f) {
                    $binar[$i] = ($f->flags & MYSQLI_BINARY_FLAG) && in_array($f->type, $tipuriBinare, true);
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
        }

        // Verificare și finalizare.
        $gz = gzopen($temp, 'rb');
        $cap = $gz ? gzread($gz, 4096) : '';
        if ($gz) {
            gzclose($gz);
        }
        if (stripos($cap, 'CREATE TABLE') === false && stripos($cap, '-- ') === false) {
            throw new NrdBackupEroare('fișierul rezultat nu arată a export SQL');
        }
        rename($temp, $final);
        $temp = null;
        file_put_contents("$final.sha256", hash_file('sha256', $final) . '  ' . basename($final) . "\n");

        $copii = glob("$dirBackup/moodle-*.sql.gz") ?: [];
        rsort($copii);
        foreach (array_slice($copii, NRD_BACKUP_PASTREAZA) as $vechi) {
            @unlink($vechi);
            @unlink("$vechi.sha256");
        }
        foreach (glob("$dirBackup/*.part") ?: [] as $rest) {
            if (filemtime($rest) < time() - 86400) {
                @unlink($rest);
            }
        }

        nrd_backup_jurnal($dirBackup, sprintf('OK %s (%s, %.1f MB)', basename($final), $metoda, filesize($final) / 1048576));
        return true;
    } catch (Throwable $e) {
        if ($temp !== null) {
            @unlink($temp);
        }
        nrd_backup_jurnal($dirBackup, 'EROARE: ' . $e->getMessage());
        return false;
    } finally {
        umask($umaskVechi);
        @ini_set('memory_limit', (string) $limitaVeche);
    }
}

// Rulat direct (php82 backup-moodle.php): face copia și iese cu 0 / 1.
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(nrd_backup_moodle() ? 0 : 1);
}
