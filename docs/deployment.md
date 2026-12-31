# Deployment (VPS ohne Docker)

Für den Produktionsserver, der per Ansible eingerichtet wird, ist
[ansible-uebergabe.md](ansible-uebergabe.md) maßgeblich (Release-Verzeichnisse wie bei The Tutor).
Dieses Dokument beschreibt dieselben Anforderungen für eine Einrichtung von Hand.

Zielsystem: netcup VPS nano G11s (2 vCore, 2 GB RAM, kein Swap ab Werk), auf dem bereits The Tutor
(`the-tutor`) mit nginx, PHP-FPM 8.5 und PostgreSQL 18 läuft. the-news nutzt dieselben Versionen
(PHP 8.5, PostgreSQL 18, Node 24 für den Build) und soll daneben mit möglichst wenig RAM auskommen.

## Laufzeit-Komponenten

| Komponente                                    | Zweck                                     | RAM (Richtwert)                                      |
| --------------------------------------------- | ----------------------------------------- | ---------------------------------------------------- |
| nginx                                         | HTTPS, statische Dateien, PHP-FPM         | ~10 MB (oft schon vorhanden)                         |
| PHP-FPM 8.5, Pool `the-news`, `pm = ondemand` | Web-Requests                              | 0 MB im Leerlauf, ~40–60 MB pro aktivem Kind         |
| `queue:work` (systemd)                        | Feed-Abrufe, Volltext, Benachrichtigungen | ~60–80 MB                                            |
| Cron `schedule:run` (jede Minute)             | stößt fällige Abrufe an                   | kurzlebig, ~0 MB im Leerlauf                         |
| PostgreSQL (bestehende Instanz)               | Daten, Suche, Queue, Cache                | kein zusätzlicher Server, nur eine weitere Datenbank |

Kein Redis, kein Horizon, kein Node-Prozess zur Laufzeit (Assets werden gebaut ausgeliefert).

## Speicher neben The Tutor

The Tutor belegt mit zwei Queue-Workern (`tutor-queue`, `tutor-queue-ai`), PHP-FPM und PostgreSQL den
größeren Teil der 2 GB; sein wöchentlicher Sync (montags 04:00 UTC) braucht bis zu 1 GB zusätzlich. Ohne
Swap kann dann der OOM-Killer zuschlagen. Deshalb einmalig eine Swap-Datei anlegen (als Puffer, nicht
als Dauerzustand):

```
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
echo 'vm.swappiness = 10' | sudo tee /etc/sysctl.d/90-swappiness.conf && sudo sysctl --system
```

