# 0110 — Deployment: the supported setups and the files people copy

- Status: Proposed
- Date: 2026-12-16

## Context

`0.8.0` should let anyone put SightPress on a real server and keep it running without help. What exists today was
built for development and for our own tests:

- The skeleton's `docker-compose.yml` is a local environment (Mailpit, the MinIO console, Xdebug, the code mounted
  read-write). `docker-compose.multi.yml` runs two app containers for the shared-session and rate-limit checks
  (ADR-0081, ADR-0102), not as a layout to copy.
- The upload and input limits are set once in `.env` and written to PHP and nginx together by `docker/limits.sh`
  (M-5a). On a server without Docker, people edit nginx and `php.ini` by hand, and the two drift apart.
  `system:check --recommend` prints the values the sites' limits need (`Http\Upload\ServerRecommendation`), but as
  one mixed list for `.env`, `php.ini`, nginx, Apache and Caddy.
- The scheduler is a compose service or one crontab line (ADR-0029). Its lock is a file in the project's `var/`, so
  two servers that don't share `var/` both run it, and nothing tells the operator when it has stopped.
- There is no web server config for a host, no PHP-FPM pool, no systemd unit, no health check for a load balancer,
  and no deployment guide beyond *Update SightPress*.

This ADR decides which setups are supported, where the files people copy live, how they get their limits, what the
health check and the scheduler look like with several servers, and what we deliberately don't provide. The files
themselves are written by later tasks (see *Who does what*); this ADR only fixes their names and places.

## Decision

### Four setups, each tested in CI

