#!/usr/bin/env bash
#
# Throwaway WordPress site in Docker for developing and testing this plugin.
#
#   bin/dev-site.sh up       start MySQL + WordPress, install WordPress, deploy and activate the plugin
#   bin/dev-site.sh deploy   copy the working tree into the site again
#   bin/dev-site.sh test     run the end-to-end tests (fixture plugins and themes that break on
#                            update, and a real core update from WordPress.org, which needs
#                            the internet and leaves the site in Japanese). To run only some,
#                            name them: bin/dev-site.sh test cli_run freeze_and_expiry
#                            (see the bottom of this file for the list)
#   bin/dev-site.sh check    Plugin Check and debug.log
#   bin/dev-site.sh wp ...   run a WP-CLI command against the site
#   bin/dev-site.sh status   show the containers, volumes and network this script created
#   bin/dev-site.sh down     remove the containers, volumes and network (images are kept)
#   bin/dev-site.sh clean    down, then also remove the local state directory
#
# The site listens on 127.0.0.1 only. Everything created is labelled so that
# "down" removes exactly what "up" made and nothing else.
#
# Unlike a plugin that only reads its own files, this one renames and
# hard-links plugin folders, so the plugin is copied into the WordPress
# volume rather than bind-mounted read-only. Apache also listens on the
# published port inside the container, so the site's requests to its own
# URL (the health checks) reach it from inside as well as from outside.
#
# TKAUTOPILOT_DEV_NAME and TKAUTOPILOT_DEV_PORT make further sites next to the
# first, so that test groups can run at the same time.
#
set -euo pipefail

SLUG="takumi-autopilot"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# A second site next to the first, so that test groups can run at the same
# time: TKAUTOPILOT_DEV_NAME=b TKAUTOPILOT_DEV_PORT=18182 bin/dev-site.sh up
NAME="${TKAUTOPILOT_DEV_NAME:+-${TKAUTOPILOT_DEV_NAME}}"
STATE="${XDG_STATE_HOME:-${HOME}/.local/state}/${SLUG}-dev-site${NAME}"
PORT="${TKAUTOPILOT_DEV_PORT:-18082}"
URL="http://127.0.0.1:${PORT}"

LABEL="moriyama.test=${SLUG}${NAME}"
NET="tpa-dev${NAME}-net"
DB="tpa-dev${NAME}-db"
WP="tpa-dev${NAME}-wp"
DB_VOL="tpa-dev${NAME}-db-data"
WP_VOL="tpa-dev${NAME}-wp-html"

DB_IMAGE="mysql:8.0"
WP_IMAGE="wordpress:php8.3-apache"
CLI_IMAGE="wordpress:cli-php8.3"

DOCROOT="/var/www/html"
FIXTURES=(tkap-good tkap-broken tkap-adminbreak)
THEME_FIXTURES=(tkap-theme-good tkap-theme-broken)
# The core test installs this release first and lets the plugin update it to
# whatever WordPress.org offers now, which must be a newer major version.
OLD_CORE="7.1.4"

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

deploy() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
	local stage="${STATE}/stage/${SLUG}"
	rm -rf "${stage}"
	mkdir -p "${stage}"
	rsync -a \
		--exclude '.git' --exclude '.gitignore' --exclude 'bin/' --exclude 'tests/' \
		--exclude 'dist/' --exclude '*.md' --exclude 'languages/*.po' --exclude 'languages/*.mo' \
		"${ROOT}/" "${stage}/"
	push_dir "${stage}" "${DOCROOT}/wp-content/plugins/${SLUG}"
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
			-e WORDPRESS_CONFIG_EXTRA="define( 'WP_DEBUG_LOG', true ); define( 'WP_DEBUG_DISPLAY', false ); define( 'WP_ENVIRONMENT_TYPE', 'local' );" \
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
			--title="Autopilot dev" \
			--admin_user=admin \
			--admin_password="$(secret admin-password)" \
			--admin_email=admin@example.com \
			--skip-email >/dev/null
		wp_cli rewrite structure '/%postname%/' >/dev/null
		# Bundled plugins would be updated for real from WordPress.org and
		# make the tests depend on what was released this week.
		wp_cli plugin delete akismet hello >/dev/null 2>&1 || true
	fi

	deploy
	wp_cli plugin activate "${SLUG}" >/dev/null
	log "Ready: ${URL}/wp-admin/  (user: admin, password in ${STATE}/admin-password)"
}

# --- fixtures ----------------------------------------------------------------

build_packages() {
	local out="${STATE}/packages"
	rm -rf "${out}"
	mkdir -p "${out}"
	python3 - "${ROOT}/tests/fixtures" "${out}" "${FIXTURES[@]}" "${THEME_FIXTURES[@]}" <<'PY'
import os, sys, zipfile
src, out, slugs = sys.argv[1], sys.argv[2], sys.argv[3:]
for slug in slugs:
    base = os.path.join(src, slug, '2.0.0')
    with zipfile.ZipFile(os.path.join(out, slug + '-2.0.0.zip'), 'w', zipfile.ZIP_DEFLATED) as z:
        for root, _, files in os.walk(base):
            for name in files:
                path = os.path.join(root, name)
                z.write(path, os.path.relpath(path, base))
PY
	push_dir "${out}" "${DOCROOT}/wp-content/tkap-packages"
}

