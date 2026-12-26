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
- Set a strong webhook secret in GitHub and make the same value available as
  `GITHUB_WEBHOOK_SECRET` to PHP-FPM (or the web server running PHP). Configure
  it outside this repository and restart the service. Missing or invalid
  signatures are rejected; an unset secret disables the endpoint.
- Install crontab:
  ```
  * * * * * cd /home/ivan/.nvm; . ./nvm.sh ; cd /web/comics.ob-ivan.ru; nvm install >/dev/null 2>&1; nvm install-latest-npm >/dev/null 2>&1; ./deploy.sh
  ```

## Deployment

Composer must be executable on `PATH`. The script searches `/home/<user>/bin` first
and uses standard system directories if `PATH` is unset or empty.

The cron user must have write access to `var/`, a checkout of `master` with a
configured upstream, and access to the Git remote. For an SSH remote, install
the deploy user's private key and verify the Git server's host key against a
trusted source before accepting it in `/home/<user>/.ssh/known_hosts`. For
GitHub, compare the fingerprint with
[GitHub's published SSH fingerprints](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints).
Test access as the cron user with `HOME=/home/<user> git -C <checkout> ls-remote origin`.
Do not disable SSH host-key verification.

Each request is consumed before deployment starts. A failed deployment is
reported once rather than retried every minute; after fixing the failure,
retry with `touch <checkout>/var/deploy.request`. The persistent
`var/deploy.lock` file is managed by `flock` and does not need to be removed.

- `git pull`
- `composer install`
- Doctrine migrations
- `npm ci`
- `npm run build`

## Development

- This project uses `npm` to manage JavaScript dependencies.
- Please use `npm run dev` and `npm run watch` to create development builds.