| Setup | What runs | Who it suits | Tested by |
|---|---|---|---|
| **Laptop** | `bin/sightpress serve` (PHP's built-in server) and SQLite; the scheduler run by hand | Trying SightPress, writing a theme or a module. **Not for production**, and the command and the guide say so | H-3.3 |
| **One server** | nginx + PHP-FPM, the scheduler as a systemd timer, SQLite or a database server | Most sites: one rented server, run by one person or a small team | H-3.2 |
| **Docker Compose** | `docker-compose.prod.yml` on one host, built from the skeleton's Dockerfile | People who already run Docker; the same setup on any host with Docker | H-3.1 |
| **Several servers** | Two or more app servers behind a load balancer, a shared database or Redis store, cloud storage | Busy sites or sites that must stay up while one server is replaced | H-3.4 |

- **One server uses nginx.** Apache (`mod_proxy_fcgi`) and Caddy (`php_fastcgi`) configs are provided and checked on
  every pull request with `apachectl configtest` and `caddy validate`, but the guide and its CI job use nginx. People
  who choose Apache or Caddy get a working file, not a second guide.
- **Docker Compose for production is a separate file**, `docker-compose.prod.yml`, not a profile in
  `docker-compose.yml`. The local file stays simple, and nothing from development (Mailpit, the MinIO console, Xdebug,
  PCOV, dev Composer packages, open debug ports) can leak into production by a forgotten `--profile`. It is used on
  its own (`docker compose -f docker-compose.prod.yml …`), never merged with the local file. It builds a production
  target of the existing `docker/php/Dockerfile`.
- **Several servers build on the compose multi layout** (`docker-compose.multi.yml`, extended by H-3.4) for the CI
  job, and on the one-server files for hosts: every app server gets the same nginx config and PHP-FPM pool; only one
  gets the scheduler.
- **The laptop setup has no file to copy.** `bin/sightpress serve` and its router script are part of core, so they
  update with `composer update`. The router serves `public/` and refuses dotfiles and `sites/`, as the nginx config
  does.

### Windows

SightPress is tested on Linux only. On Windows it runs through Docker Desktop or inside WSL, where the laptop,
one-server and Docker Compose guides apply unchanged. Running PHP for Windows directly may work but is neither
tested nor supported, and no guide covers it.

### Where the files live

All in the skeleton, so every new project has them (`composer create-project` copies the whole skeleton; nothing
under `deploy/` is left out of the archive) and an operator can compare them with the next version's.

| File | For | Filled by |
|---|---|---|
| `deploy/README.md` | What each file is for and which guide uses it | H-3.2 … H-3.5 |
| `deploy/nginx/sightpress.conf` | nginx site for one or several servers | H-3.2 |
| `deploy/apache/sightpress.conf` | Apache virtual host, the same rules | H-3.2 |
| `deploy/caddy/Caddyfile` | Caddy site, the same rules | H-3.2 |
| `deploy/php-fpm/sightpress.conf` | The PHP-FPM pool: user, process sizing, limits, health check | H-3.2 |
| `deploy/systemd/sightpress-scheduler.service` | Runs `bin/sightpress schedule:run` once | H-3.2 |
| `deploy/systemd/sightpress-scheduler.timer` | Starts it every minute, catching up after downtime (`Persistent=true`) | H-3.2 |
| `deploy/logrotate/sightpress` | Keeps nginx's access log 14 days (GD-8) and rotates SightPress's own log when `log.path` is a file | H-3.2 |
| `deploy/github-actions/deploy.yml` | The example deploy workflow (see below) | H-3.5 |
| `docker-compose.prod.yml` | The production compose stack | H-3.1 |

- The files Docker needs stay in `docker/` (the Dockerfile, `entrypoint.sh`, `limits.sh`, the nginx templates); H-3.1
  adds to them rather than duplicating them under `deploy/`.
- The host files assume the project lives in **`/srv/sightpress/current`** (a folder, or a symlink to a release
  folder when the example action deploys), runs as its own system user, and is served from `current/public`. One path
  in every file and guide means the one-server guide and the example action share a layout.
- **The example GitHub Action** (`deploy/github-actions/deploy.yml`) lives outside `.github/workflows`, so it never
  runs in the skeleton itself or in a project made from it until someone copies it there on purpose. It deploys to
  one server over SSH: `composer install --no-dev`, upload with rsync into a new release folder, switch the `current`
  symlink in one step, `bin/sightpress upgrade --yes`, reload PHP-FPM, check the health address, keep the last three
  releases to go back to. Its header and the guide say it is an example to adapt, not a supported service.

### Every limit comes from `.env`

The M-5a design stays the one source: the operator sets `UPLOAD_MAX_SIZE`, `INPUT_MAX_SIZE`, `INPUT_MAX_VARS`,
`MAX_FILE_UPLOADS`, `PHP_MEMORY_LIMIT` and `UPLOAD_TIMEOUT` in `.env`, and everything else is worked out from them.

- **In Docker** (local, production and multi), `docker/limits.sh` writes them to PHP and nginx at start, as today.
- **On a host**, `bin/sightpress system:check --recommend --format=<nginx|apache|caddy|php-ini>` prints a snippet to
  paste: the `client_max_body_size` and timeouts for nginx, `LimitRequestBody` and the timeouts for Apache,
  `request_body` for Caddy, or the `php.ini` / pool lines (`upload_max_filesize`, `post_max_size`, `max_input_vars`,
  `max_file_uploads`, `memory_limit`, `max_input_time`). The values come from the `.env` variables when they are set,
  read with the same defaults and the same rules as `docker/limits.sh` (`post_max_size` is the larger of the form size
  and the file size plus 1 MB), and otherwise from `ServerRecommendation`. The output says which, and warns when a
  value in `.env` is lower than the sites' upload limits need. `--recommend` without `--format` prints what it prints
  today.
- **SightPress writes no web server or PHP config file**, ever: the operator pastes the snippet, reloads the server,
  and `system:check --probe-url=…` confirms the limit the web server really applies (ADR-0050).
- The shipped host files contain the snippet's lines with the default values and a comment naming the command that
  prints them for this install.

### The health check

- **PHP-FPM's own ping**, not an app route. The pool sets `ping.path = /.well-known/sightpress-health` and the web
  server passes only that exact address to PHP-FPM, answering only to loopback and private networks (`127.0.0.0/8`,
  `::1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `fc00::/7`); anyone else gets a 404. Load balancers and
  container platforms ask it there.
- It says one thing: this server's web server and PHP-FPM answer. It doesn't touch the database or the session
  store, so a database that is down doesn't make a load balancer take every server out at once, and the answer
  reveals nothing about the install. `system:check` stays the place for the deep checks.
- **Docker:** the production PHP image gets a `HEALTHCHECK` that asks PHP-FPM's ping directly over FastCGI, and the
  nginx container one that asks the health address; compose's `depends_on` waits for both.
- **Draining a server:** `bin/sightpress maintenance:on --drain` (H-4.2) also writes the marker file `var/drain` on
  the server it runs on, and the shipped nginx, Apache and Caddy configs answer the health address with `503` while
  that file exists. The load balancer takes the server out; visitors already on it are still served. `maintenance:off`
  removes the marker. Plain `maintenance:on` leaves the health check at `200`, so a load balancer doesn't drop every
  server during an update.
- No new frozen URL in the app, nothing for the app to secure, and it works the same on one server and on twenty.

### One scheduler

- `schedule:run` runs **on one server only**: the systemd timer is installed on one host, compose has one
  `scheduler` service, and the several-servers guide says which node runs it.
- As a guard against a second runner, `schedule:run` takes its lock in the shared store when there is one
  (`cache.store` `database` or `redis`, the store that already holds rate limits and the page cache, ADR-0096 and
  ADR-0102). A second runner that can't get the lock writes one log line and stops with exit code 0. With the `files`
  store the lock stays the `var/schedule.lock` file of ADR-0029.
- Each run records when it finished, where every server can read it. `system:check` warns when the last run is more
  than five minutes old ("The scheduler hasn't run since …"), so a stopped timer is noticed before a scheduled page
  is late.

### Guides and their CI share one copy of every command

The commands of each deployment guide exist only in the docs, in fenced blocks marked for extraction (for example
`{.sh .guide-step}`). The skeleton's `deploy-guides` workflow checks out the docs at the same version, extracts the
blocks in order, fills in placeholders such as `<your domain>` with CI values, and runs them. A guide changed
without its job changing fails, because the job *is* the guide. The skeleton depends on the docs repo for this one
workflow; they release together.

### Files people copy are product code

Everything under `deploy/`, `docker/` and the compose files is reviewed like `src/` and is in the security scope as
part of the operator surface (ADR-0094, area 9): a weak default there (a world-readable `.env`, `sites/` served by
the web server, PHP-FPM listening on a public port, a missing `server_tokens off`) is a vulnerability in SightPress,
not a configuration mistake by the operator. Each file:

- holds **no secret, password, key or real host name**: only placeholders (`<your domain>`, `example.org`,
  `/srv/sightpress`) and variables the operator fills in; the example action reads its secrets from GitHub
  environments only, pins every action by commit SHA and passes the workflow checks of ADR-0101 (no `${{ }}` inside
  `run:`);
- starts with a header comment saying what it is for, which guide uses it, and what must be changed before use;
- denies dotfiles, `sites/`, `config/`, `var/` and `vendor/` wherever it serves files, and sends only `index.php`
  (and the health address) to PHP.

### What is not provided

- **No published container image** in `0.8`: people build the image from the skeleton's Dockerfile, which they can
  read. An image on a registry is one more thing to sign, scan and rebuild on every PHP and Debian fix. We look at
  it again before `1.0`.
- **No Kubernetes manifests or Helm chart**, and no Ansible, Terraform or cloud templates. The compose files and the
  several-servers guide describe what such a setup needs; we don't maintain one per platform.
- **No telemetry and no update check.** No setup and no file phones home; a site that only answers visitors makes
  no outbound request (ADR-0082). New versions are announced in the release notes.
- **No new required service.** One host with files and SQLite stays a supported production setup; Redis, a database
  server, cloud storage and a load balancer are options the guides explain, never requirements.
- **No config written by SightPress**, no app health route, and no hosted deployment service: the example action is
  a starting point that people own once they copy it.

## Consequences

- Operators get one file per job, in one place, each with a guide that CI follows word for word; a change to a file,
  a command or a guide that breaks a setup fails before release.
- The skeleton now carries files that must be maintained like code: a new PHP version, a new nginx default or a new
  public folder means checking `deploy/` and `docker/` too. The Apache and Caddy files are only checked for syntax,
  so they can be wrong in ways `configtest` doesn't see; their header says so, and the guide steers people to nginx.
- Until the tasks below land, `deploy/` holds stubs: header comments only, each saying it is not usable yet. A
  project created in between gets the stubs and must not copy them.
- `system:check` gets more to say (the limits per server type, the scheduler's last run, the server-ready checks),
  and `--recommend --format=` becomes an option people script against, so its formats are public CLI surface under
  the versioning policy.
- The health check proves only that PHP answers. A server whose database is unreachable stays in the load balancer
  and shows errors; that is the trade for not taking every server out at once, and monitoring the error rate is the
  operator's job (the guides say so).
- Without a published image, Docker users build on their own host and must rebuild to get PHP and Debian fixes; the
  Docker guide says how and how often. Revisit before `1.0`.
- Windows users depend on Docker Desktop or WSL working; we don't test either beyond what Linux CI covers.

### Who does what

| Task | Implements |
|---|---|
| H-3.0 | This ADR and the `deploy/` stubs |
| H-3.1 | `docker-compose.prod.yml`, the production image target, its `HEALTHCHECK`s, the scheduler as one service; the area-9 note on the image (non-root user, no secrets in layers) |
| H-3.2 | The nginx, Apache and Caddy files, the PHP-FPM pool with `ping.path`, the systemd service and timer, logrotate, `system:check --recommend --format=…`, the scheduler's last-run warning and the other server-ready checks |
| H-3.3 | `bin/sightpress serve` and its router, in core |
| H-3.4 | The several-servers layout on `docker-compose.multi.yml`, the scheduler lock in the shared store, external databases with TLS, moving a site |
| H-3.5 | `deploy/github-actions/deploy.yml` and its CI run against an SSH container |
| H-3.6 | The skeleton's `deploy-guides` workflow and the extraction of guide commands from the docs |
| H-3.7 | The deployment section of the docs, including the guides each `deploy/` file names |
| H-4.2 | `maintenance:on --drain` and the `var/drain` marker the web server configs read |