reset_fixtures() {
	local slug
	# Whatever an earlier, failed test left open is rolled back first.
	wp_cli eval 'TKAutopilot_Window::abort_open_window( "deactivated" ); TKAutopilot_Restore_Point::discard();' >/dev/null 2>&1 || true
	wp_cli plugin deactivate "${FIXTURES[@]}" >/dev/null 2>&1 || true
	for slug in "${FIXTURES[@]}"; do
		push_dir "${ROOT}/tests/fixtures/${slug}/1.0.0/${slug}" "${DOCROOT}/wp-content/plugins/${slug}"
	done
	in_wp mkdir -p "${DOCROOT}/wp-content/mu-plugins"
	docker cp "${ROOT}/tests/fixtures/test-updates.php" "${WP}:${DOCROOT}/wp-content/mu-plugins/tkap-test-updates.php"
	in_wp chown -R www-data:www-data "${DOCROOT}/wp-content/mu-plugins"
	build_packages
	wp_cli plugin activate "${FIXTURES[@]}" >/dev/null
	# WP-Cron stays off unless a test turns it on. The plugin acts on its
	# hourly tick - it repeats a run that was cut short, for one - and a
	# tick that WP-Cron happens to fire in the middle of a test would start
	# a run of its own next to the one being tested. For the same reason the
	# tick is marked as having just run.
	wp_cli eval '
		global $wpdb;
		foreach ( array( "tkap_broken_schema", "tkap_test_offer", "tkap_test_nopackage", "tkap_test_updater_off", "tkap_test_ignore_vcs", "tkap_test_drop_handover", "tkap_test_mail_fails", "tkautopilot_last_kick" ) as $o ) { delete_option( $o ); }
		update_option( "tkap_test_no_cron", 1 );
		update_option( "tkautopilot_last_tick", time() );
		wp_clear_scheduled_hook( "tkautopilot_tick" );
		wp_schedule_event( time() + HOUR_IN_SECONDS, "hourly", "tkautopilot_tick" );
		wp_clear_scheduled_hook( "tkautopilot_send_mail" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tkap_broken_new" );
		foreach ( array( "held", "failing", "throttle", "outbox", "last_gate", "last_started", "started_due", "last_skipped", "skip_told", "retry_after_close", "retry_held_only", "error_streak", "interrupt_streak", "soft_fail", "check_failing_since", "tick_lock", "tick_source", "kick_hash", "last_failure", "mail_failing_since" ) as $k ) { TKAutopilot_State::delete( $k ); }
		$wpdb->query( "UPDATE {$wpdb->prefix}tkautopilot_jobs SET status = \"cancelled\" WHERE status IN ( \"pending\", \"running\" )" );
	' >/dev/null
	in_wp rm -f "${DOCROOT}/wp-content/tkap-mail.log" "${DOCROOT}/wp-content/tkautopilot/freeze.php"
	in_wp sh -c ": > ${DOCROOT}/wp-content/debug.log; chown www-data:www-data ${DOCROOT}/wp-content/debug.log"
}

# --- tests -------------------------------------------------------------------

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$*"; }
ng()  { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$*"; }
expect() { # description, actual, wanted
	if [[ "$2" == "$3" ]]; then ok "$1"; else ng "$1 (got '$2', wanted '$3')"; fi
}

http_code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
plugin_version() { wp_cli plugin get "$1" --field=version 2>/dev/null; }
mail_count() {
	local n
	n="$(in_wp sh -c "grep -c '^=== $1' ${DOCROOT}/wp-content/tkap-mail.log 2>/dev/null || true")"
	echo "${n:-0}"
}
# How often a line occurs in the bodies of the emails sent so far.
mail_lines() {
	local n
	n="$(in_wp sh -c "grep -c '$1' ${DOCROOT}/wp-content/tkap-mail.log 2>/dev/null || true")"
	echo "${n:-0}"
}
leftover_tables() {
	wp_cli eval 'global $wpdb; echo count( $wpdb->get_col( "SHOW TABLES LIKE \"{$wpdb->prefix}tkautopilot\\_rp\\_%\"" ) ) + count( $wpdb->get_col( "SHOW TABLES LIKE \"{$wpdb->prefix}tkautopilot\\_old\\_%\"" ) );'
}
leftover_files() { in_wp sh -c "ls -d ${DOCROOT}/wp-content/tkautopilot/rp-* ${DOCROOT}/wp-content/tkautopilot/freeze.php 2>/dev/null | wc -l"; }

# The settings screen, as the administrator sees it.
admin_page() {
	local jar
	jar="$(mktemp)"
	curl -s -o /dev/null -c "${jar}" -b 'wordpress_test_cookie=WP%20Cookie%20check' \
		--data-urlencode 'log=admin' --data-urlencode "pwd=$(secret admin-password)" \
		--data-urlencode 'testcookie=1' "${URL}/wp-login.php"
	curl -s -b "${jar}" "${URL}/wp-admin/tools.php?page=${SLUG}"
	rm -f "${jar}"
}
screen_shows() { # description, text that must be on the settings screen
	local page
	page="$(admin_page)"
	if grep -qF -- "$2" <<<"${page}"; then ok "$1"; else ng "$1 (not on the settings screen: $2)"; fi
}

# Ask for the home page over and over while something else runs, as visitors
# would, and say which answers they got.
VISITS=""
VISITOR=""
visitors_arrive() {
	VISITS="$(mktemp)"
	( while :; do curl -s -o /dev/null -m 10 -w '%{http_code}\n' "${URL}/" >>"${VISITS}"; sleep 0.1; done ) &
	VISITOR=$!
}
visitors_leave() { # prints the codes, each once
	kill "${VISITOR}" 2>/dev/null; wait "${VISITOR}" 2>/dev/null || true
	sort -u "${VISITS}" | paste -sd' '
	rm -f "${VISITS}"
}

last_event() { wp_cli eval '$l = TKAutopilot_State::recent_logs( 1 ); echo $l ? $l[0]->event : "none";'; }
# One line per held update: key, tries, and whether the next try is at least six days away.
held_summary() {
	wp_cli eval 'foreach ( TKAutopilot_Window::held() as $k => $h ) { echo preg_replace( "~^.*[:/]|\\.php$~", "", $k ), " ", $h["attempts"], " ", TKAutopilot_Window::retry_time( $h ) > time() + 6 * DAY_IN_SECONDS ? "later" : "now", "\n"; }' | sort | paste -sd, -
}

assert_clean_end() {
	expect "no freeze file or restore point folder is left" "$(leftover_files)" 0
	expect "WordPress's own maintenance file is not left behind" "$(in_wp sh -c "test -e ${DOCROOT}/.maintenance && echo present || echo absent")" absent
	expect "no restore point tables are left" "$(leftover_tables)" 0
	expect "the home page answers 200" "$(http_code "${URL}/")" 200
}

assert_rollback_outcome() {
	expect "tkap-good was updated" "$(plugin_version tkap-good)" 2.0.0
	expect "tkap-broken is back on 1.0.0" "$(plugin_version tkap-broken)" 1.0.0
	expect "tkap-adminbreak is back on 1.0.0" "$(plugin_version tkap-adminbreak)" 1.0.0
	expect "tkap-broken's database change was undone (option)" "$(wp_cli option get tkap_broken_schema 2>/dev/null || echo missing)" missing
	expect "tkap-broken's database change was undone (table)" \
		"$(wp_cli eval 'global $wpdb; echo $wpdb->get_var( "SHOW TABLES LIKE \"{$wpdb->prefix}tkap_broken_new\"" ) ? "present" : "absent";')" absent
	expect "two updates are on hold" "$(wp_cli eval 'echo count( TKAutopilot_Window::held() );')" 2
	expect "each was tried a second time on its own before being held for a week" "$(held_summary)" "tkap-adminbreak 2 later,tkap-broken 2 later"
	expect "WordPress's own check after the update got past the maintenance page" \
		"$(wp_cli eval '$h = TKAutopilot_Window::held(); echo implode( ",", array_keys( $h["plugin:tkap-broken/tkap-broken.php"]["problems"] ) );')" update
	expect "one rollback email per broken update, sent after the second try" "$(mail_count '\[Autopilot dev\] Update of')" 2
	assert_clean_end
}

test_cli_run() {
	echo "WP-CLI run with one good and two broken updates"
	reset_fixtures

	local out
	if out="$(wp_cli takumi-autopilot check 2>&1)"; then ok "check: site is ready"; else ng "check failed:"; printf '%s\n' "${out}"; fi
	[[ "${out}" == *"tkap-broken"* && "${out}" == *"tkap-adminbreak"* && "${out}" == *"tkap-good"* ]] \
		&& ok "check lists the three fixture updates" || ng "check did not list the fixtures"

	if out="$(wp_cli takumi-autopilot run 2>&1)"; then
		ng "run exited 0 although updates were rolled back"
	else
		ok "run exits non-zero when something was rolled back"
	fi
	printf '%s\n' "${out}" | sed 's/^/        /'
	assert_rollback_outcome

	out="$(wp_cli takumi-autopilot run 2>&1)" && ok "a second run has nothing to do and exits 0" || { ng "second run failed:"; printf '%s\n' "${out}"; }
	expect "held updates stay on 1.0.0 in the second run" "$(plugin_version tkap-broken)" 1.0.0
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"on hold"* && "${out}" == *"next try"* ]] && ok "status says what is on hold and when it is tried again" || { ng "status did not list the held updates:"; printf '%s\n' "${out}"; }

	echo "  the week is over: the held version gets another try"
	wp_cli eval '$h = TKAutopilot_Window::held(); $h["plugin:tkap-broken/tkap-broken.php"]["retry_at"] = time() - 1; TKAutopilot_State::set( "held", $h );' >/dev/null
	wp_cli takumi-autopilot run >/dev/null 2>&1 || true
	expect "it failed again and waits longer; the other one was left alone" "$(held_summary)" "tkap-adminbreak 2 later,tkap-broken 3 later"
	expect "tkap-broken is still on 1.0.0" "$(plugin_version tkap-broken)" 1.0.0
	expect "no second email about the same version" "$(mail_count '\[Autopilot dev\] Update of')" 2
	screen_shows "the settings screen lists the held updates with their tries and next try" '<th>Tries</th><th>Next try</th>'
	screen_shows "and says that updates are waiting" 'updates are waiting, for the reasons given below'
	assert_clean_end
}

