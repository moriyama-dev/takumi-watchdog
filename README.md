English | [日本語](README.ja.md)

# Takumi Watchdog

**A WordPress plugin that watches the site it runs on and writes to you when something is wrong — pages that fail, PHP fatal errors, WP-Cron that has stopped, email that is not going out, an expiring certificate, changed core files and more. One alert per problem, one when it is fixed. No account, no outside service.**

[Report a problem](https://github.com/moriyama-dev/takumi-watchdog/issues/new?labels=bug) · [Send a request](https://github.com/moriyama-dev/takumi-watchdog/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-watchdog/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.7%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

---

## Why this exists

Most sites break quietly. A plugin update leaves a fatal error on one page. WP-Cron stops, and the scheduled posts stay unpublished. The contact form's email stops going out. The certificate runs out on a Sunday. Nothing on the dashboard changes, and the owner hears about it from a customer, days later.

The tools that would have noticed tend to fall into two groups. Uptime services look from outside and see one thing: whether the home page answers. Monitoring plugins see more, but most want an account with their service, send a report every day whether or not anything happened, or repeat the same alert until someone switches them off.

Takumi Watchdog is the plain version: it looks at the site from inside every five minutes, and stays silent until there is something to say.

## What an alert looks like

```text
Subject: [Example Shop] Problem: The HTTPS certificate expires in 2 days (December 27, 2026)

Takumi Watchdog, watching https://example.com/

NEW PROBLEMS
------------
[CRITICAL] The HTTPS certificate expires in 2 days (December 27, 2026)
Since: December 25, 2026 10:45 pm

After that day, browsers show visitors a full-page security warning instead of the site.

What to do: Ask your host, or whoever set up HTTPS for the site, to renew the
certificate. If it is renewed automatically (Let's Encrypt), the renewal is failing:
the host's control panel usually says why.
```

What happened, since when, what it means, what to do next. Plain text, so it reads the same in every mail program and in a chat channel.

## What it checks

| | Check | It is a problem when |
|---|---|---|
| **Is the site up?** | Pages | The home page, or a page you listed, answers with an error, comes back blank, shows a PHP error, redirects in a loop, times out, or no longer contains a text you said must be there. Twice in a row. |
| | Speed | The home page takes longer than your limit (5 s by default), three times in a row. |
| | PHP errors | A fatal error stopped a page — any page, for any visitor. Recorded as it happens, with file, line, and the plugin or theme it comes from. |
| **Is it doing its work?** | Scheduled tasks | WP-Cron has stopped running. The overdue tasks are named. |
| | Scheduled posts | A post was due and was not published. |
| | Email | WordPress reports that sending failed, and nothing has gone out since. |
| **Is something about to break?** | HTTPS certificate | It expires within 14 days (critical within 3). |
| | Disk space | Less than 1 GB free (critical below 250 MB), or the uploads folder cannot be written to. |
| | Theme | The active theme, or its parent, is missing or broken. |
| | Updates | An update has waited longer than your limit (14 days by default), or the site has stopped checking for updates. |
| **Is something there that should not be?** | Closed plugins | An installed plugin was closed on WordPress.org. Critical when it is active and the reason is a security issue. |
| | Abandoned plugins | An active plugin has had no update for two years. Shown on the screen; alerts are off by default. |
| | WordPress files | A core file differs from the checksums WordPress.org publishes, or a PHP file that is not part of WordPress sits in `wp-admin` or `wp-includes`. |
| | Uploads folder | A PHP file is in the uploads folder. |
| | Search engines | "Discourage search engines" is ticked on a live site. |
| | Site Health | WordPress's own Site Health marks something as critical that is not covered above. |

It also tells you, the same day, about changes that are not faults but that an owner wants to know about:

- a new administrator account, or an account that was made an administrator;
- the administration email address was changed — this message also goes to the **old** address;
- the address of the site was changed;
- a plugin stopped being active without anyone switching it off (WordPress does this when an update of the plugin fails), or is listed as active while its files are gone;
- the theme changed without anyone switching it.

## How the alerts behave

The rule the plugin is built around: **a message means something changed.**

- A problem is reported once. You hear again when a warning becomes critical, or when the same check finds something new — one more changed file, one more closed plugin.
- When it is fixed, one message says so. (Can be switched off.)
- A problem that stays open is brought up again every 7 days. Set the number of days, or 0 for never.
- Every message lists what else is still open, so the latest one is always the whole picture.
- Checks that can fail for a moment must fail more than once in a row before they count.
- Alerts can be switched off per check. The check still runs and is shown on the screen.
- If the alert email cannot be sent, it is kept and tried again — and the webhook is used either way.

## When the whole site is down

A plugin runs inside WordPress. When the server is off or the database is gone, the plugin is gone too. Two small things let something outside notice. Neither needs an account with this plugin.

**Heartbeat.** Enter an address, and the site requests it after every run, about every five minutes. Services with a "heartbeat" or "ping" check (Healthchecks.io, Uptime Kuma, Better Stack and others) raise their alarm when the requests stop. Optionally the heartbeat pauses while a critical problem is open, so the same service reports those too.

**Status address.** A private address on the site that an uptime monitor can watch instead of the home page:

```text
GET https://example.com/wp-json/takumi-watchdog/v1/status?key=…

HTTP/1.1 503 Service Unavailable
Cache-Control: no-store

{
  "status": "critical",
  "site": "https://example.com/",
  "checked": "2026-12-25T22:45:46+00:00",
  "age": 116,
  "stale": false,
  "problems": [
    {
      "check": "certificate",
      "status": "critical",
      "summary": "The HTTPS certificate expires in 2 days (December 27, 2026)",
      "since": "2026-12-25T22:45:46+00:00"
    }
  ]
}
```

`200` while all is well, `503` while a critical problem is open, no answer at all when the site is down. The key is long and random, and can be replaced on the settings screen.

## It does not depend on WP-Cron

A plugin that reports "WP-Cron has stopped" cannot rely on WP-Cron to say so.

1. Normally a WP-Cron event starts the run every five minutes.
2. If no run has happened for about 20 minutes, the next visit to the site starts one in a separate background request.
3. If that does not work either — some hosts do not let a site request itself — a short run takes place at the end of a visitor's request. The slow checks are left out of that run.

Whichever way the run was started is shown on the settings screen, and when it was not WP-Cron, the "Scheduled tasks" check tells you so.

PHP fatal errors do not wait for a run at all: the plugin loads before the other plugins, catches the error in the request that died, and sends the alert from there (at most one every 15 minutes).

## Requirements

- WordPress 6.7 or later, PHP 7.4 or later
- Not a multisite network (the plugin refuses to activate on one for now)

## Installation

### From WordPress.org (once listed — easiest, and updates itself)

Not listed yet. Once it is: **Plugins → Add New**, search for "Takumi Watchdog", **Install**, **Activate**. WordPress then keeps the plugin up to date.

### From GitHub (now)

1. Download the latest code: **Code → Download ZIP** on this page.
2. Unzip it and rename the folder from `takumi-watchdog-main` to `takumi-watchdog`.
3. Zip that folder again, then in WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, **Install Now**, **Activate**.

With SSH access and WP-CLI on the server, this is the easier way to stay up to date:

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-watchdog.git
wp plugin activate takumi-watchdog

# later, to update
cd wp-content/plugins/takumi-watchdog && git pull
```

A plugin installed from GitHub is not updated automatically.

## Setting it up

There is nothing that has to be set. After activation the checks start within a few minutes, and alerts go to the administration email address of the site.

Worth two minutes, under **Settings → Takumi Watchdog**:

1. Press **Send a test alert**, and see that it arrives. An alert that lands in the spam folder is no alert.
2. Add the pages the site lives on — the contact form, the checkout — one path per line. To make sure a page shows what it should, add a vertical bar and a few words that are always on it: `/contact/ | Send message`.
3. Add a webhook if you would rather hear in a chat channel, or as well. It keeps working when the site cannot send email.
4. Give the status address or a heartbeat address to a monitor outside the site.

## Settings

| Setting | Default | |
|---|---|---|
| Email addresses | the site's administration address | Up to 5, one per line. |
| Webhook | — | An incoming webhook of Slack, Discord or Google Chat (recognised by its address), an ntfy topic (choose plain text), or anything that accepts a POST. |
| When a problem ends | send a message | |
| While a problem stays open | 7 days between reminders | 0 for none. |
| Pages besides the home page | — | Up to 5 paths, each optionally with a text that must be on the page. |
| Slow | more than 5 seconds, three times in a row | |
| Updates | overdue after 14 days | |
| Send alerts for | every check except "Abandoned plugins" | |
| Heartbeat | — | With the option to pause while a critical problem is open. |
| Status address | made at activation | A new key can be made at any time. |

Anything other than Slack, Discord and Google Chat receives this JSON:

```json
{
  "title": "[Example Shop] Problem: Only 500 MB of disk space left",
  "text": "…the same text as the email…",
  "site": "https://example.com/",
  "url": "https://example.com/wp-admin/options-general.php?page=takumi-watchdog",
  "status": "warning",
  "problems": [ { "check": "disk", "status": "warning", "summary": "Only 500 MB of disk space left" } ],
  "resolved": [],
  "events": []
}
```

## WP-CLI

```bash
wp takumi-watchdog status                  # what every check found the last time it ran, and when (site time)
wp takumi-watchdog status --format=json
wp takumi-watchdog check                   # run every check now; alerts are sent as usual
wp takumi-watchdog check pages certificate # only these
wp takumi-watchdog check --due             # only the ones whose turn it is
wp takumi-watchdog test                    # a test alert to every address and the webhook
```

`check` exits with code 2 while a critical problem is open, so it can end a deploy script, or run from the system's cron instead of WP-Cron:

```cron
*/5 * * * * cd /var/www/example.com && wp takumi-watchdog check --due --quiet
```

## For developers

A check is a small class. Add your own with the `tkwatchdog_checks` filter; it then gets everything the built-in ones have — the schedule, "report once", reminders, the row on the settings screen, the switch for its alerts.

```php
add_filter( 'tkwatchdog_checks', function ( $checks ) {
	$checks[] = new class() extends TKWatchdog_Check {
		public function id() {
			return 'orders_stalled';
		}

		public function label() {
			return 'Orders';
		}

		public function description() {
			return 'The shop took an order in the last two days.';
		}

		public function interval() {
			return HOUR_IN_SECONDS;
		}

		public function run() {
			$last = (int) get_option( 'myshop_last_order_time' );
			if ( $last > time() - 2 * DAY_IN_SECONDS ) {
				return $this->ok( 'Orders are coming in.' );
			}
			return $this->problem(
				self::WARNING,
				'No order for two days',
				'The last order came in on ' . $this->when( $last ) . '.',
				'Place a test order to see whether the checkout still works.'
			);
		}
	};
	return $checks;
} );
```

Other filters:

```php
// A folder in uploads where a plugin legitimately keeps PHP files.
add_filter( 'tkwatchdog_uploads_php_ignore', function ( $paths ) {
	$paths[] = 'some-plugin/cache/';
	return $paths;
} );

// Site Health tests whose critical results should not raise an alert.
add_filter( 'tkwatchdog_site_health_skip', function ( $tests ) {
	$tests[] = 'persistent_object_cache';
	return $tests;
} );

// The certificate is ended somewhere PHP cannot see (a proxy, a load balancer):
// say when it expires, as a Unix timestamp.
add_filter( 'tkwatchdog_certificate_expires', function ( $expires, $host ) {
	return strtotime( '2027-03-01 00:00:00 UTC' );
}, 10, 2 );

// Free disk space in bytes, where disk_free_space() is disabled or wrong.
add_filter( 'tkwatchdog_disk_free', function ( $free ) {
	return 12 * GB_IN_BYTES;
} );
```

## How it is tested

`bin/dev-site.sh` starts a throwaway WordPress and MySQL in Docker, bound to `127.0.0.1`, and runs the suite against it over HTTP and WP-CLI:

```bash
bin/dev-site.sh up      # WordPress 7.2, PHP 8.3, MySQL 8.0
bin/dev-site.sh test    # 354 end-to-end checks
bin/dev-site.sh check   # Plugin Check, and debug.log
bin/dev-site.sh down    # remove everything it created
```

The suite breaks the site on purpose and reads what the plugin then sends. A small must-use plugin can make any page blank, slow or a 500, throw a real fatal error, make email fail, answer for WordPress.org, and move the stored timestamps back by hours or days; every email and every webhook request is written to a log the tests read. So the tests cover the rules that matter most and are easiest to get wrong: one message per problem, none in between, a second one only when it gets worse, a reminder after the set number of days, a resolved message only for problems that were announced — and that the checks keep running when WP-Cron is switched off and the site cannot request itself.

Not covered by the suite: real Slack, Discord and ntfy endpoints (the requests are checked, not their arrival), reading a real certificate over HTTPS (the test site is HTTP), and Windows servers.

## Not in this version

- Multisite networks
- Checking the files of plugins and themes (core files and the uploads folder are checked)
- Uptime statistics and history beyond the recent entries on the settings screen
- Translations of the screens (the plugin is ready for them; only English ships)

## Uninstalling

Deactivating the plugin stops the checks. Deleting it removes its settings, its history and its scheduled task. Nothing is left in the database.

## Privacy

The plugin has no service of its own and sends nothing to its author. It contacts:

- **WordPress.org** — to ask whether each installed plugin is still listed (the plugin's slug is sent, a few plugins per run, every three days) and for the checksums of your WordPress version (once a day). Both are requests WordPress itself makes in other places.
- **The webhook and heartbeat addresses you enter**, if you enter any.
- **Your own site** — to load its pages the way a visitor would, and to read its certificate.

Nothing about your visitors is collected or sent.

## License

GPL v2 or later. See [LICENSE](LICENSE).
