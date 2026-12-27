#!/usr/bin/env bash
#
# Throwaway WordPress site in Docker for developing and testing this plugin.
#
#   bin/dev-site.sh up       start MySQL + WordPress, install WordPress, deploy and activate the plugin
#   bin/dev-site.sh deploy   copy the working tree into the site again
#   bin/dev-site.sh test     run the end-to-end tests, or only the groups named after it
#   bin/dev-site.sh check    Plugin Check and debug.log
#   bin/dev-site.sh pot      regenerate languages/takumi-watchdog.pot
#   bin/dev-site.sh wp ...   run a WP-CLI command against the site
#   bin/dev-site.sh status   show the containers, volumes and network this script created
#   bin/dev-site.sh down     remove the containers, volumes and network (images are kept)
#   bin/dev-site.sh clean    down, then also remove the local state directory
#
# The site listens on 127.0.0.1 only. Everything created is labelled so that
# "down" removes exactly what "up" made and nothing else.
#
# A must-use plugin (tests/fixtures/tkwd-test-helper.php) stands in for the
# outside world: it keeps outgoing email in a file, answers the webhook and
# heartbeat addresses used by the tests, and provides pages that break on
# purpose. WP-Cron is switched off by it, so that nothing runs between two
# steps of a test unless the test asks for it.
#
set -euo pipefail

SLUG="takumi-watchdog"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
INSTANCE="${TKWATCHDOG_DEV_INSTANCE:+-${TKWATCHDOG_DEV_INSTANCE}}"
STATE="${XDG_STATE_HOME:-${HOME}/.local/state}/${SLUG}-dev-site${INSTANCE}"
PORT="${TKWATCHDOG_DEV_PORT:-18089}"
URL="http://127.0.0.1:${PORT}"

LABEL="moriyama.test=${SLUG}${INSTANCE}"
NET="tkwd-dev${INSTANCE}-net"
DB="tkwd-dev${INSTANCE}-db"
WP="tkwd-dev${INSTANCE}-wp"
DB_VOL="tkwd-dev${INSTANCE}-db-data"
WP_VOL="tkwd-dev${INSTANCE}-wp-html"

DB_IMAGE="mysql:8.0"
WP_IMAGE="wordpress:php8.3-apache"
CLI_IMAGE="wordpress:cli-php8.3"

DOCROOT="/var/www/html"
CONTENT="${DOCROOT}/wp-content"
MAIL_LOG="${CONTENT}/tkwd-mail.log"
HTTP_LOG="${CONTENT}/tkwd-http.log"

log() { printf '==> %s\n' "$*"; }
die() { printf 'error: %s\n' "$*" >&2; exit 1; }

secret() {
	local file="${STATE}/$1"
	if [[ ! -s "${file}" ]]; then
		head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24 > "${file}"
		chmod 600 "${file}"
	fi
	cat "${file}"
}

db_env() {
	printf -- '-e\nWORDPRESS_DB_HOST=%s\n-e\nWORDPRESS_DB_NAME=wordpress\n-e\nWORDPRESS_DB_USER=wp\n-e\nWORDPRESS_DB_PASSWORD=%s\n' \
		"${DB}" "$(secret db-password)"
}

# WP-CLI shares the WordPress container's network namespace, so
# 127.0.0.1:${PORT} is Apache for it too.
wp_cli() {
	local -a env
	mapfile -t env < <(db_env)
	docker run --rm -i \
		--label "${LABEL}" \
		--network "container:${WP}" \
		--volumes-from "${WP}" \
		--user 33:33 \
		--cap-drop ALL \
		--security-opt no-new-privileges \
		--pids-limit 256 \
		--memory 512m \
		-e HOME=/tmp \
		"${env[@]}" \
		"${CLI_IMAGE}" wp "$@"
}

in_wp() { docker exec "${WP}" "$@"; }

# Copy a host directory into the container, owned by www-data.
push_dir() {
	local src="$1" dest="$2"
	in_wp rm -rf "${dest}"
	in_wp mkdir -p "${dest}"
	tar -C "${src}" -cf - . | docker exec -i "${WP}" tar -C "${dest}" -xf -
	in_wp chown -R www-data:www-data "${dest}"
}

