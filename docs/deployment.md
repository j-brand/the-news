# Deployment (VPS ohne Docker)

Zielsystem: kleiner VPS (z. B. netcup VPS nano, 2 vCore, 2 GB RAM), auf dem bereits eine andere
Anwendung samt PostgreSQL läuft. the-news soll daneben mit möglichst wenig RAM auskommen.

## Laufzeit-Komponenten

| Komponente                                    | Zweck                                     | RAM (Richtwert)                                      |
| --------------------------------------------- | ----------------------------------------- | ---------------------------------------------------- |
| nginx                                         | HTTPS, statische Dateien, PHP-FPM         | ~10 MB (oft schon vorhanden)                         |
| PHP-FPM 8.4, Pool `the-news`, `pm = ondemand` | Web-Requests                              | 0 MB im Leerlauf, ~40–60 MB pro aktivem Kind         |
| `queue:work` (systemd)                        | Feed-Abrufe, Volltext, Benachrichtigungen | ~60–80 MB                                            |
| Cron `schedule:run` (jede Minute)             | stößt fällige Abrufe an                   | kurzlebig, ~0 MB im Leerlauf                         |
| PostgreSQL (bestehende Instanz)               | Daten, Suche, Queue, Cache                | kein zusätzlicher Server, nur eine weitere Datenbank |

Kein Redis, kein Horizon, kein Node-Prozess zur Laufzeit (Assets werden gebaut ausgeliefert).

## PHP

Benötigte Erweiterungen: `pdo_pgsql`, `intl`, `mbstring`, `dom`/`xml`, `curl`, `gd`, `bcmath`, `zip`.

Eigener FPM-Pool `/etc/php/8.4/fpm/pool.d/the-news.conf` (nicht den Pool der anderen App teilen):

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
```

OPcache aktiv lassen (`opcache.memory_consumption=64` reicht für beide Apps meist aus).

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
MemoryMax=192M
Nice=10

[Install]
WantedBy=multi-user.target
```

`--max-time` beendet den Worker stündlich, systemd startet ihn neu (gegen schleichendes Speicherwachstum).

## Scheduler

Crontab des Benutzers `the-news`:

```
* * * * * cd /var/www/the-news && php artisan schedule:run >> /dev/null 2>&1
```

Der Scheduler startet: `feeds:dispatch-due` (minütlich), `entries:purge` (03:30), `maintenance:prune`
(03:45) und `queue:prune-failed` (täglich, behält eine Woche).

## Backup

Täglicher Dump der Datenbank, 14 Tage aufbewahrt (Crontab des Benutzers `the-news`, `~/.pgpass` mit
dem Passwort, Rechte 600):

```
15 3 * * * pg_dump -Fc -h 127.0.0.1 -U the_news the_news > ~/backups/the-news-$(date +\%F).dump && find ~/backups -name 'the-news-*.dump' -mtime +14 -delete
```

Wiederherstellen: `pg_restore -c -d the_news ~/backups/the-news-YYYY-MM-DD.dump`. Die VAPID-Schlüssel
aus der `.env` gehören mit ins Backup, sonst müssen alle Geräte Push neu aktivieren.

## .env (Produktion, Auszug)

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://news.example.de
APP_LOCALE=de

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_DATABASE=the_news
DB_USERNAME=the_news

QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=file
SESSION_LIFETIME=43200
SESSION_SECURE_COOKIE=true

# Web Push: einmalig `php artisan webpush:vapid` (schreibt die Schlüssel in .env)
VAPID_SUBJECT="${APP_URL}"
VAPID_PUBLIC_KEY=…
VAPID_PRIVATE_KEY=…

# Telegram-Bot für Regel-Benachrichtigungen (über @BotFather anlegen)
TELEGRAM_BOT_TOKEN=…

# Optional: YouTube Data API v3, falls die Kanalseite beim Auflösen von @handles nichts liefert
YOUTUBE_API_KEY=
```

Die VAPID-Schlüssel nach dem ersten Einrichten nicht mehr ändern: Sonst müssen alle Geräte die
Benachrichtigungen neu aktivieren.

## nginx

Server-Block `/etc/nginx/sites-available/the-news` (Zertifikat z. B. per certbot):

```nginx
server {
    listen 443 ssl http2;
    server_name news.example.de;
    root /var/www/the-news/public;

    ssl_certificate     /etc/letsencrypt/live/news.example.de/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/news.example.de/privkey.pem;

    index index.php;
    charset utf-8;
    client_max_body_size 10m;   # OPML-Upload

    # Gebaute Assets haben Hashes im Namen und dürfen ewig gecacht werden.
    location /build/ {
        expires max;
        add_header Cache-Control "public, immutable";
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
    return 301 https://$host$request_uri;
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
übertragen; `pnpm install` + Vite braucht kurzzeitig mehrere hundert MB.

## Noch offen

- Domain und Zertifikat.
