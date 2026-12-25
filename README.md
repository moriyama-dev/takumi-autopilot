English | [日本語](README.ja.md)

# Takumi Autopilot — Auto Updates with Backup & Rollback

**Updates WordPress core, plugins, themes and translations on its own. Takes a restore point first, checks the site after every update, and rolls everything back if something breaks. Emails you only when there is a problem.**

[Report a problem](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=bug) · [Send a request](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-autopilot/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.7%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.2.1-green?style=flat)

---

## Why this exists

Plenty of plugins say they keep a site updated. In practice something is always left over: major WordPress versions, themes, the plugin that broke the site last time and was switched off by hand. And when an update does break the site, putting it back is still somebody's job.

Worse, when an update does not happen, nothing says so. Another plugin switched the updater off, the server could not reach WordPress.org that night, a folder turned out to be read-only - and the site stays on the old version until somebody happens to look.

Takumi Autopilot is built around two rules:

1. **An update is only started if it can be undone, and it is undone automatically if it breaks the site.**
2. **An update that was not installed is never passed over in silence.** The reason is found, shown on the settings screen and sent in one email.

## What a run does

| Step | What happens |
|---|---|
| Safety checks | Can a rollback be guaranteed on this server? Measured with small throwaway tests, not guessed from settings. If not, nothing is updated and WordPress's own auto-updates stay in charge. |
| Check before | Home page, latest post, login page, REST API and dashboard (as an administrator). A site that is already failing is not updated. |
| Maintenance page | Visitors get HTTP 503 with `Retry-After`. Nothing they do can be lost by a rollback. |
| Restore point | Every table is copied inside the same database. The folders the updates write to are copied (plugins and themes are hard-linked where possible: no extra space). |
| Update, check, repeat | One item at a time, installed by WordPress's own updater, each followed by the same checks. |
| Rollback | A failed check is repeated first, so one slow answer does not undo a good update. Then: one atomic `RENAME TABLE` for the database, `rename()` for the folders. Everything else is applied again without the update that broke the site, which then gets a second try on its own. |
| Hold | An update that failed twice is put on hold and tried again after a week, then at longer intervals. A newer version is installed as soon as it comes out. |
| Done | Restore point deleted, visitors let back in. One email if — and only if — something needed your attention. |

## What it catches that WordPress alone does not

Since 6.6, WordPress puts a plugin's files back if the plugin causes a fatal error on the home page right after an auto-update. Takumi Autopilot runs that same updater and adds:

- the **database** — changes a broken update already made are undone too;
- **core, themes and translations**, not only plugins;
- the **dashboard, login page, REST API and latest post**, not only the home page;
- **holding back** the broken version, finishing everything else without it, and trying the held one again later.

## When an update does not go in

WordPress's own updater has many reasons for skipping an update and mentions none of them. Each one is checked for and reported:

| What is in the way | What Takumi Autopilot does |
|---|---|
| WordPress.org cannot be reached | Does not treat it as "nothing to update". Tries again within the hour; emails after a day of it. |
| Automatic updates switched off in `wp-config.php`, or by another plugin or the host through a filter | Respects the decision, pauses, and says which switch it was. |
| The WordPress folder (or the plugins or themes folder) is read-only | Skips only the updates that go into that folder and installs the rest. |
| Single files or folders of a plugin, a theme or WordPress belong to another user (typical after files were copied to the server by hand) | Skips only that update, names one of the files and how many there are. Unreadable translation files do not count: nobody needs them for a rollback. |
| An update is announced without a download (a paid plugin whose licence has lapsed) | Lists it as needing you; keeps updating everything else. |
| The whole site is in a Git (or similar) repository, even one further up the folder tree - WordPress then declines every update without a word | Pauses before the maintenance page goes up, and names the folder. WordPress's `automatic_updates_is_vcs_checkout` filter overrides it. |
| A plugin or theme is under version control, or needs a newer PHP | Lists it as needing you; keeps updating everything else. |
| WordPress declines an update for another reason | Looks up which of its conditions said no and reports it. |
| The server cannot request its own pages | Pauses, because the site could not be checked before and after an update, and explains what to ask the host. |
| WP-Cron is switched off, or the scheduled event has been deleted | The first page view after the run is overdue starts it, and the event is put back. |
| A background request never arrives | The request that is still running carries on by itself. |
| The run itself had to stop | Everything is put back, and the settings screen and `status` say when and why it stopped and what is still waiting. |
| The email cannot be sent | Kept and tried again every hour, a few times. Emails are sent from a request with all plugins loaded, so an SMTP plugin is used. |
| The server kills the process in the middle of an update | The next visit rolls back; the run is repeated within the hour. An update that stops the run twice is put on hold so the others can go ahead. |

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

Nothing to set up. Updates run every night at 03:00 site time. **Tools → Takumi Autopilot** shows what is happening - including every update that is waiting and why - and lets you change the time and the email address.

The run is started by WordPress's scheduled tasks, and by the next page view if those do not run. On a site that may go days without a single visit, call it from the server's cron instead:

```bash
# Every night at 03:00
0 3 * * * cd /path/to/wordpress && wp takumi-autopilot run --quiet
```

## Command line

| Command | What it does |
|---|---|
| `wp takumi-autopilot run` | Run now and wait. Exit status 1 if anything was rolled back or the run could not finish. |
| `wp takumi-autopilot status` | Show whether updates are running, when they last ran, and every update that is waiting, with the reason. |
| `wp takumi-autopilot check` | Show what would be updated, run the safety checks and the health check. Changes nothing. Run it as the web server's user to see what a nightly run sees; it warns you if you did not. |
| `wp takumi-autopilot held` | List updates on hold, with the number of tries and the date of the next one. |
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

The tests install three fixture plugins and offer a 2.0.0 update for each: one that is fine, one that changes the database and then dies with a fatal error, and one that breaks only the dashboard. They check that only the good update stays, that the database change is undone, that a run left half-way is rolled back by the next visit, and that nothing is left behind. They also put things in the way on purpose - WordPress.org blocked, the updater switched off half-way through a run, WP-Cron disabled and its event deleted, a background request that never arrives, an update without a download - and check that the run either finishes anyway or says exactly what stopped it. A real WordPress update from WordPress.org is rolled back and applied as part of the same run.

## License

GPLv2 or later.

Developed by Yoshiro Moriyama, [Takumi Web Services](https://takumi.ca) — Toronto, Canada.