require_site() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
}

deploy() {
	require_site
	local stage="${STATE}/stage/${SLUG}"
	rm -rf "${stage}"
	mkdir -p "${stage}"
	rsync -a \
		--exclude '.git' --exclude '.gitignore' --exclude 'bin/' --exclude 'tests/' \
		--exclude 'dist/' --exclude '*.md' --exclude 'languages/*.po' --exclude 'languages/*.mo' \
		"${ROOT}/" "${stage}/"
	push_dir "${stage}" "${CONTENT}/plugins/${SLUG}"

	in_wp mkdir -p "${CONTENT}/mu-plugins"
	docker cp -q "${ROOT}/tests/fixtures/tkwd-test-helper.php" "${WP}:${CONTENT}/mu-plugins/tkwd-test-helper.php"
	in_wp chown -R www-data:www-data "${CONTENT}/mu-plugins"

	# Plugins the tests switch on and off, close and abandon.
	local fixture
	for fixture in "${ROOT}"/tests/fixtures/plugins/*/; do
		[[ -d "${fixture}" ]] || continue
		push_dir "${fixture}" "${CONTENT}/plugins/$(basename "${fixture}")"
	done

	# The test files that run inside WordPress (wp eval-file).
	push_dir "${ROOT}/tests/php" "${CONTENT}/tkwd-tests"

	log "Deployed $(git -C "${ROOT}" rev-parse --short HEAD 2>/dev/null || echo 'working tree')"
}

wait_for_db() {
	local i
	for i in $(seq 1 60); do
		if docker exec "${DB}" mysqladmin ping -h 127.0.0.1 -uwp -p"$(secret db-password)" --silent >/dev/null 2>&1; then
			return 0
		fi
		sleep 2
	done
	die "MySQL did not become ready; see: docker logs ${DB}"
}

cmd_up() {
	mkdir -p "${STATE}"
	chmod 700 "${STATE}"

	docker network inspect "${NET}" >/dev/null 2>&1 || docker network create --label "${LABEL}" "${NET}" >/dev/null
	docker volume inspect "${DB_VOL}" >/dev/null 2>&1 || docker volume create --label "${LABEL}" "${DB_VOL}" >/dev/null
	docker volume inspect "${WP_VOL}" >/dev/null 2>&1 || docker volume create --label "${LABEL}" "${WP_VOL}" >/dev/null

	if ! docker container inspect "${DB}" >/dev/null 2>&1; then
		log "Starting MySQL"
		docker run -d --name "${DB}" \
			--label "${LABEL}" \
			--network "${NET}" \
			-v "${DB_VOL}:/var/lib/mysql" \
			--cap-drop ALL \
			--cap-add CHOWN --cap-add SETUID --cap-add SETGID --cap-add DAC_OVERRIDE --cap-add FOWNER \
			--security-opt no-new-privileges \
			--pids-limit 512 \
			--memory 1g \
			-e MYSQL_RANDOM_ROOT_PASSWORD=yes \
			-e MYSQL_DATABASE=wordpress \
			-e MYSQL_USER=wp \
			-e MYSQL_PASSWORD="$(secret db-password)" \
			"${DB_IMAGE}" >/dev/null
	fi
	wait_for_db

	if ! docker container inspect "${WP}" >/dev/null 2>&1; then
		log "Starting WordPress on ${URL}"
		local -a env
		mapfile -t env < <(db_env)
		docker run -d --name "${WP}" \
			--label "${LABEL}" \
			--network "${NET}" \
			-p "127.0.0.1:${PORT}:${PORT}" \
			-v "${WP_VOL}:${DOCROOT}" \
			--cap-drop ALL \
			--cap-add CHOWN --cap-add SETUID --cap-add SETGID --cap-add DAC_OVERRIDE --cap-add FOWNER \
			--cap-add NET_BIND_SERVICE --cap-add KILL \
			--security-opt no-new-privileges \
			--pids-limit 512 \
			--memory 1g \
			"${env[@]}" \
			-e WORDPRESS_DEBUG=1 \
			-e WORDPRESS_CONFIG_EXTRA="define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false );" \
			--entrypoint bash \
			"${WP_IMAGE}" -c "echo 'Listen ${PORT}' >> /etc/apache2/ports.conf && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:*>/' /etc/apache2/sites-enabled/000-default.conf && exec docker-entrypoint.sh apache2-foreground" >/dev/null
	fi

	local i
	for i in $(seq 1 60); do
		in_wp test -f "${DOCROOT}/wp-config.php" 2>/dev/null && break
		sleep 1
	done

	if ! wp_cli core is-installed >/dev/null 2>&1; then
		log "Installing WordPress"
		wp_cli core install \
			--url="${URL}" \
			--title="Watchdog dev" \
			--admin_user=admin \
			--admin_password="$(secret admin-password)" \
			--admin_email=admin@example.com \
			--skip-email >/dev/null
		wp_cli rewrite structure '/%postname%/' >/dev/null
		wp_cli plugin delete akismet hello >/dev/null 2>&1 || true
	fi

	deploy
	wp_cli plugin activate "${SLUG}" >/dev/null
	log "Ready: ${URL}/wp-admin/  (user: admin, password in ${STATE}/admin-password)"
}

# --- tests -------------------------------------------------------------------

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$*"; }
ng()  { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$*"; }
expect() { # description, actual, wanted
	if [[ "$2" == "$3" ]]; then ok "$1"; else ng "$1 (got '$2', wanted '$3')"; fi
}
expect_has() { # description, haystack, needle
	if [[ "$2" == *"$3"* ]]; then ok "$1"; else ng "$1 (no '$3' in '${2:0:600}')"; fi
}
expect_lacks() { # description, haystack, needle
	if [[ "$2" != *"$3"* ]]; then ok "$1"; else ng "$1 (found '$3')"; fi
}

TEST_GROUPS=(incidents checks events outside cron wpcron cli admin uninstall)

TESTS="${CONTENT}/tkwd-tests"

# Run a snippet inside WordPress with the test library loaded.
wp_php() {
	wp_cli eval "require '${TESTS}/lib.php'; $1"
}

# Most of the tests are PHP files that run inside WordPress and print one
# line per assertion: "ok<TAB>name" or "FAIL<TAB>name<TAB>detail".
php_group() { # file name without .php
	local line status name detail seen=0
	echo "$1"
	while IFS=$'\t' read -r status name detail; do
		case "${status}" in
			ok) ok "${name}"; seen=1 ;;
			FAIL) ng "${name} (${detail})"; seen=1 ;;
			'') ;;
			*) ng "unexpected output: ${status} ${name} ${detail}" ;;
		esac
	done < <(wp_cli eval-file "${TESTS}/$1.php" 2>&1)
	(( seen )) || ng "$1 produced no result"
}

test_incidents() { php_group incidents; }
test_checks() { php_group checks; }
test_events() { php_group events; }
test_outside() { php_group outside; }
test_cron() { php_group cron; }

# The run as wp-cron.php starts it, in a real request.
test_wpcron() {
	echo "wpcron"
	wp_php "t_reset(); t_flag( 'cron_on', 1 ); wp_clear_scheduled_hook( 'tkwatchdog_tick' ); wp_schedule_event( time() - 5, 'tkwatchdog_five_minutes', 'tkwatchdog_tick' );" >/dev/null
	expect_has "the run is on the list of scheduled events" "$(wp_cli cron event list --fields=hook,recurrence --format=csv)" 'tkwatchdog_tick,"5 minutes"'
	curl -s -o /dev/null --max-time 180 "${URL}/wp-cron.php"
	expect "a request to wp-cron.php starts the run" "$(wp_php "echo t_state( 'source' );")" "cron"
	expect "all checks had their turn" "$(wp_php "echo count( TKWatchdog_Store::checks() );")" "16"
	expect_has "the next run is scheduled" "$(wp_php "echo wp_next_scheduled( 'tkwatchdog_tick' ) > time() ? 'later' : 'not';")" "later"
	wp_php "t_reset();" >/dev/null
}

test_cli() {
	echo "cli"
	local out code
	wp_php "t_reset();" >/dev/null

	out="$(wp_cli takumi-watchdog check disk theme 2>&1)" && code=0 || code=$?
	expect "wp takumi-watchdog check: exit status 0 when nothing is critical" "${code}" "0"
	expect_has "it names the checks it carried out" "${out}" "Carried out: disk, theme"

	out="$(wp_cli takumi-watchdog status --format=json 2>/dev/null)"
	expect "wp takumi-watchdog status lists every check" "$(python3 -I -c 'import json,sys; print(len(json.load(sys.stdin)))' <<<"${out}")" "16"
	expect "with the result of the ones that ran" "$(python3 -I -c 'import json,sys; print([r["status"] for r in json.load(sys.stdin) if r["check"]=="disk"][0])' <<<"${out}")" "ok"

	# The time of a check is given on the site's clock. A site nine hours
	# ahead of UTC shows the difference.
	local zone at
	zone="$(wp_cli option get timezone_string 2>/dev/null || true)"
	wp_cli option update timezone_string 'Asia/Tokyo' >/dev/null 2>&1
	at="$(wp_php "echo t_entry( 'disk' )['checked'];")"
	out="$(wp_cli takumi-watchdog status --format=json 2>/dev/null)"
	expect "the time of a check is the site's own, with its offset from UTC" \
		"$(python3 -I -c 'import json,sys; print([r["checked"] for r in json.load(sys.stdin) if r["check"]=="disk"][0])' <<<"${out}")" \
		"$(TZ=Asia/Tokyo date -d "@${at}" '+%Y-%m-%d %H:%M:%S +09:00')"
	expect "a check that has not run yet has no time" \
		"$(python3 -I -c 'import json,sys; print(repr([r["checked"] for r in json.load(sys.stdin) if r["check"]=="pages"][0]))' <<<"${out}")" "''"
	wp_cli option update timezone_string "${zone}" >/dev/null 2>&1

	wp_php "t_flag( 'disk_free', 100 * MB_IN_BYTES );" >/dev/null
	out="$(wp_cli takumi-watchdog check disk 2>&1)" && code=0 || code=$?
	expect "exit status 2 while a critical problem is open" "${code}" "2"
	expect_has "with the count" "${out}" "Open problems: 1 critical, 0 warning"
	expect_has "and a note that an alert went out" "${out}" "An alert was sent."

	out="$(wp_cli takumi-watchdog check no_such_check 2>&1)" && code=0 || code=$?
	expect_has "an unknown check is refused" "${out}" "No such check: no_such_check"

	out="$(wp_cli takumi-watchdog test 2>&1)" && code=0 || code=$?
	expect_has "wp takumi-watchdog test sends the test alert" "${out}" "email: sent"
	expect_has "and says that no webhook is set" "${out}" "webhook: not set up"
	wp_php "t_reset();" >/dev/null
}

# --- the settings screen, through HTTP like a browser ---------------------------

JAR=""

login() { # user, password
	JAR="$(mktemp "${STATE}/cookies.XXXXXX")"
	curl -s -o /dev/null -c "${JAR}" -b "wordpress_test_cookie=WP%20Cookie%20check" \
		--data-urlencode "log=$1" --data-urlencode "pwd=$2" --data-urlencode "testcookie=1" \
		--data-urlencode "wp-submit=Log In" "${URL}/wp-login.php"
}

admin_get() { curl -s -b "${JAR}" "${URL}/wp-admin/$1"; }

# The nonce of the form that posts the given action.
nonce_for() { # page html, action
	python3 -I -c '
import re, sys
html = sys.stdin.read()
m = re.search(r"name=\"_wpnonce\" value=\"([0-9a-f]+)\"[^<]*<input[^>]*_wp_http_referer[^>]*>\s*<input type=\"hidden\" name=\"action\" value=\"" + re.escape(sys.argv[1]) + "\"", html)
print(m.group(1) if m else "")
' "$2" <<<"$1"
}

# POST to admin-post.php; prints "status location".
admin_post() { # curl data arguments...
	curl -s -o /dev/null -b "${JAR}" -w '%{http_code} %{redirect_url}' "$@" "${URL}/wp-admin/admin-post.php"
}

test_admin() {
	echo "admin"
	local page out nonce screen="options-general.php?page=${SLUG}"
	wp_php "t_reset();" >/dev/null

	expect "the screen is not for visitors" "$(curl -s -o /dev/null -w '%{http_code}' "${URL}/wp-admin/${screen}")" "302"

	login admin "$(secret admin-password)"
	page="$(admin_get "${screen}")"
	expect_has "an administrator gets the screen" "${page}" "<h1>Takumi Watchdog</h1>"
	expect_has "before the first run it says so" "${page}" "The first checks are about to run"
	expect_has "it has the button to run the checks" "${page}" "Check everything now"
	expect_has "and the one for a test alert" "${page}" "Send a test alert"
	expect_has "it shows the status address" "${page}" "/wp-json/takumi-watchdog/v1/status?key="
	expect_has "it lists the checks (first)" "${page}" "<strong>Pages</strong>"
	expect_has "it lists the checks (last)" "${page}" "<strong>Site Health</strong>"
	expect_has "abandoned plugins are marked as not sending alerts" "${page}" "<strong>Abandoned plugins</strong> <span class=\"tkwatchdog-tag\">alerts off</span>"
	expect_has "it links to Report a problem" "${page}" "github.com/moriyama-dev/takumi-watchdog/issues/new?labels=bug"
	expect_has "then Send a request" "${page}" "github.com/moriyama-dev/takumi-watchdog/issues/new?labels=enhancement"
	expect_has "the report comes with the versions filled in" "${page}" "Takumi%20Watchdog%3A%200.1.0"
	expect_lacks "and nothing that identifies the site" "$(grep -o 'issues/new[^"]*' <<<"${page}")" "127.0.0.1"
	expect_has "the Plugins screen links to the settings" "$(admin_get plugins.php)" "${screen}\">Settings</a>"

	# Run the checks.
	nonce="$(nonce_for "${page}" tkwatchdog_check)"
	out="$(admin_post --data-urlencode "action=tkwatchdog_check" --data-urlencode "_wpnonce=${nonce}")"
	expect_has "Check everything now runs and comes back" "${out}" "302 ${URL}/wp-admin/${screen}&notice=checked"
	page="$(admin_get "${screen}&notice=checked")"
	expect_has "with a line about what was done" "${page}" "checks carried out."
	expect_has "the results are on the screen" "${page}" "1 page loads."
	expect_has "a finding is shown with what to do" "${page}" "Details and what to do"
	expect_has "and since when" "${page}" "Since "
	expect_has "the history has it" "${page}" "The plugin TKWD Fixture Closed has been closed on WordPress.org"
	expect_has "the headline counts it" "${page}" "1 problem to look at"
	expect "the finding was sent as an alert" "$(wp_php "echo count( t_mails() );")" "1"

	# The admin bar.
	expect_has "the admin bar shows a badge while a problem is open" "$(curl -s -b "${JAR}" "${URL}/")" "Watchdog: 1 problem"
	expect_lacks "visitors see nothing of it" "$(curl -s "${URL}/")" "tkwatchdog"

	# The test alert.
	nonce="$(nonce_for "${page}" tkwatchdog_test)"
	out="$(admin_post --data-urlencode "action=tkwatchdog_test" --data-urlencode "_wpnonce=${nonce}")"
	expect_has "Send a test alert comes back" "${out}" "notice=tested"
	expect_has "and says where the email went" "$(admin_get "${screen}&notice=tested")" "Test email handed to the mail system for admin@example.com."
	expect_has "the email is a test alert" "$(wp_php "echo t_mail()['subject'];")" "Test alert from Takumi Watchdog"

	# Saving.
	nonce="$(nonce_for "${page}" tkwatchdog_save)"
	local -a shown=()
	local id
	for id in $(wp_php "echo implode( ' ', array_keys( TKWatchdog_Checks::all() ) );"); do
		shown+=(--data-urlencode "shown[]=${id}")
		[[ "${id}" == "updates" ]] || shown+=(--data-urlencode "alert[]=${id}")
	done
	out="$(admin_post --data-urlencode "action=tkwatchdog_save" --data-urlencode "_wpnonce=${nonce}" \
		--data-urlencode "recipients=first@example.com, second@example.com" \
		--data-urlencode "webhook_url=https://example.com/tkwd-hook" --data-urlencode "webhook_format=text" \
		--data-urlencode "notify_resolved=1" --data-urlencode "reminder_days=3" \
		--data-urlencode "pages=/?tkwd_page=ok | Watchdog dev" --data-urlencode "slow_seconds=4" --data-urlencode "update_days=30" \
		--data-urlencode "heartbeat_url=https://example.com/tkwd-beat" --data-urlencode "heartbeat_pause=1" \
		"${shown[@]}")"
	expect_has "saving comes back with a confirmation" "${out}" "notice=saved"
	expect "everything entered is stored" \
		"$(wp_php "\$s = TKWatchdog_Settings::all(); echo wp_json_encode( array( \$s['recipients'], \$s['webhook_url'], \$s['webhook_format'], \$s['notify_resolved'], \$s['reminder_days'], \$s['pages'], \$s['slow_seconds'], \$s['update_days'], \$s['heartbeat_url'], \$s['heartbeat_pause'], \$s['muted'] ), JSON_UNESCAPED_SLASHES );")" \
		'[["first@example.com","second@example.com"],"https://example.com/tkwd-hook","text",true,3,[{"path":"/?tkwd_page=ok","text":"Watchdog dev"}],4,30,"https://example.com/tkwd-beat",true,["updates"]]'
	page="$(admin_get "${screen}&notice=saved")"
	expect_has "the screen says saved" "${page}" "Settings saved."
	expect_has "and shows the values again" "${page}" "/?tkwd_page=ok | Watchdog dev</textarea>"
	expect_has "the muted check is marked" "${page}" "<strong>Updates</strong> <span class=\"tkwatchdog-tag\">alerts off</span>"

	local key
	key="$(wp_php "echo TKWatchdog_Settings::status_key();")"
	out="$(admin_post --data-urlencode "action=tkwatchdog_save" --data-urlencode "_wpnonce=${nonce}" \
		--data-urlencode "recipients=first@example.com not-an-address" \
		--data-urlencode "webhook_url=javascript:alert(1)" --data-urlencode "heartbeat_url=http://127.0.0.1:22/x" \
		--data-urlencode "pages=../../etc/passwd" --data-urlencode "new_key=1" "${shown[@]}")"
	expect_has "values that make no sense are pointed out" "${out}" "notice=rejected"
	page="$(admin_get "${screen}&notice=rejected")"
	expect_has "by name (email)" "${page}" "one of the email addresses"
	expect_has "by name (webhook)" "${page}" "the webhook address"
	expect_has "by name (heartbeat)" "${page}" "the heartbeat address"
	expect_has "by name (pages)" "${page}" "one of the pages to check"
	expect "and the previous addresses are kept" \
		"$(wp_php "\$s = TKWatchdog_Settings::all(); echo wp_json_encode( array( \$s['recipients'], \$s['webhook_url'], \$s['heartbeat_url'] ), JSON_UNESCAPED_SLASHES );")" \
		'[["first@example.com"],"https://example.com/tkwd-hook","https://example.com/tkwd-beat"]'
	expect "an unticked box is stored as off" "$(wp_php "\$s = TKWatchdog_Settings::all(); var_export( array( \$s['notify_resolved'], \$s['heartbeat_pause'] ) );" | tr -d ' \n')" "array(0=>false,1=>false,)"
	expect_lacks "a new key was made on request" "$(wp_php "echo TKWatchdog_Settings::status_key();")" "${key}"

	# Who may do what.
	out="$(admin_post --data-urlencode "action=tkwatchdog_save" --data-urlencode "_wpnonce=0000000000" --data-urlencode "recipients=evil@example.com")"
	expect_has "a request without a valid nonce is refused" "${out}" "403"
	expect_lacks "and changes nothing" "$(wp_php "echo wp_json_encode( TKWatchdog_Settings::get( 'recipients' ) );")" "evil@"

	wp_cli user create tkwd_reader tkwd_reader@example.com --role=subscriber --user_pass=reader-pass-18089 >/dev/null 2>&1 || true
	rm -f "${JAR}"
	login tkwd_reader reader-pass-18089
	expect "the screen is refused to a subscriber" "$(curl -s -o /dev/null -b "${JAR}" -w '%{http_code}' "${URL}/wp-admin/${screen}")" "403"
	out="$(admin_post --data-urlencode "action=tkwatchdog_check" --data-urlencode "_wpnonce=${nonce}")"
	expect_has "and so is running the checks" "${out}" "403"
	out="$(curl -s -b "${JAR}" "${URL}/")"
	expect_has "a subscriber has an admin bar" "${out}" "wp-admin-bar-my-account"
	expect_lacks "but no badge in it" "${out}" "tkwatchdog"
	rm -f "${JAR}"
	wp_cli user delete tkwd_reader --yes >/dev/null 2>&1 || true
	wp_php "t_reset();" >/dev/null
}

test_uninstall() {
	echo "uninstall"
	wp_php "t_reset(); t_run( null, 'cli', true );" >/dev/null
	expect_has "while active, the plugin has records" "$(wp_cli option list --search='tkwatchdog*' --field=option_name)" "tkwatchdog_checks"

	wp_cli plugin deactivate "${SLUG}" >/dev/null
	expect_lacks "deactivating takes the run off the schedule" "$(wp_cli cron event list --field=hook)" "tkwatchdog_tick"
	expect_has "and keeps the records" "$(wp_cli option list --search='tkwatchdog*' --field=option_name)" "tkwatchdog_settings"

	wp_cli plugin uninstall "${SLUG}" >/dev/null
	expect "deleting the plugin removes every option" "$(wp_cli option list --search='tkwatchdog*' --field=option_name | wc -l | tr -d ' ')" "0"
	expect_lacks "and leaves nothing scheduled" "$(wp_cli cron event list --field=hook)" "tkwatchdog"

	# One command that switches the plugin off and deletes it: the plugin's
	# code is still loaded while WordPress removes it.
	deploy >/dev/null
	wp_cli plugin activate "${SLUG}" >/dev/null
	wp_php "t_reset(); t_run( null, 'cli', true );" >/dev/null
	wp_cli plugin uninstall "${SLUG}" --deactivate >/dev/null
	expect "deleting it while it is still loaded removes every option as well" "$(wp_cli option list --search='tkwatchdog*' --field=option_name | wc -l | tr -d ' ')" "0"
	expect_lacks "and leaves nothing scheduled either" "$(wp_cli cron event list --field=hook)" "tkwatchdog"

	deploy >/dev/null
	wp_cli plugin activate "${SLUG}" >/dev/null
	expect_has "activating again schedules the run" "$(wp_cli cron event list --field=hook)" "tkwatchdog_tick"
	expect "and makes a key for the status address" "$(wp_cli eval 'echo strlen( TKWatchdog_Settings::status_key() );')" "32"
	expect "with the plugin first in the list" "$(wp_cli eval 'echo get_option( "active_plugins" )[0];')" "${SLUG}/${SLUG}.php"
}

cmd_test() { # group...
	local group
	for group in "$@"; do
		[[ " ${TEST_GROUPS[*]} " == *" ${group} "* ]] || die "no such test group: ${group} (there are: ${TEST_GROUPS[*]})"
	done
	(( $# )) || set -- "${TEST_GROUPS[@]}"

	require_site
	deploy
	# Judge this run by its own output only.
	in_wp bash -c ": > '${CONTENT}/debug.log'; chown www-data:www-data '${CONTENT}/debug.log'"
	for group in "$@"; do
		"test_${group}"
	done
	cmd_debuglog
	echo
	echo "passed ${PASS}, failed ${FAIL}"
	[[ "${FAIL}" == 0 ]]
}

cmd_debuglog() {
	echo "PHP notices"
	local body
	body="$(in_wp cat "${CONTENT}/debug.log" 2>/dev/null || true)"
	# The pages that die on purpose are expected to be in the log.
	body="$(grep -v 'tkwd test fatal\|tkwd-test-helper.php' <<<"${body}" || true)"
	if grep -i "${SLUG}\|tkwatchdog" <<<"${body}" >/dev/null; then
		ng "debug.log mentions the plugin:"
		grep -i "${SLUG}\|tkwatchdog" <<<"${body}" | head -20
	else
		ok "no notice or warning from the plugin in debug.log"
	fi
}

cmd_check() {
	require_site
	deploy
	local body
	echo "Plugin Check"
	if ! wp_cli plugin is-installed plugin-check; then
		wp_cli plugin install plugin-check >/dev/null
	fi
	wp_cli plugin activate plugin-check >/dev/null 2>&1 || true
	if body="$(wp_cli plugin check "${SLUG}" --format=table 2>&1)"; then
		if grep -qP '\tERROR\t' <<<"${body}"; then
			ng "Plugin Check reported errors:"
		else
			ok "Plugin Check found no errors"
		fi
		printf '%s\n' "${body}"
	else
		ng "Plugin Check failed to run:"
		printf '%s\n' "${body}"
	fi
	wp_cli plugin deactivate plugin-check >/dev/null 2>&1 || true
	cmd_debuglog
	echo
	echo "passed ${PASS}, failed ${FAIL}"
	[[ "${FAIL}" == 0 ]]
}

# WP-CLI's container has no writable folder of its own that outlives it, so
# the file is written inside wp-content and copied out.
cmd_pot() {
	require_site
	deploy
	wp_cli i18n make-pot "${CONTENT}/plugins/${SLUG}" "${CONTENT}/${SLUG}.pot" --slug="${SLUG}" --domain="${SLUG}" >/dev/null
	mkdir -p "${ROOT}/languages"
	docker cp -q "${WP}:${CONTENT}/${SLUG}.pot" "${ROOT}/languages/${SLUG}.pot"
	in_wp rm -f "${CONTENT}/${SLUG}.pot"
	log "Wrote languages/${SLUG}.pot ($(grep -c '^msgid ' "${ROOT}/languages/${SLUG}.pot") entries)"
}

cmd_status() {
	docker ps -a --filter "label=${LABEL}" --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'
	docker volume ls --filter "label=${LABEL}" --format '{{.Name}}'
	docker network ls --filter "label=${LABEL}" --format '{{.Name}}'
}

cmd_down() {
	local ids
	ids="$(docker ps -aq --filter "label=${LABEL}")"
	[[ -n "${ids}" ]] && docker rm -f ${ids} >/dev/null
	ids="$(docker volume ls -q --filter "label=${LABEL}")"
	[[ -n "${ids}" ]] && docker volume rm ${ids} >/dev/null
	ids="$(docker network ls -q --filter "label=${LABEL}")"
	[[ -n "${ids}" ]] && docker network rm ${ids} >/dev/null
	log "Removed the dev site (images are kept)"
}

case "${1:-}" in
	up) cmd_up ;;
	deploy) deploy ;;
	test) shift; cmd_test "$@" ;;
	check) cmd_check ;;
	pot) cmd_pot ;;
	wp) shift; wp_cli "$@" ;;
	status) cmd_status ;;
	down) cmd_down ;;
	clean) cmd_down; rm -rf "${STATE}"; log "Removed ${STATE}" ;;
	*) sed -n '3,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
