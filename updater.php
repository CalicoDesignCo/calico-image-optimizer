<?php

namespace Calico\ImageOptimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Public GitHub releases through the native WordPress Update URI API. */
final class Updater {
	const REPO = 'https://github.com/CalicoDesignCo/calico-image-optimizer';
	const API = 'https://api.github.com/repos/CalicoDesignCo/calico-image-optimizer/releases/latest';
	const SLUG = 'calico-image-optimizer';
	const CACHE = 'calico_image_optimizer_public_release_v1';

	private static $plugin;

	public static function register( $file ) {
		self::$plugin = plugin_basename( $file );
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'update' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_action( 'load-update-core.php', array( __CLASS__, 'refresh' ), 1 );
		add_action( 'load-plugins.php', array( __CLASS__, 'refresh' ), 1 );
	}

	public static function refresh() {
		if ( isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) {
			delete_site_transient( self::CACHE );
		}
	}

	private static function parse( $release ) {
		$tag = $release['tag_name'] ?? null;
		if ( ! is_array( $release ) || empty( $release['id'] ) || empty( $release['published_at'] )
			|| false !== ( $release['draft'] ?? null ) || false !== ( $release['prerelease'] ?? null )
			|| ! is_string( $tag ) || ! preg_match( '/^v?(\d+\.\d+\.\d+)$/D', $tag, $matches ) ) {
			return false;
		}

		$asset_name = self::SLUG . '.zip';
		$package = self::REPO . '/releases/download/' . $tag . '/' . $asset_name;
		foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
			if ( is_array( $asset ) && $asset_name === ( $asset['name'] ?? '' ) && 'uploaded' === ( $asset['state'] ?? '' )
				&& ! empty( $asset['size'] ) && $package === ( $asset['browser_download_url'] ?? '' ) ) {
				return array( 'version' => $matches[1], 'package' => $package, 'tag' => $tag );
			}
		}
		return false;
	}

	public static function release() {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) && array_key_exists( 'release', $cached ) ) {
			return $cached['release'];
		}

		$response = wp_safe_remote_get( self::API, array(
			'timeout' => 8,
			'redirection' => 2,
			'sslverify' => true,
			'limit_response_size' => 524288,
			'headers' => array(
				'Accept' => 'application/vnd.github+json',
				'User-Agent' => 'Calico-Image-Optimizer-Updater',
			),
		) );
		$release = false;
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$release = self::parse( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}
		set_site_transient( self::CACHE, array( 'release' => $release ), $release ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
		return $release;
	}

	public static function update( $update, $data, $file ) {
		if ( self::$plugin !== $file ) {
			return $update;
		}
		$release = self::release();
		if ( ! $release || ! version_compare( $release['version'], $data['Version'] ?? '0', '>' ) ) {
			// Keep the native auto-update control available between releases.
			return array(
				'id'      => self::REPO,
				'slug'    => self::SLUG,
				'version' => $data['Version'] ?? '0',
				'url'     => self::REPO,
				'package' => '',
			);
		}
		return array(
			'id' => self::REPO,
			'slug' => self::SLUG,
			'version' => $release['version'],
			'url' => self::REPO . '/releases/tag/' . $release['tag'],
			'package' => $release['package'],
			'requires' => '6.5',
			'requires_php' => '7.4',
		);
	}

	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = self::release();
		if ( ! $release ) {
			return $result;
		}
		return (object) array(
			'name' => 'Calico Image Optimizer',
			'slug' => self::SLUG,
			'version' => $release['version'],
			'author' => 'Calico Design',
			'homepage' => self::REPO,
			'requires' => '6.5',
			'requires_php' => '7.4',
			'download_link' => $release['package'],
			'sections' => array(
				'description' => 'Local WebP and AVIF copies for WordPress images.',
				'changelog' => '<p>See the <a href="' . esc_url( self::REPO . '/releases/tag/' . $release['tag'] ) . '">release notes on GitHub</a>.</p>',
			),
		);
	}
}
