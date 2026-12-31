# the-news: Eckpunkte für den Server (Ansible)

Privater RSS-Reader (Laravel 13, Vue-PWA, Filament-Admin). Läuft auf **demselben VPS wie The Tutor**
und folgt dessen Konventionen. Repo: `https://github.com/j-brand/the-news.git` (öffentlich, kein
Deploy-Key), Branch `main`. Details zur App: [deployment.md](deployment.md).

## Vom Tutor mitbenutzen (nichts neu installieren)

- PHP 8.5 (FPM + CLI), PostgreSQL 18, nginx, certbot (Webroot `/var/www/letsencrypt`), Node 24 +
  Composer für den Build, Zeitzone UTC.
- Release-Layout wie `/srv/tutor`: `/srv/the-news/{releases,current,shared}`, `.env` und `storage` aus
  `shared` verlinkt, 3 Releases behalten.
- Catch-all-`default_server` und nginx-Zone `auth` des Tutors; Offsite-Backup (rsync) des Tutors.

## Neu

- **Swap** 2 GB (`vm.swappiness=10`) für den ganzen Server: 2 GB RAM, Tutor-Sync braucht montags bis 1 GB.
- **Systemnutzer** `the-news` (ohne Shell).
- **PostgreSQL:** Rolle und DB `the_news`, als Superuser `CREATE EXTENSION unaccent` in `the_news`.
- **FPM-Pool** `the-news`, eigener Socket, `pm = ondemand`, `max_children = 3`, `memory_limit 128M`,
  Uploads 16M.
- **systemd** `the-news-queue`: `php artisan queue:work --queue=fetch,notifications,fulltext,default
  --sleep=3 --max-time=3600 --memory=128`, `MemoryMax=192M`, `Restart=always`, `TimeoutStopSec=960`
  (der Worker beendet auf SIGTERM erst den laufenden Job; längster Job ist der Archiv-Import mit 900 s).
  Die Claude-Jobs (`default`) laufen bis 240 s; das Anthropic-SDK belegt im Worker nach dem ersten Aufruf
  rund 11 MB zusätzlich (bis zum stündlichen Neustart), unter `--memory=128` bleibt genug Luft.
- **Cron** (`/etc/cron.d/the-news`): `schedule:run` jede Minute; `pg_dump` 02:15 nach
  `/var/backups/the-news`, 14 Tage, mit ins Offsite-Backup.
- **nginx:** eigener Server-Block, kein `default_server`, HSTS, `client_max_body_size 16m`,
  `$realpath_root`, `limit_req zone=auth` auf `login|two-factor-challenge|forgot-password|reset-password|user/confirm-password|passkeys/login`.
  Keine CSP in nginx (setzt die App).
- **pnpm 12** global (`npm install --global pnpm@12`).

## Deploy

clone → `storage`/`.env` verlinken → `composer install --no-dev -o` → `pnpm install --frozen-lockfile
&& pnpm run build`, `node_modules` löschen → `migrate --force` → `optimize` + `filament:optimize` →
`current` umschalten → **FPM reload** (Tutor hat `opcache.validate_timestamps=0`) → `queue:restart`.
Nicht parallel zu einem Tutor-Deploy und nicht montags 04:00.

## .env / Vault

- Einmalig lokal erzeugen, **nie ändern:** `APP_KEY` (`key:generate --show`), VAPID
  (`webpush:vapid --show`).
- Produktion: `APP_NAME="The News"`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<domain>`,
  `TRUSTED_PROXIES=` (leer), `LOG_STACK=daily`, `LOG_LEVEL=warning`, `QUEUE_CONNECTION=database`,
  `CACHE_STORE=database`, `SESSION_DRIVER=file`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`.
- Mail über SMTP (smtps/465, gern das Postfach des Tutors). Optional `TELEGRAM_BOT_TOKEN`,
  `YOUTUBE_API_KEY`, `ANTHROPIC_API_KEY` (Claude; Secret, gehört in den Vault). `THENEWS_ALLOW_PRIVATE_HOSTS` nie setzen.
- Optional, kein Secret: `THENEWS_CINEMA_NAME` und `THENEWS_CINEMA_URL` (Bereich „Kino“; ohne URL aus). Danach
  einmal `cinema:releases` und `cinema:refresh` ausführen. Ausgehend: Kino-Website, `query.wikidata.org`,
  `api.kinocheck.com`. Optional dazu `TMDB_API_KEY` (Secret, gehört in den Vault; Plakate, ausgehend
  `api.themoviedb.org` und `image.tmdb.org`).

## Zeitfenster (UTC)

the-news nachts 01:40 (Kinostarts) und 02:15–02:50, Tutor 03:30–04:30 (montags Sync). Wartung/Neustarts nicht 03:30–04:30.

## Netz

Eingehend nur 80/443. Ausgehend HTTP/HTTPS zu beliebigen Hosts (Feeds), SMTP 465, Push-Dienste
(FCM, Mozilla, Apple, Windows), `api.telegram.org`.

## Nach dem ersten Deploy

`php artisan app:create-user --admin` (als `the-news`). Kein `db:seed`. Prüfen: `/up` = 200,
`artisan about --only=environment`, `systemctl status the-news-queue`, Admin-Dashboard „Betrieb“.
