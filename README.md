English | [日本語](README.ja.md)

# Takumi Autopilot — Auto Updates with Backup & Rollback

**Updates WordPress core, plugins, themes and translations on its own. Takes a restore point first, checks the site after every update, and rolls everything back if something breaks. Emails you only when there is a problem.**

[Report a problem](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=bug) · [Send a request](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-autopilot/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.7%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

---

## Why this exists

Plenty of plugins say they keep a site updated. In practice something is always left over: major WordPress versions, themes, the plugin that broke the site last time and was switched off by hand. And when an update does break the site, putting it back is still somebody's job.

Takumi Autopilot is built around one rule: **an update is only started if it can be undone, and it is undone automatically if it breaks the site.**

## What a run does

| Step | What happens |
|---|---|
| Safety checks | Can a rollback be guaranteed on this server? Measured with small throwaway tests, not guessed from settings. If not, nothing is updated and WordPress's own auto-updates stay in charge. |
| Check before | Home page, latest post, login page, REST API and dashboard (as an administrator). A site that is already failing is not updated. |
| Maintenance page | Visitors get HTTP 503 with `Retry-After`. Nothing they do can be lost by a rollback. |
| Restore point | Every table is copied inside the same database. The folders the updates write to are copied (plugins and themes are hard-linked where possible: no extra space). |
| Update, check, repeat | One item at a time, installed by WordPress's own updater, each followed by the same checks. |
| Rollback | One atomic `RENAME TABLE` for the database, `rename()` for the folders. The update that broke the site is held until a newer version comes out; everything else is applied again without it. |
| Done | Restore point deleted, visitors let back in. One email if — and only if — something needed your attention. |

## What it catches that WordPress alone does not

Since 6.6, WordPress puts a plugin's files back if the plugin causes a fatal error on the home page right after an auto-update. Takumi Autopilot runs that same updater and adds:

- the **database** — changes a broken update already made are undone too;
- **core, themes and translations**, not only plugins;
- the **dashboard, login page, REST API and latest post**, not only the home page;
- **holding back** the broken version and finishing everything else without it.

## Installation

### From WordPress.org (once listed — easiest, and updates itself)

Not listed yet. Once it is: **Plugins → Add New**, search for "Takumi Autopilot", **Install**, **Activate**. WordPress then keeps the plugin itself up to date.

### From GitHub (now)

1. Download the latest code: **Code → Download ZIP** on this page.
2. Unzip it and rename the folder from `takumi-autopilot-main` to `takumi-autopilot`.
3. Zip that folder again, then in WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, **Install Now**, **Activate**.

With WP-CLI on the server:

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-autopilot.git
wp plugin activate takumi-autopilot
```

A plugin installed from GitHub is not updated automatically. Pull or download again to update.

### After activation

Nothing to set up. Updates run every night at 03:00 site time. **Tools → Takumi Autopilot** shows what is happening and lets you change the time and the email address.

For the most reliable runs, call it from the server's cron instead of relying on visits to the site:

```bash
# Every night at 03:00
0 3 * * * cd /path/to/wordpress && wp takumi-autopilot run --quiet
```

## Command line

| Command | What it does |
|---|---|
| `wp takumi-autopilot run` | Run now and wait. Exit status 1 if anything was rolled back. |
| `wp takumi-autopilot check` | Show what would be updated, run the safety checks and the health check. Changes nothing. |
| `wp takumi-autopilot held` | List updates on hold. |
| `wp takumi-autopilot release <key>` | Let a held update be tried again. |

## Limits

- Things outside the site are not undone: payments taken, emails sent, other services notified.
- `wp-config.php`, the PHP version and server configuration are not touched.
- Multisite networks are not supported yet.
- No data leaves the server. The restore point lives next to the site for the length of a run.

## Development

```bash
bin/dev-site.sh up      # WordPress + MySQL in Docker, on 127.0.0.1:18082
bin/dev-site.sh test    # end-to-end tests with plugins built to break on update
bin/dev-site.sh check   # Plugin Check and debug.log
bin/dev-site.sh down    # remove the containers and volumes
```

The tests install three fixture plugins and offer a 2.0.0 update for each: one that is fine, one that changes the database and then dies with a fatal error, and one that breaks only the dashboard. They check that only the good update stays, that the database change is undone, that a run left half-way is rolled back by the next visit, and that nothing is left behind.

## License

GPLv2 or later.

Developed by Yoshiro Moriyama, [Takumi Web Services](https://takumi.ca) — Toronto, Canada.