# Whether the scheduler would start a run on its next tick.
RUN_IS_DUE='$m = new ReflectionMethod( "TKAutopilot_Scheduler", "run_is_due" ); $m->setAccessible( true ); echo $m->invoke( null ) ? "due" : "not due";'

# Drive a window one chunk at a time until the first update has been
# applied, then stop as if the process had died.
stop_after_first_update() {
	wp_cli eval '
		TKAutopilot_Runner::set_inline( true );
		add_filter( "tkautopilot_job_budget", function () { return 0.001; } );
		$job = TKAutopilot_Window::start( "cli" );
		for ( $i = 0; $i < 200; $i++ ) {
			TKAutopilot_Runner::run( $job );
			$row   = TKAutopilot_Jobs::get( $job );
			$state = TKAutopilot_Jobs::decode( $row->state );
			if ( isset( $state["step"] ) && "check" === $state["step"] ) { break; }
		}
		TKAutopilot_Jobs::update( $job, array( "lock_token" => null ) );
	' >/dev/null
}

test_freeze_and_expiry() {
	echo "Maintenance page, and rollback of a window that stopped making progress"
	reset_fixtures

	stop_after_first_update
	expect "the first update was applied before the stop" "$(plugin_version tkap-good)" 2.0.0

	local headers
	headers="$(curl -s -D - -o /dev/null "${URL}/")"
	[[ "${headers}" == *" 503 "* ]] && ok "visitors get 503 while the window is open" || ng "visitor status: $(head -1 <<<"${headers}")"
	[[ "${headers,,}" == *"retry-after:"* ]] && ok "the 503 carries Retry-After" || ng "no Retry-After header"
	expect "a forged health check is not let through" "$(http_code -H 'X-TKAutopilot-Pass: wrong' "${URL}/")" 503
	expect "wp-login.php is frozen too" "$(http_code "${URL}/wp-login.php")" 503
	expect "scrape parameters without WordPress's own update in progress open nothing" "$(http_code "${URL}/?wp_scrape_key=0123456789abcdef0123456789abcdef&wp_scrape_nonce=1")" 503

	wp_cli eval '$f = TKAutopilot_Guard::read_freeze(); $f["deadline"] = time() - 1; TKAutopilot_Guard::write_freeze( $f );' >/dev/null
	expect "the request that finds the window expired rolls back and still answers 503" "$(http_code "${URL}/")" 503
	expect "the applied update was rolled back" "$(plugin_version tkap-good)" 1.0.0
	expect "the rollback was logged" "$(last_event)" expired_rolled_back
	wp_cli eval 'TKAutopilot_Notifier::flush();' >/dev/null
	expect "no email yet: the run gets another go on the next tick" "$(mail_count '\[Autopilot dev\] An update run was interrupted')" 0
	expect "the scheduler is told to try again within the hour" "$(wp_cli eval "${RUN_IS_DUE}")" due
	expect "nothing is on hold after one interruption" "$(held_summary)" ""
	assert_clean_end

	echo "  the same update stops the run a second time"
	stop_after_first_update
	wp_cli eval '$f = TKAutopilot_Guard::read_freeze(); $f["deadline"] = time() - 1; TKAutopilot_Guard::write_freeze( $f );' >/dev/null
	expect "the next request rolls back again" "$(http_code "${URL}/")" 503
	expect "tkap-good is back on 1.0.0" "$(plugin_version tkap-good)" 1.0.0
	expect "the update that keeps stopping the run is put on hold" "$(held_summary)" "tkap-good 1 later"
	wp_cli eval 'TKAutopilot_Notifier::flush();' >/dev/null
	expect "now an email says the run was interrupted" "$(mail_count '\[Autopilot dev\] An update run was interrupted')" 1
	expect "the email names the update" "$(mail_lines 'It stopped while Autopilot fixture (tkap-good) was being updated')" 1
	expect "the other updates need not wait for tomorrow" "$(wp_cli eval "${RUN_IS_DUE}")" due
	assert_clean_end

	echo "  an update whose process died is not applied a second time"
	reset_fixtures
	wp_cli eval '
		TKAutopilot_Runner::set_inline( true );
		add_filter( "tkautopilot_job_budget", function () { return 0.001; } );
		$job = TKAutopilot_Window::start( "cli" );
		for ( $i = 0; $i < 200; $i++ ) {
			$state = TKAutopilot_Jobs::decode( TKAutopilot_Jobs::get( $job )->state );
			if ( isset( $state["step"] ) && "update" === $state["step"] ) { break; }
			TKAutopilot_Runner::run( $job );
		}
		// What the job row looks like when the process dies inside the update.
		$state["applying"] = true;
		TKAutopilot_Jobs::update( $job, array( "state" => wp_json_encode( $state ), "lock_token" => null ) );
		for ( $i = 0; $i < 200 && TKAutopilot_Window::open_job(); $i++ ) { TKAutopilot_Runner::run( $job ); }
	' >/dev/null
	expect "the run went back to the restore point instead" "$(last_event)" expired_rolled_back
	expect "tkap-good was not installed" "$(plugin_version tkap-good)" 1.0.0
	expect "and the run is due again" "$(wp_cli eval "${RUN_IS_DUE}")" due
	assert_clean_end
}