Die nächtlichen Jobs von the-news liegen vor 03:00 UTC (siehe [Scheduler](#scheduler)), damit sie
nicht mit Sicherung, Aufräumen und Sync von The Tutor (03:30–04:00 UTC) zusammenfallen.

## PHP

PHP 8.5 wie The Tutor: dieselbe Installation (`php8.5-fpm` und CLI), nur ein eigener Pool.
Benötigte Erweiterungen: `pdo_pgsql`, `intl`, `mbstring`, `dom`/`xml`, `curl`, `gd`, `bcmath`, `zip`
(The Tutor braucht dieselben, sie sind also schon da; für `queue:work` außerdem `pcntl` und `posix`).

Eigener FPM-Pool `/etc/php/8.5/fpm/pool.d/the-news.conf` (nicht den Pool von The Tutor teilen):

```ini
[the-news]
user = the-news
group = www-data
listen = /run/php/the-news.sock
listen.owner = www-data
listen.group = www-data

pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 30s
pm.max_requests = 300

php_admin_value[memory_limit] = 128M
; Archiv-Import in der Verwaltung bis 12 MB
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 16M
```

OPcache ist ab PHP 8.5 fest eingebaut; `opcache.memory_consumption=64` reicht für beide Apps meist aus.
Nach Änderungen am Pool: `sudo systemctl reload php8.5-fpm`.

## PostgreSQL (bestehende Instanz mitbenutzen)

Die App setzt für ihre Verbindung die Sitzungszeitzone `UTC` (`config/database.php`). Die Zeitzone der
bestehenden Instanz darf also bleiben, wie sie ist.

Einmalig als Superuser, weil `unaccent` Superuser-Rechte braucht:

```sql
CREATE ROLE the_news LOGIN PASSWORD '…';
CREATE DATABASE the_news OWNER the_news;
\c the_news
CREATE EXTENSION IF NOT EXISTS unaccent;
```

Danach legt `php artisan migrate --force` alles Weitere an.
Falls die Instanz knapp konfiguriert ist: the-news braucht nur wenige Verbindungen (FPM-Kinder + 1 Worker + Cron), `max_connections` muss dafür nicht erhöht werden.

## Queue-Worker als systemd-Dienst

`/etc/systemd/system/the-news-queue.service`:

```ini
[Unit]
Description=the-news queue worker
After=network.target postgresql.service

[Service]
User=the-news
Group=www-data
WorkingDirectory=/var/www/the-news
ExecStart=/usr/bin/php artisan queue:work --queue=fetch,notifications,fulltext,default --sleep=3 --max-time=3600 --memory=128
Restart=always
RestartSec=5
TimeoutStopSec=960
MemoryMax=192M
Nice=10

[Install]
WantedBy=multi-user.target
```

`--max-time` beendet den Worker stündlich, systemd startet ihn neu (gegen schleichendes Speicherwachstum).

`TimeoutStopSec=960` passt zum längsten Job (`ImportArchiveJob`, Timeout 900 s) und zu `retry_after` (960 s in
`config/queue.php`): Bei `systemctl stop`/`restart` oder einem Neustart des Servers beendet der Worker auf SIGTERM erst
den laufenden Job. Mit dem Standardwert (90 s) würde systemd einen laufenden Archiv-Import per SIGKILL abbrechen. Im
ungünstigsten Fall verzögert das ein Herunterfahren um bis zu 16 Minuten; meist läuft gerade nur ein kurzer Feed-Abruf.

## Scheduler

Crontab des Benutzers `the-news`:

```
* * * * * cd /var/www/the-news && php artisan schedule:run >> /dev/null 2>&1
```

Der Scheduler startet (alle Zeiten UTC, wie Server und The Tutor): `feeds:dispatch-due` (minütlich),
`entries:expire` (:05/:20/:35/:50), `ai:enrich` (alle 10 min) und `ai:digest` (:10/:25/:40/:55; die
drei nicht zwischen 03:30 und 04:30; die KI-Befehle tun ohne `ANTHROPIC_API_KEY` nichts),
`cinema:refresh` (05:20, 09:20, 13:20, 17:20), `cinema:releases` (01:40) und `cinema:notify` (alle 15 min außer
02:00–04:30; die drei tun ohne `THENEWS_CINEMA_URL` nichts), `entries:purge` (02:30), `maintenance:prune` (02:45), `websub:renew` (02:50) und `queue:prune-failed`
(täglich 00:00, behält eine Woche). The Tutor belegt 03:30–04:00 (Sicherung, Aufräumen, Sync montags 04:00);
neue nächtliche Jobs deshalb nicht in dieses Fenster legen.

## Backup

Täglicher Dump der Datenbank, 14 Tage aufbewahrt (Crontab des Benutzers `the-news`, `~/.pgpass` mit
dem Passwort, Rechte 600):

```
15 2 * * * pg_dump -Fc -h 127.0.0.1 -U the_news the_news > ~/backups/the-news-$(date +\%F).dump && find ~/backups -name 'the-news-*.dump' -mtime +14 -delete
```

Wiederherstellen: `pg_restore -c -d the_news ~/backups/the-news-YYYY-MM-DD.dump`. Die VAPID-Schlüssel
aus der `.env` gehören mit ins Backup, sonst müssen alle Geräte Push neu aktivieren.

## .env (Produktion, Auszug)

```
APP_NAME="The News"
APP_ENV=production
APP_DEBUG=false
APP_KEY=                          # einmalig `php artisan key:generate`, danach nie ändern
APP_URL=https://news.example.de   # exakt, ohne Schrägstrich am Ende (Links in Mails, Bild-Proxy)
APP_LOCALE=de

# nginx liefert die App direkt aus: kein vertrauter Proxy, sonst könnten Clients ihre IP fälschen
# (Login-Drosselung). Nur auf der Entwicklungs-VM hinter ihrem Reverse Proxy gesetzt.
TRUSTED_PROXIES=

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=the_news
DB_USERNAME=the_news
DB_PASSWORD=…

QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=file
SESSION_LIFETIME=43200
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

# Mail für E-Mail-Bestätigung und Passwort-Reset (z. B. dasselbe Postfach wie The Tutor, smtps/465)
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=…
MAIL_PORT=465
MAIL_USERNAME=…
MAIL_PASSWORD=…
MAIL_FROM_ADDRESS=news@example.de
MAIL_FROM_NAME="${APP_NAME}"

# Web Push: einmalig `php artisan webpush:vapid` (schreibt die Schlüssel in .env)
VAPID_SUBJECT="${APP_URL}"
VAPID_PUBLIC_KEY=…
VAPID_PRIVATE_KEY=…

# Telegram-Bot für Regel-Benachrichtigungen (über @BotFather anlegen)
TELEGRAM_BOT_TOKEN=…

# Optional: YouTube Data API v3, falls die Kanalseite beim Auflösen von @handles nichts liefert
YOUTUBE_API_KEY=

# Optional: Claude-API-Key (console.anthropic.com) für Bündeln, Relevanz und Lagebild.
# Ohne Key bleiben die KI-Schalter wirkungslos; Modelle und Monatsbudget stehen in der Verwaltung unter „Claude“.
ANTHROPIC_API_KEY=

# Optional: Bereich „Kino“ im Reader (Kinostarts in Deutschland, Programm dieses Kinos). Ohne Adresse gibt es ihn nicht.
THENEWS_CINEMA_NAME=
THENEWS_CINEMA_URL=

# Optional: API-Schlüssel von TMDB (der kurze, nicht der Lesezugriffstoken) für Plakate und Beschreibungen
TMDB_API_KEY=
```

Das Kinoprogramm wird aus der Website des Kinos gelesen (`CinemaPageParser`); der Parser passt nur zu dem
Baukasten, für den er geschrieben ist. Nach dem ersten Eintragen einmal `php artisan cinema:releases` und
`php artisan cinema:refresh` ausführen, sonst füllt sich der Bereich erst mit dem nächsten Zeitplan.

Die VAPID-Schlüssel nach dem ersten Einrichten nicht mehr ändern: Sonst müssen alle Geräte die
Benachrichtigungen neu aktivieren.

## Erster Start

Einmalig als Benutzer `the-news`, die Schlüssel vor dem ersten Deploy (siehe unten), weil
`php artisan optimize` die Konfiguration samt `.env` zwischenspeichert:

```
php artisan key:generate
php artisan webpush:vapid
# … erster Deploy (Ablauf je Deploy) …
php artisan app:create-user --admin   # fragt Name, E-Mail und Passwort; die Adresse gilt als bestätigt
```

Es gibt keine öffentliche Registrierung; weitere Benutzer legt ebenfalls `app:create-user` an (ohne
`--admin` sehen sie die globalen Admin-Bereiche nicht). Danach im Reader-Menü unter „Konto“ 2FA oder einen
Passkey einrichten. **Kein `db:seed`:** Der DemoSeeder legt in Produktion nichts an, er ist nur für
die Entwicklung.

## nginx

Server-Block `/etc/nginx/sites-available/the-news`, neben dem von The Tutor:

- **Kein `default_server`:** The Tutor fängt unbekannte Hosts und IP-Aufrufe mit seiner eigenen Regel ab;
  ein `default_server` hier würde sie aushebeln.
- **Zertifikat** wie bei The Tutor per certbot im Webroot-Verfahren (`/var/www/letsencrypt`): zuerst nur den
  Port-80-Block ausliefern, Zertifikat holen, dann den 443-Block aktivieren.
- Neuere nginx-Versionen wollen statt `http2` am `listen` die Direktive `http2 on;` im `server`-Block.

```nginx
server {
    listen 443 ssl http2;
    server_name news.example.de;
    root /var/www/the-news/public;

    ssl_certificate     /etc/letsencrypt/live/news.example.de/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/news.example.de/privkey.pem;

    # Die übrigen Security-Header (CSP mit Nonce, X-Frame-Options usw.) setzt die App.
    add_header Strict-Transport-Security "max-age=31536000" always;

    index index.php;
    charset utf-8;
    client_max_body_size 16m;   # Archiv-Import bis 12 MB

    # Gebaute Assets haben Hashes im Namen und dürfen ewig gecacht werden.
    location /build/ {
        expires max;
        add_header Cache-Control "public, immutable";
        # add_header in einer location ersetzt die des server-Blocks: HSTS hier wiederholen.
        add_header Strict-Transport-Security "max-age=31536000" always;
        try_files $uri =404;
    }

    # Reader (/, /r/*), API (/api/v1), Bild-Proxy (/img/*), Admin und Login laufen über Laravel.
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/the-news.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}

server {
    listen 80;
    server_name news.example.de;

    location ^~ /.well-known/acme-challenge/ {
        root /var/www/letsencrypt;
    }

    location / {
        return 301 https://$host$request_uri;
    }
}
```

Der Bild-Proxy setzt selbst `Cache-Control: immutable`, nginx muss dafür nichts tun.

**PWA:** Der Service Worker entsteht beim Build als `public/build/sw.js` und wird von Laravel unter
`/sw.js` ausgeliefert (mit `Service-Worker-Allowed: /` und `Cache-Control: no-cache`). nginx braucht
dafür keinen eigenen `location`-Block, solange es keine Datei `public/sw.js` gibt. Service Worker,
Installation und Background Sync funktionieren nur über HTTPS (oder `localhost`).

## Ablauf je Deploy

```
git pull
composer install --no-dev --optimize-autoloader
pnpm install --frozen-lockfile && pnpm run build   # oder lokal bauen und public/build hochladen
php artisan migrate --force
php artisan filament:upgrade      # veröffentlicht die Filament-Assets (nicht im Repo)
php artisan optimize
php artisan filament:optimize
php artisan queue:restart
```

Tipp für 2 GB RAM: Den Frontend-Build lieber lokal (oder in CI) machen und nur `public/build`
übertragen; `pnpm install` + Vite braucht kurzzeitig mehrere hundert MB. Auf dem Server baut Node 24
(wie bei The Tutor); `pnpm` kommt per `corepack enable` oder `npm install --global pnpm@12`.

## Noch offen

- Domain und Zertifikat.
