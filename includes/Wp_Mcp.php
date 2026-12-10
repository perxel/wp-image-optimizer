<?php

namespace Perxel_Image_Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Perxel WP MCP tools (a module, Perxel WP MCP plan 005 / plan 011): an AI
 * assistant connected to the site can read the WebP state of the media
 * library, convert chosen images, run and watch a background bulk run and
 * shrink oversized images - through this plugin's own classes, so it does
 * exactly what the Media screen and the Optimization page do, with the same
 * capability checks.
 *
 * Loaded only when Perxel WP MCP is active (`PXWM_API_VERSION`, see
 * `Plugin::boot()`). Uses only Perxel WP MCP's public module API: the
 * `pxwm_register_tools` action, the registry it passes and
 * `\Perxel_Wp_Mcp\Api`. Settings, serving, the `.htaccess` block and "Remove
 * all WebP" stay in wp-admin.
 */
class Wp_Mcp {

	/** The module name shown by Perxel WP MCP. */
	const MODULE = 'perxel-image-optimizer';

	/** Perxel WP MCP's built-in media group. */
	const GROUP = 'media';

	/** Attachment IDs optimization_status reports on at most. */
	const MAX_STATUS_IDS = 50;

	/** Images optimize_media converts per call at most. */
	const MAX_CONVERT = 10;

	/** Seconds optimize_media works before it answers with the rest in `not_done`. */
	const BUDGET = 25.0;

	/** Images resize_media handles per call at most. */
	const MAX_RESIZE = 20;

	/**
	 * Hook into Perxel WP MCP.
	 */
	public static function boot() {
		add_action( 'pxwm_register_tools', array( __CLASS__, 'register' ) );
	}

