<?php
/**
 * The settings screen: Tools > Takumi Autopilot.
 *
 * Built to be read at a glance. The first thing on the page answers "is my
 * site being looked after?"; everything else is below it.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Admin {

	const PAGE       = 'takumi-autopilot';
	const CAPABILITY = 'manage_options';
	const REPO       = 'https://github.com/moriyama-dev/takumi-autopilot';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_tkautopilot_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_tkautopilot_run_now', array( __CLASS__, 'handle_run_now' ) );
		add_action( 'admin_post_tkautopilot_release', array( __CLASS__, 'handle_release' ) );
		add_action( 'admin_post_tkautopilot_clear_incomplete', array( __CLASS__, 'handle_clear_incomplete' ) );
		add_filter( 'plugin_action_links_' . TKAUTOPILOT_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	public static function menu() {
		add_management_page(
			__( 'Takumi Autopilot', 'takumi-autopilot' ),
			__( 'Takumi Autopilot', 'takumi-autopilot' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'takumi-autopilot' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'tools_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'tkautopilot-admin', TKAUTOPILOT_PLUGIN_URL . 'admin/css/admin.css', array(), TKAUTOPILOT_VERSION );
		wp_enqueue_script( 'tkautopilot-admin', TKAUTOPILOT_PLUGIN_URL . 'admin/js/admin.js', array(), TKAUTOPILOT_VERSION, true );

		$open = TKAutopilot_Window::open_job();
		wp_localize_script(
			'tkautopilot-admin',
			'tkautopilotAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'tkautopilot_nonce' ),
				'action'  => TKAutopilot_Runner::POLL_ACTION,
				'job'     => $open ? (int) $open->id : 0,
			)
		);
	}

	// ------------------------------------------------------------------
	// Actions.
	// ------------------------------------------------------------------

	private static function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'takumi-autopilot' ), '', array( 'response' => 403 ) );
		}
	}

	private static function back( $notice ) {
		wp_safe_redirect( self::url( array( 'notice' => $notice ) ) );
		exit;
	}

	public static function handle_save() {
		self::require_capability();
		check_admin_referer( 'tkautopilot_save' );
		$input = isset( $_POST['tkautopilot'] ) && is_array( $_POST['tkautopilot'] ) ? map_deep( wp_unslash( $_POST['tkautopilot'] ), 'sanitize_text_field' ) : array();
		TKAutopilot_Settings::save( $input );
		self::back( 'saved' );
	}

	/**
	 * Start a window now. The administrator who starts it gets a cookie that
	 * lets them past the maintenance page, so they can watch it run.
	 */
	public static function handle_run_now() {
		self::require_capability();
		check_admin_referer( 'tkautopilot_run_now' );

		$owner = wp_generate_password( 40, false, false );
		$job   = TKAutopilot_Window::start( 'manual', hash( 'sha256', $owner ) );
		if ( ! $job ) {
			self::back( 'busy' );
		}

		setcookie(
			TKAutopilot_Guard::OWNER_COOKIE,
			$owner,
			array(
				'expires'  => time() + 2 * HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		TKAutopilot_Runner::dispatch( $job );
		self::back( 'started' );
	}

	public static function handle_release() {
		self::require_capability();
		check_admin_referer( 'tkautopilot_release' );
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		if ( '' !== $key ) {
			TKAutopilot_Window::release_hold( $key );
			TKAutopilot_State::log( TKAutopilot_State::LEVEL_INFO, 'hold_released', '', array( 'key' => $key ) );
		}
		self::back( 'released' );
	}

	public static function handle_clear_incomplete() {
		self::require_capability();
		check_admin_referer( 'tkautopilot_clear_incomplete' );
		TKAutopilot_Restore_Point::discard();
		TKAutopilot_State::log( TKAutopilot_State::LEVEL_INFO, 'incomplete_cleared', '', array() );
		self::back( 'cleared' );
	}

	// ------------------------------------------------------------------
	// Screen.
	// ------------------------------------------------------------------

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = TKAutopilot_Settings::all();
		$open     = TKAutopilot_Window::open_job();
		$gate     = TKAutopilot_State::get( 'last_gate' );
		$held     = TKAutopilot_Window::held();
		$failing  = TKAutopilot_Window::failing();
		$skipped  = array_filter(
			(array) TKAutopilot_State::get( 'last_skipped', array() ),
			function ( $item ) {
				return in_array( $item['skip'], TKAutopilot_Pending::needs_a_person(), true );
			}
		);
		$rp       = TKAutopilot_Restore_Point::current();
		$incomplete = $rp && 'rollback_incomplete' === $rp['status'] && ! $open;
		$format   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$unknown  = (int) TKAutopilot_State::get( 'check_failing_since', 0 );
		$failure  = TKAutopilot_Window::last_failure();
		$no_mail  = (int) TKAutopilot_State::get( 'mail_failing_since', 0 );

		echo '<div class="wrap tkautopilot">';
		echo '<h1>' . esc_html__( 'Takumi Autopilot', 'takumi-autopilot' ) . '</h1>';

		self::render_notice();

		// --- Status -----------------------------------------------------
		echo '<div class="tkautopilot-status tkautopilot-card">';
		if ( $incomplete ) {
			self::status_line( 'error', __( 'A rollback did not complete. Please check the site.', 'takumi-autopilot' ) );
			echo '<ul class="tkautopilot-list">';
			foreach ( (array) ( isset( $rp['errors'] ) ? $rp['errors'] : array() ) as $error ) {
				echo '<li><code>' . esc_html( $error ) . '</code></li>';
			}
			echo '</ul>';
			echo '<p>' . esc_html__( 'Once the site has been checked, clear this to let updates run again. This also deletes the remaining restore point copies.', 'takumi-autopilot' ) . '</p>';
			self::button_form( 'tkautopilot_clear_incomplete', __( 'The site has been checked - clear this', 'takumi-autopilot' ) );
		} elseif ( $open ) {
			$state = TKAutopilot_Jobs::decode( $open->state );
			self::status_line( 'running', __( 'Updating now. Visitors see a maintenance page until it is done.', 'takumi-autopilot' ) );
			echo '<p class="tkautopilot-progress" id="tkautopilot-progress" data-job="' . esc_attr( (string) $open->id ) . '">' . esc_html( self::step_text( isset( $state['step'] ) ? $state['step'] : 'gate' ) ) . '</p>';
		} elseif ( ! $settings['enabled'] ) {
			self::status_line( 'off', __( 'Off. WordPress\'s own automatic updates are in charge.', 'takumi-autopilot' ) );
		} elseif ( is_array( $gate ) && isset( $gate['ok'] ) && ! $gate['ok'] ) {
			self::status_line( 'paused', __( 'Paused: this site cannot be updated safely right now.', 'takumi-autopilot' ) );
			echo '<ul class="tkautopilot-list">';
			if ( ! empty( $gate['checks'] ) ) {
				foreach ( $gate['checks'] as $name => $check ) {
					if ( TKAutopilot_Preflight::FAIL === $check['status'] ) {
						echo '<li>' . esc_html( TKAutopilot_Notifier::check_text( $name, (array) $check['data'] ) ) . '</li>';
					}
				}
			}
			if ( ! empty( $gate['unhealthy'] ) ) {
				foreach ( $gate['unhealthy'] as $page => $reason ) {
					echo '<li>' . esc_html( TKAutopilot_Notifier::page_name( $page ) . ': ' . TKAutopilot_Notifier::reason_text( $reason, 0 ) ) . '</li>';
				}
			}
			if ( ! empty( $gate['loopback'] ) ) {
				/* translators: %s: error message from WordPress */
				echo '<li>' . esc_html( sprintf( __( 'The server cannot open the site\'s own address, so the site cannot be checked before and after an update: %s', 'takumi-autopilot' ), $gate['loopback'] ) ) . '</li>';
			}
			echo '</ul>';
			echo '<p>' . esc_html__( 'Until this is fixed, WordPress\'s own automatic updates are in charge. The check runs again at the next scheduled time, or now with the button below.', 'takumi-autopilot' ) . '</p>';
		} elseif ( $unknown ) {
			/* translators: %s: date and time */
			self::status_line( 'paused', sprintf( __( 'On, but WordPress.org could not be reached since %s, so it is not known whether there are updates.', 'takumi-autopilot' ), wp_date( $format, $unknown ) ) );
			echo '<p>' . esc_html__( 'It is tried again several times a day, or now with the button below. If this does not go away, the server is probably not allowed to connect to api.wordpress.org.', 'takumi-autopilot' ) . '</p>';
		} elseif ( $failure ) {
			$names = array();
			foreach ( $failure['items'] as $item ) {
				$names[] = 'translation' === $item['type'] ? __( 'Translations', 'takumi-autopilot' ) : $item['name'] . ' ' . $item['to'];
			}
			/* translators: %s: date and time */
			self::status_line( 'paused', sprintf( __( 'On, but the last run stopped at %s before it was done. The site was left as it was, on the old versions.', 'takumi-autopilot' ), wp_date( $format, (int) $failure['time'] ) ) );
			if ( '' !== $failure['message'] && 'expired' !== $failure['message'] ) {
				echo '<p><code>' . esc_html( $failure['message'] ) . '</code></p>';
			}
			if ( $names ) {
				/* translators: %s: list of names and versions */
				echo '<p>' . esc_html( sprintf( __( 'Waiting: %s.', 'takumi-autopilot' ), implode( ', ', $names ) ) ) . '</p>';
			}
			echo '<p>' . esc_html__( 'It is tried again in the next run, or now with the button below.', 'takumi-autopilot' ) . '</p>';
		} elseif ( $held || $skipped || $failing ) {
			$waiting = count( $held ) + count( $skipped ) + count( $failing );
			self::status_line(
				'on',
				sprintf(
					/* translators: %d: number of updates */
					_n( 'On. Everything else is up to date or will be tonight; %d update is waiting, for the reason given below.', 'On. Everything else is up to date or will be tonight; %d updates are waiting, for the reasons given below.', $waiting, 'takumi-autopilot' ),
					$waiting
				)
			);
		} else {
			self::status_line( 'on', __( 'On. Everything is updated automatically, with a rollback if anything breaks.', 'takumi-autopilot' ) );
		}

		// Running at all, but only because visitors keep waking it up.
		if ( $settings['enabled'] && ! $open && 'catch-up' === TKAutopilot_State::get( 'tick_source' ) ) {
			echo '<p class="description">' . esc_html__( 'WordPress\'s scheduled tasks (WP-Cron) are not running on this site, so Takumi Autopilot starts itself when the site is visited. That works, but only when there are visits: a real cron job on the server that calls wp-cron.php, or runs "wp takumi-autopilot run" once a day, is more dependable.', 'takumi-autopilot' ) . '</p>';
		}

		if ( $no_mail ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'An email about a problem could not be sent (since %s). Please check that this site can send email; until then, this screen is the only place where you are told.', 'takumi-autopilot' ), wp_date( $format, $no_mail ) ) ) . '</p>';
		}

		if ( ! $open && ! $incomplete ) {
			echo '<dl class="tkautopilot-facts">';
			$next = TKAutopilot_Scheduler::next_run();
			if ( $settings['enabled'] ) {
				echo '<dt>' . esc_html__( 'Next run', 'takumi-autopilot' ) . '</dt><dd>' . esc_html( $next <= time() ? __( 'Within the hour', 'takumi-autopilot' ) : wp_date( $format, $next ) ) . '</dd>';
			}
			$checked = (int) TKAutopilot_State::get( 'last_checked', 0 );
			echo '<dt>' . esc_html__( 'Last checked', 'takumi-autopilot' ) . '</dt><dd>' . esc_html( $checked ? wp_date( $format, $checked ) : __( 'Not yet', 'takumi-autopilot' ) ) . '</dd>';
			echo '</dl>';
			self::button_form( 'tkautopilot_run_now', __( 'Run now', 'takumi-autopilot' ), 'primary' );
		}
		echo '</div>';

		// --- Held ------------------------------------------------------
		if ( $held ) {
			echo '<div class="tkautopilot-card">';
			echo '<h2>' . esc_html__( 'On hold', 'takumi-autopilot' ) . '</h2>';
			echo '<p>' . esc_html__( 'These updates broke the site and were rolled back. Each is tried again on the date shown, in case whatever stood in its way has changed - and a newer version is installed as soon as it comes out.', 'takumi-autopilot' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'takumi-autopilot' ) . '</th><th>' . esc_html__( 'Version held', 'takumi-autopilot' ) . '</th><th>' . esc_html__( 'Since', 'takumi-autopilot' ) . '</th><th>' . esc_html__( 'Tries', 'takumi-autopilot' ) . '</th><th>' . esc_html__( 'Next try', 'takumi-autopilot' ) . '</th><th>' . esc_html__( 'What broke', 'takumi-autopilot' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $held as $key => $h ) {
				$broke = array();
				foreach ( (array) $h['problems'] as $page => $reason ) {
					$broke[] = TKAutopilot_Notifier::page_name( $page ) . ': ' . TKAutopilot_Notifier::reason_text( $reason, 0 );
				}
				echo '<tr><td>' . esc_html( 'translation' === $h['type'] ? __( 'Translations', 'takumi-autopilot' ) : $h['name'] ) . '</td>';
				echo '<td>' . esc_html( 'translation' === $h['type'] ? '-' : $h['to'] ) . '</td>';
				$retry = TKAutopilot_Window::retry_time( $h );
				echo '<td>' . esc_html( wp_date( get_option( 'date_format' ), (int) $h['since'] ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( isset( $h['attempts'] ) ? (int) $h['attempts'] : 1 ) ) . '</td>';
				echo '<td>' . esc_html( $retry <= time() ? __( 'Next run', 'takumi-autopilot' ) : wp_date( get_option( 'date_format' ), $retry ) ) . '</td>';
				echo '<td>' . esc_html( implode( '; ', $broke ) ) . '</td><td>';
				self::button_form( 'tkautopilot_release', __( 'Try again next run', 'takumi-autopilot' ), 'secondary', array( 'key' => $key ) );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		// --- Skipped ---------------------------------------------------
		if ( $skipped || $failing ) {
			echo '<div class="tkautopilot-card">';
			echo '<h2>' . esc_html__( 'Not updated automatically', 'takumi-autopilot' ) . '</h2><ul class="tkautopilot-list">';
			foreach ( $skipped as $item ) {
				/* translators: 1: name, 2: version, 3: reason */
				echo '<li>' . esc_html( sprintf( __( '%1$s %2$s: %3$s.', 'takumi-autopilot' ), $item['name'], 'translation' === $item['type'] ? '' : $item['to'], TKAutopilot_Notifier::skip_text( $item['skip'], isset( $item['files'] ) ? (array) $item['files'] : array() ) ) ) . '</li>';
			}
			foreach ( $failing as $item ) {
				$why = 'not_applied' === $item['status']
					? TKAutopilot_Notifier::decline_text( $item['reason'] )
					: ( '' !== $item['error'] ? $item['error'] : __( 'The update could not be installed. It will be tried again in the next run.', 'takumi-autopilot' ) );
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: name and version, 2: date, 3: what went wrong (a sentence) */
						__( '%1$s (since %2$s): %3$s', 'takumi-autopilot' ),
						'translation' === $item['type'] ? __( 'Translations', 'takumi-autopilot' ) : $item['name'] . ' ' . $item['to'],
						wp_date( get_option( 'date_format' ), (int) $item['since'] ),
						$why
					)
				) . '</li>';
			}
			echo '</ul></div>';
		}

		// --- Settings --------------------------------------------------
		echo '<div class="tkautopilot-card">';
		echo '<h2>' . esc_html__( 'Settings', 'takumi-autopilot' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tkautopilot_save' );
		echo '<input type="hidden" name="action" value="tkautopilot_save">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Automatic updates', 'takumi-autopilot' ) . '</th><td><label><input type="checkbox" name="tkautopilot[enabled]" value="1"' . checked( $settings['enabled'], true, false ) . '> ' . esc_html__( 'Update everything automatically', 'takumi-autopilot' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="tkautopilot-time">' . esc_html__( 'Daily run time', 'takumi-autopilot' ) . '</label></th><td><input type="time" id="tkautopilot-time" name="tkautopilot[time]" value="' . esc_attr( $settings['time'] ) . '"> <span class="description">' . esc_html( sprintf( /* translators: %s: timezone name */ __( 'Site time (%s). Choose a quiet hour: visitors see a maintenance page for the few minutes an update takes.', 'takumi-autopilot' ), wp_timezone_string() ) ) . '</span></td></tr>';
		echo '<tr><th scope="row"><label for="tkautopilot-email">' . esc_html__( 'Email problems to', 'takumi-autopilot' ) . '</label></th><td><input type="email" class="regular-text" id="tkautopilot-email" name="tkautopilot[email]" value="' . esc_attr( $settings['email'] ) . '" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"> <p class="description">' . esc_html__( 'Leave empty to use the site\'s administration email. You only get email when something needs attention.', 'takumi-autopilot' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'takumi-autopilot' ) );
		echo '</form></div>';

		// --- Preflight -------------------------------------------------
		if ( is_array( $gate ) && ! empty( $gate['checks'] ) ) {
			echo '<div class="tkautopilot-card">';
			echo '<h2>' . esc_html__( 'Safety checks', 'takumi-autopilot' ) . '</h2>';
			echo '<p>' . esc_html__( 'Run before every update. If any of these fails, nothing is updated.', 'takumi-autopilot' ) . '</p><ul class="tkautopilot-checks">';
			foreach ( $gate['checks'] as $name => $check ) {
				echo '<li class="tkautopilot-check-' . esc_attr( $check['status'] ) . '"><span class="tkautopilot-badge">' . esc_html( self::status_word( $check['status'] ) ) . '</span> ' . esc_html( self::check_label( $name ) );
				if ( TKAutopilot_Preflight::PASS !== $check['status'] ) {
					echo ' - ' . esc_html( TKAutopilot_Notifier::check_text( $name, (array) $check['data'] ) );
				}
				echo '</li>';
			}
			echo '</ul></div>';
		}

		// --- Activity --------------------------------------------------
		$logs = TKAutopilot_State::recent_logs( 30 );
		echo '<div class="tkautopilot-card">';
		echo '<h2>' . esc_html__( 'Activity', 'takumi-autopilot' ) . '</h2>';
		if ( ! $logs ) {
			echo '<p>' . esc_html__( 'Nothing yet.', 'takumi-autopilot' ) . '</p>';
		} else {
			echo '<table class="widefat striped tkautopilot-log"><tbody>';
			foreach ( $logs as $row ) {
				$text = self::log_text( $row );
				echo '<tr class="tkautopilot-level-' . esc_attr( $row->level ) . '"><td class="tkautopilot-when">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $row->created_at . ' UTC' ) ) ) . '</td>';
				echo '<td><strong>' . esc_html( $text['title'] ) . '</strong>';
				$lines = array_filter( $text['lines'], 'strlen' );
				if ( $lines && 'info' !== $row->level ) {
					echo '<details><summary>' . esc_html__( 'Details', 'takumi-autopilot' ) . '</summary><pre>' . esc_html( implode( "\n", $lines ) ) . '</pre></details>';
				} elseif ( $lines ) {
					echo '<br><span class="description">' . esc_html( implode( ', ', $lines ) ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		self::render_feedback();

		echo '</div>';
	}

	private static function render_notice() {
		$notices = array(
			'saved'    => __( 'Settings saved.', 'takumi-autopilot' ),
			'started'  => __( 'Update run started.', 'takumi-autopilot' ),
			'busy'     => __( 'An update run is already in progress.', 'takumi-autopilot' ),
			'released' => __( 'The hold was released. The update will be tried in the next run.', 'takumi-autopilot' ),
			'cleared'  => __( 'Cleared. Updates will run again.', 'takumi-autopilot' ),
		);
		$key     = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $notices[ $key ] ) ) {
			echo '<div class="notice notice-' . esc_attr( 'busy' === $key ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $notices[ $key ] ) . '</p></div>';
		}
	}

	private static function status_line( $kind, $text ) {
		echo '<p class="tkautopilot-headline tkautopilot-is-' . esc_attr( $kind ) . '"><span class="tkautopilot-dot" aria-hidden="true"></span>' . esc_html( $text ) . '</p>';
	}

	/**
	 * @param string $action Admin-post action, also the nonce action.
	 * @param string $label  Button label.
	 * @param string $type   Button type.
	 * @param array  $fields Hidden fields.
	 */
	private static function button_form( $action, $label, $type = 'secondary', array $fields = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tkautopilot-inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	public static function step_text( $step ) {
		$steps = array(
			'gate'          => __( 'Checking for updates and running the safety checks...', 'takumi-autopilot' ),
			'baseline'      => __( 'Checking the site before updating...', 'takumi-autopilot' ),
			'freeze'        => __( 'Switching on the maintenance page...', 'takumi-autopilot' ),
			'restore_point' => __( 'Taking a restore point of the database and files...', 'takumi-autopilot' ),
			'update'        => __( 'Applying an update...', 'takumi-autopilot' ),
			'check'         => __( 'Checking the site after the update...', 'takumi-autopilot' ),
			'rollback'      => __( 'Rolling back...', 'takumi-autopilot' ),
			'finish'        => __( 'Finishing...', 'takumi-autopilot' ),
		);
		return isset( $steps[ $step ] ) ? $steps[ $step ] : $step;
	}

	private static function status_word( $status ) {
		switch ( $status ) {
			case TKAutopilot_Preflight::PASS:
				return __( 'OK', 'takumi-autopilot' );
			case TKAutopilot_Preflight::WARN:
				return __( 'Warning', 'takumi-autopilot' );
		}
		return __( 'Failed', 'takumi-autopilot' );
	}

	private static function check_label( $name ) {
		$labels = array(
			'multisite'         => __( 'Single site', 'takumi-autopilot' ),
			'file_mods'         => __( 'WordPress may change files', 'takumi-autopilot' ),
			'updater_disabled'  => __( 'Automatic updates not switched off in wp-config.php', 'takumi-autopilot' ),
			'version_control'   => __( 'Site not under version control', 'takumi-autopilot' ),
			'filesystem_method' => __( 'Files can be written without FTP details', 'takumi-autopilot' ),
			'work_dir'          => __( 'Working folder', 'takumi-autopilot' ),
			'guard_loader'      => __( 'Maintenance guard installed', 'takumi-autopilot' ),
			'rename'            => __( 'Instant file rollback', 'takumi-autopilot' ),
			'db'                => __( 'Instant database rollback', 'takumi-autopilot' ),
			'disk'              => __( 'Disk space for the restore point', 'takumi-autopilot' ),
		);
		return isset( $labels[ $name ] ) ? $labels[ $name ] : $name;
	}

	/**
	 * @param object $row Log row.
	 * @return array{title:string, lines:string[]}
	 */
	private static function log_text( $row ) {
		$context = TKAutopilot_Jobs::decode( $row->context );
		switch ( $row->event ) {
			case 'hold_released':
				return array(
					'title' => __( 'Hold released', 'takumi-autopilot' ),
					'lines' => array(),
				);
			case 'incomplete_cleared':
				return array(
					'title' => __( 'Failed rollback cleared by an administrator', 'takumi-autopilot' ),
					'lines' => array(),
				);
		}
		return TKAutopilot_Notifier::describe( $row->event, $context );
	}

	// ------------------------------------------------------------------
	// Feedback.
	// ------------------------------------------------------------------

	/**
	 * Report a problem / Send a request / GitHub.
	 *
	 * The issue is pre-filled with what is needed to reproduce a problem:
	 * versions, language and time. Nothing that identifies the site - no
	 * address, no names, no email - is included.
	 */
	private static function render_feedback() {
		$env = self::environment_lines();

		$bug = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What happened?', 'takumi-autopilot' ),
					'',
					'',
					'## ' . __( 'What did you expect?', 'takumi-autopilot' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-autopilot' ),
				),
				$env
			)
		);
		$request = implode(
			"\n",
			array_merge(
				array(
					'## ' . __( 'What would you like Takumi Autopilot to do?', 'takumi-autopilot' ),
					'',
					'',
					'## ' . __( 'Why would it help?', 'takumi-autopilot' ),
					'',
					'',
					'## ' . __( 'Environment', 'takumi-autopilot' ),
				),
				$env
			)
		);

		$report_url  = self::REPO . '/issues/new?labels=bug&body=' . rawurlencode( $bug );
		$request_url = self::REPO . '/issues/new?labels=enhancement&body=' . rawurlencode( $request );

		echo '<p class="tkautopilot-feedback">';
		echo '<a href="' . esc_url( $report_url ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html__( 'Report a problem', 'takumi-autopilot' ) . '</a>';
		echo '<a href="' . esc_url( $request_url ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> ' . esc_html__( 'Send a request', 'takumi-autopilot' ) . '</a>';
		echo '<a href="' . esc_url( self::REPO ) . '" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span> GitHub</a>';
		echo '</p>';
	}

	/**
	 * @return string[]
	 */
	private static function environment_lines() {
		global $wpdb;

		$toronto = new DateTimeImmutable( 'now', new DateTimeZone( 'America/Toronto' ) );

		return array(
			'- Takumi Autopilot: ' . TKAUTOPILOT_VERSION,
			'- WordPress: ' . wp_get_wp_version(),
			'- PHP: ' . PHP_VERSION,
			'- ' . ( $wpdb->is_mysql ? 'MySQL/MariaDB' : 'Database' ) . ': ' . $wpdb->db_version(),
			'- ' . __( 'Language', 'takumi-autopilot' ) . ': ' . get_user_locale(),
			'- ' . __( 'Time', 'takumi-autopilot' ) . ': ' . $toronto->format( 'Y-m-d H:i T' ) . ' (America/Toronto)',
		);
	}
}
