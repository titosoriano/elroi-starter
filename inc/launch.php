<?php
/**
 * Launch day: move the site to its final domain and open it to search engines.
 *
 * `wp es launch` (learned on Flemington Cleaning Services, launched 2026-12-02):
 * - Backs up the options it touches (option `es_launch_backup_<time>`) and, with UpdraftPlus,
 *   takes a database backup first.
 * - Replaces only URLs of the old address (`://old.host` and the JSON-escaped `:\/\/old.host`)
 *   in every table of the site, including Rank Math's redirections, but never GUIDs and never
 *   log tables (email, security and 404 logs are history). Bare host names are left alone.
 *   When the host already did it (Hostinger's "connect a domain" rewrites every URL and moves
 *   the folder to domains/<domain>/public_html), there is nothing to replace and it says so.
 * - With --index: search engines allowed (`blog_public` 1), Rank Math's Instant Indexing
 *   module on, and every indexable page and post submitted to IndexNow (Bing, Yandex and
 *   others; Google reads the sitemap from Search Console instead). Instant Indexing is never
 *   turned on before launch: on a staging address it would announce temporary URLs.
 * - Flushes permalinks and the page cache, then reports any old address still in the content.
 *
 * It refuses to run on a site whose address is neither the old nor the new domain, so it
 * cannot touch another site on a shared account. Safe to run again.
 *
 * @package ElRoiStarter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Log tables a launch never rewrites (history), without the table prefix.
 *
 * @return string[]
 */
function es_launch_skip_tables() {
	return (array) apply_filters(
		'es_launch_skip_tables',
		array( 'fsmpt_email_logs', 'itsec_logs', 'itsec_lockouts', 'itsec_temp', 'itsec_dashboard_events', 'rank_math_404_logs', 'wpmailsmtp_debug_events', 'actionscheduler_logs' )
	);
}

/** Whether a string is a bare host name (example.com, www.example.co.uk). */
function es_launch_is_host( $host ) {
	return (bool) preg_match( '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', (string) $host );
}

/**
 * The public addresses to announce: home, every published page and post that Rank Math does not
 * mark noindex, and the categories that have posts.
 *
 * @return string[]
 */
