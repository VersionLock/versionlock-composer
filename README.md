# VersionLock for Composer

Reports a project's `composer.lock` to [VersionLock](https://versionlock.com)
after `composer install` and `composer update`. VersionLock tells you which
dependencies have known vulnerabilities, are outdated or have reached end of
life, across all your sites.

```sh
composer require versionlock/composer-plugin
```

Then, where the site is built or deployed, set the site's token, from its
page in VersionLock:

```sh
export VERSIONLOCK_TOKEN=vls_…
composer install --no-dev
```

```
VersionLock: sent composer.lock, scope deployed: snapshot 536a780a-d72f-4fd1-9c92-d4fbf83823af.
```

**Without `VERSIONLOCK_TOKEN` it sends nothing**, so developers' own installs
stay quiet. The token is never read from `composer.json`, which is committed.
A network error or a refusal is a warning: it never fails or holds up an
install, which tries once.

## What it sends

`composer.lock`, the PHP version Composer runs on, and the framework the lock
names (Drupal, Laravel or Symfony). Nothing else. VersionLock parses the file
and does not keep it.

## Seeing the result

```sh
composer versionlock            # sends now, waits up to 60 s and prints the findings
composer versionlock --dry-run  # prints what would be sent
```

```
VersionLock: 5 packages; open findings: 0 critical, 0 high, 5 medium, 0 low, 0 unknown.
  medium   GHSA-wxmh-65f7-jcvw  guzzlehttp/psr7 2.4.4, fixed in 2.4.5  Improper header name validation in guzzlehttp/psr7
```

## Settings

In `composer.json`; every key is optional:

```json
"extra": {
    "versionlock": {
        "files": ["composer.lock", "web/themes/custom/site/package-lock.json"],
        "scope": "deployed",
        "wait": 0,
        "php": true,
        "enabled": true
    }
}
```

| Key | Default | |
|---|---|---|
| `files` | `["composer.lock"]` | Lockfiles to send, relative to `composer.json`. A snapshot is the site's whole state: list every lockfile the site has. |
| `scope` | `deployed` | `deployed`: what the site runs. `repository`: what the code on a branch says. |
| `wait` | `0` | Seconds an install waits for the result to print it. |
| `php` | `true` | Report the PHP version. Set `false` when Composer runs on another PHP than the site. |
| `enabled` | `true` | `false` switches the plugin off. |
| `url` | `https://versionlock.com/api/v1` | The API address. |

The environment wins over `composer.json`: `VERSIONLOCK_TOKEN`,
`VERSIONLOCK_URL`, `VERSIONLOCK_SCOPE`, and `VERSIONLOCK_DISABLE=1` to switch
it off. `SSL_CERT_FILE` and `SSL_CERT_DIR` point at other certificate
authorities, as for Composer.

For a Drupal site, the `drupal/versionlock` module reports from the running
site, with its database and web server versions; use one or the other. To
fail a CI job on findings, use the
[versionlock CLI](https://github.com/VersionLock/versionlock).

Requires PHP 8.1 or later and Composer 2.

## Developing

`composer install && vendor/bin/phpunit`. VersionLock's own tests check that
`Payload` builds a snapshot its API accepts.

## License

MIT
