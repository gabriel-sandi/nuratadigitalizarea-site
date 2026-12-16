# nuratadigitalizarea.ro

Site-ul static (HTML/CSS/JS + `trimite.php` pentru formulare), găzduit pe Hetzner Webhosting.

| Folder din repo | Unde ajunge pe server |
|---|---|
| `site/` | `public_html/nuratadigitalizarea.ro/site` (document root) |
| `private/` | `public_html/nuratadigitalizarea.ro/private` (setări SMTP, mesaje; blocat din browser) |

## Publicare

Orice modificare pe `main` se publică automat prin GitHub Actions (`.github/workflows/deploy.yml`), prin SFTP.
Se poate porni și manual: **Actions → Publicare pe Hetzner → Run workflow**.

- În `site/`, fișierele șterse din repo se șterg și de pe server (cu excepția `.well-known/`).
- În `private/` nu se șterge nimic; folderul `private/mesaje/` (mesajele primite) nu e în repo și nu e atins.
- Publicarea scrie doar în `public_html/nuratadigitalizarea.ro/`; dacă folderele `site` sau `private` lipsesc, se oprește.

## Secrete (Settings → Secrets and variables → Actions)

| Secret | Ce conține |
|---|---|
| `FTP_HOST` | serverul, ex. `www781.your-server.de` |
| `FTP_USER` | utilizatorul FTP principal din konsoleH |
| `FTP_PASSWORD` | parola FTP |
| `SMTP_PASS` | tokenul SMTP Proton pentru `contact@nuratadigitalizarea.ro` (pus în `config.php` doar la publicare) |

Variabile opționale (tab-ul **Variables**): `DEPLOY_PROTOCOL` = `sftp` (implicit) sau `ftps`; `DEPLOY_PORT` = `22` / `21`.

## Platforma de e-learning (Moodle)

`academie.nuratadigitalizarea.ro` → `public_html/nuratadigitalizarea.ro/academie` (Moodle 4.5 LTS), date în `public_html/nuratadigitalizarea.ro/moodledata` (în afara oricărui document root).

Fișierele Moodle se urcă o singură dată, manual: **Actions → Instalare Moodle (academie) → Run workflow** (`.github/workflows/moodle.yml`). Workflow-ul nu șterge nimic și se oprește dacă `academie/config.php` există deja. Moodle nu este în repo; actualizările se fac din Moodle sau cu o versiune nouă a workflow-ului.

## Securitate (dec 2026)

- `site/.htaccess` trimite headerele HSTS, CSP, Permissions-Policy și celelalte. CSP permite un singur script inline,
  cel din `<head>` care aplică modul zi/noapte, prin hash-ul lui `sha256`. Dacă schimbați acel script, recalculați hash-ul:
  `printf "%s" "<conținutul scriptului>" | openssl dgst -sha256 -binary | base64`.
- `trimite.php` limitează numele și lungimea câmpurilor și șterge copiile mesajelor mai vechi de 24 de luni.
- `academie-config/.htaccess` se urcă pe Moodle DOAR manual: Actions → **Securitate academie (.htaccess)** → Run workflow.
  Vechiul fișier rămâne pe server ca `academie/.htaccess.bak-<data>`.

### Cont FTP dedicat

Publicarea poate folosi contul FTP suplimentar, limitat la `public_html/nuratadigitalizarea.ro`.
În Settings → Secrets and variables → Actions: secretele `FTP_USER` / `FTP_PASSWORD` = contul dedicat,
variabilele `DEPLOY_BASE` = `.` și `DEPLOY_PROTOCOL` = `ftps` (certificatul serverului e verificat).
Fără aceste variabile, publicarea merge ca înainte, cu contul principal.

## Copie automată a bazei Moodle (Cloudflare R2)

1. **Pe server**: pachetul Hetzner permite **un singur Cronjob**, așa că cronul konsoleH rulează
   `private/cron.php` la 5 minute (`/usr/bin/php82 /public_html/nuratadigitalizarea.ro/private/cron.php`).
   Acesta face o dată pe zi, prima rulare după 03:00, copia bazei (`private/backup-moodle.php`) și
   apoi, de fiecare dată, cronul Moodle (`academie/admin/cli/cron.php`). O copie eșuată nu oprește
   cronul Moodle. Copiile: `private/backup/moodle-AAAAMMZZ-HHMMSS.sql.gz` (+ `.sha256`), ultimele 3,
   jurnal în `private/backup/jurnal.txt`. Datele de conectare vin din `academie/config.php`.
   Folosește `mysqldump` dacă e permis, altfel exportă din PHP.
2. **Lunar** (workflow „Copie Moodle în R2”, pe 2 ale lunii + manual): ia cea mai nouă copie,
   verifică (max. 10 zile, sha256, ≥100 tabele), o pune în `.7z` criptat AES-256 și o urcă în R2
   la `moodle/` (bucket `nrd-backup-moodle`, jurisdicție UE). Regula de ciclu de viață din bucket șterge fișierele mai vechi de 400 de zile.
3. Secrete necesare: doar `R2_ACCESS_KEY_ID` și `R2_SECRET_ACCESS_KEY` (cheia R2 `backup-moodle-github`,
   limitată la bucketul `nrd-backup-moodle`). Opțional `BACKUP_PASSWORD` (min. 16 caractere): atunci
   copia urcă într-un `.7z` criptat. Contul, bucketul și jurisdicția (UE) sunt scrise în workflow.
4. **Restaurare:** descarcă fișierul din R2 (dacă e `.7z`, deschide-l cu Keka/7-Zip și parola) → importă `.sql.gz`
   în phpMyAdmin (sau `zcat fișier.sql.gz | mysql baza`).
