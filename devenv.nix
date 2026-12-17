{ pkgs, lib, config, ... }:

# Local development on the NixOS dev VM (replaces Sail; production is unchanged, see docs/deployment.md).
# Needs devenv >= 2.3, direnv + nix-direnv (`direnv allow` once).
#
#   devenv up -d                     Postgres 18 (127.0.0.1:54330), Mailpit (SMTP 127.0.0.1:1027, UI http://127.0.0.1:8027),
#                                    app (port 3010, all interfaces: reverse proxy), queue, scheduler
#   devenv processes start vite      Vite dev server (port 3011), only when needed (public/hot changes what pages load)
#   devenv processes list|logs <name>|restart <name>|stop <name>
#   devenv down                      stops everything
#   psql                             superuser (your OS user) over the socket, database the_news
#   capped 1G 100% <command>         runs a command with a memory/CPU cap
#
# .env stays Laravel's alone: devenv never exports DB_*, APP_*, MAIL_* (a real environment variable would beat
# phpunit.xml's DB_DATABASE=testing and let RefreshDatabase wipe the_news).
let
  appPort = 3010;
  vitePort = 3011;
  dbPort = 54330;
  mailSmtpPort = 1027;
  mailUiPort = 8027;

  # PHP 8.5 as in production (docs/deployment.md, same VPS as the-tutor) and CI. nixpkgs' default extension
  # set has everything composer.lock asks for (bcmath, intl, pdo_pgsql, zip, dom, curl …).
  php = pkgs.php85.buildEnv {
    extensions = { enabled, all }: enabled;
    # Without a php.ini nix PHP has memory_limit 128M (PHPStan needs more) and 2M uploads (OPML imports).
    extraConfig = ''
      memory_limit = 1G
      upload_max_filesize = 20M
      post_max_size = 20M
      variables_order = EGPCS
      date.timezone = UTC
    '';
  };

  # A process in its own cgroup: a runaway job is OOM-killed alone instead of taking the VM (no swap)
  # and the other projects on it down.
  capped = memory: cpu: command: "exec capped ${memory} ${cpu} ${command}";

  # Workers on a fresh database (before the first `php artisan migrate`) wait instead of crashing until devenv gives up.
  afterMigrations = command: ''
    until php artisan migrate:status --no-interaction >/dev/null 2>&1; do sleep 5; done
    ${command}
  '';

  # Readiness of a long-running artisan command: its PHP process (inside the capped scope) is up. Matches only
  # this project's checkout, the-tutor runs workers too.
  workerRunning = command: "pgrep -u \"$(id -u)\" -f ${lib.escapeShellArg "^[^ ]*/bin/php artisan ${command}"} | xargs -r -I{} readlink /proc/{}/cwd | grep -qx ${lib.escapeShellArg config.devenv.root}";

  # Workers exit on their own (--max-time, queue:restart) and are started again. devenv 2.4 reads `max = null`
  # as its default of 5 and, without a window, counts restarts over the whole run: the hourly worker stopped
  # for good after five hours. A window only stops a crash loop.
  workerRestart = { on = "always"; max = 5; window = 300; };
