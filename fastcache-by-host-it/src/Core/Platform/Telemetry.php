<?php

/**
 * FastCache - Host.it license / telemetry hook
 *
 * Always sends lifecycle events to lic.host.it (no opt-in UX), labelled with
 * environment channel so lab/local/CI traffic stays visible but separate from
 * production KPIs on the backend.
 *
 * @package   FastCache
 * @author    Host.it <info@host.it>
 * @copyright Copyright (c) 2025-2026 FastCache
 * @license   GNU/GPLv3, or later. See LICENSE file
 */

namespace FastCache\Platform;

defined( '_WP_EXEC' ) or die( 'Restricted access' );

class Telemetry
{
	const INSTALL_ID_OPTION = 'fastcache_hostit_install_id';
	const OPT_OUT_OPTION    = 'fastcache_hostit_telemetry_opt_out';
	const DEDUPE_OPTION     = 'fastcache_hostit_telemetry_dedupe';

	/** Soft dedupe window for identical action+install_id+version (seconds). */
	const DEDUPE_WINDOW = 1800; // 30 minutes (within 15–60)

	/**
	 * Send a lifecycle telemetry event (install/activate/update/deactivate/uninstall).
	 *
	 * @param string $action
	 * @return bool True if a request was attempted (or short-circuited by test filter after build).
	 */
	public static function track( $action )
	{
		$action = self::sanitize_action( $action );
		if ( $action === '' ) {
			return false;
		}

		if ( self::is_disabled() ) {
			return false;
		}

		self::get_install_id();

		if ( ! self::allow_send( $action ) ) {
			return false;
		}

		$sent = self::send( $action );
		if ( $sent ) {
			self::mark_sent( $action );
		}
		return $sent;
	}

	/**
	 * Ops kill-switch or explicit opt-out option / filter.
	 *
	 * @return bool
	 */
	public static function is_disabled()
	{
		if ( defined( 'HOSTIT_TELEMETRY_DISABLED' ) && HOSTIT_TELEMETRY_DISABLED ) {
			return true;
		}

		$opt_out = (string) get_option( self::OPT_OUT_OPTION, '' );
		if ( $opt_out === '1' || $opt_out === 'true' || $opt_out === 'yes' ) {
			return true;
		}

		/**
		 * Force telemetry opt-out (WP.org guideline #7 / privacy).
		 *
		 * @param bool $opt_out
		 */
		return (bool) apply_filters( 'hostit_fastcache_telemetry_opt_out', false );
	}

	/**
	 * Persistent UUID for this installation.
	 *
	 * @return string
	 */
	public static function get_install_id()
	{
		$id = (string) get_option( self::INSTALL_ID_OPTION, '' );
		if ( $id !== '' && preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id ) ) {
			return strtolower( $id );
		}

		if ( function_exists( 'wp_generate_uuid4' ) ) {
			$id = wp_generate_uuid4();
		} else {
			$id = sprintf(
				'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
				wp_rand( 0, 0xffff ),
				wp_rand( 0, 0xffff ),
				wp_rand( 0, 0xffff ),
				wp_rand( 0, 0x0fff ) | 0x4000,
				wp_rand( 0, 0x3fff ) | 0x8000,
				wp_rand( 0, 0xffff ),
				wp_rand( 0, 0xffff ),
				wp_rand( 0, 0xffff )
			);
		}

