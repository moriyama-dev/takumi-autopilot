=== Takumi Autopilot - Auto Updates with Backup & Rollback ===
Contributors: yoshiromoriyama
Tags: auto updates, rollback, backup, maintenance, updates
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Updates core, plugins, themes and translations on its own. Takes a restore point first and rolls back automatically if anything breaks.

== Description ==

Takumi Autopilot keeps a WordPress site up to date without anyone having to watch it.

Every night it updates **everything** - WordPress itself (major versions included), plugins, themes and translations. Before it changes anything it takes a restore point of the database and of the files the updates will write to. After **each** update it checks the site. If the site broke, it puts everything back the way it was, holds back the update that caused it, and applies the rest without it.

You get an email only when something needs your attention. When everything went fine, you hear nothing.

[Report a problem or send a request on GitHub](https://github.com/moriyama-dev/takumi-autopilot/issues)

= What happens in a run =

1. **Safety checks.** Can a rollback be guaranteed on this server? If not, nothing is updated, you are told why, and WordPress's own automatic updates stay in charge.
2. **A check before updating.** The home page, the latest post, the login page, the REST API and the dashboard (as a logged-in administrator) are requested. A site that already has errors is not updated: there would be no way to tell whether an update made it worse.
3. **Maintenance page.** Visitors see a short maintenance page (HTTP 503 with Retry-After, so search engines know it is temporary). Nothing they do can be lost by a rollback.
4. **Restore point.** Every table of the site is copied inside the same database, and the folders the updates will write to are copied (plugin and theme folders are hard-linked where the server allows it, which takes no extra space).
5. **One update at a time, each followed by the same checks.** Updates are installed by WordPress's own updater, exactly as WordPress's background updates are.
6. **If a check fails:** the database tables are swapped back in a single atomic `RENAME TABLE`, and the folders are renamed back. The broken update is put on hold until a newer version comes out, and the other updates are applied again in a fresh run.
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

= Designed for hosts that cut requests short =

A run is split into short steps that continue in the background, so it completes even where PHP requests are limited to 30 seconds. If a run stops part way - the server killed the process, say - the next visit to the site notices that it stopped making progress and rolls back.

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

WordPress's scheduled tasks run when someone visits the site. Takumi Autopilot checks every hour whether today's run has happened, so a missed hour is made up for by the next visit. If it has not been able to run for three days, it emails you. Running WordPress cron from the server, or `wp takumi-autopilot run` from the server's cron, removes the dependence on visitors entirely.

= Why does it add a file to wp-content/mu-plugins? =

`takumi-autopilot-guard.php` is loaded before ordinary plugins. While a run is in progress it shows visitors the maintenance page before any other plugin is loaded - so a plugin that an update has just broken is never loaded for them - and it lets the run's own requests through. It is removed when the plugin is deactivated.

= Why are updates paused on my server? =

The settings screen lists the safety check that failed and what to do about it. The usual causes are a `DISALLOW_FILE_MODS` or `AUTOMATIC_UPDATER_DISABLED` setting in `wp-config.php`, a server where WordPress asks for FTP details to install updates, or a database user who may not create and rename tables. While updates are paused, WordPress's own automatic updates stay in charge, exactly as if this plugin were not installed.

= Can I see what happened? =

**Tools > Takumi Autopilot** shows the state of the site, the updates on hold, the safety checks and an activity log. From the command line: `wp takumi-autopilot check` shows what would be updated and runs the checks without changing anything, and `wp takumi-autopilot held` lists the updates on hold.

= How much space does the restore point need? =

About as much again as the site's database, inside the database, for the length of a run. On disk: a copy of `wp-admin` and `wp-includes` for a WordPress update (around 100 MB), and of the languages folder for translation updates. Plugin and theme folders are hard-linked where the server allows it, which takes no space. The safety checks make sure there is room before anything starts.

= Does it update itself? =

Yes, but outside a run: a run cannot replace its own code while it is running. Takumi Autopilot leaves its own updates to WordPress's automatic updater, which since WordPress 6.6 also puts a plugin back if its update causes a fatal error.

= Does it contact any external service? =

No. It requests pages of your own site to check them. Update information and packages come from WordPress.org through WordPress's own update functions, as they would without this plugin. The "Report a problem" and "Send a request" links on the settings screen open GitHub only when you click them, and send nothing by themselves.

== Changelog ==

= 0.1.0 =
* First release.
