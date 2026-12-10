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
			$why_not = 'Perxel Image Optimizer is switched off on this site (Media > Optimization > Settings).';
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
	 * @return bool Whether the "Shrink existing images" pass is running.
	 */
	private static function shrink_running() {
		$state = get_option( Resizer::OPTION, array() );

		return is_array( $state ) && 'running' === ( $state['status'] ?? '' );
	}
}
