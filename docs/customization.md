# Customization

All images except `toolbox` share the same entrypoint (`/entrypoint`), service handling and hooks. This page describes them.

## Commands

The first argument of the container command selects what the entrypoint does:

| Command | What happens |
| --- | --- |
| `supervisord` | Default command. Starts `supervisord`, which runs all enabled [services](#services). |
| `noop` | Keeps the container running without starting services (`tail -f /dev/null`). |
| `root` | Runs the remaining arguments as `root`; without arguments it opens `bash`. |
| `cli` | Runs `CLI_SCRIPT` as `APPLICATION_USER` (default `application`); the remaining arguments are passed on. Without `CLI_SCRIPT` it fails with an error. |
| anything else (`default`) | Runs the command as given, as `root`. |

```yaml
services:
  console:
    image: webdevops/php:8.5
    environment:
      CLI_SCRIPT: php /app/bin/console
    command: ["cli", "cache:clear"]
    volumes:
      - ./:/app
```

You can add your own command: put `<name>.sh` into `/opt/docker/bin/entrypoint.d/` and start the container with `<name>` as command.

## Scripts at container start

Before the command runs, the entrypoint sources every `*.sh` file in these directories, as `root`:

1. `/opt/docker/provision/entrypoint.d/` (the image's own scripts live here too)
2. `/entrypoint.d/`

This runs on every start and for every command. Mount a directory to add your own scripts:

```yaml
services:
  app:
    image: webdevops/php-nginx:8.5
    volumes:
      - ./docker/entrypoint.d:/entrypoint.d:ro
```

## Scripts at image build

`docker-run-bootstrap` sources every `*.sh` file in these directories once and then deletes it:

- `/opt/docker/provision/bootstrap.d/`
- `/opt/docker/provision/build.d/`
- `/bootstrap.d/`
- `/build.d/`

Use it in your own Dockerfile:

```dockerfile
FROM webdevops/php-nginx:8.5
COPY docker/bootstrap.d/ /bootstrap.d/
RUN docker-run-bootstrap
```

## Tools for your Dockerfile

These commands are installed in the images. Use them in `RUN` lines of your own Dockerfile or in your start scripts.

| Command | What it does | Images |
| --- | --- | --- |
| `apt-install <packages>` | Runs `apt-get update`, installs the packages without recommended packages and removes the package lists again | Debian-based images, the `php-*` images without `-alpine` |
| `apk-install <packages>` | Installs packages with `apk add --no-cache` | Alpine-based images, the `php-*` images with an `-alpine` tag |
| `docker-php-setting [--raw] <setting> <value>` | Appends a PHP setting to `/opt/docker/etc/php/php.ini`, for example `docker-php-setting memory_limit 384M`. PHP and PHP-FPM read that file after the [PHP variables](environment-variables.md#php), so the setting wins over them. A value that is not a number is written in quotes; `--raw` writes it as it is, for example `docker-php-setting --raw error_reporting E_ERROR` | `php-*` |
| `docker-image-cleanup` | Removes package lists and caches; use it at the end of a `RUN` that installed packages | all except `toolbox` |
| `file <path>` | Shows the type of a file, for example `file --mime-type upload.bin`; tools such as GrumPHP's BOM check call it | `php`, `php-apache`, `php-nginx` and their `-dev` images |
| `go-replace -s <search> -r <replace> -- <file>` | Replaces text in files; the same tool fills the [placeholders](#placeholders) | all |
| `gosu <user> <command>` | Runs a command as another user, for example `application` | all except `toolbox` |
| `docker-service enable <service>`, `docker-service disable <service>`, also `docker-service-enable` and `docker-service-disable` | Enables or disables a [service](#services); enabling installs it if needed | all except `toolbox` |
| `docker-healthcheck` | Checks the services of supervisord and fails when one failed, see [Healthcheck](#healthcheck) | all except `toolbox` |
| `docker-cronjob '<line>'` | Adds a [cron job to the image](#cron-jobs-in-the-image); without a build, use the [`CRONJOB_<NAME>` variables](#cron-jobs) | all except `toolbox` |
| `docker-run-bootstrap` | Runs the [build scripts](#scripts-at-image-build) once and deletes them | all except `toolbox` |

`apt-install` and `apk-install` are both present in every image except `toolbox`, but each only works on its own distribution. `toolbox` only stores the commands for the other images, see [Images](README.md#images).

```dockerfile
FROM webdevops/php-nginx:8.5
RUN apt-install jq \
    && docker-image-cleanup
RUN docker-service enable postfix
RUN docker-cronjob '*/5 * * * * application /usr/local/bin/php /app/bin/console app:cleanup'
COPY docker/bootstrap.d/ /bootstrap.d/
RUN docker-run-bootstrap
```

On Alpine, use `apk-install`. `docker-image-cleanup` works, but `apk-install` keeps no package cache anyway:

```dockerfile
FROM webdevops/php-nginx:8.5-alpine
RUN apk-install jq
```

`gosu` and `go-replace` also help in [start scripts](#scripts-at-container-start):

```sh
gosu application /usr/local/bin/php /app/bin/console cache:warmup
go-replace -s '<API_URL>' -r "$API_URL" -- /app/config/app.ini
```

## Services

`supervisord` starts every enabled service. The start scripts live in `/opt/docker/bin/service.d/`.

| Image | Started by default | Available, not started |
| --- | --- | --- |
| `php`, `php-nginx`, `php-apache` | `php-fpm`, `cron`, `syslog`, plus `nginx` or `apache` | `postfix`, `ssh`, `dnsmasq` |
| `php-dev`, `php-nginx-dev`, `php-apache-dev` | as above, plus `postfix` and `ssh` | `dnsmasq`; `blackfire-agent`, which `PHP_DEBUGGER=blackfire` starts with the server credentials, see [Development images](environment-variables.md#development-images) |

Enable or disable a service with `docker-service` (or the shortcuts `docker-service-enable` and `docker-service-disable`). If the service's program is not installed yet, enabling it installs it. Do this in your Dockerfile:

```dockerfile
FROM webdevops/php-nginx:8.5
RUN docker-service enable postfix
RUN docker-service disable cron
```

When a service is enabled for the first time, `docker-service` sources `/opt/docker/provision/service.d/<service>.sh` once; these scripts install the service.

A [`CRONJOB_<NAME>` variable](#cron-jobs) switches cron on again when the container starts `supervisord`.

### Service hooks

Before a service starts, its start script sources every `*.sh` file in `/opt/docker/bin/service.d/<name>.d/`:

| Service | Hook directory |
| --- | --- |
| `php-fpm` | `/opt/docker/bin/service.d/php-fpm.d` |
| `nginx` | `/opt/docker/bin/service.d/nginx.d` |
| `apache` | `/opt/docker/bin/service.d/httpd.d` |
| `cron` | `/opt/docker/bin/service.d/cron.d` |
| `syslog` | `/opt/docker/bin/service.d/syslog-ng.d` |
| `postfix` | `/opt/docker/bin/service.d/postfix.d` |
| `ssh` | `/opt/docker/bin/service.d/ssh.d` |
| `dnsmasq` | `/opt/docker/bin/service.d/dnsmasq.d` |
| `blackfire-agent` (development images) | `/opt/docker/bin/service.d/blackfire-agent.d` |
| `supervisord` itself | `/opt/docker/bin/service.d/supervisor.d` |

Options for each service are set with environment variables, see [Services](environment-variables.md#services).

### Logs

All services write their logs to the container log, which `docker compose logs` shows, mixed in two streams: access logs and other messages to its stdout, errors to its stderr. A log collector that reads the container log, for example of Kubernetes or of a cloud provider, gets them all there, and one that sets the severity by the stream marks the errors as errors. The services write to `/docker.stdout` and `/docker.stderr`, which point to the stdout and stderr of the container.

| Service | Log |
| --- | --- |
| `nginx`, `apache` | Access log to `/docker.stdout`, error log to `/docker.stderr`, also of the virtual host for port 443 |
| `php-fpm` | Access log to `/docker.stdout`; its own messages, the errors of the PHP scripts and the [slow log](known-issues.md#slow-log-of-php-fpm) to `/docker.stderr` |
| `cron` | Its own messages to syslog |
| `postfix`, `dnsmasq` | To syslog |
| `syslog` | syslog-ng writes the messages of syslog with `[SYSLOG]` in front: up to the level `warning` to `/docker.stdout`, from the level `err` to `/docker.stderr`. It drops those of the facilities `auth` and `authpriv`, for example of `su`. What a service sends before syslog-ng listens, in about the first second after the start, is lost, for example the start messages of cron. |
| `ssh`, `blackfire-agent` | To their stderr |

What the services print to their stdout and stderr, for example the output of their [hooks](#service-hooks), supervisord writes to `/docker.stdout` and `/docker.stderr`. The messages of supervisord itself, for example `spawned: 'nginxd'`, always go to the container log; at the log level `debug` (`SERVICE_SUPERVISOR_OPTS=--loglevel=debug`) they also repeat what the services print.

The lines carry no name of the service; they tell by their format where they come from:

| Line | From |
| --- | --- |
| `[SYSLOG] CRON[85]: …`, `[SYSLOG] postfix/smtp[…]: …` | syslog, with the name of the program |
| `[php-fpm:access] …` | access log of PHP-FPM |
| `[26-Nov-2026 05:47:30] NOTICE: …`, `NOTICE: PHP message: …` | PHP-FPM, and the errors of the PHP scripts it runs |
| `127.0.0.1 - - [26/Nov/2026:05:47:30 +0000] "GET / HTTP/1.1" 200 …` | access log of Nginx or Apache |
| `2026/11/26 05:47:20 [error] 70#70: …` | error log of Nginx |
| `2026-11-26 05:47:13,244 INFO spawned: 'nginxd' …` | supervisord |

Without `syslog`, for example after `docker-service disable syslog`, the messages of `cron`, `postfix` and `dnsmasq` are lost.

`LOG_STDOUT` and `LOG_STDERR` point `/docker.stdout` and `/docker.stderr` to files instead, see [Container](environment-variables.md#container). Avoid them: each moves a whole stream of all services into one file, which `docker compose logs` does not show, and which grows until something outside the container rotates it; the image does not rotate it.

## Cron jobs

Add a cron job with an environment variable `CRONJOB_<NAME>`, without building an image: one variable per job, with any name after `CRONJOB_`. Its value is a line of the system crontab: the time, the user and the command. Cron runs the job as that user:

```yaml
services:
  app:
    image: webdevops/php-nginx:8.5
    volumes:
      - ./:/app
    environment:
      # every 5 minutes, as the user application
      CRONJOB_CLEANUP: "*/5 * * * * application /usr/local/bin/php /app/bin/console app:cleanup"
```

This works in all PHP images, Debian and Alpine. At every start, the entrypoint writes the jobs of the `CRONJOB_*` variables, sorted by name, in place of those of the last start (`docker-cronjob --environment`), so a restart does not add them twice. A variable that is empty adds no job. Each job gets a comment line with the name of its variable. The jobs go:

- in the Debian images to `/etc/cron.d/webdevops-environment`;
- in the Alpine images, whose BusyBox `crond` reads no `/etc/cron.d` but one crontab per user, without the user column, to the end of the crontab of the user, for example `/etc/crontabs/application`, between the lines `# webdevops environment begin` and `# webdevops environment end`. The other lines of the crontab stay, for example those of [`docker-cronjob`](#cron-jobs-in-the-image).

The time is five fields or one of `@reboot`, `@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight` and `@hourly`. A field is `*`, a value, a range such as `1-5` or a list such as `0,15,30`; `*` and a range can have a step, such as `*/10` or `8-18/2`. The values: minute `0`-`59`, hour `0`-`23`, day of month `1`-`31`, month `1`-`12` or `jan`-`dec`, day of week `0`-`7` or `sun`-`sat`, where `0` and `7` are Sunday; in the Alpine images, whose `crond` does not take `7`, `0`-`6`.

If a variable holds no such job, or its user does not exist, the container exits at start with exit code `1` before its command runs, and the container log names the variable, for example `[ERROR] CRONJOB_CLEANUP: '24' is not a valid hour (0-23): 0 24 * * * application /usr/local/bin/php /app/bin/console app:cleanup`. Cron would not run such a job, and cron in the Debian images would not run the other jobs of the variables either: it ignores a file in `/etc/cron.d` with an error. The check also runs for one-off commands such as `docker compose run --rm app php -v`.

Where `docker-service disable cron` switched cron off, a `CRONJOB_*` variable switches it on again when the container starts `supervisord`, its default command; the container log then says `Enabling cron for the jobs of the CRONJOB_* variables`.

The jobs of the variables and of [`docker-cronjob`](#cron-jobs-in-the-image) get the environment variables of the container, as its services get them: those of `environment` in `compose.yaml` and of `docker run -e`, and the `ENV` of the image, including its `PATH`, so `php` works without `/usr/local/bin/`. A value arrives exactly as set, also with spaces, quotes, `$`, `=` or a line break. Cron sets `HOME` and `LOGNAME` for the user of the job and `SHELL` to `/bin/sh`; `PWD`, `OLDPWD`, `SHLVL` and `_` are those of the shell of the job, not of the container. supervisord adds its own, such as `SUPERVISOR_ENABLED`. The output of the jobs, stdout and stderr, goes to the container log:

- In the Debian images, cron itself passes no variable of the container on, and would mail the output of a job, and discard it where no mail server is installed. So `/etc/cron.d/webdevops-environment` and `/etc/cron.d/webdevops-docker` begin with `SHELL=/usr/local/bin/docker-cronjob-shell`, and cron runs each job with this script, as the user of the job. It adds the variables of the container, which the start script of cron writes each time cron starts into `/run/docker-cronjob/<user>` for each user of a job in a crontab in `/etc/cron.d` with this `SHELL` line, a file that only this user and `root` can read. It runs the command with `/bin/sh` and sends its output to syslog, see below. A variable whose name is not valid in the shell, such as `php.memory_limit`, does not reach the command: `/bin/sh` drops it.
- In the Alpine images, BusyBox `crond` passes on its own variables, which are those of the container, also `php.memory_limit`, and adds `USER`. It would pass the output on without saying which job it comes from, so the jobs of the variables and of `docker-cronjob` run with `docker-cronjob-shell` too: the block of the variables and the jobs of `docker-cronjob` in `/etc/crontabs/<user>` come below a line `SHELL=/usr/local/bin/docker-cronjob-shell`, and lines above it, such as those of Alpine in the crontab of `root`, keep `/bin/sh`.
- The output of the jobs, in Debian as in Alpine: `docker-cronjob-shell` sends it to syslog, a message per line and per 1 KiB of a longer line, stdout at the level `info` and stderr at the level `err`. syslog-ng writes them as `[SYSLOG] cron-job[<process id>]: <line>` to the stdout and the stderr of the container, or to the files of `LOG_STDOUT` and `LOG_STDERR`, see [Logs](#logs). The process id tells the lines of one run apart from those of another, not the job; the exit code stays that of the command. Without syslog-ng, the output stays with cron.
- In Debian, to get the mail of cron instead, as before, add a `MAILTO` line before the jobs; it applies to the jobs below it, for example `RUN docker-cronjob 'MAILTO=ops@example.com' '*/5 * * * * application /usr/local/bin/php /app/bin/console app:cleanup'`. `docker-cronjob-shell` then only runs the command, and cron mails its output. The mail needs a mail server, for example Postfix of the `-dev` images, see [Mail](images/php.md#mail). `MAILTO=""` turns the mail off, and the output goes to syslog.

For a crontab file of your own in `/etc/cron.d`, put the same `SHELL` line at its top; otherwise cron mails the output of its jobs, and they get only the variables of cron, with `PATH=/usr/bin:/bin`, see [Known issues](known-issues.md#output-and-variables-of-cron-jobs-in-crontab-files-of-your-own).

### Cron jobs in the image

For jobs that belong in the image, `docker-cronjob` adds a cron job for each argument at build time, in the same format:

```dockerfile
FROM webdevops/php:8.5
RUN docker-cronjob '*/5 * * * * application /usr/local/bin/php /app/bin/console app:cleanup'
```

In the Debian-based images, `docker-cronjob` adds the lines as they are to `/etc/cron.d/webdevops-docker`, which it begins with the line `SHELL=/usr/local/bin/docker-cronjob-shell` for the [variables of the container and the output](#cron-jobs). In the Alpine images, it adds each line without its user to the crontab of that user, for example `/etc/crontabs/application`, below a line `SHELL=/usr/local/bin/docker-cronjob-shell` for the [output](#cron-jobs). There it fails on a line that is not a job with time, user and command, for example a comment or a variable such as `MAILTO=`, on a time that cron does not take, as above, and on a user that does not exist.

### Time zone

Cron uses the container's time zone, which is UTC. `PHP_DATE_TIMEZONE` only changes PHP's time zone, not when cron runs a job. To run jobs in local time, set `TZ`. It also changes the output of `date` and the time stamps supervisord writes to the container log. PHP keeps `PHP_DATE_TIMEZONE`, so set both:

```yaml
services:
  app:
    image: webdevops/php:8.5
    environment:
      TZ: Europe/Berlin
      PHP_DATE_TIMEZONE: Europe/Berlin
```

This works in all images, based on Debian or Alpine.

## Healthcheck

`docker-healthcheck` checks the [services](#services) of supervisord. It fails when a service failed: supervisord gave up on it (`FATAL`), is restarting it after a failed start (`BACKOFF`) or does not know its state (`UNKNOWN`), or supervisord does not answer. It prints the lines of those services. Services that run, start, are not enabled or were stopped do not count. All images except `toolbox` have the command.

Each failed check also writes its reason to the container log, so `docker compose logs` shows it, for example `docker-healthcheck: unhealthy: postfix:postfixd FATAL Exited too quickly (process log may have details)`. The first check that passes after it writes `docker-healthcheck: healthy again` there. Run it as root, as Docker does for the `HEALTHCHECK` of these images: supervisord answers only root, so as another user the check fails with `supervisord does not answer`.

From PHP 8.6 on, the PHP images run it as their `HEALTHCHECK`: the tags `8.6` and `8.6-alpine` of `php`, `php-nginx`, `php-apache` and their `-dev` images, every 30 seconds after a start period of 30 seconds; a container is `unhealthy` after three failed checks. `docker inspect --format '{{json .State.Health}}' <container>` shows the output of the last checks. The older PHP tags and the base images define no `HEALTHCHECK`; add one in `compose.yaml`:

```yaml
services:
  app:
    image: webdevops/php-nginx:8.5
    volumes:
      - ./:/app
    healthcheck:
      test: ["CMD", "docker-healthcheck"]
      interval: 30s
      timeout: 5s
      retries: 3
      start_period: 30s
```

`docker-healthcheck` does not check whether your application answers. To check that too, use one of the following checks instead, or add it in front of `docker-healthcheck`, for example `test: ["CMD-SHELL", "docker-healthcheck && curl -fsS -o /dev/null http://localhost/"]`.

For `php-nginx` and `php-apache`, request a page through the web server. If the page is a PHP script, this also checks PHP-FPM:

```yaml
services:
  app:
    image: webdevops/php-nginx:8.5
    volumes:
      - ./:/app
    healthcheck:
      test: ["CMD", "curl", "-fsS", "-o", "/dev/null", "http://localhost/"]
      interval: 30s
      timeout: 5s
      retries: 3
      start_period: 10s
```

`curl -f` fails on status `400` and higher, so use a URL that answers `200`, for example a health endpoint of your application.

For `php`, which runs PHP-FPM without a web server, check that PHP-FPM accepts connections on port `9000`:

```yaml
services:
  php:
    image: webdevops/php:8.5
    volumes:
      - ./:/app
    healthcheck:
      test: ["CMD", "php", "-r", "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"]
      interval: 30s
      timeout: 5s
      retries: 3
      start_period: 10s
```

`docker compose ps` shows the result as `healthy` or `unhealthy`.

## Configuration files

The images keep their web server, PHP and supervisord configuration in `/opt/docker/etc/`. To change a shipped file, replace it with your own file of the same name. To add settings, put a new file into one of the include directories. Both a `COPY` in your Dockerfile and a mounted file work; see [Placeholders](#placeholders) for the one limit of mounted files.

```yaml
services:
  app:
    image: webdevops/php-nginx:8.5
    volumes:
      - ./:/app
      - ./docker/nginx/10-headers.conf:/opt/docker/etc/nginx/vhost.common.d/10-headers.conf:ro
      - ./docker/ssl:/opt/docker/etc/nginx/ssl:ro
```

### Nginx

Images: `php-nginx`, `php-nginx-dev`. The distribution's configuration loads `main.conf` through `/etc/nginx/conf.d/10-docker.conf`. Files in `/opt/docker/etc/nginx/`:

| File | Content |
| --- | --- |
| `main.conf` | Includes, in this order: `global.conf`, `php.conf`, `conf.d/*.conf`, `vhost.conf` |
| `global.conf` | Empty; for your settings at `http` level |
| `conf.d/*.conf` | Settings at `http` level. `conf.d/10-php.conf` defines the upstream `php` (`WEB_PHP_SOCKET`). |
| `vhost.conf` | The default server for port 80 and port 443: `server_name`, `root`, `index`. Both include `vhost.common.d/*.conf`; port 443 also includes `vhost.ssl.conf`. |
| `vhost.ipv6/listen-80.conf`, `vhost.ipv6/listen-443.conf` | `listen [::]:80` and `listen [::]:443` for the default server, included by `vhost.conf`. Deleted at start if the container has no IPv6, so the default server listens on IPv4 only. |
| `vhost.ssl.conf` | TLS protocols, ciphers and the paths of `ssl/server.crt` and `ssl/server.key` |
| `vhost.common.d/10-general.conf` | `client_max_body_size` (`SERVICE_NGINX_CLIENT_MAX_BODY_SIZE`) |
| `vhost.common.d/10-location-root.conf` | `location /` with `try_files $uri $uri/ /<DOCUMENT_INDEX>?$query_string` |
| `vhost.common.d/10-log.conf` | Access log to `/docker.stdout`, error log to `/docker.stderr` |
| `vhost.common.d/10-php.conf` | `location ~ \.php$`, passes requests to PHP-FPM (`WEB_PHP_TIMEOUT`) |
| `nginx.conf` | Alpine only: the main `nginx.conf`; `/etc/nginx/nginx.conf` links to it |
| `php.conf` | Leftover, empty. `main.conf` still includes it. |
| `vhost.common.conf` | Leftover, not included anywhere |

### Apache

Images: `php-apache`, `php-apache-dev`. The distribution's configuration loads `main.conf` through `/etc/apache2/sites-enabled/10-docker.conf` (Debian) or `/etc/apache2/conf.d/zzz-docker.conf` (Alpine). Files in `/opt/docker/etc/httpd/`:

| File | Content |
| --- | --- |
| `main.conf` | Includes, in this order: `global.conf`, `php.conf`, `conf.d/*.conf`, `vhost.conf` |
| `global.conf` | Empty; for your settings at server level |
| `conf.d/10-error-document.conf` | Short plain-text error pages for static files (images, CSS, JavaScript and similar) |
| `conf.d/10-log.conf` | Log format; access log to `/docker.stdout`, error log to `/docker.stderr` |
| `conf.d/10-php.conf` | Passes `*.php` to PHP-FPM (`WEB_PHP_SOCKET`, `WEB_PHP_TIMEOUT`) |
| `conf.d/10-server.conf` | `ServerName`, `DirectoryIndex`, `DocumentRoot` and its `<Directory>` block with `AllowOverride All` |
| `vhost.conf` | The virtual hosts for port 80 and port 443. Both include `vhost.common.d/*.conf`; port 443 also includes `vhost.ssl.conf`. |
| `vhost.ssl.conf` | TLS settings and the paths of `ssl/server.crt` and `ssl/server.key` |
| `vhost.common.d/01-boilerplate.conf` | Empty; for your settings inside both virtual hosts |
| `php.conf` | Leftover, empty. `main.conf` still includes it. |
| `vhost.common.conf` | Leftover, not included anywhere |

### Placeholders

When the web server's configuration is prepared at container start, these placeholders are replaced in every `*.conf` file below `/opt/docker/etc/nginx/` or `/opt/docker/etc/httpd/`, including subdirectories and your own files:

| Placeholder | Value |
| --- | --- |
| `<DOCUMENT_ROOT>` | `WEB_DOCUMENT_ROOT` |
| `<DOCUMENT_INDEX>` | `WEB_DOCUMENT_INDEX` |
| `<ALIAS_DOMAIN>` | `WEB_ALIAS_DOMAIN` |
| `<SERVERNAME>` | the container's host name |
| `<PHP_SOCKET>` | `WEB_PHP_SOCKET` |
| `<PHP_TIMEOUT>` | `WEB_PHP_TIMEOUT` |
| `<SERVICE_NGINX_CLIENT_MAX_BODY_SIZE>` | `SERVICE_NGINX_CLIENT_MAX_BODY_SIZE` (Nginx only) |

Files with other extensions are left alone. The files are rewritten in place, which matters for mounted files:

- A file without placeholders can be mounted `:ro`.
- A file with placeholders must not be mounted `:ro`: the file cannot be rewritten, and the container exits with code 2 at start.
- A file with placeholders that is mounted read-write is rewritten on the host as well; after the first start it contains the values instead of the placeholders.

Use `COPY` in a Dockerfile for files with placeholders.

If `WEB_PHP_SOCKET` is empty, the files that connect the web server to PHP-FPM are deleted at start: `conf.d/10-php.conf` and `vhost.common.d/10-php.conf` (Nginx), `conf.d/10-php.conf` (Apache). This is the default in `nginx` and `apache`.

If the container has no IPv6, the files in `vhost.ipv6/` are deleted at start (Nginx); if you mount `/opt/docker/etc/nginx/` as a whole, also on the host. No other file is changed: a file of your own with `listen [::]` keeps Nginx from starting without IPv6.

### PHP

Images: `php-*`. Files in `/opt/docker/etc/php/`:

| File | Content |
| --- | --- |
| `php.webdevops.ini` | The image's PHP defaults, followed by the values of the `php.*` and `PHP_*` variables. Loaded as `98-webdevops.ini`. At every start it is reset to the image's version and the variables are written again, so do not replace or edit it. |
| `php.ini` | For your settings, empty by default; [`docker-php-setting`](#tools-for-your-dockerfile) appends to it. Loaded as `99-docker.ini`, after `98-webdevops.ini`, so its values win over the environment variables. A `:ro` mount works. |
| `fpm/php-fpm.conf` | PHP-FPM main configuration; `FPM_PROCESS_MAX` and `fpm.global.*` are appended at every start. |
| `fpm/pool.d/application.conf` | The PHP-FPM pool `[www]`. You can replace it, also with a `:ro` mount, unless `php.error_log` is set: its value is written into this file at start, and with `:ro` the container exits at start. |
| `fpm/pool.d/zz-environment.conf` | Written at every start: the `fpm.pool.*` values, the `FPM_*` values except `FPM_PROCESS_MAX`, `PHP_SENDMAIL_PATH` and the user of the pool. Do not replace or edit it. |

`PHP_SENDMAIL_PATH` is the exception to the order above. It is also written into the pool as `php_admin_value[sendmail_path]`, and it is always set (default `/usr/sbin/sendmail -t -i`). So for requests handled by PHP-FPM, `sendmail_path` in your `php.ini` has no effect; only the PHP CLI uses it. Set `PHP_SENDMAIL_PATH` instead.

PHP-FPM reads the `*.conf` files in `fpm/pool.d/` in the order of their names: `application.conf`, then `docker.conf` of the official PHP image, then `zz-environment.conf`. For a directive set in more than one of them, the last one wins. So the variables win over `application.conf`, over `docker.conf` and over pool files of your own whose names sort before `zz-environment.conf`, such as `www.conf`. Name your pool file `zzz-pool.conf`, for example, if its directives should win over the variables. For `php_value[...]` and `php_admin_value[...]` it is the other way round: the first one wins.

### supervisord

All images except `toolbox`.

| File | Content |
| --- | --- |
| `/opt/docker/etc/supervisor.conf` | Main configuration; includes `supervisor.d/*.conf` |
| `/opt/docker/etc/supervisor.d/<service>.conf` | One group per service with one program, for example the group `nginx` with the program `nginxd` |

Add your own program as a new file in `supervisor.d/`. Like the services of the image, it should write its output with `stdout_logfile=/docker.stdout` and `stderr_logfile=/docker.stderr`, each with `stdout_logfile_maxbytes=0` and `stderr_logfile_maxbytes=0`, see [Logs](#logs). In a running container, `supervisorctl` controls the services. Address a program as `<group>:<program>`, or all programs of a group as `<group>:`; `supervisorctl restart nginx` fails with `no such process`.

```sh
docker compose exec app supervisorctl status
docker compose exec app supervisorctl restart nginx:nginxd
```

## Compression

The web servers contain the modules for gzip, Brotli and Zstandard. No image enables compression for any content type: the modules are loaded, but there is no `SetOutputFilter`, `AddOutputFilterByType`, `gzip on`, `brotli on` or `zstd on` in the default configuration. You switch compression on in your own configuration.

| Image | Modules |
| --- | --- |
| `php-nginx`, `php-nginx-dev` | `ngx_http_gzip_module` (built in), dynamic modules `ngx_http_brotli_filter_module`, `ngx_http_brotli_static_module` ([`google/ngx_brotli`](https://github.com/google/ngx_brotli)), `ngx_http_zstd_filter_module` and `ngx_http_zstd_static_module` ([`tokers/zstd-nginx-module`](https://github.com/tokers/zstd-nginx-module)) |
| `php-apache`, `php-apache-dev` | `deflate_module`, `brotli_module`, `zstd_module` ([`nono303/mod_zstd`](https://github.com/nono303/mod_zstd), built against the system `libzstd`; its license is in `/usr/share/doc/mod_zstd/LICENSE`) |

`php`, `php-nginx` and `php-apache` also contain the PHP extensions `brotli`, `zstd` and `zlib`, see [PHP extensions](images/php.md#php-extensions).

Which nginx modules load is controlled by `NGINX_MODULES_ENABLE`, which Apache modules are enabled in addition by `APACHE_MODULES_ENABLE`, see [Web server](environment-variables.md#web-server).

### Nginx

Put the directives into a file in `/opt/docker/etc/nginx/vhost.common.d/` (server level) or `conf.d/` (`http` level), see [Nginx](#nginx).:

```nginx
gzip on;
gzip_comp_level 4;
gzip_types text/plain text/css application/javascript application/json;
gzip_vary on;

brotli on;
brotli_comp_level 4;
brotli_types text/plain text/css application/javascript application/json;

zstd on;
zstd_comp_level 3;
zstd_types text/plain text/css application/javascript application/json;
```

### Apache

Apache does not choose between the encodings itself. The example offers Brotli first, then Zstandard, then gzip, depending on the `Accept-Encoding` header of the request. Put it into a file in `/opt/docker/etc/httpd/vhost.common.d/` and change the `Content_Type` pattern, which only matches `text/plain` here:

```apache
SetEnvIfNoCase Accept-Encoding "(^|[,[:space:]])br([,[:space:]]|$)" accepts_br=1
SetEnvIfNoCase Accept-Encoding "(^|[,[:space:]])zstd([,[:space:]]|$)" accepts_zstd=1
SetEnvIfNoCase Accept-Encoding "(^|[,[:space:]])gzip([,[:space:]]|$)" accepts_gzip=1
SetEnvIfNoCase Accept-Encoding "(^|[,[:space:]])(br|zstd)([,[:space:]]|$)" no-gzip=1

BrotliCompressionQuality 4
DeflateCompressionLevel 4
ZstdCompressionLevel 3
ZstdAlterETag AddSuffix

FilterDeclare ACCEPT_ENCODING_COMPRESS CONTENT_SET
FilterProvider ACCEPT_ENCODING_COMPRESS BROTLI_COMPRESS "%{Content_Type} =~ m#^text/plain#i && env('accepts_br') == '1'"
FilterProtocol ACCEPT_ENCODING_COMPRESS BROTLI_COMPRESS change=yes;byteranges=no
FilterProvider ACCEPT_ENCODING_COMPRESS ZSTD_COMPRESS "%{Content_Type} =~ m#^text/plain#i && env('accepts_br') != '1' && env('accepts_zstd') == '1'"
FilterProtocol ACCEPT_ENCODING_COMPRESS ZSTD_COMPRESS change=yes;byteranges=no
FilterProvider ACCEPT_ENCODING_COMPRESS DEFLATE "%{Content_Type} =~ m#^text/plain#i && env('accepts_br') != '1' && env('accepts_zstd') != '1' && env('accepts_gzip') == '1'"
FilterProtocol ACCEPT_ENCODING_COMPRESS DEFLATE change=yes;byteranges=no
FilterChain ACCEPT_ENCODING_COMPRESS
Header append Vary Accept-Encoding env=!dont-vary
```

## Locales

| Image | Locales |
| --- | --- |
| Debian-based `php-*` images | several hundred locales, for example `de_DE.utf8` and `en_US.utf8` |
| Alpine-based images | none; they have no `locale` command |

List them with `docker compose exec app locale -a`.

## Application user

All `php-*` images contain the user and group `application` (UID and GID `1000`) and the directory `/app`, owned by that user. PHP-FPM runs as `application`.

`docker compose exec` runs commands as `root`. Files they create belong to `root`, on the host too when `/app` is mounted from there. Run commands that write files as `application`:

```sh
docker compose exec -u application app composer install
```

The development images (`php-dev`, `php-nginx-dev`, `php-apache-dev`) start an SSH server and set the password `dev` for both `root` and `application`. Use the development images for local development only.

### Other UID or GID

Setting `APPLICATION_UID` or `APPLICATION_GID` in a container does not change the user. If the files on your host belong to another UID than `1000`, change the user in your own image:

```dockerfile
FROM webdevops/php-nginx:8.5
ARG APPLICATION_UID=1000
ARG APPLICATION_GID=1000
RUN groupmod -g "$APPLICATION_GID" application \
    && usermod -u "$APPLICATION_UID" -g "$APPLICATION_GID" application \
    && chown -R application:application /app /home/application
```

```yaml
services:
  app:
    build:
      context: .
      args:
        APPLICATION_UID: "1001"
        APPLICATION_GID: "1001"
    volumes:
      - ./:/app
```

Use the output of `id -u` and `id -g` on your host. PHP-FPM, `docker compose exec -u application` and the `cli` command then run with these IDs. `usermod` and `groupmod` leave `/app` with UID and GID `1000` and the files in `/home/application` with GID `1000`; the `chown` fixes that. This works in the Debian and the Alpine images.