function es_launch_urls() {
	$urls = array( home_url( '/' ) );
	$ids  = get_posts(
		array(
			'post_type'      => array( 'page', 'post' ),
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'has_password'   => false,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);
	foreach ( $ids as $id ) {
		$robots = (array) get_post_meta( $id, 'rank_math_robots', true );
		if ( in_array( 'noindex', $robots, true ) ) {
			continue;
		}
		$urls[] = get_permalink( $id );
	}
	foreach ( get_categories( array( 'hide_empty' => true ) ) as $term ) {
		$urls[] = get_category_link( $term );
	}
	return array_values( array_unique( array_filter( (array) apply_filters( 'es_launch_urls', $urls ) ) ) );
}

/**
 * Open the site to search engines: blog_public 1 and Rank Math Instant Indexing on.
 *
 * @param bool $dry Report only.
 * @return string[] What changed (or would change).
 */
function es_launch_open( $dry = false ) {
	$done = array();
	if ( '1' !== (string) get_option( 'blog_public' ) ) {
		$dry || update_option( 'blog_public', '1' );
		$done[] = 'Search engines allowed (Settings > Reading).';
	}
	if ( defined( 'RANK_MATH_VERSION' ) ) {
		$modules = (array) get_option( 'rank_math_modules', array() );
		if ( ! in_array( 'instant-indexing', $modules, true ) ) {
			$modules[] = 'instant-indexing';
			$dry || update_option( 'rank_math_modules', array_values( $modules ) );
			$done[] = 'Rank Math Instant Indexing (IndexNow) on.';
		}
	}
	return $done;
}

/**
 * Submit the public addresses to IndexNow through Rank Math (the key file must answer on the
 * final domain first, so DNS and SSL must be live).
 *
 * @param bool $dry Report only.
 * @return array{ok: bool, count: int, message: string}
 */
function es_launch_submit( $dry = false ) {
	$urls = es_launch_urls();
	if ( ! class_exists( '\RankMath\Instant_Indexing\Api' ) ) {
		return array( 'ok' => false, 'count' => count( $urls ), 'message' => 'Rank Math Instant Indexing is not loaded (run again after it is on, or submit in Rank Math > Instant Indexing).' );
	}
	if ( $dry ) {
		return array( 'ok' => true, 'count' => count( $urls ), 'message' => 'Would submit ' . count( $urls ) . ' addresses to IndexNow.' );
	}
	$api = \RankMath\Instant_Indexing\Api::get();
	$key = method_exists( $api, 'get_key_location' ) ? $api->get_key_location() : '';
	if ( $key ) {
		$r = wp_remote_get( $key, array( 'timeout' => 15 ) );
		if ( 200 !== wp_remote_retrieve_response_code( $r ) ) {
			return array( 'ok' => false, 'count' => count( $urls ), 'message' => 'The IndexNow key file ' . $key . ' does not answer yet (DNS or SSL not live?). Nothing submitted; run `wp es launch --index` again later.' );
		}
	}
	$ok = $api->submit( $urls, true );
	return array( 'ok' => (bool) $ok, 'count' => count( $urls ), 'message' => $ok ? 'IndexNow accepted ' . count( $urls ) . ' addresses (Rank Math > Instant Indexing > History). Accepted is not indexed.' : 'IndexNow refused the submission; see Rank Math > Instant Indexing > History.' );
}

/**
 * How many rows still contain an old address, per table (GUIDs and log tables excluded).
 *
 * @param string $host Old host.
 * @return array<string, int>
 */
function es_launch_leftovers( $host ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( '//' . $host ) . '%';
	$out  = array(
		'posts'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s OR post_excerpt LIKE %s", $like, $like ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'postmeta' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'options'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s AND option_name NOT LIKE %s", $like, $wpdb->esc_like( 'es_launch_backup_' ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	);
	return array_filter( $out );
}

/** Clear permalinks and every cache the site may have. */
function es_launch_flush() {
	flush_rewrite_rules( false );
	wp_cache_flush();
	do_action( 'litespeed_purge_all' );
	do_action( 'es_launch_flush' );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Launch the site on its final domain.
	 *
	 * ## OPTIONS
	 *
	 * [--to=<domain>]
	 * : The final domain (example.com). Default: the current one (the host already moved the URLs).
	 *
	 * [--from=<domain>]
	 * : The old address to replace. Default: the site's current address.
	 *
	 * [--index]
	 * : Open the site to search engines, turn on Rank Math Instant Indexing and submit every page to IndexNow. Only with the client's launch approval.
	 *
	 * [--no-submit]
	 * : With --index, do not submit to IndexNow now.
	 *
	 * [--no-backup]
	 * : Skip the UpdraftPlus database backup.
	 *
	 * [--dry-run]
	 * : Show what would change, change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp es launch --to=acmeroofing.com --dry-run
	 *     wp es launch --to=acmeroofing.com --index
	 *     wp es launch --index            # the host already switched the domain
	 */
	WP_CLI::add_command(
		'es launch',
		function ( $args, $assoc ) {
			$dry   = ! empty( $assoc['dry-run'] );
			$now   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$to    = strtolower( trim( (string) ( $assoc['to'] ?? $now ) ) );
			$from  = strtolower( trim( (string) ( $assoc['from'] ?? $now ) ) );
			$site  = (string) wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );
			$index = ! empty( $assoc['index'] );
			if ( ! es_launch_is_host( $to ) || ! es_launch_is_host( $from ) ) {
				WP_CLI::error( 'Give bare domains, e.g. --to=example.com (no https://, no path).' );
			}
			if ( $site !== $from && $site !== $to ) {
				WP_CLI::error( "This site's address is {$site}, neither {$from} nor {$to}. Stopping: wrong site?" );
			}
			WP_CLI::log( "Site: {$site}  Old: {$from}  New: {$to}" . ( $dry ? '  (dry run)' : '' ) );

			if ( ! $dry ) {
				$keep = array( 'siteurl', 'home', 'blog_public', 'rank_math_modules', 'rank-math-options-general', 'rank-math-options-titles' );
				$back = array();
				foreach ( $keep as $o ) {
					$back[ $o ] = get_option( $o );
				}
				$name = 'es_launch_backup_' . gmdate( 'Ymd\THis\Z' );
				add_option( $name, $back, '', false );
				WP_CLI::log( "Options saved in {$name}." );
				if ( empty( $assoc['no-backup'] ) && isset( $GLOBALS['updraftplus'] ) && method_exists( $GLOBALS['updraftplus'], 'boot_backup' ) ) {
					WP_CLI::log( 'UpdraftPlus database backup...' );
					$GLOBALS['updraftplus']->boot_backup( 0, 1 );
				}
			}

			if ( $from !== $to ) {
				global $wpdb;
				$skip = implode( ',', array_map( fn( $t ) => $wpdb->prefix . $t, es_launch_skip_tables() ) );
				$base = '--all-tables-with-prefix --skip-columns=guid --report-changed-only --skip-tables=' . escapeshellarg( $skip ) . ( $dry ? ' --dry-run' : '' );
				foreach ( array( array( "://{$from}", "://{$to}" ), array( ":\\/\\/{$from}", ":\\/\\/{$to}" ) ) as $pair ) {
					WP_CLI::runcommand( 'search-replace ' . escapeshellarg( $pair[0] ) . ' ' . escapeshellarg( $pair[1] ) . ' ' . $base );
				}
				if ( ! $dry && 'https://' . $to !== get_option( 'home' ) ) {
					WP_CLI::warning( 'Home is ' . get_option( 'home' ) . ': check http/https and www.' );
				}
			} else {
				WP_CLI::log( 'Addresses: nothing to replace (the site is already on ' . $to . ').' );
			}

			if ( $index ) {
				foreach ( es_launch_open( $dry ) as $line ) {
					WP_CLI::log( $line );
				}
				if ( empty( $assoc['no-submit'] ) ) {
					$r = es_launch_submit( $dry );
					$r['ok'] ? WP_CLI::log( $r['message'] ) : WP_CLI::warning( $r['message'] );
				}
			} else {
				WP_CLI::log( 'Search engines: unchanged (blog_public ' . get_option( 'blog_public' ) . '). Add --index at launch.' );
			}

			if ( ! $dry ) {
				es_launch_flush();
			}
			if ( $from !== $to && ! $dry ) {
				$left = es_launch_leftovers( $from );
				$left ? WP_CLI::warning( 'Old address still found: ' . wp_json_encode( $left ) . ' (page builders or serialized data a search-replace cannot reach).' ) : WP_CLI::log( "No {$from} address left in content or settings." );
			}
			WP_CLI::log( 'Then: Search Console Domain property (DNS TXT) and sitemap_index.xml; Site Kit connected; Google Business Profile website link; test redirects, canonical and robots on the new domain. See AGENTS.md > Launch.' );
			WP_CLI::success( $dry ? 'Dry run: nothing changed.' : 'Launch steps done.' );
		}
	);
}
