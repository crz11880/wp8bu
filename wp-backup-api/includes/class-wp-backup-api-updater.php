<?php
/**
 * GitHub-basierte Aktualisierungsprüfung für das Plugin.
 *
 * Erscheint im normalen WP-Admin-Bildschirm "Aktualisierungen". Die neueste
 * Version wird als GitHub-Release mit dem Asset `wp-backup-api.zip` erwartet.
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

class WP_Backup_API_Updater {

	const REPO            = 'crz11880/wp8bu';
	const ASSET           = 'wp-backup-api.zip';
	const PLUGIN_SLUG     = 'wp-backup-api';
	const BASENAME        = 'wp-backup-api/wp-backup-api.php';
	const CACHE_TRANSIENT = 'wp_backup_api_gh_release';
	const CACHE_TTL       = 43200; // 12 Stunden.
	const CACHE_FAIL_TTL  = 3600;  // 1 Stunde bei Fehlern (Rate-Limit-Schutz).

	/**
	 * Hooks registrieren.
	 */
	public function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'maybe_offer_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_information' ), 10, 3 );
		add_action( 'admin_post_wpbapi_check_update', array( $this, 'check_now' ) );
		add_action( 'wp_backup_api_admin_settings', array( $this, 'render_check_button' ) );
	}

	/**
	 * Knopf auf der Plugin-Seite: verwaisten Release-Cache verwerfen und
	 * sofort neu bei GitHub nachfragen.
	 */
	public function check_now() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'wp-backup-api' ) );
		}

		check_admin_referer( 'wp-backup-api-update' );

		delete_transient( self::CACHE_TRANSIENT );
		$this->latest_release();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		wp_safe_redirect( self_admin_url( 'update-core.php' ), 303 );
		exit;
	}

	/**
	 * Knopf und Standsanzeige auf der Plugin-Einstellungsseite.
	 */
	public function render_check_button() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$release = $this->latest_release();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		wp_nonce_field( 'wp-backup-api-update' );
		echo '<input type="hidden" name="action" value="wpbapi_check_update" />';
		submit_button( __( 'Nach Updates suchen', 'wp-backup-api' ), 'secondary', 'wp_backup_api_update_check', false );
		echo ' <span style="color:#646970;">' . esc_html(
			$release
				/* translators: %s: GitHub-Release-Version. */
				? sprintf( __( 'Neuester GitHub-Stand: %s', 'wp-backup-api' ), $release['version'] )
				: __( 'GitHub-Release konnte nicht ermittelt werden.', 'wp-backup-api' )
		) . '</span></p></form>';
	}

	/**
	 * Bietet dem Kern-Update- Zyklus eine neuere GitHub-Version an.
	 *
	 * @param object|false $transient Der Update-Transient des Kerns.
	 * @return object
	 */
	public function maybe_offer_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return (object) $transient;
		}

		if ( ! isset( $transient->checked[ self::BASENAME ] ) ) {
			return $transient;
		}

		$installed = (string) $transient->checked[ self::BASENAME ];
		$release   = $this->latest_release();

		if ( empty( $release ) ) {
			return $transient;
		}

		$update = (object) array(
			'slug'        => self::PLUGIN_SLUG,
			'plugin'      => self::BASENAME,
			'new_version' => $release['version'],
			'url'         => $release['url'],
			'package'     => $release['package'],
		);

		if ( version_compare( $release['version'], $installed, '>' ) ) {
			$transient->response[ self::BASENAME ] = $update;
			unset( $transient->no_update[ self::BASENAME ] );
		} else {
			$transient->no_update[ self::BASENAME ] = $update;
			unset( $transient->response[ self::BASENAME ] );
		}

		return $transient;
	}

	/**
	 * Detail-Dialog im Aktualisierungen-Bildschirm füllen.
	 *
	 * @param object|false $result Ergebnis anderer Anbieter.
	 * @param string       $action Angeforderte Aktion.
	 * @param object       $args   Argumente (enthält slug).
	 * @return object|false
	 */
	public function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( empty( $args->slug ) || self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$release = $this->latest_release();

		if ( empty( $release ) ) {
			return $result;
		}

		return (object) array(
			'name'             => 'WP Backup API',
			'slug'             => self::PLUGIN_SLUG,
			'version'          => $release['version'],
			'author'           => 'Christian Hilgenberg',
			'homepage'         => $release['url'],
			'requires'         => '5.3',
			'requires_php'     => '7.4',
			'update_supported' => true,
			'sections'         => array(
				'description' => 'Sichere REST-API für remote gesteuerte Backups (z. B. n8n). Updates über GitHub-Releases.',
				'changelog'   => $release['changelog'],
			),
		);
	}

	/**
	 * Neuesten Release von GitHub holen (12 h gecacht).
	 *
	 * @return array{version:string,package:string,url:string,changelog:string}|array{}
	 */
	protected function latest_release() {
		$cached = get_transient( self::CACHE_TRANSIENT );

		if ( is_array( $cached ) && isset( $cached['version'], $cached['package'] ) ) {
			return $cached;
		}

		if ( 'none' === $cached ) {
			return array();
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'wp-backup-api-updater',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::CACHE_TRANSIENT, 'none', self::CACHE_FAIL_TTL );
			return array();
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $data['tag_name'] ) ) {
			set_transient( self::CACHE_TRANSIENT, 'none', self::CACHE_FAIL_TTL );
			return array();
		}

		$package = '';

		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( isset( $asset['name'], $asset['browser_download_url'] )
					&& self::ASSET === $asset['name']
					&& preg_match( '#^https://#', $asset['browser_download_url'] )
				) {
					$package = (string) $asset['browser_download_url'];
					break;
				}
			}
		}

		if ( '' === $package ) {
			set_transient( self::CACHE_TRANSIENT, 'none', self::CACHE_FAIL_TTL );
			return array();
		}

		$release = array(
			'version'   => ltrim( (string) $data['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => isset( $data['html_url'] ) ? (string) $data['html_url'] : '',
			'changelog' => isset( $data['body'] ) ? (string) $data['body'] : '',
		);

		set_transient( self::CACHE_TRANSIENT, $release, self::CACHE_TTL );

		return $release;
	}
}