test_run_now_over_http() {
	echo "Run now from the settings screen (loopback runner, owner cookie)"
	reset_fixtures

	local jar page nonce i open
	jar="$(mktemp)"
	curl -s -o /dev/null -c "${jar}" -b 'wordpress_test_cookie=WP%20Cookie%20check' \
		--data-urlencode 'log=admin' --data-urlencode "pwd=$(secret admin-password)" \
		--data-urlencode 'testcookie=1' "${URL}/wp-login.php"
	page="$(curl -s -b "${jar}" "${URL}/wp-admin/tools.php?page=${SLUG}")"
	[[ "${page}" == *"Takumi Autopilot"* && "${page}" == *"Report a problem"* ]] && ok "the settings screen renders with the feedback links" || ng "the settings screen did not render"
	nonce="$(grep -o 'name="_wpnonce" value="[0-9a-f]*"' <<<"${page}" | sed -n 's/.*value="\([0-9a-f]*\)"/\1/p' | head -1)"
	# The first nonce on the page belongs to the "Run now" form.
	curl -s -o /dev/null -b "${jar}" -c "${jar}" \
		--data-urlencode 'action=tkautopilot_run_now' --data-urlencode "_wpnonce=${nonce}" \
		"${URL}/wp-admin/admin-post.php"
	grep -q tkautopilot_owner "${jar}" && ok "the administrator who started it gets the owner cookie" || ng "no owner cookie"

	for i in $(seq 1 120); do
		open="$(wp_cli eval 'echo TKAutopilot_Window::open_job() ? 1 : 0;')"
		[[ "${open}" == 0 ]] && break
		sleep 2
	done
	expect "the window ran to the end without a browser polling it" "${open}" 0
	# The requests that do the updating leave the other plugins out, and one
	# of those may be what makes email work. Nobody opens a page here: the
	# email has to find its own way into a request with everything loaded.
	for i in $(seq 1 20); do
		[[ "$(mail_count '\[Autopilot dev\] Update of')" -ge 2 ]] && break
		sleep 1
	done
	expect "WordPress does not raise its own alarm about what the health check found" "$(mail_count '\[Autopilot dev\] Your Site is Experiencing')" 0
	expect "both emails were sent with the site's other plugins loaded" "$(mail_lines 'sent with the other plugins')" 2
	expect "and none without them" "$(mail_lines 'sent without the other plugins')" 0
	assert_rollback_outcome
	rm -f "${jar}"
}

tick_source() { wp_cli eval 'echo (string) TKAutopilot_State::get( "tick_source", "" );'; }

