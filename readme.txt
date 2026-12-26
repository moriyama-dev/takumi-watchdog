=== Takumi Watchdog ===
Contributors: yoshiromoriyama
Tags: monitoring, uptime, alerts, notifications, health check
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Watches your site and tells you when something is wrong. One alert per problem, one when it is fixed. Email and webhook. No account needed.

== Description ==

Most sites break quietly. A plugin update leaves a fatal error on one page, WP-Cron stops and the scheduled posts stay unpublished, the contact form's email stops going out, the certificate runs out on a Sunday. The owner hears about it from a customer, days later.

Takumi Watchdog checks the site every five minutes and writes to you when something is wrong - in plain words: what happened, since when, and what to do next.

* **One message per problem.** Not one every five minutes. You hear again only if it gets worse, and once more when it is fixed.
* **Quiet when all is well.** No daily report, no "everything is fine" email.
* **No account, no service to sign up for.** Everything runs on your own site.
* **Email and webhook.** Slack, Discord, Google Chat, ntfy, or anything that accepts a POST.
* **For the day the whole site is down:** a heartbeat the site sends out, and a status address an uptime monitor can read. A site that is down cannot send its own alert, so these two let something outside notice.

[Report a problem or send a request on GitHub](https://github.com/moriyama-dev/takumi-watchdog/issues)

= What it checks =

**Is the site up?**

* **Pages.** The home page, and any other pages you list, are requested every five minutes. A page counts as broken when it answers with an error (4xx or 5xx), comes back blank, shows a PHP error in its text, redirects in a loop, takes too long - or no longer contains a text you said must be on it.
* **Speed.** The home page is slower than the limit you set (5 seconds unless you change it), three checks in a row.
* **PHP errors.** Fatal errors are recorded at the moment they happen, on any page, with the file and line and the plugin or theme they come from. The alert is sent from the request that failed, so you hear about it even when no check is due.

**Is the site doing its work?**

* **Scheduled tasks.** Notices when WP-Cron has stopped running, and names the tasks that are overdue.
* **Scheduled posts.** A post that was due and was not published.
* **Email.** WordPress reports that sending failed and no email has gone out since.

**Is something about to break?**

* **HTTPS certificate.** Warns 14 days before it expires, and again at 3 days.
* **Disk space.** Less than 1 GB free, and again below 250 MB. Also when the uploads folder cannot be written to.
* **Theme.** The active theme is missing or broken.
* **Updates.** An update has been waiting longer than the number of days you set (14 unless you change it), or the site has stopped checking for updates.

**Is something there that should not be?**

* **Closed plugins.** A plugin you have installed was closed on WordPress.org, so it gets no more updates - and WordPress does not tell you. When the reason is a security issue and the plugin is active, this is a critical alert.
* **Abandoned plugins.** An active plugin that has not been updated for two years. Shown on the screen; not sent unless you switch it on.
* **WordPress files.** The files of WordPress itself are compared with the checksums WordPress.org publishes for your version. Changed files, and PHP files in `wp-admin` and `wp-includes` that do not belong to WordPress, are listed.
* **Uploads folder.** Uploads are for images and documents. A PHP file there is a common sign of a break-in.
* **Search engines.** "Discourage search engines from indexing this site" is ticked on a live site.
* **Site Health.** Anything WordPress's own Site Health marks as critical that is not already covered above.

= Changes it tells you about =

Some things are not a fault, but an owner wants to know the same day:

* a new administrator account, or an existing account made an administrator;
* the administration email address was changed (this one also goes to the **old** address);
* the address of the site was changed;
* a plugin stopped being active without anyone switching it off - WordPress does this when an update of the plugin fails;
* a plugin is listed as active but its files are missing;
* the theme changed without anyone switching it.

Plugins and themes that someone switched off or changed from the dashboard are kept in the history on the settings screen, without an email.

= How the alerts behave =

* A problem is reported **once**. Checks that can fail for a moment (a page, the speed, scheduled tasks) must fail more than once in a row first.
* You hear again when a warning becomes critical, or when a check finds something new - one more changed file, one more closed plugin.
* If a problem stays open, a reminder comes every 7 days. You choose the number of days, or none.
* When it is fixed you get one message saying so. This can be switched off.
* Every message lists what else is still open, so the latest one is always the whole picture.
* Alerts can be switched off for each check separately. The check is still carried out and shown on the screen.
* If an alert email cannot be sent, it is kept and tried again, and the webhook is still used.

= When the whole site is down =

A plugin runs inside WordPress. If the server is down, the database is gone or PHP does not start, it cannot tell anyone. Two things cover that:

* **Heartbeat.** Give the plugin an address and it requests that address every five minutes for as long as it is running. Free services such as Healthchecks.io, or any uptime monitor with a "heartbeat" or "push" check, tell you when the requests stop. You can have the heartbeat pause while a critical problem is open, so that the same service also reports those.
* **Status address.** A private address on your site that answers `200` when all is well and `503` when a critical problem is open, with a short JSON summary. Point any uptime monitor at it.

Neither needs an account with this plugin.

= It does not depend on WP-Cron =

A plugin that watches WP-Cron must not stop when WP-Cron does. If the five-minute run is late, the next visit to the site starts it in a separate request; if the site cannot reach itself either, a short run happens at the end of a visitor's request. The light checks keep running, and "WP-Cron has stopped" is one of the things you are then told.

= WP-CLI =

* `wp takumi-watchdog status` - what is open now. `--format=json` for scripts.
* `wp takumi-watchdog check` - run all checks now. Exits with code 2 when something critical is open, so it can be used from a system cron job or a deploy script.
* `wp takumi-watchdog test` - send a test message to every address and webhook.

= What it does not do =

* It does not fix anything. It tells you, and says what to do next.
* It is not a firewall or a malware scanner. The file checks find changed core files and PHP files in the uploads folder; they do not inspect plugins and themes.
* It keeps no long-term statistics or uptime percentages.
* Version 0.1 is for single sites. On a multisite network it does not activate.

== External services ==

This plugin contacts the following services. It has no service of its own, and sends nothing to its author.

**WordPress.org API** (`api.wordpress.org`)

* *Plugin information* (`https://api.wordpress.org/plugins/info/1.2/`). Used by the checks "Closed plugins" and "Abandoned plugins" to learn whether each installed plugin is still listed and when it was last updated. One request per installed plugin, a few at a time, repeated every three days. Sent: the plugin's slug (its folder name), and the same User-Agent WordPress itself uses, which contains the WordPress version and the address of your site.
* *Core checksums* (`https://api.wordpress.org/core/checksums/1.0/`). Used once a day by the check "WordPress files", through WordPress's own function. Sent: your WordPress version and locale, with the same User-Agent.

This service is provided by WordPress.org: [privacy policy](https://wordpress.org/about/privacy/).

**The webhook address you enter** (optional; nothing is sent until you enter one)

When an alert goes out, it is also posted to this address. Sent: the name and address of your site, the text of the alert, and a link to the settings screen. The service is whichever one you chose - for example Slack, Discord, Google Chat or ntfy - and its own terms and privacy policy apply.

**The heartbeat address you enter** (optional; nothing is sent until you enter one)

Requested every five minutes with a plain GET request. Nothing about the site is added to the request. The service is whichever one you chose, and its own terms and privacy policy apply.

**Your own site**

To check pages and response time, the site requests its own pages. To check the certificate, it opens an HTTPS connection to its own address. When WP-Cron has stopped, it starts its run with a request to its own `admin-ajax.php`. These requests go to the address of your own site and nowhere else.

== Installation ==

1. In the dashboard, go to Plugins > Add New, search for "Takumi Watchdog", install and activate it. Or upload the `takumi-watchdog` folder to `wp-content/plugins/` and activate it.
2. That is all that is needed. Alerts go to the administration email address of the site.
3. Optional: go to Settings > Takumi Watchdog to add other email addresses, a webhook, more pages to watch, or a heartbeat address. "Send a test alert" shows whether the alerts reach you.

== Frequently Asked Questions ==

= I installed it and heard nothing. Is it working? =

Yes - silence means nothing is wrong. Settings > Takumi Watchdog shows every check with its last result and when it last ran. "Send a test alert" sends one message to every address and webhook, so you can see that alerts reach you.

= Can it tell me when the site is completely down? =

Not by itself, and no plugin can: when PHP or the database is down, the plugin is not running. Use the heartbeat or the status address with a monitor outside the site. Both are described above, and both work with free services.

= How often does it check? =

The run is every five minutes. Pages, speed and scheduled tasks are looked at each time, scheduled posts and email every ten minutes, most other things every few hours, and the file checks once a day. The settings screen shows when each check last ran.

= Will it slow the site down? =

The checks run in the background, not while a visitor waits. A run is limited to 20 seconds, and the file checks continue where they stopped the next time, so a large site is scanned over several runs.

= I get an alert for something I do not care about. =

On the settings screen, under "Send alerts for", take the tick away from that check. It is still carried out and shown on the screen, but nothing is sent for it.

= Why did an alert say "This site cannot open its own pages"? =

Some servers do not allow a site to request its own address. The page checks cannot work there, and the plugin says so once instead of reporting the site as down. Everything else keeps working. Ask the host to allow loopback requests - WordPress itself needs them too.

= Which webhook services work? =

Slack, Discord and Google Chat incoming webhooks are recognised by their address and get the format they expect. For ntfy and similar services choose the plain text format. Anything else receives JSON with `title`, `text`, `site`, `url`, `status`, `problems`, `resolved` and `events`.

= Who can see the status address? =

Only someone who has the address: it contains a long random key. The answer holds the address of the site, when the checks last ran, and a one-line summary of each open problem. You can replace the key on the settings screen at any time; the old address then stops working.

= Does it work with a persistent object cache or a page cache? =

The checks request the pages the way a visitor does, so a cached page that is fine counts as fine. The plugin stores its state in the options table and reads it fresh at the start of each run.

= What does it leave behind when I delete it? =

Nothing. Deleting the plugin removes its settings, its history and its scheduled task.

== Changelog ==

= 0.1.0 =
* First version.
