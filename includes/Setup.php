<?php
namespace ReallyCache;

/**
 * Activation and deactivation: writes the config file, installs the
 * advanced-cache.php drop-in and toggles WP_CACHE in wp-config.php.
 */
class Setup {

	public static function activate() {
		$config = Config::save( [ 'cache_enabled' => true ] );

		copy( REALLYCACHE_DIR . '/advanced-cache.php', WP_CONTENT_DIR . '/advanced-cache.php' );

		self::set_wp_cache_constant( true );
		BrowserCache::sync( $config );
		Updater::enable_auto_update();

		if ( ! wp_next_scheduled( 'reallycache_gc' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'reallycache_gc' );
		}
	}

	/**
	 * Self-heal: reinstall the drop-in and re-enable WP_CACHE. Site
	 * migrations and PHP upgrades routinely lose one or both, which used
	 * to silently disable all caching until a manual reactivation.
	 */
	public static function repair() {
		if ( is_file( REALLYCACHE_DIR . '/advanced-cache.php' ) ) {
			@copy( REALLYCACHE_DIR . '/advanced-cache.php', WP_CONTENT_DIR . '/advanced-cache.php' );
		}
		self::set_wp_cache_constant( true );
		Config::save( [] ); // Refreshes plugin_dir in the config file too.
	}

	/**
	 * Keeps the installed drop-in identical to the one in this version. An old
	 * copy used to stay in wp-content after the plugin itself was updated. A
	 * drop-in that belongs to another cache plugin is never replaced here, and
	 * a missing one is left to repair().
	 */
	public static function refresh_dropin() {
		$source = REALLYCACHE_DIR . '/advanced-cache.php';
		$target = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( ! is_file( $source ) || ! is_file( $target ) ) {
			return;
		}
		$ours    = (string) file_get_contents( $source );
		$current = (string) file_get_contents( $target );
		if ( '' === $ours || $ours === $current || false === strpos( $current, 'ReallyCache' ) ) {
			return;
		}
		$tmp = $target . '.' . uniqid( 'rc', true ) . '.tmp';
		if ( strlen( $ours ) !== @file_put_contents( $tmp, $ours ) || ! @rename( $tmp, $target ) ) {
			@unlink( $tmp );
		}
	}

	/**
	 * Adds WP_CACHE to wp-config.php by itself when it is missing, also from
	 * cron, so a site where nobody opens wp-admin is not left without a
	 * cache. The admin screens have the same check in reallycache.php.
	 */
	public static function heal_wp_cache() {
		if ( defined( 'REALLYCACHE_DROPIN' ) || ( defined( 'WP_CLI' ) && WP_CLI ) || get_transient( 'reallycache_repair' ) ) {
			return;
		}
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $dropin ) && false === strpos( (string) file_get_contents( $dropin ), 'ReallyCache' ) ) {
			return; // Another cache plugin is in charge.
		}
		set_transient( 'reallycache_repair', 1, 5 * MINUTE_IN_SECONDS );
		self::repair();
	}

	public static function deactivate() {
		// Only remove the drop-in if it is ours — another cache plugin may
		// have installed its own since.
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $dropin ) && false !== strpos( (string) file_get_contents( $dropin ), 'ReallyCache' ) ) {
			unlink( $dropin );
		}

		self::set_wp_cache_constant( false );
		wp_clear_scheduled_hook( 'reallycache_gc' );
		Warmer::reset();
		Media\Webp::reset();
		BrowserCache::remove();
		Redis\Manager::disable();

		$engine = Engine::instance();
		if ( $engine ) {
			$engine->purge_all();
		}
	}

	/**
	 * Rewrites the WP_CACHE define in wp-config.php. Conservative on
	 * purpose: only a plain boolean literal is ever replaced — any other
	 * form (expression, getenv, constant) is left alone rather than risk
	 * corrupting the file. The write is atomic (temp file + rename), so a
	 * request dying mid-write can never leave a torn wp-config, and no
	 * plaintext backup with DB credentials is ever parked in the web root.
	 */
	private static function set_wp_cache_constant( $value ) {
		$path = self::wp_config_path();
		if ( ! $path || ! is_writable( $path ) || ! is_writable( dirname( $path ) ) ) {
			return;
		}

		$original = file_get_contents( $path );
		if ( false === $original || '' === trim( $original ) ) {
			return;
		}

		$contents = preg_replace( "/\r\n|\r|\n/", "\n", $original );
		$value    = $value ? 'true' : 'false';
		$literal  = '/define\s*\(\s*([\'"])WP_CACHE\1\s*,\s*(?:true|false)\s*\)\s*;/';

		if ( preg_match( $literal, $contents ) ) {
			$contents = preg_replace( $literal, "define( 'WP_CACHE', {$value} );", $contents, 1 );
		} elseif ( preg_match( '/[\'"]WP_CACHE[\'"]/', $contents ) ) { // Quoted: WP_CACHE_KEY_SALT is another constant.
			return; // Defined in a non-literal way — never touch it.
		} else {
			$contents = preg_replace( '/(<\?php)/', "$1\ndefine( 'WP_CACHE', {$value} );", $contents, 1 );
		}

		if ( ! is_string( $contents ) || '' === trim( $contents ) ) {
			return;
		}

		if ( "\n" !== PHP_EOL ) {
			$contents = str_replace( "\n", PHP_EOL, $contents );
		}

		// The new file takes the old one's permissions before the credentials go
		// in: a wp-config kept at 0600 must not come back readable by everyone.
		$tmp   = $path . '.' . uniqid( 'rc', true ) . '.tmp';
		$perms = fileperms( $path );
		if ( false === $perms || ! touch( $tmp ) || ! chmod( $tmp, $perms & 0777 ) || false === file_put_contents( $tmp, trim( $contents ) ) ) {
			@unlink( $tmp );
			return;
		}
		if ( ! rename( $tmp, $path ) ) {
			@unlink( $tmp );
		}
	}

	private static function wp_config_path() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		if ( file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			return dirname( ABSPATH ) . '/wp-config.php';
		}

		return '';
	}
}