		update_option( self::INSTALL_ID_OPTION, $id, false );
		return $id;
	}

	/**
	 * @return string
	 */
	public static function get_wp_environment()
	{
		if ( function_exists( 'wp_get_environment_type' ) ) {
			return (string) wp_get_environment_type();
		}
		return 'production';
	}

	/**
	 * Context channel for backend traffic classification.
	 * CI → ci; local/dev/reserved hosts/non-80/443 → local; staging → staging; else production.
	 * Override: HOSTIT_TELEMETRY_CHANNEL or filter hostit_fastcache_telemetry_channel.
	 *
	 * @return string local|ci|lab|staging|production
	 */
	public static function get_telemetry_channel()
	{
		$allowed = array( 'local', 'ci', 'lab', 'staging', 'production' );

		if ( defined( 'HOSTIT_TELEMETRY_CHANNEL' ) ) {
			$forced = strtolower( self::sanitize_key_local( (string) HOSTIT_TELEMETRY_CHANNEL ) );
			if ( in_array( $forced, $allowed, true ) ) {
				return $forced;
			}
		}

		$channel = 'production';

		if ( self::is_ci_context() ) {
			$channel = 'ci';
		} else {
			$env = self::get_wp_environment();
			if ( in_array( $env, array( 'local', 'development' ), true ) || self::is_reserved_or_dev_host() ) {
				$channel = 'local';
			} elseif ( $env === 'staging' ) {
				$channel = 'staging';
			}
		}

		/**
		 * Filter the telemetry channel label sent to lic.host.it.
		 *
		 * @param string $channel One of local|ci|lab|staging|production.
		 */
		$filtered = apply_filters( 'hostit_fastcache_telemetry_channel', $channel );
		$filtered = strtolower( self::sanitize_key_local( (string) $filtered ) );
		return in_array( $filtered, $allowed, true ) ? $filtered : $channel;
	}

	/**
	 * @return bool
	 */
	public static function is_ci_context()
	{
		$flags = array(
			'CI',
			'CONTINUOUS_INTEGRATION',
			'GITHUB_ACTIONS',
			'GITLAB_CI',
			'CIRCLECI',
			'TRAVIS',
			'BUILDKITE',
			'TEAMCITY_VERSION',
			'TF_BUILD',
			'JENKINS_URL',
			'BITBUCKET_BUILD_NUMBER',
		);
		foreach ( $flags as $flag ) {
			if ( self::env_flag_truthy( $flag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $flag
	 * @return bool
	 */
	private static function env_flag_truthy( $flag )
	{
		/**
		 * Override a single env flag for tests (null = read real env).
		 *
		 * @param bool|null $value
		 * @param string    $flag
		 */
		$override = apply_filters( 'hostit_fastcache_telemetry_env_flag', null, $flag );
		if ( $override !== null ) {
			return (bool) $override;
		}

		if ( ! empty( $_ENV[ $flag ] ) ) {
			return true;
		}
		$v = getenv( $flag );
		return $v !== false && $v !== '' && $v !== '0';
	}

	/**
	 * Reserved/dev hosts and non-standard ports → local lab traffic.
	 *
	 * @return bool
	 */
	public static function is_reserved_or_dev_host()
	{
		$home   = home_url( '/' );
		$host   = (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $home, PHP_URL_HOST ) : parse_url( $home, PHP_URL_HOST ) );
		$port   = function_exists( 'wp_parse_url' ) ? wp_parse_url( $home, PHP_URL_PORT ) : parse_url( $home, PHP_URL_PORT );
		$host_l = strtolower( $host );

		if ( $host_l === '' || $host_l === 'localhost' || $host_l === '127.0.0.1' || $host_l === '::1' ) {
			return true;
		}

		$suffixes = array( '.local', '.localhost', '.test', '.invalid', '.example', '.internal', '.lan', '.home' );
		foreach ( $suffixes as $suffix ) {
			if ( substr( $host_l, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		if ( preg_match( '/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $host_l ) ) {
			return true;
		}

		if ( $port !== null && (int) $port > 0 ) {
			$p = (int) $port;
			if ( ! in_array( $p, array( 80, 443 ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Soft dedupe check: same action + install_id + plugin version at most once per window.
	 * First event always allowed. Call mark_sent() only after a successful send attempt.
	 *
	 * @param string $action
	 * @return bool
	 */
	public static function allow_send( $action )
	{
		$window = (int) apply_filters( 'hostit_fastcache_telemetry_dedupe_window', self::DEDUPE_WINDOW, $action );
		if ( $window <= 0 ) {
			return true;
		}

		$key   = self::dedupe_key( $action );
		$now   = time();
		$store = self::get_dedupe_store( $window, $now );

		if ( isset( $store[ $key ] ) && ( (int) $store[ $key ] + $window ) > $now ) {
			return false;
		}

		return true;
	}

	/**
	 * Record a successful send for soft dedupe.
	 *
	 * @param string $action
	 * @return void
	 */
	public static function mark_sent( $action )
	{
		$window = (int) apply_filters( 'hostit_fastcache_telemetry_dedupe_window', self::DEDUPE_WINDOW, $action );
		if ( $window <= 0 ) {
			return;
		}

		$key   = self::dedupe_key( $action );
		$now   = time();
		$store = self::get_dedupe_store( $window, $now );
		$store[ $key ] = $now;
		update_option( self::DEDUPE_OPTION, $store, false );
	}

	/**
	 * @param string $action
	 * @return string
	 */
	private static function dedupe_key( $action )
	{
		$install_id = self::get_install_id();
		$version    = defined( 'FASTCACHE_VERSION' ) ? (string) FASTCACHE_VERSION : '';
		return $action . '|' . $install_id . '|' . $version;
	}

	/**
	 * @param int $window
	 * @param int $now
	 * @return array
	 */
	private static function get_dedupe_store( $window, $now )
	{
		$store = get_option( self::DEDUPE_OPTION, array() );
		if ( ! is_array( $store ) ) {
			$store = array();
		}

		foreach ( $store as $k => $ts ) {
			if ( ! is_string( $k ) || (int) $ts < ( $now - max( $window * 2, 86400 ) ) ) {
				unset( $store[ $k ] );
			}
		}

		return $store;
	}

	/**
	 * Build payload and POST to lic.host.it. Does not skip local/CI hosts.
	 *
	 * @param string $action
	 * @return bool
	 */
	private static function send( $action )
	{
		$url = defined( 'FASTCACHE_HOST_LICENSE_SERVER_URL' ) ? FASTCACHE_HOST_LICENSE_SERVER_URL : '';
		if ( $url === '' ) {
			return false;
		}

		if ( ! self::is_endpoint_available( $url ) ) {
			return false;
		}

		$wp_version = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '';
		$ua         = sprintf(
			'FastCache/%s; WordPress/%s; +https://host.it',
			defined( 'FASTCACHE_VERSION' ) ? FASTCACHE_VERSION : '0',
			$wp_version !== '' ? $wp_version : 'unknown'
		);

		$payload = array(
			'action'             => $action,
			'site_url'           => get_site_url(),
			'home_url'           => get_home_url(),
			'plugin_version'     => defined( 'FASTCACHE_VERSION' ) ? FASTCACHE_VERSION : '',
			'plugin_name'        => defined( 'FASTCACHEHOST_HOST_PLUGINNAME' ) ? FASTCACHEHOST_HOST_PLUGINNAME : 'fastcache',
			'plugin_slug'        => defined( 'FASTCACHEHOST_HOST_PLUGINNAME' ) ? FASTCACHEHOST_HOST_PLUGINNAME : 'fastcache',
			'plugin_type'        => 'wordpress',
			'admin_url'          => get_admin_url(),
			'admin_email'        => get_option( 'admin_email' ),
			'wp_environment'     => self::get_wp_environment(),
			'telemetry_channel'  => self::get_telemetry_channel(),
			'install_id'         => self::get_install_id(),
		);

		/**
		 * Filter telemetry payload before send. Return false to abort (tests / privacy).
		 *
		 * @param array|false $payload
		 * @param string      $action
		 */
		$filtered = apply_filters( 'hostit_fastcache_telemetry_payload', $payload, $action );
		if ( $filtered === false ) {
			return false;
		}
		if ( is_array( $filtered ) ) {
			$payload = $filtered;
		}

		/**
		 * Return false to skip the HTTP POST (payload already built — useful in tests).
		 *
		 * @param bool  $send
		 * @param array $payload
		 */
		if ( apply_filters( 'hostit_fastcache_telemetry_send', true, $payload ) === false ) {
			return true;
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return false;
		}

		$ch = curl_init();
		if ( ! $ch ) {
			return false;
		}

		curl_setopt( $ch, CURLOPT_URL, $url );
		curl_setopt( $ch, CURLOPT_POST, 1 );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( $payload ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 3 );
		curl_setopt( $ch, CURLOPT_USERAGENT, $ua );
		curl_exec( $ch );
		curl_close( $ch );

		return true;
	}

	/**
	 * GET health check (body "OK").
	 *
	 * @param string $url
	 * @return bool
	 */
	private static function is_endpoint_available( $url )
	{
		/**
		 * Override health check (null = perform real GET). Useful in unit tests.
		 *
		 * @param bool|null $available
		 * @param string    $url
		 */
		$override = apply_filters( 'hostit_fastcache_telemetry_endpoint_available', null, $url );
		if ( $override !== null ) {
			return (bool) $override;
		}

		$response = '';
		$ua       = 'FastCache/' . ( defined( 'FASTCACHE_VERSION' ) ? FASTCACHE_VERSION : '0' ) . '; +https://host.it';

		if ( function_exists( 'curl_init' ) ) {
			$ch = curl_init();
			if ( $ch ) {
				curl_setopt( $ch, CURLOPT_URL, $url );
				curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
				curl_setopt( $ch, CURLOPT_TIMEOUT, 1 );
				curl_setopt( $ch, CURLOPT_USERAGENT, $ua );
				$response = curl_exec( $ch );
				curl_close( $ch );
			}
		} elseif ( function_exists( 'wp_remote_get' ) ) {
			$remote = wp_remote_get(
				$url,
				array(
					'timeout'    => 1,
					'sslverify'  => true,
					'user-agent' => $ua,
				)
			);
			if ( ! is_wp_error( $remote ) ) {
				$response = wp_remote_retrieve_body( $remote );
			}
		}

		return trim( (string) $response ) === 'OK';
	}

	/**
	 * @param string $action
	 * @return string
	 */
	private static function sanitize_action( $action )
	{
		if ( function_exists( 'sanitize_key' ) ) {
			return sanitize_key( (string) $action );
		}
		return self::sanitize_key_local( (string) $action );
	}

	/**
	 * @param string $key
	 * @return string
	 */
	private static function sanitize_key_local( $key )
	{
		$key = strtolower( $key );
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}