test_when_something_is_in_the_way() {
	echo "When something is in the way: say what, and keep trying"
	reset_fixtures
	local out i

	echo "  1) WordPress.org does not answer"
	# One blocked run, then what the log and the scheduler make of it.
	local blocked='
		define( "WP_HTTP_BLOCK_EXTERNAL", true );
		TKAutopilot_Runner::set_inline( true );
		$job = TKAutopilot_Window::start( "cli" );
		for ( $i = 0; $i < 50 && TKAutopilot_Window::open_job(); $i++ ) { TKAutopilot_Runner::run( $job ); }
		TKAutopilot_Notifier::flush();
	'
	wp_cli eval "${blocked}" >/dev/null
	expect "the run says the check failed, not that there is nothing to update" "$(last_event)" check_failed
	expect "nothing was updated on a guess" "$(plugin_version tkap-good)" 1.0.0
	expect "the scheduler tries again within the hour instead of tomorrow" "$(wp_cli eval "${RUN_IS_DUE}")" due
	expect "no email for a check that failed once" "$(mail_count '\[Autopilot dev\] Could not check for updates')" 0
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"WordPress.org unreachable since"* ]] && ok "status shows since when WordPress.org has been out of reach" || { ng "status does not mention it:"; printf '%s\n' "${out}"; }
	screen_shows "so does the settings screen" 'but WordPress.org could not be reached since'
	wp_cli eval 'TKAutopilot_State::set( "check_failing_since", time() - 2 * DAY_IN_SECONDS );' >/dev/null
	wp_cli eval "${blocked}" >/dev/null
	expect "after a day of it, one email" "$(mail_count '\[Autopilot dev\] Could not check for updates')" 1
	wp_cli eval "${blocked}" >/dev/null
	expect "the same email is not sent again the next time" "$(mail_count '\[Autopilot dev\] Could not check for updates')" 1

	echo "  2) an update without a download, and one WordPress refuses to install"
	reset_fixtures
	wp_cli option update tkap_test_nopackage '["tkap-adminbreak"]' --format=json >/dev/null
	wp_cli option update tkap_test_offer '["tkap-good","tkap-adminbreak"]' --format=json >/dev/null
	# The updater is switched off after the safety checks have passed, so
	# that WordPress declines the update itself, without a word.
	wp_cli eval '
		TKAutopilot_Runner::set_inline( true );
		add_filter( "tkautopilot_job_budget", function () { return 0.001; } );
		$job = TKAutopilot_Window::start( "cli" );
		for ( $i = 0; $i < 200 && TKAutopilot_Window::open_job(); $i++ ) {
			$state = TKAutopilot_Jobs::decode( TKAutopilot_Jobs::get( $job )->state );
			if ( isset( $state["step"] ) && "update" === $state["step"] ) { add_filter( "automatic_updater_disabled", "__return_true" ); }
			TKAutopilot_Runner::run( $job );
		}
		TKAutopilot_Notifier::flush();
	' >/dev/null
	expect "tkap-good was not installed" "$(plugin_version tkap-good)" 1.0.0
	expect "the reason WordPress declined is on record" "$(wp_cli eval '$f = TKAutopilot_Window::failing(); $i = reset( $f ); echo $i ? $i["status"] . " " . $i["reason"] : "none";')" "not_applied updater_disabled"
	expect "an email says so the first time, because tomorrow will not change it" "$(mail_count '\[Autopilot dev\] Autopilot fixture (tkap-good) was not updated')" 1
	expect "an email lists the update that has no download" "$(mail_count '\[Autopilot dev\] Some updates need you')" 1
	expect "it names the missing licence as the likely cause" "$(mail_lines 'Autopilot fixture (tkap-adminbreak) 2.0.0: its update server offers no download')" 1
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"needs you"* && "${out}" == *"failing since"* ]] && ok "status lists both, with the reasons" || { ng "status did not list them:"; printf '%s\n' "${out}"; }
	screen_shows "the settings screen lists the update without a download" 'its update server offers no download for this site'
	screen_shows "and the one WordPress refused" 'Automatic updates are switched off on this site'
	assert_clean_end

	out="$(wp_cli takumi-autopilot run 2>&1)" && ok "the next run installs what it can and exits 0" || { ng "the next run failed:"; printf '%s\n' "${out}"; }
	expect "tkap-good is installed now" "$(plugin_version tkap-good)" 2.0.0
	expect "and is no longer listed as failing" "$(wp_cli eval 'echo count( TKAutopilot_Window::failing() );')" 0
	expect "the update without a download is not reported twice" "$(mail_count '\[Autopilot dev\] Some updates need you')" 1

	echo "  3) automatic updates switched off by another plugin"
	reset_fixtures
	wp_cli option update tkap_test_updater_off 1 >/dev/null
	wp_cli takumi-autopilot run >/dev/null 2>&1 || true
	expect "nothing is updated against that decision" "$(plugin_version tkap-good)" 1.0.0
	expect "an email says updates are paused" "$(mail_count '\[Autopilot dev\] Automatic updates are paused')" 1
	expect "and that a plugin or the host switched them off" "$(mail_lines 'the automatic_updater_disabled filter')" 1
	screen_shows "the settings screen says updates are paused, and why" 'the automatic_updater_disabled filter'
	wp_cli option delete tkap_test_updater_off >/dev/null

	echo "  3b) the whole site is in a Git repository"
	reset_fixtures
	in_wp mkdir "${DOCROOT}/.git"
	wp_cli takumi-autopilot run >/dev/null 2>&1 || true
	expect "nothing is updated in a working copy" "$(plugin_version tkap-good)" 1.0.0
	expect "and the site was not closed for it" "$(wp_cli eval 'echo TKAutopilot_State::get( "last_gate" )["ok"] ? "closed" : "stopped before";')" "stopped before"
	expect "an email says updates are paused" "$(mail_count '\[Autopilot dev\] Automatic updates are paused')" 1
	expect "and where the repository is" "$(mail_lines "under version control (${DOCROOT}/.git)")" 1
	screen_shows "so does the settings screen" "under version control (${DOCROOT}/.git)"
	wp_cli option update tkap_test_ignore_vcs 1 >/dev/null
	wp_cli takumi-autopilot run >/dev/null 2>&1 || true
	expect "with WordPress's filter the site is updated all the same" "$(plugin_version tkap-good)" 2.0.0
	in_wp rmdir "${DOCROOT}/.git"
	wp_cli option delete tkap_test_ignore_vcs >/dev/null
	assert_clean_end

	echo "  4) the scheduled event has gone missing, and WP-Cron is switched off"
	reset_fixtures
	# Nothing is due, so the tick has nothing to start: this is about whether it runs at all.
	wp_cli eval 'TKAutopilot_State::set( "last_started", time() ); wp_clear_scheduled_hook( "tkautopilot_tick" ); update_option( "tkautopilot_last_tick", time() - 3 * HOUR_IN_SECONDS );' >/dev/null
	expect "the event is gone" "$(wp_cli eval 'echo wp_next_scheduled( "tkautopilot_tick" ) ? "scheduled" : "missing";')" missing
	curl -s -o /dev/null "${URL}/"
	expect "one ordinary page view puts it back" "$(wp_cli eval 'echo wp_next_scheduled( "tkautopilot_tick" ) ? "scheduled" : "missing";')" scheduled
	for i in $(seq 1 20); do
		[[ "$(tick_source)" == "catch-up" ]] && break
		sleep 1
	done
	expect "the overdue tick ran without WP-Cron, started by that page view" "$(tick_source)" catch-up
	expect "the tick is up to date again" "$(wp_cli eval 'echo time() - (int) get_option( "tkautopilot_last_tick" ) < 120 ? "fresh" : "stale";')" fresh
	screen_shows "the settings screen says that WP-Cron is not running" '(WP-Cron) are not running on this site'
	expect "the catch-up address does nothing without the key" \
		"$(curl -s -o /dev/null -w '%{http_code}' --data 'action=tkautopilot_kick&key=wrong' "${URL}/wp-admin/admin-ajax.php") $(wp_cli eval 'echo TKAutopilot_Window::open_job() ? "started" : "idle";')" "200 idle"

	echo "  5) a continuation request that never arrives"
	reset_fixtures
	wp_cli option update tkap_test_offer '["tkap-good"]' --format=json >/dev/null
	wp_cli option update tkap_test_drop_handover 1 >/dev/null
	# The scheduler's own code path, with so little time per request that
	# every step has to be handed over.
	wp_cli eval '
		add_filter( "tkautopilot_job_budget", function () { return 0.001; } );
		TKAutopilot_Scheduler::tick();
	' >/dev/null 2>&1
	expect "the run finished in the same process instead of waiting to be rescued" "$(wp_cli eval 'echo TKAutopilot_Window::open_job() ? "open" : "closed";')" closed
	expect "tkap-good was updated" "$(plugin_version tkap-good)" 2.0.0
	expect "the lost hand-over is remembered" "$(wp_cli option get tkautopilot_loopback_ok 2>/dev/null || echo unset)" 0
	wp_cli option delete tkap_test_drop_handover >/dev/null
	assert_clean_end

	echo "  6) a run the server cut short is repeated by the next hourly tick"
	reset_fixtures
	wp_cli option update tkap_test_offer '["tkap-good"]' --format=json >/dev/null
	stop_after_first_update
	wp_cli eval '$f = TKAutopilot_Guard::read_freeze(); $f["deadline"] = time() - 1; TKAutopilot_Guard::write_freeze( $f );' >/dev/null
	curl -s -o /dev/null "${URL}/"
	expect "the interrupted update was rolled back" "$(plugin_version tkap-good)" 1.0.0
	# WP-Cron back on, with the hourly tick due: the next page view starts it.
	wp_cli eval 'wp_clear_scheduled_hook( "tkautopilot_tick" ); wp_schedule_event( time() - 1, "hourly", "tkautopilot_tick" ); delete_option( "tkap_test_no_cron" );' >/dev/null
	curl -s -o /dev/null "${URL}/"
	for i in $(seq 1 60); do
		[[ "$(plugin_version tkap-good)" == 2.0.0 && "$(wp_cli eval 'echo TKAutopilot_Window::open_job() ? 1 : 0;')" == 0 ]] && break
		sleep 2
	done
	expect "the tick ran the updates again, and this time they went in" "$(plugin_version tkap-good)" 2.0.0
	expect "that run was started by the schedule" "$(wp_cli eval '$j = TKAutopilot_Jobs::latest( TKAutopilot_Window::JOB_TYPE ); $p = TKAutopilot_Jobs::decode( $j->payload ); echo $p["trigger"], " ", $j->status;')" "schedule complete"
	wp_cli option update tkap_test_no_cron 1 >/dev/null
	assert_clean_end
}

