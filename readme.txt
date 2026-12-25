=== Takumi Autopilot - Auto Updates with Backup & Rollback ===
Contributors: yoshiromoriyama
Tags: auto updates, rollback, backup, maintenance, updates
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Updates core, plugins, themes and translations on its own. Takes a restore point first and rolls back automatically if anything breaks.

== Description ==

Takumi Autopilot keeps a WordPress site up to date without anyone having to watch it.

Every night it updates **everything** - WordPress itself (major versions included), plugins, themes and translations. Before it changes anything it takes a restore point of the database and of the files the updates will write to. After **each** update it checks the site. If the site broke, it puts everything back the way it was, sets the update that caused it aside, and applies the rest without it.

And when an update cannot be installed at all, it says so. Updates that quietly never happen are the reason this plugin was written: whatever is in the way - WordPress.org cannot be reached, another plugin has switched updates off, a folder is read-only, a licence has run out - is named on the settings screen and in one email, instead of the site simply staying on an old version.

You get an email only when something needs your attention. When everything went fine, you hear nothing.

[Report a problem or send a request on GitHub](https://github.com/moriyama-dev/takumi-autopilot/issues)

= What happens in a run =

1. **Safety checks.** Can a rollback be guaranteed on this server? If not, nothing is updated, you are told why, and WordPress's own automatic updates stay in charge.
2. **A check before updating.** The home page, the latest post, the login page, the REST API and the dashboard (as a logged-in administrator) are requested. A site that already has errors is not updated: there would be no way to tell whether an update made it worse.
3. **Maintenance page.** Visitors see a short maintenance page (HTTP 503 with Retry-After, so search engines know it is temporary). Nothing they do can be lost by a rollback.
4. **Restore point.** Every table of the site is copied inside the same database, and the folders the updates will write to are copied (plugin and theme folders are hard-linked where the server allows it, which takes no extra space).
5. **One update at a time, each followed by the same checks.** Updates are installed by WordPress's own updater, exactly as WordPress's background updates are.
6. **If a check fails:** it is repeated a few seconds later, so that one slow answer does not undo a good update. If it fails again, the database tables are swapped back in a single atomic `RENAME TABLE`, and the folders are renamed back. The other updates are applied again in a fresh run, and then the update that failed gets a second try on its own. If it fails again it is put on hold.
7. **Done.** The restore point is deleted and visitors are let back in.

= Why rollback is a rename, not a restore =

A restore that unpacks an archive takes time, and can fail half way - leaving a site that is neither the old one nor the new one. Here the restore point is already in place next to the live site, so rolling back is a rename of tables and folders: it takes a moment, and either happens completely or not at all.

= What it catches that WordPress alone does not =

Since WordPress 6.6, WordPress puts a plugin's files back if the plugin causes a fatal error on the home page right after an automatic update. Takumi Autopilot builds on that and adds:

* the **database**: a broken update that already changed tables or options is undone too;
* **core, themes and translations**, not only plugins;
* the **dashboard, login page, REST API and latest post**, not only the home page;
* **holding back** the broken version and finishing the other updates without it;
* **one email** that says what broke, what was undone and what is on hold.

= An update on hold is not forgotten =

A version that broke the site may work a week later: the other plugin it clashed with has been updated, or the server was simply having a bad night. So a held update is tried again after one week, then after one more, then after two, then every four - always with the same restore point and the same checks - and as soon as a newer version comes out, that one is installed instead. You are told once, when it goes on hold, and not again for the same version.

= Nothing is skipped silently =

WordPress's own updater has many reasons for not installing an update, and it mentions none of them. Takumi Autopilot checks for each and reports it:

* **WordPress.org could not be reached.** That is not the same as "nothing to update". The check is repeated within the hour, and if it keeps failing for a day you are told.
* **Automatic updates are switched off** - by `AUTOMATIC_UPDATER_DISABLED` or `DISALLOW_FILE_MODS` in `wp-config.php`, or by another plugin or the host doing the same through a filter. The decision is respected, and you are told which of the two it was.
* **A folder is read-only.** If the host keeps the WordPress folder read-only, only the WordPress update is held back; plugins, themes and translations are still updated.
* **Files belong to another user** - typical after a site was copied to the server by hand. Only the updates that would have to replace those files are held back, and one of the files is named.
* **An update has no download** - typically a paid plugin whose licence has run out or was never entered.
* **The whole site is in a Git (or similar) repository** - even one further up the folder tree. WordPress then declines every update. You are told which folder it is, and the site is not closed for a run that could not install anything.
* **A plugin or theme is under version control,** or needs a newer PHP than the server has.
* **WordPress declined an update** for any other reason. The reason is looked up and shown.
* **The server cannot request its own pages,** so the site cannot be checked before and after an update.

Each of these is listed under **Tools > Takumi Autopilot** and by `wp takumi-autopilot status`.

= Designed for hosts that cut requests short =

A run is split into short steps that continue in the background, so it completes even where PHP requests are limited to 30 seconds. Every hand-over to the next background request is confirmed; if it does not arrive, the request that is still running carries on by itself.

If a run stops part way - the server killed the process, say - the next visit to the site notices that it stopped making progress and rolls back, and the run is repeated within the hour. If the same update stops the run twice, that update is put on hold and the others go ahead without it.

= It does not depend on WP-Cron alone =

The run is started by WordPress's scheduled tasks. Where those do not run - WP-Cron switched off, the scheduled event deleted by a clean-up tool, a site restored from a backup - the first page view after the run is overdue starts it instead, and the missing event is put back.

= What it does not do =

* It does not undo things outside the site: payments taken, emails sent, other services notified.
* It does not touch `wp-config.php`, the PHP version or the server's configuration.
* It does not support multisite networks yet.
* It does not send the site's data anywhere. The restore point stays on your server and is deleted at the end of each run.

== Installation ==

1. Install and activate the plugin from **Plugins > Add New**.
2. That is all. Updates run every night at 03:00 site time. To change the time, or the address problem emails go to, open **Tools > Takumi Autopilot**.

For the most reliable runs, let the server run WordPress's scheduled tasks instead of waiting for visitors, or run Takumi Autopilot from the server's cron with WP-CLI:

`wp takumi-autopilot run`

== Frequently Asked Questions ==

= What does "the site broke" mean, exactly? =

A page that answered normally before the update now answers with a server error, a PHP fatal error, a page that stops part way through, no answer at all, or an error status it did not give before (for example 404 instead of 200). You can add your own important pages - a shop's checkout, for example - with the `tkautopilot_health_targets` filter.

= My site has few visitors. Will the updates still run? =

Yes, as long as there is a visit now and then. WordPress's scheduled tasks run when someone visits the site, and Takumi Autopilot checks every hour whether today's run has happened, so a missed hour is made up for by the next visit - also when WP-Cron is switched off. If it has not been able to run for three days, it emails you. Running WordPress cron from the server, or `wp takumi-autopilot run` from the server's cron, removes the dependence on visitors entirely.

= An update is on hold. Will it stay there for ever? =

No. It is tried again after a week, and then at longer intervals, each time with a restore point and a rollback if it breaks the site again. A newer version is installed as soon as it comes out. To have the held version tried in the next run, press **Try again next run** on the settings screen, or use `wp takumi-autopilot release`.

= Why does it add a file to wp-content/mu-plugins? =

`takumi-autopilot-guard.php` is loaded before ordinary plugins. While a run is in progress it shows visitors the maintenance page before any other plugin is loaded - so a plugin that an update has just broken is never loaded for them - and it lets the run's own requests through. It is removed when the plugin is deactivated.

= Why are updates paused on my server? =

The settings screen lists the safety check that failed and what to do about it. The usual causes are a `DISALLOW_FILE_MODS` or `AUTOMATIC_UPDATER_DISABLED` setting in `wp-config.php`, another plugin (or the host) that switches automatic updates off, a server where WordPress asks for FTP details to install updates, a database user who may not create and rename tables, or a server that cannot make requests to its own address. While updates are paused, WordPress's own automatic updates stay in charge, exactly as if this plugin were not installed.

= Can I see what happened? =

**Tools > Takumi Autopilot** shows the state of the site, the updates on hold and when each is tried again, the updates that could not be installed and why, the safety checks and an activity log. From the command line: `wp takumi-autopilot status` shows the same, `wp takumi-autopilot check` shows what would be updated and runs the checks without changing anything, and `wp takumi-autopilot held` lists the updates on hold.

= How much space does the restore point need? =

About as much again as the site's database, inside the database, for the length of a run. On disk: a copy of `wp-admin` and `wp-includes` for a WordPress update (around 100 MB), and of the languages folder for translation updates. Plugin and theme folders are hard-linked where the server allows it, which takes no space. The safety checks make sure there is room before anything starts.

= Does it update itself? =

Yes, but outside a run: a run cannot replace its own code while it is running. Takumi Autopilot leaves its own updates to WordPress's automatic updater, which since WordPress 6.6 also puts a plugin back if its update causes a fatal error.

= Does it contact any external service? =

No. It requests pages of your own site to check them, and to start or continue a run. Update information and packages come from WordPress.org through WordPress's own update functions, as they would without this plugin. The "Report a problem" and "Send a request" links on the settings screen open GitHub only when you click them, and send nothing by themselves.

== Changelog ==

= 0.2.1 =
* Checks beforehand whether the web server may read and replace the files of each update. An update it cannot replace is listed with the name of a file, and the others are installed. Before, one such file stopped the whole run.
* Notices before the run starts that the whole site is in a Git (or similar) repository, where WordPress declines every automatic update, and names the folder. Before, the maintenance page went up for nothing.
* A translation file the web server cannot read no longer stops a run. It stays where it is, also after a rollback.
* The settings screen and `wp takumi-autopilot status` say when the last run had to stop, why, and what is still waiting.
* Emails are sent from a request with the site's other plugins loaded, so that a plugin that sends email through SMTP is used. An email that cannot be sent is kept and tried again.
* While an update is being checked, WordPress no longer sends its own "technical issue" email about an error that is undone moments later.
* While WordPress itself is updated or rolled back by the command `wp takumi-autopilot run`, visitors see the maintenance page all the way through. Before, the page could give way to an error for a second or two.
* Folders keep their exact permissions after a rollback.
* `wp takumi-autopilot check` says so when it is run as another user than the web server's, because the result can differ.
* `wp takumi-autopilot run` no longer exits with status 1 only because an update needs a person.

= 0.2.0 =
* An update on hold is tried again: once more in the same night on its own, then after a week, and at longer intervals after that. A newer version is still installed as soon as it comes out.
* A failed check for updates is reported as such instead of counting as "nothing to update", and is repeated within the hour.
* Says why an update was not installed: automatic updates switched off by another plugin or the host, a read-only folder, an update without a download, or WordPress declining it.
* A read-only WordPress folder holds back only the WordPress update, not the others.
* Starts by itself on the next page view when WP-Cron is switched off or the scheduled event is missing.
* A background request that does not arrive no longer stalls a run: the running request carries on.
* A run the server cut short is repeated within the hour, and an update that stops the run twice is put on hold.
* A failed health check is repeated before anything is rolled back.
* New command: `wp takumi-autopilot status`.
* A site that is updated from the server's cron with `wp takumi-autopilot run` is no longer told that its scheduled tasks have stopped.
* The maintenance page no longer lets a request through on the strength of WordPress's scrape parameters alone.

= 0.1.0 =
* First release.
