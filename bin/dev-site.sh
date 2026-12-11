#!/usr/bin/env bash
#
# Throwaway WordPress site in Docker for developing and testing this plugin.
#
#   bin/dev-site.sh up       start MySQL + WordPress, install WordPress, deploy and activate the plugin
#   bin/dev-site.sh deploy   copy the working tree into the site again
#   bin/dev-site.sh test     run the end-to-end tests (fixture plugins and themes that break on
#                            update, and a real core update from WordPress.org, which needs
#                            the internet and leaves the site in Japanese)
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
set -euo pipefail

SLUG="takumi-autopilot"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE="${XDG_STATE_HOME:-${HOME}/.local/state}/${SLUG}-dev-site"
PORT="${TKAUTOPILOT_DEV_PORT:-18082}"
URL="http://127.0.0.1:${PORT}"

LABEL="moriyama.test=${SLUG}"
NET="tpa-dev-net"
DB="tpa-dev-db"
WP="tpa-dev-wp"
DB_VOL="tpa-dev-db-data"
WP_VOL="tpa-dev-wp-html"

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
	wp_cli plugin deactivate "${FIXTURES[@]}" >/dev/null 2>&1 || true
	for slug in "${FIXTURES[@]}"; do
		push_dir "${ROOT}/tests/fixtures/${slug}/1.0.0/${slug}" "${DOCROOT}/wp-content/plugins/${slug}"
	done
	in_wp mkdir -p "${DOCROOT}/wp-content/mu-plugins"
	docker cp "${ROOT}/tests/fixtures/test-updates.php" "${WP}:${DOCROOT}/wp-content/mu-plugins/tkap-test-updates.php"
	in_wp chown -R www-data:www-data "${DOCROOT}/wp-content/mu-plugins"
	build_packages
	wp_cli plugin activate "${FIXTURES[@]}" >/dev/null
	wp_cli option delete tkap_broken_schema tkap_test_offer >/dev/null 2>&1 || true
	wp_cli eval '
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tkap_broken_new" );
		foreach ( array( "held", "throttle", "outbox", "last_gate", "last_started", "retry_after_close", "error_streak" ) as $k ) { TKAutopilot_State::delete( $k ); }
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
mail_count() { in_wp sh -c "grep -c '^=== $1' ${DOCROOT}/wp-content/tkap-mail.log 2>/dev/null || true"; }
leftover_tables() {
	wp_cli eval 'global $wpdb; echo count( $wpdb->get_col( "SHOW TABLES LIKE \"{$wpdb->prefix}tkautopilot\\_rp\\_%\"" ) ) + count( $wpdb->get_col( "SHOW TABLES LIKE \"{$wpdb->prefix}tkautopilot\\_old\\_%\"" ) );'
}
leftover_files() { in_wp sh -c "ls -d ${DOCROOT}/wp-content/tkautopilot/rp-* ${DOCROOT}/wp-content/tkautopilot/freeze.php 2>/dev/null | wc -l"; }

assert_clean_end() {
	expect "no freeze file or restore point folder is left" "$(leftover_files)" 0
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
	expect "one rollback email per broken update" "$(mail_count '\[Autopilot dev\] Update of')" 2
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
}