in
{
  dotenv.disableHint = true;

  languages.php = {
    enable = true;
    package = php;
    lsp.enable = false;
  };

  languages.javascript = {
    enable = true;
    package = pkgs.nodejs_24; # as CI and the production build; vite-plus needs ^22.18, ^24.11 or >= 26
    pnpm.enable = true;
  };

  packages = [
    pkgs.coreutils
    pkgs.gzip
    pkgs.procps
    # For Claude Code's Playwright MCP server (.mcp.json): it drives nixpkgs' Chromium, its own downloaded
    # browsers do not run on NixOS.
    pkgs.chromium
  ];

  # Postgres sorts like production (en_US.UTF-8); devenv's default is C.
  env.LOCALE_ARCHIVE = "${pkgs.glibcLocales.override { allLocales = false; locales = [ "en_US.UTF-8/UTF-8" ]; }}/lib/locale/locale-archive";

  services.postgres = {
    enable = true;
    package = pkgs.postgresql_18; # unaccent is contrib, part of the server package
    listen_addresses = "127.0.0.1";
    port = dbPort;
    createDatabase = false; # role and databases come from the task news:db-roles
    initdbArgs = [ "--locale=en_US.UTF-8" "--encoding=UTF8" ];
    settings = {
      timezone = "UTC";
      log_timezone = "UTC";
      shared_buffers = "128MB";
      work_mem = "8MB";
    };
    # The socket sits in $DEVENV_RUNTIME (0700, only this user): trust there, passwords over TCP.
    hbaConf = ''
      local all all              trust
      host  all all 127.0.0.1/32 scram-sha-256
      host  all all ::1/128      scram-sha-256
    '';
  };

  # psql/pg_dump in the shell: superuser over the socket, straight into the app database.
  env.PGHOST = "${config.env.DEVENV_RUNTIME}/postgres";
  env.PGDATABASE = "the_news";

  services.mailpit = {
    enable = true;
    smtpListenAddress = "127.0.0.1:${toString mailSmtpPort}";
    uiListenAddress = "127.0.0.1:${toString mailUiPort}";
  };

  # The app role (DB_USERNAME, no superuser, as in production) owns the_news and testing. Idempotent, so it runs
  # on every `devenv up` and also picks up a changed DB_PASSWORD. Alone: `devenv tasks run news:db-roles`.
  # unaccent is a trusted extension: the database owner may create it, the migrations need no superuser.
  tasks."news:db-roles" = {
    description = "Create the app role and its databases";
    after = [ "devenv:processes:postgres" ];
    exec = ''
      set -euo pipefail
      cd ${lib.escapeShellArg config.devenv.root}
      env_file=.env; [ -f "$env_file" ] || env_file=.env.example
      from_env() {
        local value
        value="$(sed -n "s/^$1=//p" "$env_file" | tail -n 1)"
        value="''${value%\"}"; value="''${value#\"}"
        echo "''${value:-$2}"
      }
      app_user="$(from_env DB_USERNAME the_news)"
      app_password="$(from_env DB_PASSWORD password)"
      app_database="$(from_env DB_DATABASE the_news)"

      until pg_isready --quiet; do sleep 1; done

      psql -v ON_ERROR_STOP=1 --no-psqlrc --quiet --dbname postgres \
        -v app_user="$app_user" -v app_password="$app_password" <<'SQL'
      SELECT format('CREATE ROLE %I LOGIN', :'app_user')
      WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = :'app_user')\gexec
      ALTER ROLE :"app_user" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD :'app_password';
      SQL

      for database in "$app_database" testing; do
        psql -v ON_ERROR_STOP=1 --no-psqlrc --quiet --dbname postgres \
          -v database="$database" -v app_user="$app_user" <<'SQL'
      SELECT format('CREATE DATABASE %I OWNER %I', :'database', :'app_user')
      WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'database')\gexec
      ALTER DATABASE :"database" OWNER TO :"app_user";
      SQL
      done
      echo "news:db-roles: $app_user owns $app_database and testing."
    '';
  };

  processes = {
    # All interfaces: the reverse proxy (APP_URL) reaches the VM on this port; the NixOS firewall has to open it.
    # --no-reload, otherwise `artisan serve` ignores PHP_CLI_SERVER_WORKERS (then .env changes need a restart).
    app = {
      exec = capped "1G" "200%" "php artisan serve --no-reload --host=0.0.0.0 --port=${toString appPort}";
      ports.http.allocate = appPort;
      env.PHP_CLI_SERVER_WORKERS = "4"; # the reader loads images through /img in parallel
      after = [ "news:db-roles" ];
    };

    # Behind the proxy too when THENEWS_VITE_URL is set (vite.config.ts). Started by hand: `devenv processes start vite`.
    vite = {
      exec = "exec pnpm run dev --host 0.0.0.0 --port ${toString vitePort} --strictPort";
      ports.http.allocate = vitePort;
      start.enable = false;
    };

    # One worker for all queues, as in production. After code changes: `php artisan queue:restart`.
    queue = {
      exec = afterMigrations (capped "768M" "100%" "php artisan queue:work --queue=fetch,notifications,fulltext,default --sleep=3 --max-time=3600");
      # Without a probe devenv shows "starting" forever after the worker restarted itself (queue:restart, --max-time).
      ready.exec = workerRunning "queue:work --queue=fetch,notifications,fulltext,default";
      after = [ "news:db-roles" ];
      restart = workerRestart;
      shutdown.grace = 30;
    };

    # Starts the feed fetches (routes/console.php); without it no feed updates.
    scheduler = {
      exec = afterMigrations (capped "512M" "50%" "php artisan schedule:work");
      ready.exec = workerRunning "schedule:work";
      after = [ "news:db-roles" ];
      restart = workerRestart;
    };
  };

  # `capped <MemoryMax> <CPUQuota> <command…>`: runs the command in a transient systemd user scope (keeps cwd and
  # environment) and kills whatever is left in it afterwards. SIGTERM and Ctrl+C reach the command as SIGTERM, so
  # queue workers finish their job. Without a user systemd (no session, no linger) it warns and runs uncapped.
  scripts.capped.exec = ''
    memory="$1"; cpu="$2"; shift 2
    # devenv starts its processes without the session's XDG_RUNTIME_DIR/DBUS_SESSION_BUS_ADDRESS.
    export XDG_RUNTIME_DIR="''${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
    if [ ! -S "$XDG_RUNTIME_DIR/systemd/private" ]; then
      echo "capped: no systemd user instance, running without limits" >&2
      exec "$@"
    fi
    unit="news-$(basename "$1")-$$"
    systemd-run --user --scope --quiet --collect --unit="$unit" \
      -p MemoryMax="$memory" -p MemorySwapMax=0 -p CPUQuota="$cpu" -p TasksMax=4096 -- "$@" &
    child=$!
    trap 'kill -TERM "$child" 2>/dev/null' TERM INT HUP
    status=0
    while kill -0 "$child" 2>/dev/null; do
      wait "$child"; status=$?
    done
    systemctl --user kill --signal=SIGKILL "$unit.scope" >/dev/null 2>&1 || true
    exit "$status"
  '';
}
