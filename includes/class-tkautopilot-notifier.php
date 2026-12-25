<?php
/**
 * Emails about problems, and only about problems.
 *
 * The window queues events in an outbox (see TKAutopilot_Window::record()).
 * They are sent from an ordinary request later on, for three reasons: some
 * are queued at must-use time, before wp_mail() exists; an email should not
 * hold up a rollback; and the requests that do the updating run without the
 * site's other plugins. One of those is often the plugin that makes email
 * work at all, by sending it through SMTP. Without it WordPress falls back
 * to the server's own mail program, which may not exist, or whose mail is
 * thrown away as spam - and the one message that mattered is lost.
 *
 * This class is also where event codes become sentences, for the emails and
 * for the activity log on the settings screen.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Notifier {

	const SEND_HOOK = 'tkautopilot_send_mail';

	/** How often an email is tried before it is given up. */
	const MAX_TRIES = 5;

	/** Seconds between two tries. */
	const TRY_EVERY = 3000;

	public static function init() {
		add_action( self::SEND_HOOK, array( __CLASS__, 'flush' ) );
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

		if ( TKAutopilot_Guard::is_isolated() ) {
			// Not from here: the plugin that sends the site's email is not
			// loaded. Ask for a request in which it is. If WP-Cron is
			// switched off, the next tick or admin page sends it.
			if ( ! wp_next_scheduled( self::SEND_HOOK ) ) {
				wp_schedule_single_event( time(), self::SEND_HOOK );
			}
			spawn_cron();
			return;
		}

		// Empty it first. If sending dies half way, losing an email is
		// better than sending the same one on every request from now on.
		TKAutopilot_State::set( TKAutopilot_Window::OUTBOX_KEY, array() );

		$later = array();
		foreach ( $outbox as $entry ) {
			if ( isset( $entry['not_before'] ) && time() < (int) $entry['not_before'] ) {
				$later[] = $entry;
				continue;
			}

			if ( self::send( $entry ) ) {
				TKAutopilot_State::delete( 'mail_failing_since' );
				continue;
			}

			$entry['tries'] = isset( $entry['tries'] ) ? (int) $entry['tries'] + 1 : 1;
			if ( 1 === $entry['tries'] ) {
				TKAutopilot_State::log( TKAutopilot_State::LEVEL_ERROR, 'mail_failed', '', array( 'event' => $entry['event'] ) );
				if ( ! TKAutopilot_State::get( 'mail_failing_since' ) ) {
					TKAutopilot_State::set( 'mail_failing_since', time() );
				}
			}
			if ( $entry['tries'] < self::MAX_TRIES ) {
				$entry['not_before'] = time() + self::TRY_EVERY;
				$later[]             = $entry;
			}
		}

		if ( $later ) {
			// Something may have been queued while these were being sent.
			$new = TKAutopilot_State::get( TKAutopilot_Window::OUTBOX_KEY, array() );
			TKAutopilot_State::set( TKAutopilot_Window::OUTBOX_KEY, array_merge( $later, is_array( $new ) ? $new : array() ) );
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

		return (bool) $sent;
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
				$lines = array_merge( $lines, self::hold_lines( $item, $context ) );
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
				$lines[] = self::is_second_try_pending( $context )
					? __( 'You do not need to do anything.', 'takumi-autopilot' )
					: __( 'You do not need to do anything. To have the held version tried again sooner, release it on the settings screen.', 'takumi-autopilot' );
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
				$name  = isset( $context['item'] ) ? (string) $context['item'] : '';
				$lines = array(
					__( 'An update run stopped before it finished - usually because the server ended the process. To be safe, the site was put back to how it was before the run started.', 'takumi-autopilot' ),
				);
				if ( '' !== $name ) {
					/* translators: %s: plugin, theme or "WordPress" */
					$lines[] = sprintf( __( 'It stopped while %s was being updated.', 'takumi-autopilot' ), $name );
				}
				if ( '' !== $name && ! empty( $context['held'] ) ) {
					$lines[] = sprintf(
						/* translators: 1: plugin, theme or "WordPress", 2: date */
						__( 'This has now happened more than once with %1$s, so that update is on hold until %2$s. The other updates go ahead without it.', 'takumi-autopilot' ),
						$name,
						wp_date( get_option( 'date_format' ), (int) $context['retry_at'] )
					);
				} elseif ( ! empty( $context['soon'] ) ) {
					$lines[] = __( 'The run will be tried again within the hour.', 'takumi-autopilot' );
				} else {
					$lines[] = __( 'The updates will be tried again in the next run. If this keeps happening, the server may be stopping long requests; running WordPress cron from the server (or WP-CLI) avoids that.', 'takumi-autopilot' );
				}
				return array(
					'title' => __( 'An update run was interrupted and undone', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'check_failed':
				$kinds = array(
					'core'    => __( 'WordPress', 'takumi-autopilot' ),
					'plugins' => __( 'plugins', 'takumi-autopilot' ),
					'themes'  => __( 'themes', 'takumi-autopilot' ),
				);
				$what  = array();
				foreach ( (array) ( isset( $context['failed'] ) ? $context['failed'] : array() ) as $kind ) {
					$what[] = isset( $kinds[ $kind ] ) ? $kinds[ $kind ] : $kind;
				}
				$lines = array(
					sprintf(
						/* translators: %s: date and time */
						__( 'Since %s, Takumi Autopilot has not been able to ask WordPress.org whether there are updates. Until it can, nothing is updated - and it will not pretend that everything is up to date.', 'takumi-autopilot' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), isset( $context['since'] ) ? (int) $context['since'] : time() )
					),
				);
				if ( $what ) {
					/* translators: %s: list such as "WordPress, plugins, themes" */
					$lines[] = sprintf( __( 'The check that failed: %s.', 'takumi-autopilot' ), implode( ', ', $what ) );
				}
				if ( ! empty( $context['error'] ) ) {
					$lines[] = __( 'Details from WordPress:', 'takumi-autopilot' );
					$lines[] = $context['error'];
				}
				$lines[] = '';
				$lines[] = __( 'It keeps trying several times a day. If this message comes back, the server is probably not allowed to connect to api.wordpress.org; your host can change that.', 'takumi-autopilot' );
				return array(
					'title' => __( 'Could not check for updates', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'loopback_failed':
				$lines = array(
					sprintf(
						/* translators: %s: site address */
						__( 'Takumi Autopilot did not update the site, because the server could not open the site\'s own address (%s).', 'takumi-autopilot' ),
						isset( $context['url'] ) ? $context['url'] : home_url( '/' )
					),
				);
				if ( ! empty( $context['error'] ) ) {
					$lines[] = __( 'Details from WordPress:', 'takumi-autopilot' );
					$lines[] = $context['error'];
				}
				$lines[] = '';
				$lines[] = __( 'Before and after every update, Takumi Autopilot loads a few pages of the site to see whether it still works. Without that it cannot tell a good update from one that broke the site, so it does not update at all. Visitors may well see the site normally.', 'takumi-autopilot' );
				$lines[] = __( 'This is usually a firewall, a DNS setting or a password on the whole site. Ask your host to let the server make requests to its own address (loopback requests). Tools > Site Health shows the same problem.', 'takumi-autopilot' );
				if ( ! empty( $context['items'] ) ) {
					$lines[] = '';
					/* translators: %s: list of names */
					$lines[] = sprintf( __( 'Waiting to be updated: %s.', 'takumi-autopilot' ), implode( ', ', (array) $context['items'] ) );
				}
				return array(
					'title' => __( 'The site cannot reach itself; updates are paused', 'takumi-autopilot' ),
					'lines' => $lines,
				);

			case 'needs_you':
				$lines = array(
					__( 'These updates are available, but cannot be installed automatically:', 'takumi-autopilot' ),
					'',
				);
				foreach ( (array) ( isset( $context['items'] ) ? $context['items'] : array() ) as $skipped ) {
					$lines[] = '- ' . sprintf(
						/* translators: 1: name, 2: version, 3: reason */
						__( '%1$s %2$s: %3$s.', 'takumi-autopilot' ),
						$skipped['name'],
						$skipped['to'],
						self::skip_text( $skipped['skip'], isset( $skipped['files'] ) ? (array) $skipped['files'] : array() )
					);
				}
				$lines[] = '';
				$lines[] = __( 'Everything else is updated as usual. You will not be told about these again unless something changes.', 'takumi-autopilot' );
				return array(
					'title' => __( 'Some updates need you', 'takumi-autopilot' ),
					'lines' => $lines,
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
					__( 'Takumi Autopilot did not update the site, because a check it makes before every run failed:', 'takumi-autopilot' ),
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
				if ( isset( $context['status'] ) && 'not_applied' === $context['status'] ) {
					return array(
						'title' => sprintf(
							/* translators: %s: plugin, theme or "WordPress" */
							__( '%s was not updated', 'takumi-autopilot' ),
							$context['name']
						),
						'lines' => array(
							sprintf(
								/* translators: %s: plugin, theme or "WordPress" */
								__( 'WordPress refused to install the update for %s. Nothing on the site was changed.', 'takumi-autopilot' ),
								$context['name']
							),
							self::decline_text( isset( $context['reason'] ) ? $context['reason'] : '' ),
						),
					);
				}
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
						__( 'Takumi Autopilot is started by WordPress\'s scheduled tasks and, if those do not run, by the next visit to the site. Neither has happened: either nobody visited the site in that time, or the server cannot make requests to its own address.', 'takumi-autopilot' ),
						__( 'To make it independent of visits, ask your host to call wp-cron.php every few minutes with a real cron job, or to run "wp takumi-autopilot run" once a day.', 'takumi-autopilot' ),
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
	 * What happens next to an update that was rolled back.
	 *
	 * @param array $item    The update.
	 * @param array $context Event context.
	 * @return string[]
	 */
	private static function hold_lines( array $item, array $context ) {
		$name = self::item_name( $item );

		if ( ! isset( $context['retry_at'] ) ) {
			// Recorded by a version that kept no schedule for held updates.
			return array(
				sprintf(
					/* translators: 1: plugin, theme or "WordPress", 2: version */
					__( '%1$s %2$s is now on hold. When a newer version comes out, it will be tried automatically.', 'takumi-autopilot' ),
					$name,
					$item['to']
				),
			);
		}

		// The first failure in company: it may have been the company.
		if ( self::is_second_try_pending( $context ) ) {
			if ( ! empty( $context['retrying'] ) ) {
				/* translators: 1: plugin, theme or "WordPress", 2: version */
				$text = __( '%1$s %2$s has been set aside. Once the other updates are in, it gets a second try on its own, to rule out a coincidence.', 'takumi-autopilot' );
			} else {
				/* translators: 1: plugin, theme or "WordPress", 2: version */
				$text = __( '%1$s %2$s has been set aside. In the next run it gets a second try on its own, to rule out a coincidence.', 'takumi-autopilot' );
			}
			return array( sprintf( $text, $name, $item['to'] ) );
		}

		$lines   = array();
		$attempt = isset( $context['attempt'] ) ? (int) $context['attempt'] : 1;
		if ( $attempt > 1 ) {
			/* translators: %d: number of tries, 2 or more */
			$lines[] = sprintf( __( 'This version has now been tried %d times, and each time it had to be undone.', 'takumi-autopilot' ), $attempt );
		}
		$lines[] = sprintf(
			/* translators: 1: plugin, theme or "WordPress", 2: version, 3: date */
			__( '%1$s %2$s is on hold until %3$s, when it will be tried again - whatever stood in its way may have changed by then. If a newer version comes out first, that one is installed instead.', 'takumi-autopilot' ),
			$name,
			$item['to'],
			wp_date( get_option( 'date_format' ), (int) $context['retry_at'] )
		);
		return $lines;
	}

	/**
	 * Whether the rolled-back update is about to get its second try, as
	 * opposed to being on hold until a date. Mirrors the rule in
	 * TKAutopilot_Window::hold().
	 *
	 * @param array $context Event context.
	 */
	private static function is_second_try_pending( array $context ) {
		$attempt = isset( $context['attempt'] ) ? (int) $context['attempt'] : 1;
		return isset( $context['retry_at'] ) && $attempt <= 1 && ( ! empty( $context['reverted'] ) || ! empty( $context['untried'] ) );
	}

	/**
	 * Why an update cannot be installed without a person.
	 *
	 * @param string $skip One of the TKAutopilot_Pending::SKIP_* reasons.
	 */
	public static function skip_text( $skip, array $files = array() ) {
		switch ( $skip ) {
			case TKAutopilot_Pending::SKIP_PERMISSIONS:
				$count = isset( $files['count'] ) ? (int) $files['count'] : 0;
				return sprintf(
					/* translators: 1: number of files and folders, 2: path of one of them */
					_n( 'the web server is not allowed to read or replace %1$d of its files or folders (%2$s) - correct the owner or the permissions on the server', 'the web server is not allowed to read or replace %1$d of its files and folders (for example %2$s) - correct the owner or the permissions on the server', $count, 'takumi-autopilot' ),
					$count,
					isset( $files['example'] ) ? $files['example'] : ''
				);
			case TKAutopilot_Pending::SKIP_VCS:
				return __( 'it is under version control (Git or similar), so updating it would overwrite your working copy', 'takumi-autopilot' );
			case TKAutopilot_Pending::SKIP_REQUIREMENTS:
				return __( 'the new version needs a newer WordPress, PHP or database than this site has', 'takumi-autopilot' );
			case TKAutopilot_Pending::SKIP_NO_PACKAGE:
				return __( 'its update server offers no download for this site - usually a licence that has expired or has not been entered', 'takumi-autopilot' );
			case TKAutopilot_Pending::SKIP_READ_ONLY:
				return __( 'WordPress may not write to the folder it is in without FTP details - ask your host to let PHP write there', 'takumi-autopilot' );
		}
		return $skip;
	}

	/**
	 * Why WordPress's updater turned an update down.
	 *
	 * @param string $reason Reason code from TKAutopilot_Window::why_declined().
	 */
	public static function decline_text( $reason ) {
		switch ( $reason ) {
			case 'updater_disabled':
				return __( 'Automatic updates are switched off on this site, in wp-config.php or by another plugin.', 'takumi-autopilot' );
			case 'filesystem':
				return __( 'WordPress cannot write to the folder this update goes into without FTP details. Ask your host to let PHP write to the WordPress folders.', 'takumi-autopilot' );
			case 'vcs':
				return __( 'The folder is under version control (Git or similar), and WordPress does not overwrite a working copy.', 'takumi-autopilot' );
			case 'filter':
				return __( 'Another plugin, or the host, forbids automatic updates for it.', 'takumi-autopilot' );
			case 'requirements':
				return __( 'The new version needs a newer PHP or database than this server has.', 'takumi-autopilot' );
			case 'locked':
				return __( 'Another update was running at the same moment. It will be tried again in the next run.', 'takumi-autopilot' );
		}
		return __( 'WordPress gave no reason. It will be tried again in the next run.', 'takumi-autopilot' );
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
			case 'interrupted':
				return __( 'the update did not finish, more than once', 'takumi-autopilot' );
			case 'exception':
				return __( 'the update stopped with a PHP error', 'takumi-autopilot' );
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
				if ( isset( $data['by'] ) && 'filter' === $data['by'] ) {
					return __( 'A plugin or the host has switched off file changes on this site (the file_mod_allowed filter), so WordPress may not update anything.', 'takumi-autopilot' );
				}
				return __( 'DISALLOW_FILE_MODS is set in wp-config.php, so WordPress may not change files at all.', 'takumi-autopilot' );
			case 'updater_disabled':
				if ( isset( $data['by'] ) && 'filter' === $data['by'] ) {
					return __( 'A plugin or the host has switched off automatic updates on this site (the automatic_updater_disabled filter). Takumi Autopilot respects that decision. Look for a plugin or a must-use plugin that disables updates.', 'takumi-autopilot' );
				}
				return __( 'AUTOMATIC_UPDATER_DISABLED is set in wp-config.php. Takumi Autopilot respects that decision. Remove it to let Takumi Autopilot update the site.', 'takumi-autopilot' );
			case 'version_control':
				if ( empty( $data['path'] ) ) {
					return __( 'A plugin or the host says that this site is under version control (the automatic_updates_is_vcs_checkout filter), and WordPress does not update a working copy on its own.', 'takumi-autopilot' );
				}
				/* translators: 1: path of the .git folder, 2: name of a filter hook */
				return sprintf( __( 'The site is under version control (%1$s), and WordPress does not update a working copy on its own. If that folder is a leftover, remove it. To have the site updated all the same, return false from the %2$s filter.', 'takumi-autopilot' ), $data['path'], 'automatic_updates_is_vcs_checkout' );
			case 'filesystem_method':
				if ( ! empty( $data['paths'] ) ) {
					/* translators: %s: folder paths */
					return sprintf( __( 'WordPress cannot write to %s directly and would ask for FTP details, which an unattended update cannot answer. Ask your host to let PHP write to the WordPress folders.', 'takumi-autopilot' ), implode( ', ', (array) $data['paths'] ) );
				}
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
