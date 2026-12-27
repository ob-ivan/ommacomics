# OmmaComics

A web-comics hosting engine.

## Supported features

- Upload a chapter for your private preview.
- Choose reading mode: vertical or horizontal.
- Edit the display name of a chapter.
- Publish uploaded chapters for the readers.
- Move chapters to the recycle bin and remove them permanently from there.

## Requirements
- PHP 8.0
- nginx
- node 24.22.1
- npm 12

## Installation
- Clone this repository to a directory.
- Add the nginx configuration from another repository: [ob-ivan/nginx-conf.d](https://github.com/ob-ivan/nginx-conf.d)
- Configure a GitHub webhook targeting `https://<your-host>/githook.php` with
  the **push** and **pull request** events. JSON and form-encoded deliveries
  are supported. GitHub sends a push event when a merge updates master; the
  pull request event also covers merged pull requests targeting master.
  HTTP (`http://<your-host>/githook.php`) also works if HTTPS is unavailable,
  but exposes deliveries to observation and replay; HTTPS is recommended.
- Set a strong webhook secret in GitHub and make the same value available as
  `GITHUB_WEBHOOK_SECRET` to PHP-FPM (or the web server running PHP). Configure
  it outside this repository and restart the service. Missing or invalid
  signatures are rejected; an unset secret disables the endpoint.
  For example, in the PHP-FPM pool configuration serving this site, add
  `env[GITHUB_WEBHOOK_SECRET] = <the-same-secret>` and restart PHP-FPM.
  Protect the configuration file and do not commit the secret.
- Install a crontab for the deployment user, replacing the paths below with
  the checkout and the directory containing the installed Node.js and npm:
  ```cron
  PATH=/path/to/node/bin:/usr/local/bin:/usr/bin:/bin
  * * * * * /path/to/checkout/deploy.sh
  ```

## Deployment

Git, Composer, Node.js, and npm must be executable on `PATH`. The script
searches `/home/<user>/bin` first and uses standard system directories if
`PATH` is unset or empty. It also requires the PHP CLI at `/usr/bin/php`.

Cron executes the script as the crontab's user; no separate deployment user is
required. That user needs write access to the checkout and `var/`, a checkout
of `master` with a configured upstream, and access to the Git remote. The PHP
web server user also needs write access to `var/` to request deployments and
to `var/log/` if that directory already exists.
For an SSH remote, install the cron user's private key and verify the Git
server's host key against a trusted source before accepting it in
`/home/<user>/.ssh/known_hosts`. For
GitHub, compare the fingerprint with
[GitHub's published SSH fingerprints](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints).
Test access as the cron user with `HOME=/home/<user> git -C <checkout> ls-remote origin`.
Do not disable SSH host-key verification.

Each request is consumed before deployment starts. A failed deployment is
reported once rather than retried every minute; after fixing the failure,
retry with `touch <checkout>/var/deploy.request`. The persistent
`var/deploy.lock` file is managed by `flock` and does not need to be removed.

The webhook reads the event from the `X-GitHub-Event` header, not the payload.
A successful response says whether deployment was requested or why the event
was ignored. A push must update `refs/heads/master` without deleting it; a pull
request must be closed and merged into `master`. If an existing installation
returns an empty 200 response, confirm that it is serving the current
`public/githook.php` and that the web server and cron use the same checkout.
Check `var/log/githook.log` for queued requests and PHP-FPM's error log for
write errors. The request can be consumed as soon as cron runs.

- `git pull`
- `composer install`
- Doctrine migrations
- `npm ci`
- `npm run build`

## Development

- This project uses `npm` to manage JavaScript dependencies.
- Please use `npm run dev` and `npm run watch` to create development builds.
