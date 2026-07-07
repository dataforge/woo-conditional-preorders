<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Updater {

	private const GITHUB_REPO = 'dataforge/woo-conditional-preorders';
	private const SLUG        = 'woo-conditional-preorders';
	private const CACHE_KEY   = 'wcpr_github_release';
	private const CACHE_TTL   = 12 * HOUR_IN_SECONDS;

	public static function init(): void {
		add_filter( 'update_plugins_github.com', [ __CLASS__, 'check_update' ], 10, 4 );
		add_filter( 'upgrader_install_package_result', [ __CLASS__, 'fix_directory' ], 10, 2 );
		add_filter( 'plugins_api', [ __CLASS__, 'plugin_info' ], 10, 3 );
		add_action( 'admin_post_wcpr_check_updates', [ __CLASS__, 'handle_check_updates' ] );
		add_filter( 'plugin_action_links_' . WCPR_PLUGIN_BASENAME, [ __CLASS__, 'action_links' ] );
	}

	public static function check_update( $update, $plugin_data, $plugin_file, $locales ) {
		if ( WCPR_PLUGIN_BASENAME !== $plugin_file ) {
			return $update;
		}

		$release = self::fetch_latest_release();
		if ( ! $release ) {
			return $update;
		}

		$remote_version = (string) preg_replace( '/^v/', '', (string) $release->tag_name );
		return [
			'slug'    => self::SLUG,
			'version' => $remote_version,
			'new_version' => $remote_version,
			'url'     => $release->html_url,
			'package' => self::get_asset_url( $release ),
		];
	}

	public static function is_update_available(): bool {
		$release = self::fetch_latest_release();
		if ( ! $release || empty( $release->tag_name ) ) {
			return false;
		}

		$remote_version = (string) preg_replace( '/^v/', '', (string) $release->tag_name );

		return version_compare( WCPR_VERSION, $remote_version, '<' );
	}

	public static function fix_directory( $result, $options ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! isset( $options['plugin'] ) || WCPR_PLUGIN_BASENAME !== $options['plugin'] ) {
			return $result;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() ) {
			return $result;
		}

		global $wp_filesystem;

		$expected_dir = trailingslashit( WP_PLUGIN_DIR ) . self::SLUG;
		$actual_dir   = isset( $result['destination'] ) ? rtrim( $result['destination'], '/' ) : '';

		if ( $actual_dir === $expected_dir ) {
			return $result;
		}

		$backup_dir = '';
		if ( $wp_filesystem->exists( $expected_dir ) ) {
			$backup_dir = $expected_dir . '.bak-' . time() . '-' . wp_rand( 1000, 9999 );
			if ( ! $wp_filesystem->move( $expected_dir, $backup_dir, true ) ) {
				return $result;
			}
		}

		if ( $wp_filesystem->move( $actual_dir, $expected_dir, true ) ) {
			$result['destination']        = $expected_dir;
			$result['destination_name']   = self::SLUG;
			$result['remote_destination'] = $expected_dir;

			if ( '' !== $backup_dir && $wp_filesystem->exists( $backup_dir ) ) {
				$wp_filesystem->delete( $backup_dir, true );
			}
		} elseif ( '' !== $backup_dir ) {
			$wp_filesystem->move( $backup_dir, $expected_dir, true );
		}

		return $result;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$release = self::fetch_latest_release();
		if ( ! $release ) {
			return $result;
		}

		$remote_version = (string) preg_replace( '/^v/', '', (string) $release->tag_name );

		$info                = new stdClass();
		$info->name          = 'Woo Conditional Preorders';
		$info->slug          = self::SLUG;
		$info->version       = $remote_version;
		$info->author        = '<a href="https://github.com/dataforge">Dataforge</a>';
		$info->homepage      = 'https://github.com/' . self::GITHUB_REPO;
		$info->requires      = '5.8';
		$info->requires_php  = '7.4';
		$info->download_link = self::get_asset_url( $release );
		$info->sections      = [
			'description' => 'Conditional preorder campaigns for WooCommerce. Customers reserve a product; payment is only charged if the campaign goal is met before the deadline.',
			'changelog'   => nl2br( esc_html( $release->body ?? '' ) ),
		];

		return $info;
	}

	public static function handle_check_updates(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_check_updates' );

		delete_transient( self::CACHE_KEY );
		wp_clean_plugins_cache( true );
		wp_update_plugins();

		wp_safe_redirect( add_query_arg(
			[ 'update_check' => '1' ],
			admin_url( 'admin.php?page=wcpr-campaigns' )
		) );
		exit;
	}

	public static function action_links( array $links ): array {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}

		$url  = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_check_updates' ),
			'wcpr_check_updates'
		);
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for Updates', 'woo-conditional-preorders' ) . '</a>';
		array_unshift( $links, $link );

		return $links;
	}

	private static function get_asset_url( $release ): string {
		if ( ! empty( $release->assets ) ) {
			foreach ( $release->assets as $asset ) {
				$name = $asset->name ?? '';
				if ( '.zip' === substr( $name, -4 ) ) {
					return (string) ( $asset->browser_download_url ?? '' );
				}
			}
		}

		return (string) ( $release->zipball_url ?? '' );
	}

	private static function fetch_latest_release() {
		$force = ! empty( $_GET['force-check'] ) || ( defined( 'DOING_CRON' ) && DOING_CRON ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( false !== $cached ) {
				if ( is_array( $cached ) && ! empty( $cached['__error'] ) ) {
					return false;
				}
				return $cached;
			}
		}

		$url = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';

		$response = wp_remote_get( $url, array(
			'headers' => array(
				'Accept'     => 'application/vnd.github.v3+json',
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
			),
			'timeout' => 10,
		) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::CACHE_KEY, array( '__error' => true ), 5 * MINUTE_IN_SECONDS );
			return false;
		}

		$release = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! $release || empty( $release->tag_name ) ) {
			set_transient( self::CACHE_KEY, array( '__error' => true ), 5 * MINUTE_IN_SECONDS );
			return false;
		}

		$slim              = new stdClass();
		$slim->tag_name    = $release->tag_name;
		$slim->html_url    = $release->html_url ?? '';
		$slim->body        = $release->body ?? '';
		$slim->zipball_url = $release->zipball_url ?? '';
		$slim->assets      = array();
		if ( ! empty( $release->assets ) && is_array( $release->assets ) ) {
			foreach ( $release->assets as $asset ) {
				$a                       = new stdClass();
				$a->name                 = $asset->name ?? '';
				$a->browser_download_url = $asset->browser_download_url ?? '';
				$slim->assets[]          = $a;
			}
		}

		set_transient( self::CACHE_KEY, $slim, self::CACHE_TTL );

		return $slim;
	}
}