test_freeze_and_expiry() {
	echo "Maintenance page, and rollback of a window that stopped making progress"
	reset_fixtures

	# Drive the window one chunk at a time until the first update has been
	# applied, then stop as if the process had died.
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
	expect "the first update was applied before the stop" "$(plugin_version tkap-good)" 2.0.0

	local headers
	headers="$(curl -s -D - -o /dev/null "${URL}/")"
	[[ "${headers}" == *" 503 "* ]] && ok "visitors get 503 while the window is open" || ng "visitor status: $(head -1 <<<"${headers}")"
	[[ "${headers,,}" == *"retry-after:"* ]] && ok "the 503 carries Retry-After" || ng "no Retry-After header"
	expect "a forged health check is not let through" "$(http_code -H 'X-TKAutopilot-Pass: wrong' "${URL}/")" 503
	expect "wp-login.php is frozen too" "$(http_code "${URL}/wp-login.php")" 503

	wp_cli eval '$f = TKAutopilot_Guard::read_freeze(); $f["deadline"] = time() - 1; TKAutopilot_Guard::write_freeze( $f );' >/dev/null
	expect "the request that finds the window expired rolls back and still answers 503" "$(http_code "${URL}/")" 503
	expect "the applied update was rolled back" "$(plugin_version tkap-good)" 1.0.0
	expect "the rollback was logged" "$(wp_cli eval '$l = TKAutopilot_State::recent_logs( 1 ); echo $l[0]->event;')" expired_rolled_back
	wp_cli eval 'TKAutopilot_Notifier::flush();' >/dev/null
	expect "an email says the run was interrupted" "$(mail_count '\[Autopilot dev\] An update run was interrupted')" 1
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
	wp_cli eval 'TKAutopilot_Notifier::flush();' >/dev/null
	assert_rollback_outcome
	rm -f "${jar}"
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
	wp_cli option update tkap_coreguard_pinned "${OLD_CORE}" >/dev/null
	wp_cli plugin activate tkap-coreguard >/dev/null
	wp_cli option update tkap_test_offer '["tkap-theme-good"]' --format=json >/dev/null
	out="$(wp_cli takumi-autopilot check 2>&1)" || true
	[[ "${out}" == *"WordPress"* && "${out}" == *"fixture theme (good)"* ]] && ok "check lists core and the theme" || { ng "check did not list core and the theme:"; printf '%s\n' "${out}"; }
	[[ "${out}" == *"Translations"* ]] && ok "check lists the translations" || ng "check did not list the translations"

	if out="$(wp_cli takumi-autopilot run 2>&1)"; then ng "run exited 0 although core was rolled back"; else ok "run exits non-zero"; fi
	printf '%s\n' "${out}" | sed 's/^/        /'
	expect "core is back on ${OLD_CORE}" "$(core_version)" "${OLD_CORE}"
	expect "the database upgrade was undone (db_version)" "$(db_version)" "${old_db}"
	expect "core is on hold" "$(held_keys)" core
	expect "the good theme was updated in the retry without core" "$(theme_version tkap-theme-good)" 2.0.0
	[[ "$(po_date)" != *2020-01-01* ]] && ok "the out-of-date translation was updated" || ng "the translation is still the old one"
	expect "one email about the core rollback" "$(mail_count '\[Autopilot dev\] Update of WordPress')" 1
	assert_clean_end

	echo "  2) core goes through, an active theme breaks"
	wp_cli plugin deactivate tkap-coreguard >/dev/null
	wp_cli takumi-autopilot release core >/dev/null
	wp_cli option update tkap_test_offer '["tkap-theme-broken"]' --format=json >/dev/null
	in_wp rm -f "${DOCROOT}/wp-content/tkap-mail.log"
	if out="$(wp_cli takumi-autopilot run 2>&1)"; then ng "run exited 0 although the theme was rolled back"; else ok "run exits non-zero"; fi
	printf '%s\n' "${out}" | sed 's/^/        /'
	expect "core was updated to ${new_core}" "$(core_version)" "${new_core}"
	[[ "$(db_version)" != "${old_db}" ]] && ok "the database was upgraded for the new core" || ng "db_version is still ${old_db}"
	expect "the broken theme is back on 1.0.0" "$(theme_version tkap-theme-broken)" 1.0.0
	expect "the broken theme is still the active theme" "$(wp_cli option get stylesheet)" tkap-theme-broken
	expect "the theme is on hold" "$(held_keys)" theme:tkap-theme-broken
	expect "one email about the theme rollback" "$(mail_count '\[Autopilot dev\] Update of Autopilot fixture theme (broken)')" 1
	expect "the core translation matches the new core" "$(wp_cli language core list --status=active --field=update 2>/dev/null)" none
	assert_clean_end
}

cmd_test() {
	docker container inspect "${WP}" >/dev/null 2>&1 || die "the site is not running; run: bin/dev-site.sh up"
	deploy
	test_cli_run
	test_freeze_and_expiry
	test_run_now_over_http
	test_core_themes_translations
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
	test) cmd_test ;;
	check) cmd_check ;;
	wp) shift; wp_cli "$@" ;;
	status) cmd_status ;;
	down) cmd_down ;;
	clean) cmd_down; rm -rf "${STATE}"; log "Removed ${STATE}" ;;
	*) sed -n '3,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