	/**
	 * Add the tools.
	 *
	 * @param object $registry Perxel WP MCP's tool registry.
	 */
	public static function register( $registry ) {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'api_version' ) || $registry->api_version() < 1 ) {
			return;
		}

		$ids = static function ( $max ) {
			return array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => $max,
				'uniqueItems' => true,
				'description' => sprintf( 'Attachment (media) IDs, 1 to %d. find_media gives them.', $max ),
			);
		};

		$registry->add(
			'optimization_status',
			array(
				'label'        => 'WebP status of the media library',
				'description'  => 'Perxel Image Optimizer: how much of the media library is converted to WebP (attachments, converted, coverage %, bytes saved), whether the plugin is on and can convert on this server, and for administrators the settings in effect, the background bulk run and the failure counts. Give `ids` (up to 50 attachment IDs) for each image\'s own status (done, partial, failed, skipped, never converted; sizes converted). `refresh: true` (administrators) recounts the library first; otherwise the figures come from the plugin\'s cached count (`scanned_at`, `stale`).',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'ids'     => $ids( self::MAX_STATUS_IDS ),
						'refresh' => array(
							'type'        => 'boolean',
							'description' => 'Recount the library before answering (administrators only; a few quick database counts).',
						),
					),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'optimization_status' ),
				'cap'          => 'upload_files',
				'group'        => self::GROUP,
				'default'      => true,
				'readonly'     => true,
				'idempotent'   => true,
				'module'       => self::MODULE,
			)
		);

		$registry->add(
			'optimize_media',
			array(
				'label'        => 'Convert images to WebP now',
				'description'  => 'Perxel Image Optimizer: convert 1 to 10 images (attachment IDs) to WebP now, every size the plugin\'s settings cover, exactly like the "Convert" button in the Media library. Images already converted are kept unless `force: true` (reconvert). Each image answers done, partial, failed or skipped (with why: not JPEG/PNG, PNG conversion off, too large for this server, no gain). Stops after about 25 seconds; IDs not reached come back in `not_done`: call again with those. You need to be able to edit every image. For the whole library, an administrator starts a background run (start_bulk_optimize).',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'ids'   => $ids( self::MAX_CONVERT ),
						'force' => array(
							'type'        => 'boolean',
							'description' => 'Reconvert even when the WebP copies look current. Default false.',
						),
					),
					'required'             => array( 'ids' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'optimize_media' ),
				'cap'          => 'upload_files',
				'permission'   => array( __CLASS__, 'can_convert_all' ),
				'group'        => self::GROUP,
				'default'      => true,
				'idempotent'   => true,
				'module'       => self::MODULE,
			)
		);

		$registry->add(
			'get_bulk_progress',
			array(
				'label'        => 'Progress of the bulk WebP conversion',
				'description'  => 'Perxel Image Optimizer: the background bulk WebP run - phase (idle, running, paused, complete), percent, images processed of total, converted, failed, too large for this server, bytes saved, images per second, seconds left, whether it has stalled, why it is paused and why it finished. Poll it every few seconds while a run is going.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'get_bulk_progress' ),
				'cap'          => 'manage_options',
				'group'        => self::GROUP,
				'default'      => true,
				'readonly'     => true,
				'idempotent'   => true,
				'module'       => self::MODULE,
			)
		);

		$registry->add(
			'start_bulk_optimize',
			array(
				'label'        => 'Start a bulk WebP conversion',
				'description'  => 'Perxel Image Optimizer: start the background bulk WebP conversion of the media library (the "Start conversion" button of Media > Optimization), run by the site\'s scheduler, so it goes on after this call. `scope` "all" (default) or "months" with `months` (YYYY-MM keys of upload months; a refusal lists them). Images already converted are skipped. Answers how many images it will walk and the plugin\'s estimate; follow it with get_bulk_progress, stop it with control_bulk_optimize. Refused while a run is active or a shrink pass is running. Adds .webp files beside the images; changes no image.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'scope'  => array(
							'type'        => 'string',
							'enum'        => array( 'all', 'months' ),
							'description' => 'all (default): the whole library; months: only the upload months in `months`.',
						),
						'months' => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'string',
								'pattern' => '^[0-9]{4}-[0-9]{2}$',
							),
							'minItems'    => 1,
							'maxItems'    => 600,
							'uniqueItems' => true,
							'description' => 'Upload months, "YYYY-MM" (with scope "months").',
						),
					),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'start_bulk_optimize' ),
				'cap'          => 'manage_options',
				'group'        => self::GROUP,
				'default'      => false,
				'module'       => self::MODULE,
			)
		);

		$registry->add(
			'control_bulk_optimize',
			array(
				'label'        => 'Pause, resume or cancel the bulk WebP conversion',
				'description'  => 'Perxel Image Optimizer: `action` "pause" (stop after the current batch, keep the place), "resume" (go on from there in the background) or "cancel" (stop for good; images already converted keep their WebP copies, and the report email goes out if the plugin\'s settings ask for one). The same as the Pause / Resume / Cancel buttons of Media > Optimization. Refused when no run is active.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'action' => array(
							'type' => 'string',
							'enum' => array( 'pause', 'resume', 'cancel' ),
						),
					),
					'required'             => array( 'action' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'control_bulk_optimize' ),
				'cap'          => 'manage_options',
				'group'        => self::GROUP,
				'default'      => false,
				'module'       => self::MODULE,
			)
		);

		$registry->add(
			'resize_media',
			array(
				'label'        => 'Shrink oversized images',
				'description'  => 'Perxel Image Optimizer: for 1 to 20 images, delete the original WordPress keeps beside a "-scaled" copy and resize a full-size file still larger than the plugin\'s size limit, in place (same file name, so links keep working; the WebP copy is made again shortly after). DELETES FILES. `dry_run` is true by default: nothing changes and the answer says per image what would be freed; give `dry_run: false` to really do it. Refused while a bulk conversion or a shrink pass is running. The whole-library pass stays a button in Media > Optimization > Settings.',
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'ids'     => $ids( self::MAX_RESIZE ),
						'dry_run' => array(
							'type'        => 'boolean',
							'description' => 'Default true: only report. false: delete and resize.',
						),
					),
					'required'             => array( 'ids' ),
					'additionalProperties' => false,
				),
				'callback'     => array( __CLASS__, 'resize_media' ),
				'cap'          => 'manage_options',
				'permission'   => array( __CLASS__, 'can_resize_all' ),
				'group'        => self::GROUP,
				'default'      => false,
				'destructive'  => true,
				'idempotent'   => true,
				'module'       => self::MODULE,
			)
		);
	}

	/* ----- Read tools ----- */

	/**
	 * The optimization_status tool.
	 *
	 * @param array $input `{ids?, refresh?}`.
	 * @return array
	 */
	public static function optimization_status( $input ) {
		$admin = current_user_can( 'manage_options' );
		$notes = array();

		if ( ! empty( $input['refresh'] ) ) {
			if ( $admin ) {
				Scan::run();
			} else {
				$notes[] = 'refresh was ignored: recounting the library needs the manage_options capability (administrators).';
			}
		}

		$disabled = (bool) Settings::get( 'disabled' );
		$can      = Environment::can_convert();
		$why_not  = '';
		if ( $disabled ) {
			$why_not = 'Perxel Image Optimizer is switched off on this site (its `disabled` setting): it converts and resizes nothing, and its admin screens are hidden.';
		} elseif ( ! $can ) {
			$why_not = 'This server cannot encode WebP: its image library (GD or Imagick) has no WebP support. Ask the hosting provider to enable it.';
		}

		$stats = Scan::stats();
		$out   = array(
			'plugin'  => array(
				'active'      => ! $disabled,
				'disabled'    => $disabled,
				'can_convert' => ! $disabled && $can,
				'why_not'     => $why_not,
				'version'     => defined( 'PERXEL_IMAGE_OPTIMIZER_VERSION' ) ? PERXEL_IMAGE_OPTIMIZER_VERSION : '',
			),
			'library' => array(
				'counted'      => $stats['scanned'],
				'scanned_at'   => $stats['scanned_at'] ? gmdate( 'c', $stats['scanned_at'] ) : '',
				'stale'        => $stats['stale'] || ( $stats['scanned'] && Scan::is_stale() ),
				'attachments'  => $stats['attachments'],
				'converted'    => $stats['converted'],
				'settled'      => $stats['settled'],
				'coverage_pct' => $stats['coverage_pct'],
				'saved_bytes'  => $stats['saved_bytes'],
				'saved'        => size_format( $stats['saved_bytes'], 1 ),
				'webp_bytes'   => $stats['webp_bytes'],
				'source_bytes' => $stats['src_bytes'],
				'saved_pct'    => $stats['saved_pct'],
			),
		);
		if ( ! $stats['scanned'] ) {
			$notes[] = $admin
				? 'The library has not been counted yet: ask again with refresh: true.'
				: 'The library has not been counted yet: an administrator can count it (refresh: true, or open Media > Optimization).';
		} elseif ( $out['library']['stale'] ) {
			$notes[] = $admin
				? 'The library figures are out of date (images changed since the last count): ask again with refresh: true for exact ones.'
				: 'The library figures are out of date (images changed since the last count).';
		}

		if ( $admin ) {
			$settings        = Settings::all();
			$out['settings'] = array(
				'jpeg_quality'      => (int) $settings['jpeg_quality'],
				'png_quality'       => (int) $settings['png_quality'],
				'convert_png'       => (bool) $settings['convert_png'],
				'sizes'             => array_values( array_map( 'strval', (array) $settings['sizes'] ) ),
				'convert_on_upload' => (bool) $settings['convert_on_upload'],
				'serve'             => (bool) $settings['serve'],
				'max_size'          => (int) $settings['max_size'],
				'delete_originals'  => (bool) $settings['delete_originals'],
				'skip_converted'    => (bool) $settings['skip_converted'],
			);
			$progress        = Runner::progress();
			$out['bulk']     = array(
				'phase'    => $progress['phase'],
				'active'   => Runner::is_active(),
				'stalled'  => (bool) $progress['stalled'],
				'percent'  => (int) $progress['percent'],
				'progress' => sprintf( '%d of %d', $progress['processed'], $progress['total'] ),
			);
			$out['shrink']   = array( 'running' => self::shrink_running() );
			$out['failures'] = Failures::counts();
		} else {
			$notes[] = 'Settings, the bulk run and the failure counts are shown to administrators only (manage_options).';
		}

		if ( ! empty( $input['ids'] ) ) {
			$out['images'] = array();
			foreach ( array_slice( array_map( 'intval', (array) $input['ids'] ), 0, self::MAX_STATUS_IDS ) as $id ) {
				$out['images'][] = self::image_status( $id );
			}
		}

		$out['notes'] = $notes;
		return $out;
	}

	/**
	 * The get_bulk_progress tool.
	 *
	 * @return array
	 */
	public static function get_bulk_progress() {
		$p = Runner::progress();

		return array(
			'phase'          => (string) $p['phase'],
			'active'         => Runner::is_active(),
			'percent'        => (int) $p['percent'],
			'processed'      => (int) $p['processed'],
			'total'          => (int) $p['total'],
			'remaining'      => (int) $p['remaining'],
			'converted'      => (int) $p['converted'],
			'failed'         => (int) $p['failed'],
			'too_large'      => (int) $p['too_large'],
			'saved_bytes'    => (int) $p['saved_bytes'],
			'saved'          => size_format( (int) $p['saved_bytes'], 1 ),
			'rate_per_sec'   => (float) $p['rate'],
			'eta_seconds'    => (int) $p['eta_seconds'],
			'stalled'        => (bool) $p['stalled'],
			'driver'         => (string) $p['driver'],
			'month'          => (string) $p['month'],
			'pause_reason'   => (string) $p['pause_reason'],
			'finish_reason'  => (string) $p['finish_reason'],
			'started_at'     => $p['started_at'] ? gmdate( 'c', (int) $p['started_at'] ) : '',
			'finished_at'    => $p['finished_at'] ? gmdate( 'c', (int) $p['finished_at'] ) : '',
			'shrink_running' => self::shrink_running(),
		);
	}

	/* ----- Writes ----- */

	/**
	 * The optimize_media tool.
	 *
	 * @param array $input `{ids, force?}`.
	 * @return array|\WP_Error
	 */
	public static function optimize_media( $input ) {
		$ids = self::ids( $input['ids'] ?? array(), self::MAX_CONVERT );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		foreach ( $ids as $id ) {
			if ( ! wp_attachment_is_image( $id ) ) {
				return self::error( 'pxio_not_image', sprintf( 'Media item %1$d ("%2$s") is not an image, so it has no WebP copy. Nothing was converted: call again without it.', $id, self::name( $id ) ) );
			}
		}
		$refused = self::refuse_conversion();
		if ( $refused ) {
			return $refused;
		}

		self::raise_limits();
		$force   = ! empty( $input['force'] );
		$started = microtime( true );
		$images  = array();
		$changes = array();
		$left    = array();

		foreach ( $ids as $i => $id ) {
			if ( $i > 0 && ( microtime( true ) - $started ) > self::BUDGET ) {
				$left = array_slice( $ids, $i );
				break;
			}

			$result = Converter::convert_attachment( $id, $force );

			// The same bookkeeping as the Media library's button (Ajax::convert_one()).
			if ( 'failed' === ( $result['status'] ?? '' ) ) {
				Failures::record( $id, ( ! empty( $result['error'] ) ? $result['error'] : 'conversion failed' ), 'failed' );
			} else {
				Failures::clear_one( $id );
			}
			Scan::mark_stale();

			$saved = max( 0, (int) $result['src_bytes'] - (int) $result['webp_bytes'] );
			$new   = (int) $result['converted'];

			$images[] = array(
				'id'          => $id,
				'title'       => get_the_title( $id ),
				'file'        => self::file( $id ),
				'status'      => (string) $result['status'],
				'converted'   => $new,
				'kept'        => self::count_kept( $result['sizes'] ),
				'failed'      => (int) ( $result['failed_count'] ?? 0 ),
				'too_large'   => (int) ( $result['too_large_count'] ?? 0 ),
				'no_gain'     => self::count_no_gain( $result['sizes'] ),
				'saved_bytes' => $saved,
				'error'       => (string) $result['error'],
				'note'        => self::convert_note( $result ),
			);
			if ( $new > 0 ) {
				$changes[] = sprintf(
					'Converted "%1$s" (post %2$d): %3$s to WebP, saved %4$s',
					self::name( $id ),
					$id,
					1 === $new ? '1 size' : $new . ' sizes',
					size_format( $saved, 1 )
				);
			}
		}

		$out = array(
			'images'   => $images,
			'not_done' => $left,
			'changes'  => $changes,
		);
		if ( $left ) {
			$out['note'] = sprintf( 'Stopped after about %d seconds: call optimize_media again with not_done.', (int) self::BUDGET );
		}
		if ( 1 === count( $ids ) ) {
			$out['post_id'] = $ids[0];
		}
		return $out;
	}

	/**
	 * The start_bulk_optimize tool.
	 *
	 * @param array $input `{scope?, months?}`.
	 * @return array|\WP_Error
	 */
	public static function start_bulk_optimize( $input ) {
		$refused = self::refuse_conversion();
		if ( ! $refused ) {
			$refused = self::refuse_busy( 'start a bulk conversion' );
		}
		if ( $refused ) {
			return $refused;
		}

		$scope  = ( $input['scope'] ?? 'all' ) === 'months' ? 'months' : 'all';
		$known  = wp_list_pluck( Sections::months(), 'ym' );
		$months = array_values( array_unique( array_map( 'strval', (array) ( $input['months'] ?? array() ) ) ) );
		if ( 'months' === $scope ) {
			if ( ! $months ) {
				return self::error( 'pxio_invalid', 'scope "months" needs `months`: upload months as "YYYY-MM". ' . self::months_hint( $known ) );
			}
			$unknown = array_diff( $months, $known );
			if ( $unknown ) {
				return self::error( 'pxio_invalid', sprintf( 'No JPEG or PNG images were uploaded in %s. ', implode( ', ', $unknown ) ) . self::months_hint( $known ) );
			}
		} elseif ( $months ) {
			return self::error( 'pxio_invalid', '`months` goes with scope "months"; scope "all" takes the whole library. Give one or the other.' );
		}
		if ( ! $known ) {
			return array(
				'started' => false,
				'note'    => 'The media library has no JPEG or PNG images: nothing to convert.',
				'changes' => array(),
			);
		}

		// The prepare screen recounts a stale library before a run; so does this.
		if ( Scan::is_stale() ) {
			Scan::run();
		}

		$chosen  = 'months' === $scope ? $months : $known;
		$pending = Sections::pending_count( $chosen, (bool) Settings::get( 'skip_converted' ) );
		if ( $pending < 1 ) {
			return array(
				'started' => false,
				'note'    => 'No pending images in that scope: every image there is already converted under the current settings.',
				'changes' => array(),
			);
		}

		$state = Runner::start(
			array(
				'scope'  => $scope,
				'months' => $months,
				'driver' => 'background',
			)
		);
		if ( ! $state ) {
			return array(
				'started' => false,
				'note'    => 'No images in that scope.',
				'changes' => array(),
			);
		}

		$estimate = Estimator::project( 'months' === $scope ? $state['months'] : null );
		$where    = 'months' === $scope ? 'uploaded in ' . implode( ', ', $state['months'] ) : 'in the whole library';

		return array(
			'started'          => true,
			'phase'            => (string) $state['phase'],
			'driver'           => (string) $state['driver'],
			'scope'            => $scope,
			'months'           => array_values( $state['months'] ),
			'total_candidates' => (int) $state['total_candidates'],
			'estimate'         => array(
				'images_in_scope' => (int) $estimate['images'],
				'eta_seconds'     => (int) $estimate['eta_seconds'],
				'saved_bytes_max' => (int) $estimate['saved_bytes'],
				'saved_max'       => size_format( (int) $estimate['saved_bytes'], 1 ),
			),
			'note'             => 'Runs in the background (the site\'s scheduler). Follow it with get_bulk_progress.',
			'changes'          => array(
				sprintf( 'Started the bulk WebP conversion of %1$d images %2$s (background)', (int) $state['total_candidates'], $where ),
			),
		);
	}

	/**
	 * The control_bulk_optimize tool.
	 *
	 * @param array $input `{action}`.
	 * @return array|\WP_Error
	 */
	public static function control_bulk_optimize( $input ) {
		$action = (string) ( $input['action'] ?? '' );
		if ( ! Runner::is_active() ) {
			return self::error( 'pxio_no_run', 'No bulk conversion is running or paused, so there is nothing to ' . $action . '. start_bulk_optimize starts one.', 409 );
		}

		$before = Runner::progress();
		$done   = sprintf( '%d of %d images', $before['processed'], $before['total'] );

		switch ( $action ) {
			case 'pause':
				if ( 'paused' === $before['phase'] ) {
					return self::error( 'pxio_paused', 'The bulk conversion is already paused (' . $done . '). Use "resume" or "cancel".', 409 );
				}
				Runner::pause();
				$line = 'Paused the bulk WebP conversion (' . $done . ' done)';
				break;
			case 'resume':
				if ( 'running' === $before['phase'] && ! $before['stalled'] ) {
					return self::error( 'pxio_running', 'The bulk conversion is already running (' . $done . '). get_bulk_progress follows it.', 409 );
				}
				$refused = self::refuse_conversion();
				if ( $refused ) {
					return $refused;
				}
				Runner::resume( 'background' );
				$line = 'Resumed the bulk WebP conversion in the background (' . $done . ' done)';
				break;
			case 'cancel':
				Runner::cancel();
				$line = 'Cancelled the bulk WebP conversion (' . $done . ' done; converted images keep their WebP copies)';
				break;
			default:
				return self::error( 'pxio_invalid', '`action` is "pause", "resume" or "cancel".' );
		}

		$out            = self::get_bulk_progress();
		$out['changes'] = array( $line );
		return $out;
	}

	/**
	 * The resize_media tool.
	 *
	 * @param array $input `{ids, dry_run?}`.
	 * @return array|\WP_Error
	 */
	public static function resize_media( $input ) {
		$ids = self::ids( $input['ids'] ?? array(), self::MAX_RESIZE );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( Settings::get( 'disabled' ) ) {
			return self::refuse_conversion();
		}
		$refused = self::refuse_busy( 'shrink images' );
		if ( $refused ) {
			return $refused;
		}

		$dry_run = ! array_key_exists( 'dry_run', $input ) || false !== $input['dry_run'];
		$max     = (int) Settings::get( 'max_size' );
		$images  = array();
		$changes = array();
		$freed   = 0;
		$resized = false;

		self::raise_limits();
		foreach ( $ids as $id ) {
			$row = array(
				'id'    => $id,
				'title' => get_the_title( $id ),
				'file'  => self::file( $id ),
			);
			if ( ! in_array( get_post_mime_type( $id ), Resizer::MIMES, true ) ) {
				$images[] = $row + array(
					'done' => false,
					'note' => 'Skipped: only JPEG and PNG images are shrunk.',
				);
				continue;
			}
			if ( get_transient( 'perxel_image_optimizer_lock_' . $id ) ) {
				$images[] = $row + array(
					'done' => false,
					'note' => 'Skipped: the image is being converted to WebP right now. Try again in a minute.',
				);
				continue;
			}

			$r      = Resizer::shrink( $id, null, $dry_run );
			$freed += (int) $r['freed'];
			$what   = array();
			if ( $r['original'] > 0 ) {
				$what[] = sprintf( 'original %s %s', size_format( (int) $r['original'], 1 ), $dry_run ? 'would be deleted' : 'deleted' );
			}
			if ( $r['resized'] ) {
				$what[]  = sprintf( '%1$s px %2$s %3$s px', $r['from'], $dry_run ? 'would be resized to' : '->', $r['to'] );
				$resized = $resized || ! $dry_run;
			}
			if ( '' !== $r['error'] ) {
				$what[] = 'resize failed: ' . $r['error'];
			}

			$images[] = $row + array(
				'done'           => ! $dry_run && (bool) $r['changed'],
				'original_bytes' => (int) $r['original'],
				'resized'        => (bool) $r['resized'],
				'from'           => (string) $r['from'],
				'to'             => (string) $r['to'],
				'freed_bytes'    => (int) $r['freed'],
				'error'          => (string) $r['error'],
				'note'           => $what ? ucfirst( implode( ', ', $what ) ) . '.' : sprintf( 'Nothing to do: no kept original, and within %d px.', $max ),
			);
			if ( ! $dry_run && $what && ( $r['changed'] || '' !== $r['error'] ) ) {
				$changes[] = sprintf( 'Shrank "%1$s" (post %2$d): %3$s', self::name( $id ), $id, implode( ', ', $what ) );
			}
		}

		if ( ! $dry_run ) {
			// As the library pass does (Resizer::step()).
			Scan::mark_stale();
			if ( $resized ) {
				Catchup::schedule();
			}
		}

		$out = array(
			'dry_run'     => $dry_run,
			'note'        => $dry_run
				? 'Nothing was changed. This is what would happen: ' . sprintf( '%s would be freed. Call again with dry_run: false to do it.', size_format( $freed, 1 ) )
				: sprintf( 'Done: %s freed. Resized images get their WebP copy again shortly (in the background).', size_format( $freed, 1 ) ),
			'freed_bytes' => $freed,
			'max_size'    => $max,
			'images'      => $images,
			'changes'     => $changes,
		);
		if ( 1 === count( $ids ) ) {
			$out['post_id'] = $ids[0];
		}
		return $out;
	}

	/* ----- Permissions ----- */

	/**
	 * The optimize_media object check: at most 10 IDs, `edit_post` on every one.
	 *
	 * @param array $input Tool input.
	 * @return true|\WP_Error
	 */
	public static function can_convert_all( $input ) {
		return self::can_edit_all( $input, self::MAX_CONVERT );
	}

	/**
	 * The resize_media object check: at most 20 IDs, `edit_post` on every one.
	 *
	 * @param array $input Tool input.
	 * @return true|\WP_Error
	 */
	public static function can_resize_all( $input ) {
		return self::can_edit_all( $input, self::MAX_RESIZE );
	}

	/**
	 * `edit_post` on every attachment, all checked before any work (the count
	 * first: not every caller checks the input schema before the permission).
	 *
	 * @param array $input Tool input.
	 * @param int   $max   IDs allowed per call.
	 * @return true|\WP_Error The first refusal.
	 */
	private static function can_edit_all( $input, $max ) {
		$ids = array_values( (array) ( $input['ids'] ?? array() ) );
		if ( count( $ids ) > $max ) {
			return self::error( 'pxio_invalid', sprintf( 'At most %1$d images per call (%2$d given): split them into several calls. Nothing was done.', $max, count( $ids ) ) );
		}
		foreach ( $ids as $id ) {
			$ok = \Perxel_Wp_Mcp\Api::can_edit( (int) $id );
			if ( true !== $ok ) {
				return $ok;
			}
		}
		return true;
	}

	/* ----- Helpers ----- */

	/**
	 * One attachment's conversion status, no server paths.
	 *
	 * @param int $id Attachment ID.
	 * @return array
	 */
	private static function image_status( $id ) {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return array(
				'id'     => $id,
				'status' => 'not_found',
				'note'   => sprintf( 'No media item with ID %d.', $id ),
			);
		}

		$meta  = Converter::get_meta( $id );
		$sizes = $meta ? (array) ( $meta['sizes'] ?? array() ) : array();
		$done  = 0;
		$fail  = 0;
		foreach ( $sizes as $row ) {
			if ( ! empty( $row['ok'] ) ) {
				++$done;
			} else {
				++$fail;
			}
		}
		$image = wp_attachment_is_image( $id );

		return array(
			'id'           => $id,
			'title'        => get_the_title( $id ),
			'file'         => self::file( $id ),
			'mime'         => (string) get_post_mime_type( $id ),
			'status'       => $meta ? (string) ( $meta['status'] ?? '' ) : ( $image ? 'not_converted' : 'not_an_image' ),
			'needs_work'   => $image ? Converter::needs_work( $id ) : false,
			'sizes_done'   => $done,
			'sizes_failed' => $fail,
			'saved_bytes'  => (int) get_post_meta( $id, Converter::META_SAVED, true ),
			'error'        => $meta ? (string) ( $meta['error'] ?? '' ) : '',
			'converted_at' => $meta && ! empty( $meta['ts'] ) ? gmdate( 'c', (int) $meta['ts'] ) : '',
		);
	}

	/**
	 * The attachment's file, relative to the uploads folder (never a server path).
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function file( $id ) {
		return (string) get_post_meta( $id, '_wp_attached_file', true );
	}

	/**
	 * Validated attachment IDs: every one a media item.
	 *
	 * @param mixed $raw IDs from the input.
	 * @param int   $max At most.
	 * @return int[]|\WP_Error
	 */
	private static function ids( $raw, $max ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $raw ) ) ) );
		if ( ! $ids ) {
			return self::error( 'pxio_invalid', 'Give at least one attachment ID in `ids` (find_media lists them).' );
		}
		if ( count( $ids ) > $max ) {
			return self::error( 'pxio_invalid', sprintf( 'At most %1$d images per call (%2$d given): split them into several calls. Nothing was done.', $max, count( $ids ) ) );
		}
		foreach ( $ids as $id ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				return self::error( 'pxio_not_found', sprintf( 'No media item with ID %d. Nothing was done: call again without it (find_media lists the media library).', $id ), 404 );
			}
		}
		return $ids;
	}

	/**
	 * Why nothing can be converted now (plugin off, no WebP encoder).
	 *
	 * @return \WP_Error|null
	 */
	private static function refuse_conversion() {
		if ( Settings::get( 'disabled' ) ) {
			return self::error( 'pxio_disabled', 'Perxel Image Optimizer is switched off on this site (its kill switch, the `disabled` value of its settings, which has no screen), so it converts and resizes nothing. A developer has to turn the kill switch off first.', 409 );
		}
		if ( ! Environment::can_convert() ) {
			return self::error( 'pxio_no_webp', 'This server cannot encode WebP: its image library (GD or Imagick) has no WebP support. Ask the hosting provider to enable it; nothing was converted.', 409 );
		}
		return null;
	}

	/**
	 * Refused while a bulk run or a shrink pass is working on the library.
	 *
	 * @param string $what What the caller wanted to do.
	 * @return \WP_Error|null
	 */
	private static function refuse_busy( $what ) {
		if ( Runner::is_active() ) {
			$p = Runner::progress();
			return self::error( 'pxio_busy', sprintf( 'A bulk WebP conversion is %1$s (%2$d of %3$d images), so this can\'t %4$s now: pause or cancel it first (control_bulk_optimize), or wait until it finishes (get_bulk_progress).', 'paused' === $p['phase'] ? 'paused' : 'running', $p['processed'], $p['total'], $what ), 409 );
		}
		if ( self::shrink_running() ) {
			return self::error( 'pxio_busy', sprintf( 'The "Shrink existing images" pass is running, so this can\'t %s now. Let it finish in Media > Optimization > Settings, then try again.', $what ), 409 );
		}
		return null;
	}

	/**
	 * @param string[] $known Upload months, newest first.
	 * @return string The months to choose from.
	 */
	private static function months_hint( array $known ) {
		if ( ! $known ) {
			return 'The media library has no JPEG or PNG images.';
		}
		$shown = array_slice( $known, 0, 24 );
		return 'Months with images, newest first: ' . implode( ', ', $shown ) . ( count( $known ) > 24 ? sprintf( ' (and %d older)', count( $known ) - 24 ) : '' ) . '.';
	}

	/**
	 * More time and memory for image work, as the plugin's background jobs take.
	 */
	private static function raise_limits() {
		wp_raise_memory_limit( 'image' );
	}

	/**
	 * @param array $sizes Converter's per-size rows.
	 * @return int Sizes whose WebP copy was already current.
	 */
	private static function count_kept( $sizes ) {
		$kept = 0;
		foreach ( (array) $sizes as $row ) {
			if ( ! empty( $row['ok'] ) && ! empty( $row['kept'] ) ) {
				++$kept;
			}
		}
		return $kept;
	}

	/**
	 * @param array $sizes Converter's per-size rows.
	 * @return int Sizes left without WebP because it would be larger.
	 */
	private static function count_no_gain( $sizes ) {
		$n = 0;
		foreach ( (array) $sizes as $row ) {
			if ( empty( $row['ok'] ) && 'no_gain' === ( $row['reason'] ?? '' ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * One plain sentence for a conversion result.
	 *
	 * @param array $result Converter::convert_attachment().
	 * @return string
	 */
	private static function convert_note( array $result ) {
		$error = (string) ( $result['error'] ?? '' );
		switch ( $result['status'] ) {
			case 'done':
				$no_gain = self::count_no_gain( $result['sizes'] );
				if ( (int) $result['converted'] > 0 ) {
					return $no_gain > 0 ? sprintf( 'Converted; %d size(s) left without WebP because the WebP would be larger.', $no_gain ) : 'Converted.';
				}
				if ( $no_gain > 0 && 0 === self::count_kept( $result['sizes'] ) ) {
					return 'No WebP kept: for this image the WebP would be larger than the original, so the original is served. Nothing to do.';
				}
				return 'Already converted: nothing new to do (force: true reconverts).';
			case 'partial':
				return 'Some sizes failed; the others are converted. Try again later or with force: true.';
			case 'skipped':
				if ( 'png conversion disabled' === $error ) {
					return 'Skipped: PNG conversion is switched off in the plugin\'s settings.';
				}
				if ( 0 === strpos( $error, 'unsupported mime' ) ) {
					return 'Skipped: only JPEG and PNG images are converted.';
				}
				if ( 'too large for this server' === $error ) {
					return 'Skipped: too large for this server to decode safely.';
				}
				return 'Skipped' . ( '' !== $error ? ': ' . $error : '' ) . '.';
			default:
				if ( 'attachment busy' === $error ) {
					return 'Not converted: the image is being converted by another job right now. Try again in a minute.';
				}
				return 'Failed' . ( '' !== $error ? ': ' . $error : '' ) . '.';
		}
	}

	/**
	 * @param int $id Attachment ID.
	 * @return string The file name (no folder), else the title.
	 */
	private static function name( $id ) {
		$file = self::file( $id );
		return '' !== $file ? wp_basename( $file ) : get_the_title( $id );
	}

	/**
	 * A refusal through Perxel WP MCP's API.
	 *
	 * @param string $code    Error code.
	 * @param string $message Plain words: what is wrong, what to do.
	 * @param int    $status  HTTP-like status.
	 * @return \WP_Error
	 */
	private static function error( $code, $message, $status = 400 ) {
		return \Perxel_Wp_Mcp\Api::error( $code, $message, $status );
	}

	/**
	 * @return bool Whether the "Shrink existing images" pass is running.
	 */
	private static function shrink_running() {
		$state = get_option( Resizer::OPTION, array() );

		return is_array( $state ) && 'running' === ( $state['status'] ?? '' );
	}
}