test_files_out_of_reach() {
	echo "Files that belong to another user, and a run that cannot finish"
	reset_fixtures
	local out closed="${DOCROOT}/wp-content/plugins/tkap-adminbreak/closed"

	echo "  1) a folder the web server may not write to"
	wp_cli option update tkap_test_offer '["tkap-good","tkap-adminbreak"]' --format=json >/dev/null
	in_wp sh -c "mkdir ${closed} && echo x > ${closed}/file.txt && chown -R root:root ${closed} && chmod 755 ${closed}"
	out="$(wp_cli takumi-autopilot run 2>&1)" && ok "the run exits 0" || { ng "the run failed:"; printf '%s\n' "${out}"; }
	expect "the other plugin is updated all the same" "$(plugin_version tkap-good)" 2.0.0
	expect "the one with the closed folder is left alone" "$(plugin_version tkap-adminbreak)" 1.0.0
	expect "an email says that an update needs somebody" "$(mail_count '\[Autopilot dev\] Some updates need you')" 1
	expect "and names the folder" "$(mail_lines 'wp-content/plugins/tkap-adminbreak/closed')" 1
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"needs you"* && "${out}" == *"tkap-adminbreak/closed"* ]] && ok "so does status" || { ng "status does not mention it:"; printf '%s\n' "${out}"; }
	screen_shows "and the settings screen" 'is not allowed to read or replace'
	assert_clean_end
	in_wp chown -R www-data:www-data "${closed}"
	expect "once the owner is corrected it is offered again" "$(wp_cli eval '$p = TKAutopilot_Pending::collect(); echo implode( ",", array_column( $p["items"], "id" ) );')" tkap-adminbreak/tkap-adminbreak.php
	in_wp sh -c "echo x > ${closed}/secret.txt && chown root:root ${closed}/secret.txt && chmod 600 ${closed}/secret.txt"
	expect "a file that cannot be read keeps it out as well" "$(wp_cli eval '$p = TKAutopilot_Pending::collect(); echo implode( ",", array_column( $p["skipped"], "skip" ) );')" permissions

	echo "  2) a run that stops half way, on a site that cannot send email"
	reset_fixtures
	wp_cli option update tkap_test_offer '["tkap-good"]' --format=json >/dev/null
	out="$(wp_cli takumi-autopilot status 2>&1)"
	wp_cli option update tkap_test_mail_fails 1 >/dev/null
	# A file where the restore point wants to make a folder.
	wp_cli eval '
		TKAutopilot_Runner::set_inline( true );
		add_filter( "tkautopilot_job_budget", function () { return 0.001; } );
		$job = TKAutopilot_Window::start( "cli" );
		for ( $i = 0; $i < 200 && TKAutopilot_Window::open_job(); $i++ ) {
			$rp = TKAutopilot_Restore_Point::current();
			if ( $rp && "building" === $rp["status"] && ! file_exists( $rp["dir"] . "/0" ) ) {
				is_dir( $rp["dir"] ) || mkdir( $rp["dir"] );
				touch( $rp["dir"] . "/0" );
			}
			TKAutopilot_Runner::run( $job );
		}
		TKAutopilot_Notifier::flush();
	' >/dev/null 2>&1
	expect "nothing was updated" "$(plugin_version tkap-good)" 1.0.0
	expect "the site is open" "$(http_code "${URL}/")" 200
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"stopped at"*"mkdir_failed"* && "${out}" == *"tkap-good"*"waiting"* ]] && ok "status says the run stopped, why, and what is waiting" || { ng "status hides the failed run:"; printf '%s\n' "${out}"; }
	[[ "${out}" != *"Nothing is waiting"* ]] && ok "it does not claim that everything is installed" || ng "status claims that nothing is waiting"
	screen_shows "the settings screen says so too" 'On, but the last run stopped at'
	screen_shows "and lists what is waiting" 'Waiting: Autopilot fixture (tkap-good) 2.0.0'
	screen_shows "and that email does not work" 'An email about a problem could not be sent'
	expect "the email is kept for later" "$(wp_cli eval 'echo count( TKAutopilot_State::get( "outbox", array() ) );')" 1
	wp_cli eval 'TKAutopilot_Notifier::flush(); TKAutopilot_Notifier::flush();' >/dev/null
	expect "it is not tried again on every request" "$(wp_cli eval '$o = TKAutopilot_State::get( "outbox", array() ); echo $o[0]["tries"];')" 1
	wp_cli option delete tkap_test_mail_fails >/dev/null
	wp_cli eval '$o = TKAutopilot_State::get( "outbox", array() ); $o[0]["not_before"] = time() - 1; TKAutopilot_State::set( "outbox", $o ); TKAutopilot_Notifier::flush();' >/dev/null
	expect "an hour later it goes out" "$(mail_count '\[Autopilot dev\] An update run was stopped and undone')" 1
	expect "and is no longer waiting" "$(wp_cli eval 'echo count( TKAutopilot_State::get( "outbox", array() ) ), (int) TKAutopilot_State::get( "mail_failing_since", 0 );')" 00
	assert_clean_end
	wp_cli takumi-autopilot run >/dev/null 2>&1 || true
	expect "the next run installs the update" "$(plugin_version tkap-good)" 2.0.0
	out="$(wp_cli takumi-autopilot status 2>&1)"
	[[ "${out}" == *"Nothing is waiting"* && "${out}" != *"stopped at"* ]] && ok "and status has forgotten the failed one" || { ng "status after the good run:"; printf '%s\n' "${out}"; }
	# The planted file made PHP warn, as it should have.
	in_wp sh -c ": > ${DOCROOT}/wp-content/debug.log"
}

