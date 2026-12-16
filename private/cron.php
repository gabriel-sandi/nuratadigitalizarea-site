<?php
/**
 * Cronjob-ul unic al pachetului Hetzner (konsoleH permite unul singur), la fiecare 5 minute:
 *   /usr/bin/php82 /public_html/nuratadigitalizarea.ro/private/cron.php
 *
 * 1. O dată pe zi, prima rulare după ora 03:00 (ora serverului), face copia bazei Moodle
 *    (backup-moodle.php). O copie eșuată se scrie în backup/jurnal.txt și nu oprește pasul 2.
 * 2. De fiecare dată pornește cronul Moodle (academie/admin/cli/cron.php), exact ca înainte.
 */

$academie = dirname(__DIR__) . '/academie';
$dirBackup = __DIR__ . '/backup';
$marcaj = $dirBackup . '/ultima-copie.txt';

try {
    $azi = date('Y-m-d');
    if ((int) date('G') >= 3 && @trim((string) @file_get_contents($marcaj)) !== $azi) {
        require_once __DIR__ . '/backup-moodle.php';
        if (!is_dir($dirBackup)) {
            @mkdir($dirBackup, 0700, true);
        }
        // Marcajul se scrie înainte, ca o eroare să nu reîncerce la fiecare 5 minute.
        @file_put_contents($marcaj, $azi . "\n", LOCK_EX);
        nrd_backup_moodle($academie . '/config.php');
    }
} catch (Throwable $e) {
    @file_put_contents($dirBackup . '/jurnal.txt', date('Y-m-d H:i:s') . ' EROARE cron: ' . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
}

unset($azi, $marcaj, $dirBackup, $e);

// Cronul Moodle, neschimbat (folosește propriile căi relative la __DIR__).
require $academie . '/admin/cli/cron.php';
