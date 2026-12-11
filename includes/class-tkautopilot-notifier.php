<?php
/**
 * Emails about problems, and only about problems.
 *
 * The window queues events in an outbox (see TKAutopilot_Window::record()).
 * They are sent from an ordinary request later on, for two reasons: some
 * are queued at must-use time, before wp_mail() exists, and an email should
 * not hold up a rollback.
 *
 * This class is also where event codes become sentences, for the emails and
 * for the activity log on the settings screen.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Notifier {

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'flush' ) );
		add_action( TKAutopilot_Scheduler::TICK_HOOK, array( __CLASS__, 'flush' ), 20 );
		add_action( 'tkautopilot_job_finished', array( __CLASS__, 'flush' ), 20 );
	}

	/**
	 * Send everything in the outbox.
	 */
	public static function flush() {
		$outbox = TKAutopilot_State::get( TKAutopilot_Window::OUTBOX_KEY, array() );
		if ( ! is_array( $outbox ) || ! $outbox ) {
			return;
		}

		// Empty it first. If sending dies half way, losing an email is
		// better than sending the same one on every request from now on.
		TKAutopilot_State::set( TKAutopilot_Window::OUTBOX_KEY, array() );

		foreach ( $outbox as $entry ) {
			self::send( $entry );
		}
	}

	/**
	 * @param array $entry Outbox entry.
	 */
	private static function send( array $entry ) {
		$switched = switch_to_locale( get_locale() );

		$text    = self::describe( $entry['event'], (array) $entry['context'] );
		$subject = sprintf(
			/* translators: 1: site name, 2: what happened */
			__( '[%1$s] %2$s', 'takumi-autopilot' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$text['title']
		);

		$body   = $text['lines'];
		$body[] = '';
		$body[] = __( 'Activity log and settings:', 'takumi-autopilot' );
		$body[] = admin_url( 'tools.php?page=takumi-autopilot' );
		$body[] = '';
		$body[] = sprintf(
			/* translators: %s: site address */
			__( 'Sent by Takumi Autopilot on %s. It only emails you when something needs your attention.', 'takumi-autopilot' ),
			home_url( '/' )
		);

		$sent = wp_mail( TKAutopilot_Settings::email(), $subject, implode( "\n", $body ) );

		if ( $switched ) {
			restore_previous_locale();
		}

		if ( ! $sent ) {
			TKAutopilot_State::log( TKAutopilot_State::LEVEL_ERROR, 'mail_failed', '', array( 'event' => $entry['event'] ) );
		}
	}

	/**
	 * Turn an event into a title and lines of plain text.
	 *
	 * @param string $event   Event code.
	 * @param array  $context Event context.
	 * @return array{title:string, lines:string[]}
	 */
	public static function describe( $event, array $context ) {
		switch ( $event ) {
			case 'rolled_back':
				$item  = $context['culprit'];
				$lines = array(
					sprintf(
						/* translators: 1: plugin, theme or "WordPress", 2: old version, 3: new version */
						__( 'Takumi Autopilot updated %1$s from %2$s to %3$s, and the site stopped working properly:', 'takumi-autopilot' ),
						self::item_name( $item ),
						$item['from'] ? $item['from'] : '-',
						$item['to']
					),
				);
				$lines = array_merge( $lines, self::problem_lines( $context['problems'], isset( $context['probe'] ) ? $context['probe'] : array() ) );
				$lines[] = '';
				if ( ! empty( $context['healthy_after'] ) ) {
					$lines[] = __( 'The site was put back to exactly how it was before the update - database and files - and it is working again.', 'takumi-autopilot' );
				} else {
					$lines[] = __( 'The site was put back to how it was before the update, but the check afterwards still found a problem. Please look at the site.', 'takumi-autopilot' );
				}
				$lines[] = sprintf(
					/* translators: 1: plugin, theme or "WordPress", 2: version */
					__( '%1$s %2$s is now on hold and will not be installed again. When a newer version comes out, it will be tried automatically.', 'takumi-autopilot' ),
					self::item_name( $item ),
					$item['to']
				);
				if ( ! empty( $context['reverted'] ) || ! empty( $context['untried'] ) ) {
					$others  = array_merge( (array) $context['reverted'], (array) $context['untried'] );
					$lines[] = ! empty( $context['retrying'] )
						? sprintf(
							/* translators: %s: list of names */
							__( 'The other updates in the same run (%s) are being applied again now, without it.', 'takumi-autopilot' ),
							implode( ', ', $others )
						)
						: sprintf(
							/* translators: %s: list of names */
							__( 'The other updates in the same run (%s) will be applied in the next run.', 'takumi-autopilot' ),
							implode( ', ', $others )
						);
				}
				$lines[] = '';
				$lines[] = __( 'You do not need to do anything. To install the held version anyway, release it on the settings screen.', 'takumi-autopilot' );
				if ( ! empty( $context['result']['error'] ) ) {
					$lines[] = '';
					$lines[] = __( 'Details from WordPress:', 'takumi-autopilot' );
					$lines[] = $context['result']['error'];
				}
				return array(
					'title' => sprintf(
						/* translators: %s: plugin, theme or "WordPress" */
						__( 'Update of %s rolled back', 'takumi-autopilot' ),
						self::item_name( $item )
					),
					'lines' => $lines,
				);

			case 'rollback_incomplete':
				$lines   = array(
					__( 'An update broke the site, and Takumi Autopilot could not put everything back. Please check the site now.', 'takumi-autopilot' ),
				);
				$lines[] = '';
				$lines[] = __( 'What went wrong:', 'takumi-autopilot' );
				foreach ( (array) $context['errors'] as $error ) {
					$lines[] = '- ' . $error;
				}
				$lines[] = '';
				$lines[] = __( 'Takumi Autopilot will not start another update until this has been looked at.', 'takumi-autopilot' );
				return array(
					'title' => __( 'Urgent: a rollback did not complete', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'expired_rolled_back':
				return array(
					'title' => __( 'An update run was interrupted and undone', 'takumi-autopilot' ),
					'lines' => array(
						__( 'An update run stopped before it finished - usually because the server ended the process. To be safe, the site was put back to how it was before the run started.', 'takumi-autopilot' ),
						__( 'The updates will be tried again in the next run. If this keeps happening, the server may be stopping long requests; running WordPress cron from the server (or WP-CLI) avoids that.', 'takumi-autopilot' ),
					),
				);

			case 'aborted':
				return array(
					'title' => __( 'An update run was stopped and undone', 'takumi-autopilot' ),
					'lines' => array(
						__( 'An update run was stopped before it finished, and the site was put back to how it was before the run started.', 'takumi-autopilot' ),
						isset( $context['message'] ) && '' !== $context['message'] ? $context['message'] : '',
					),
				);

			case 'window_failed':
				return array(
					'title' => __( 'Updates could not run', 'takumi-autopilot' ),
					'lines' => array(
						__( 'An update run failed before anything on the site was changed. The site was not touched.', 'takumi-autopilot' ),
						isset( $context['message'] ) ? $context['message'] : '',
					),
				);

			case 'preflight_failed':
				$lines = array(
					__( 'Takumi Autopilot did not update the site, because on this server it could not guarantee that a failed update can be rolled back:', 'takumi-autopilot' ),
					'',
				);
				foreach ( (array) $context['failed'] as $check => $data ) {
					$lines[] = '- ' . self::check_text( $check, (array) $data );
				}
				$lines[] = '';
				$lines[] = __( 'Until this is fixed, WordPress\'s own automatic updates are left in charge, exactly as if Takumi Autopilot were not installed.', 'takumi-autopilot' );
				return array(
					'title' => __( 'Automatic updates are paused', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'unhealthy_before':
				$lines   = array(
					__( 'Takumi Autopilot did not update the site, because the site already had errors before any update:', 'takumi-autopilot' ),
				);
				$lines   = array_merge( $lines, self::problem_lines( $context['problems'], isset( $context['results'] ) ? $context['results'] : array() ) );
				$lines[] = '';
				$lines[] = __( 'Updating a site that is already failing would make it impossible to tell whether an update made things worse. Updates resume once the pages above work again.', 'takumi-autopilot' );
				return array(
					'title' => __( 'The site has errors; updates are paused', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'blocked_by_incomplete_rollback':
				return array(
					'title' => __( 'Updates are stopped until a failed rollback is looked at', 'takumi-autopilot' ),
					'lines' => array(
						__( 'An earlier rollback did not complete. Takumi Autopilot will not start new updates until the site has been checked and the problem cleared on the settings screen.', 'takumi-autopilot' ),
					),
				);

			case 'item_failed':
				return array(
					'title' => sprintf(
						/* translators: %s: plugin, theme or "WordPress" */
						__( '%s keeps failing to update', 'takumi-autopilot' ),
						$context['name']
					),
					'lines' => array(
						sprintf(
							/* translators: %s: plugin, theme or "WordPress" */
							__( '%s could not be updated several runs in a row. The site was not affected.', 'takumi-autopilot' ),
							$context['name']
						),
						isset( $context['error'] ) ? $context['error'] : '',
					),
				);

			case 'not_running':
				return array(
					'title' => __( 'Automatic updates have not run for a while', 'takumi-autopilot' ),
					'lines' => array(
						sprintf(
							/* translators: %d: number of days */
							_n( 'Takumi Autopilot has not been able to run for %d day.', 'Takumi Autopilot has not been able to run for %d days.', (int) $context['days'], 'takumi-autopilot' ),
							(int) $context['days']
						),
						__( 'Scheduled tasks in WordPress only run when someone visits the site, or when the server runs them. If the site has few visitors, ask your host to run WordPress cron every few minutes.', 'takumi-autopilot' ),
					),
				);

			case 'window_complete':
				$names = array();
				foreach ( (array) $context['updated'] as $u ) {
					$names[] = sprintf( '%s %s → %s', $u['name'], $u['from'] ? $u['from'] : '-', $u['to'] );
				}
				return array(
					'title' => $names ? __( 'Updates applied', 'takumi-autopilot' ) : __( 'Checked for updates', 'takumi-autopilot' ),
					'lines' => $names ? $names : array( __( 'Nothing needed updating.', 'takumi-autopilot' ) ),
				);

			case 'mail_failed':
				return array(
					'title' => __( 'An email could not be sent', 'takumi-autopilot' ),
					'lines' => array( __( 'WordPress could not send a problem report by email. Check that this site can send email.', 'takumi-autopilot' ) ),
				);
		}

		return array(
			'title' => $event,
			'lines' => array(),
		);
	}

	/**
	 * @param array $item Item.
	 */
	private static function item_name( array $item ) {
		if ( 'translation' === $item['type'] ) {
			return __( 'translations', 'takumi-autopilot' );
		}
		return $item['name'];
	}

	/**
	 * @param array $problems Name => reason.
	 * @param array $results  Name => probe result, for the URL.
	 * @return string[]
	 */
	private static function problem_lines( array $problems, array $results ) {
		$lines = array();
		foreach ( $problems as $name => $reason ) {
			$url     = isset( $results[ $name ]['url'] ) ? $results[ $name ]['url'] : '';
			$code    = isset( $results[ $name ]['code'] ) ? (int) $results[ $name ]['code'] : 0;
			$lines[] = sprintf(
				'- %1$s: %2$s%3$s',
				self::page_name( $name ),
				self::reason_text( $reason, $code ),
				$url ? ' (' . $url . ')' : ''
			);
		}
		return $lines;
	}

	public static function page_name( $name ) {
		$names = array(
			'home'  => __( 'Home page', 'takumi-autopilot' ),
			'post'  => __( 'Latest post', 'takumi-autopilot' ),
			'login' => __( 'Login page', 'takumi-autopilot' ),
			'rest'  => __( 'REST API', 'takumi-autopilot' ),
			'admin'  => __( 'Dashboard', 'takumi-autopilot' ),
			'update' => __( 'WordPress\'s own check right after the update', 'takumi-autopilot' ),
		);
		return isset( $names[ $name ] ) ? $names[ $name ] : $name;
	}

	/**
	 * @param string $reason Reason code from TKAutopilot_Health::problem().
	 * @param int    $code   HTTP status.
	 */
	public static function reason_text( $reason, $code ) {
		switch ( $reason ) {
			case 'no_response':
				return __( 'did not respond', 'takumi-autopilot' );
			case 'fatal_error':
				return __( 'PHP fatal error', 'takumi-autopilot' );
			case 'did_not_finish':
				return __( 'the page did not finish loading', 'takumi-autopilot' );
			case 'server_error':
				/* translators: %d: HTTP status code */
				return sprintf( __( 'server error (HTTP %d)', 'takumi-autopilot' ), $code );
			case 'status_changed':
				/* translators: %d: HTTP status code */
				return sprintf( __( 'now answers HTTP %d', 'takumi-autopilot' ), $code );
			case 'database_upgrade_required':
				return __( 'asks for a database update', 'takumi-autopilot' );
			case 'database_not_upgraded':
				return __( 'the database could not be updated for the new version', 'takumi-autopilot' );
		}
		return $reason;
	}

	/**
	 * Explain a failed preflight check, with what to do about it.
	 *
	 * @param string $check Check name.
	 * @param array  $data  Check data.
	 */
	public static function check_text( $check, array $data ) {
		switch ( $check ) {
			case 'multisite':
				return __( 'This is a multisite network, which is not supported yet.', 'takumi-autopilot' );
			case 'file_mods':
				return __( 'DISALLOW_FILE_MODS is set in wp-config.php, so WordPress may not change files at all.', 'takumi-autopilot' );
			case 'updater_disabled':
				return __( 'AUTOMATIC_UPDATER_DISABLED is set in wp-config.php. Takumi Autopilot respects that decision. Remove it to let Takumi Autopilot update the site.', 'takumi-autopilot' );
			case 'filesystem_method':
				return __( 'WordPress cannot write files directly and would ask for FTP details, which an unattended update cannot answer. Ask your host to let PHP write to the WordPress folder.', 'takumi-autopilot' );
			case 'work_dir':
				/* translators: %s: folder path */
				return sprintf( __( 'The working folder %s could not be created or is not writable.', 'takumi-autopilot' ), isset( $data['path'] ) ? $data['path'] : '' );
			case 'guard_loader':
				/* translators: %s: file path */
				return sprintf( __( 'The guard file %s could not be written, so a broken plugin could still be loaded during an update.', 'takumi-autopilot' ), isset( $data['path'] ) ? $data['path'] : '' );
			case 'rename':
				/* translators: %s: folder paths */
				return sprintf( __( 'Files cannot be moved instantly between the working folder and %s (they are probably on different disks), so a rollback would not be instant.', 'takumi-autopilot' ), implode( ', ', isset( $data['paths'] ) ? (array) $data['paths'] : array() ) );
			case 'db':
				if ( ! empty( $data['triggers'] ) ) {
					return __( 'Some of the site\'s database tables have triggers, which a rollback would lose.', 'takumi-autopilot' );
				}
				return __( 'The database user is not allowed to create, rename and drop tables, which a rollback needs.', 'takumi-autopilot' );
			case 'disk':
				return sprintf(
					/* translators: 1: space needed, 2: space free */
					__( 'Not enough disk space for the restore point: %1$s needed, %2$s free.', 'takumi-autopilot' ),
					size_format( isset( $data['need'] ) ? $data['need'] : 0 ),
					size_format( isset( $data['free'] ) ? (int) $data['free'] : 0 )
				);
		}
		return $check;
	}
}