core_version() { wp_cli eval 'echo wp_get_wp_version();' 2>/dev/null; }
db_version() { wp_cli option get db_version 2>/dev/null; }
theme_version() { wp_cli theme get "$1" --field=version 2>/dev/null; }
held_keys() { wp_cli eval 'echo implode( ",", array_keys( TKAutopilot_Window::held() ) );'; }
THEME_PO="${DOCROOT}/wp-content/languages/themes/twentytwentyfive-ja.po"
po_date() { in_wp sh -c "grep -h '^\"PO-Revision-Date' ${THEME_PO} 2>/dev/null | head -1"; }

test_core_themes_translations() {
	echo "Core, themes and translations (core and translations are real packages from WordPress.org)"
	reset_fixtures

	local slug out new_core old_db
	for slug in "${THEME_FIXTURES[@]}"; do
		push_dir "${ROOT}/tests/fixtures/${slug}/1.0.0/${slug}" "${DOCROOT}/wp-content/themes/${slug}"
	done
	wp_cli theme activate tkap-theme-broken >/dev/null
	push_dir "${ROOT}/tests/fixtures/tkap-coreguard" "${DOCROOT}/wp-content/plugins/tkap-coreguard"

	# An older core in Japanese, with one theme translation made to look
	# out of date so that WordPress.org offers it again.
	wp_cli core download --version="${OLD_CORE}" --force --skip-content >/dev/null 2>&1
	wp_cli eval 'global $wp_db_version; update_option( "db_version", $wp_db_version );' >/dev/null
	wp_cli language core install ja --activate >/dev/null 2>&1
	wp_cli language theme install twentytwentyfive ja >/dev/null 2>&1
	in_wp sed -i 's/^"PO-Revision-Date: .*/"PO-Revision-Date: 2020-01-01 00:00:00+0000\\n"/' "${THEME_PO}"
	old_db="$(db_version)"
	expect "the site now runs WordPress ${OLD_CORE}" "$(core_version)" "${OLD_CORE}"
	expect "the site works on ${OLD_CORE}" "$(http_code "${URL}/")" 200

	new_core="$(wp_cli eval 'TKAutopilot_Pending::refresh(); $o = TKAutopilot_Pending::core_offer(); echo $o ? $o->current . " " . $o->locale : "none";')"
	[[ "${new_core}" == *" ja" && "${new_core%% *}" != "${OLD_CORE}" ]] && ok "WordPress.org offers ${new_core} (localized)" || ng "unexpected core offer: ${new_core}"
	new_core="${new_core%% *}"

	expect "an admin page sent to the database update screen counts as a problem" \
		"$(wp_cli eval 'echo TKAutopilot_Health::problem( array( "code" => 302, "marker" => "ok", "location" => admin_url( "upgrade.php?_wp_http_referer=%2Fwp-admin%2F" ) ), array( "code" => 200 ) );')" database_upgrade_required

	echo "  1) a core update that breaks the site"
	# A translation left behind by another user, closed to the web server.
	# Nobody needs it, so it must not stop the run - nor get lost in it.
	local locked="${DOCROOT}/wp-content/languages/tkap-locked-ja.mo"
	in_wp sh -c "echo x > ${locked} && chown root:root ${locked} && chmod 600 ${locked}"
	# As www-data: root in this container may not set the setgid bit.
	docker exec -u www-data "${WP}" chmod 2775 "${DOCROOT}/wp-content/languages"
	wp_cli option update tkap_coreguard_pinned "${OLD_CORE}" >/dev/null
	wp_cli plugin activate tkap-coreguard >/dev/null
	wp_cli option update tkap_test_offer '["tkap-theme-good"]' --format=json >/dev/null
	out="$(wp_cli takumi-autopilot check 2>&1)" || true
	[[ "${out}" == *"WordPress"* && "${out}" == *"fixture theme (good)"* ]] && ok "check lists core and the theme" || { ng "check did not list core and the theme:"; printf '%s\n' "${out}"; }
	[[ "${out}" == *"Translations"* ]] && ok "check lists the translations" || ng "check did not list the translations"

	visitors_arrive
	if out="$(wp_cli takumi-autopilot run 2>&1)"; then ng "run exited 0 although core was rolled back"; else ok "run exits non-zero"; fi
	expect "visitors saw the site or the maintenance page, never an error" "$(visitors_leave)" "200 503"
	printf '%s\n' "${out}" | sed 's/^/        /'
	expect "core is back on ${OLD_CORE}" "$(core_version)" "${OLD_CORE}"
	expect "the database upgrade was undone (db_version)" "$(db_version)" "${old_db}"
	expect "core is on hold" "$(held_keys)" core
	expect "the good theme was updated in the retry without core" "$(theme_version tkap-theme-good)" 2.0.0
	[[ "$(po_date)" != *2020-01-01* ]] && ok "the out-of-date translation was updated" || ng "the translation is still the old one"
	expect "the unreadable translation is still there, as it was" "$(in_wp stat -c '%U %a' "${locked}")" "root 600"
	expect "the folder kept its permissions" "$(in_wp stat -c '%a' "${DOCROOT}/wp-content/languages")" 2775
	expect "one email about the core rollback" "$(mail_count '\[Autopilot dev\] Update of WordPress')" 1
	assert_clean_end

	echo "  2) core goes through, an active theme breaks"
	wp_cli plugin deactivate tkap-coreguard >/dev/null
	wp_cli takumi-autopilot release core >/dev/null
	wp_cli option update tkap_test_offer '["tkap-theme-broken"]' --format=json >/dev/null
	in_wp rm -f "${DOCROOT}/wp-content/tkap-mail.log"
	visitors_arrive
	if out="$(wp_cli takumi-autopilot run 2>&1)"; then ng "run exited 0 although the theme was rolled back"; else ok "run exits non-zero"; fi
	expect "visitors saw the site or the maintenance page, never an error" "$(visitors_leave)" "200 503"
	printf '%s\n' "${out}" | sed 's/^/        /'
	expect "core was updated to ${new_core}" "$(core_version)" "${new_core}"
	[[ "$(db_version)" != "${old_db}" ]] && ok "the database was upgraded for the new core" || ng "db_version is still ${old_db}"
	expect "the broken theme is back on 1.0.0" "$(theme_version tkap-theme-broken)" 1.0.0
	expect "the broken theme is still the active theme" "$(wp_cli option get stylesheet)" tkap-theme-broken
	expect "the theme is on hold" "$(held_keys)" theme:tkap-theme-broken
	expect "one email about the theme rollback" "$(mail_count '\[Autopilot dev\] Update of Autopilot fixture theme (broken)')" 1
	expect "the core translation matches the new core" "$(wp_cli language core list --status=active --field=update 2>/dev/null)" none
	assert_clean_end

	echo "  3) the same core update in background requests, as at night"
	wp_cli core download --version="${OLD_CORE}" --force --skip-content >/dev/null 2>&1
	wp_cli eval '
		global $wp_db_version;
		update_option( "db_version", $wp_db_version );
		TKAutopilot_State::delete( "last_started" );
		wp_clear_scheduled_hook( "tkautopilot_tick" );
		wp_schedule_event( time() - 1, "hourly", "tkautopilot_tick" );
	' >/dev/null
	in_wp rm -f "${DOCROOT}/wp-content/tkap-mail.log"
	expect "the site runs WordPress ${OLD_CORE} again" "$(core_version)" "${OLD_CORE}"
	visitors_arrive
	curl -s -o /dev/null -m 5 "${URL}/wp-cron.php" || true
	local i
	for i in $(seq 1 60); do
		[[ "$(core_version)" == "${new_core}" && "$(wp_cli eval 'echo TKAutopilot_Window::open_job() ? 1 : 0;')" == 0 ]] && break
		sleep 1
	done
	expect "visitors saw the site or the maintenance page, never an error" "$(visitors_leave)" "200 503"
	expect "core was updated to ${new_core}" "$(core_version)" "${new_core}"
	expect "core is not on hold" "$(held_keys)" theme:tkap-theme-broken
	expect "and there was nothing to email about" "$(mail_count '')" 0
	assert_clean_end
}

