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