cmd_test() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
	deploy
	local -a names=("$@")
	[[ ${#names[@]} -gt 0 ]] || names=(cli_run freeze_and_expiry run_now_over_http when_something_is_in_the_way files_out_of_reach core_themes_translations)
	local name
	for name in "${names[@]}"; do
		declare -F "test_${name}" >/dev/null || die "no such test: ${name} (there are: cli_run, freeze_and_expiry, run_now_over_http, when_something_is_in_the_way, files_out_of_reach, core_themes_translations)"
	done
	for name in "${names[@]}"; do
		"test_${name}"
	done
	cmd_debuglog
	echo
	echo "passed ${PASS}, failed ${FAIL}"
	[[ "${FAIL}" == 0 ]]
}

cmd_debuglog() {
	echo "PHP notices"
	local body
	body="$(in_wp cat "${DOCROOT}/wp-content/debug.log" 2>/dev/null || true)"
	if grep -i "${SLUG}\|tkautopilot" <<<"${body}" | grep -v 'tkap_' >/dev/null; then
		ng "debug.log mentions the plugin:"
		grep -i "${SLUG}\|tkautopilot" <<<"${body}" | head -20
	else
		ok "no notice or warning from the plugin in debug.log"
	fi
}

cmd_check() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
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
	wp) shift; wp_cli "$@" ;;
	status) cmd_status ;;
	down) cmd_down ;;
	clean) cmd_down; rm -rf "${STATE}"; log "Removed ${STATE}" ;;
	*) sed -n '3,14p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
