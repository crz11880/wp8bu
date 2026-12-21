<?php
/**
 * Kern: API-Schluessel-Authentifizierung, Job-Store (CAS-atomar),
 * REST-Endpunkte, Backup-Runner (via WP-Cron) und Admin-Oberflaeche.
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WP_Backup_Api
 */
final class WP_Backup_Api {

	const REST_NAMESPACE = 'wp-backup/v1';

	const OPTION_KEY_HASH  = 'wp_backup_api_key_hash';
	const OPTION_JOBS      = 'wp_backup_api_jobs';
	const OPTION_LOCK      = 'wp_backup_api_lock';

	/**
	 * Ausstehende Veroeffentlichungen bei unklarem Commit-Ausgang –
	 * ein Optionsdatensatz PRO Job und Worker
	 * ("wp_backup_api_pending_{job}|{token}"), damit Markierung und
	 * Entfernung atomar pro Schluessel sind.
	 *
	 * @var string
	 */
	const OPTION_PENDING_PUBLISH = 'wp_backup_api_pending_';

	/**
	 * Handle der Ausfuehrungssperre (flock) – offen bis einschliesslich
	 * Veroeffentlichung; stirbt der Prozess, gibt das OS den Lock frei.
	 *
	 * @var resource|null
	 */
	private $execution_lock = null;

	/**
	 * Job-ID, deren Ausfuehrungssperre dieser Prozess haelt.
	 *
	 * @var string|null
	 */
	private $execution_job = null;

	/**
	 * Legacy-Option (Klartext-Schluessel), wird bei der Umstellung
	 * entfernt.
	 *
	 * @var string
	 */
	const OPTION_SHOW_KEY_LEGACY = 'wp_backup_api_show_key';

	const CRON_HOOK          = 'wp_backup_api_run';
	const CLEANUP_CRON_HOOK  = 'wp_backup_api_cleanup';

	/**
	 * Lock gilt aelter als dies und der Halterjob ist nicht mehr frische
	 * "running", dann wird der Lock als verwaist gewertet.
	 *
	 * @var int
	 */
	const LOCK_TTL = 1800;

	/**
	 * Ein "running"-Job gilt laenger nicht mehr als lebendig.
	 *
	 * @var int
	 */
	const RUNNING_GRACE = 21600;

	/**
	 * Pending-Job-Schwelle: jünger, dann gilt der Run als aktiv.
	 *
	 * @var int
	 */
	const PENDING_FRESH = 600;

	/**
	 * Pending-Job-Schwelle aelter, dann wird nachgeplant oder verworfen.
	 *
	 * @var int
	 */
	const PENDING_STALE = 86400;

	/**
	 * Maximale Anzahl gespeicherter Jobs.
	 *
	 * @var int
	 */
	const MAX_JOBS = 100;

	/**
	 * Maximal sichtbare Einträge in GET /backups.
	 *
	 * @var int
	 */
	const LIST_LIMIT = 20;

	/**
	 * Singleton.
	 *
	 * @var WP_Backup_Api|null
	 */
	private static $instance = null;

	/**
	 * Offener Download-Stream fuer rest_pre_serve_request.
	 *
	 * @var array|null
	 */
	private $download_stream = null;

	/**
	 * Feedback fuer die Admin-Seite (Body-Ausgabe statt Redirect).
	 *
	 * @var array|null
	 */
	private $admin_feedback = null;

	/**
	 * Instanz holen.
	 *
	 * @return WP_Backup_Api
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Konstruktor: Hooks registrieren.
	 */
	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_job' ), 10, 1 );
		add_action( self::CLEANUP_CRON_HOOK, array( $this, 'run_cleanup' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_post' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_progress' ) );
		add_action( 'wp_ajax_wp_backup_api_progress', array( $this, 'ajax_admin_progress' ) );

		// Migration: legacy Klartext-Option entfernen.
		if ( false !== get_option( self::OPTION_SHOW_KEY_LEGACY, false ) ) {
			delete_option( self::OPTION_SHOW_KEY_LEGACY );
		}

		// Aktivierung/Upgrade: woechentliches Cleanup sicherstellen,
		// damit vorhandene Archive auch ohne weiteren POST geraeumt werden.
		$installed = get_option( 'wp_backup_api_version' );

		if ( $installed !== WP_BACKUP_API_VERSION ) {
			update_option( 'wp_backup_api_version', WP_BACKUP_API_VERSION );

			if ( ! wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CLEANUP_CRON_HOOK );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * API-Schluessel
	 * ------------------------------------------------------------------- */

	/**
	 * Erzeugt (oder rotiert) den API-Schluessel. In der DB liegt nur der
	 * Hash; der Klartext wird nur in der Antwort auf den Erzeugungs-POST
	 * (Redirect-Query-Parameter) ausgegeben.
	 *
	 * @return string Klartext-Schluessel oder '' bei Speicherfehler.
	 */
	public function generate_key() {
		$key = 'wbp_' . bin2hex( random_bytes( 24 ) );

		$saved = update_option( self::OPTION_KEY_HASH, wp_hash( $key ), false );

		return $saved ? $key : '';
	}

	/**
	 * Schluessel widerrufen.
	 */
	public function revoke_key() {
		delete_option( self::OPTION_KEY_HASH );
	}

	/**
	 * Prueft einen REST-Request gegen den gespeicherten Schluessel-Hash.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return bool true bei gueltigem "Authorization: Bearer <key>" oder
	 *              ersatzweise "X-WP8BU-Key: <key>".
	 */
	private function is_authorized( $request ) {
		$hash = get_option( self::OPTION_KEY_HASH, '' );

		if ( ! $hash ) {
			return false;
		}

		$auth = $request->get_header( 'authorization' );
		$key  = '';

		if ( $auth && preg_match( '/^Bearer\s+(\S+)$/i', $auth, $matches ) ) {
			$key = $matches[1];
		} else {
			/*
			 * Fallback: Manche Hosts/Proxys (z. B. WorldSpace) entfernen den
			 * Authorization-Header vor Apache. Derselbe Schluessel wird dann im
			 * Header "X-WP8BU-Key" akzeptiert.
			 */
			$key = (string) $request->get_header( 'x-wp8bu-key' );
		}

		if ( '' === $key ) {
			return false;
		}

		return hash_equals( $hash, wp_hash( $key ) );
	}

	/**
	 * Prueft, ob der Request ueber eine verschluesselte Verbindung kam.
	 *
	 * WordPress' is_ssl() wertet Forwarding-Header nicht aus; der
	 * HTTPS-Status des Proxys muss per $_SERVER['HTTPS'] bereitgestellt
	 * werden (siehe README-Snippet). Zusaetzliche Test-Ausnahme:
	 * WP_BACKUP_API_ALLOW_HTTP.
	 *
	 * @return bool
	 */
	private function is_secure_transport() {
		if ( is_ssl() ) {
			return true;
		}

		return defined( 'WP_BACKUP_API_ALLOW_HTTP' ) && WP_BACKUP_API_ALLOW_HTTP;
	}

	/**
	 * Permission-Callback fuer alle Endpunkte.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return true|WP_Error
	 */
	public function permission_callback( $request ) {
		if ( ! $this->is_authorized( $request ) ) {
			return new WP_Error(
				'wp_backup_api_unauthorized',
				__( 'Ungueltiger oder fehlender API-Schluessel.', 'wp-backup-api' ),
				array( 'status' => 401 )
			);
		}

		if ( ! $this->is_secure_transport() ) {
			return new WP_Error(
				'wp_backup_api_https_required',
				__( 'Die Backup-API erfordert HTTPS (oder WP_BACKUP_API_ALLOW_HTTP definieren).', 'wp-backup-api' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Job-Store (CAS-atomar)
	 * ------------------------------------------------------------------- */

	/**
	 * Alle Jobs.
	 *
	 * @return array<string,array> Job-ID => Job.
	 */
	public static function get_jobs() {
		$jobs = get_option( self::OPTION_JOBS, array() );

		if ( ! is_array( $jobs ) ) {
			$jobs = array();
		}

		return $jobs;
	}

	/**
	 * Wendet einen Mutator auf den Job-Store an und schreibt das
	 * Ergebnis compare-and-swap-geschuetzt. Der Mutator gibt null
	 * zurueck, wenn keine Änderung noetig ist.
	 *
	 * @param callable $mutator function( array $jobs ): ?array $jobs.
	 *
	 * @return bool true wenn geschrieben bzw. unveraendert.
	 */
	private function mutate_jobs( $mutator ) {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$old = self::get_jobs();
			$new = call_user_func( $mutator, $old );

			if ( null === $new ) {
				return true;
			}

			if ( $this->cas_option( self::OPTION_JOBS, $old, $new ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Begrenzt Metadaten ohne zugehoerige Dateien. Weder der Umfang
	 * des Job-Stores noch das Alter eines Backups berechtigt zur Loeschung.
	 */
	private function evict_to_limit() {
		$this->mutate_jobs(
			function ( $jobs ) {
				$need = count( $jobs ) - self::MAX_JOBS;
				if ( $need <= 0 ) {
					return null;
				}

				$removed = 0;
				foreach ( $jobs as $id => $job ) {
					$metadata_only = 'packages' === ( $job['format'] ?? '' )
						? ! empty( $job['transfer_cleanup_finished'] )
						: 'failed' === $job['status'] && empty( $job['file'] );
					if ( ! $metadata_only ) {
						continue;
					}

					unset( $jobs[ $id ] );
					if ( ++$removed === $need ) {
						break;
					}
				}
				return $removed ? $jobs : null;
			}
		);
	}

	/**
	 * Eigene DB-Verbindung fuer Options-CAS und Lock: getrennt von der
	 * Snapshot-Verbindung des Exports, waehrend dort ein offenes
	 * MYSQLI_USE_RESULT-Resultset laeuft (Heartbeat).
	 *
	 * @var mysqli|null
	 */
	private $cas_connection = null;

	/**
	 * Getrennte Verbindung fuer Options-CAS/Lock.
	 *
	 * @return mysqli|false
	 */
	private function cas_dbh() {
		global $wpdb;

		if ( $this->cas_connection instanceof mysqli ) {
			if ( $this->cas_connection->ping() ) {
				return $this->cas_connection;
			}

			$this->cas_connection->close();
			$this->cas_connection = null;
		}

		$host   = $wpdb->dbhost;
		$port   = null;
		$socket = null;

		// DB_HOST-Parsing inkl. IPv6 in eckigen Klammern ("[::1]:3306")
		// und Socket-Angaben (":/var/run/mysqld/mysqld.sock").
		if ( 0 === strpos( $host, '[' ) ) {
			$close = strpos( $host, ']' );

			if ( false !== $close ) {
				$full = $host;
				$host = substr( $host, 0, $close + 1 );
				$tail = substr( $full, $close + 1 );

				if ( 0 === strpos( $tail, ':' ) ) {
					$port = (int) substr( $tail, 1 );
				} elseif ( '' !== $tail && '/' === $tail[0] ) {
					$socket = substr( $tail, 1 );
				}
			}
		} elseif ( false !== strpos( $host, ':' ) ) {
			list( $host, $tail ) = explode( ':', $host, 2 );

			if ( is_numeric( $tail ) ) {
				$port = (int) $tail;
			} else {
				$socket = $tail;
			}
		}

		// Verbindungsflags uebernehmen (z. B. MYSQLI_CLIENT_SSL fuer
		// erzwungenes DB-TLS), damit die separate Verbindung dieselben
		// Sicherheitseigenschaften wie WordPress' Verbindung hat. Der
		// Konstruktor nimmt keine Flags – daher mysqli_init() +
		// real_connect() mit siebtem Argument.
		$flags = 0;

		if ( defined( 'WP_BACKUP_API_DB_FLAGS' ) ) {
			$flags = (int) WP_BACKUP_API_DB_FLAGS;
		} elseif ( defined( 'MYSQL_CLIENT_FLAGS' ) ) {
			$flags = (int) MYSQL_CLIENT_FLAGS;
		}

		$conn = @new mysqli();

		if ( ! $conn->real_connect( $host, $wpdb->dbuser, $wpdb->dbpassword, $wpdb->dbname, $port, $socket, $flags ) ) {
			return false;
		}

		$charset = ! empty( $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';

		if ( ! $conn->set_charset( $charset ) ) {
			$conn->close();
			return false;
		}

		$this->cas_connection = $conn;

		return $conn;
	}

	/**
	 * Liest den Lock-Wert direkt ueber die getrennte Verbindung – auch
	 * die Lese-Seite darf nicht auf die Exportverbindung mit offenem
	 * Resultset angewiesen sein.
	 *
	 * @return array Lock-Wert.
	 */
	private function lock_read() {
		return $this->read_array_option( self::OPTION_LOCK );
	}

	/**
	 * Liest eine Array-Option ohne Cache ueber die getrennte Verbindung.
	 *
	 * @param string $option Optionsname.
	 * @return array
	 */
	private function read_array_option( $option ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return array();
		}

		$name = $dbh->real_escape_string( $option );
		$res  = $dbh->query( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '{$name}' LIMIT 1" );

		if ( ! $res ) {
			return array();
		}

		$row  = $res->fetch_row();
		$res->free();

		$value = $row ? maybe_unserialize( $row[0] ) : null;
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Compare-and-swap-loeschen einer Option (eine atomare Operation,
	 * bytegenauer Vergleich des erwarteten Werts).
	 *
	 * @param string $name     Optionsname.
	 * @param mixed  $expected Bisheriger Wert (wie von get_option).
	 *
	 * @return bool
	 */
	private function cas_delete_option( $name, $expected ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return false;
		}

		$table  = $wpdb->options;
		$name_s = $dbh->real_escape_string( $name );
		$old_s  = $dbh->real_escape_string( maybe_serialize( $expected ) );

		$deleted = $dbh->query( "DELETE FROM {$table} WHERE option_name = '{$name_s}' AND BINARY option_value = '{$old_s}'" );

		if ( false === $deleted ) {
			return false;
		}

		$affected = (int) $dbh->affected_rows;

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return $affected > 0;
	}

	/**
	 * Compare-and-swap auf eine Option.
	 *
	 * @param string $name         Optionsname.
	 * @param mixed  $expected     Bisheriger Wert (wie von get_option).
	 * @param mixed  $new          Neuer Wert.
	 * @param bool   $allow_insert Erlaubt INSERT, wenn die Option fehlt
	 *                             (Lock-Heartbeat: nein – geloeschter
	 *                             Lock wird nicht wieder angelegt).
	 *
	 * @return bool true bei erfolgreichem CAS.
	 */
	private function cas_option( $name, $expected, $new, $allow_insert = true ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return false;
		}

		$table  = $wpdb->options;
		$name_s = $dbh->real_escape_string( $name );
		$new_s  = $dbh->real_escape_string( maybe_serialize( $new ) );
		$old_s  = $dbh->real_escape_string( maybe_serialize( $expected ) );

		$updated = $dbh->query( "UPDATE {$table} SET option_value = '{$new_s}' WHERE option_name = '{$name_s}' AND BINARY option_value = '{$old_s}'" );

		if ( false === $updated ) {
			return false;
		}

		// mysqli::query() liefert bei UPDATE/DELETE true – auch bei null
		// betroffenen Zeilen; erst affected_rows entscheidet.
		$affected = (int) $dbh->affected_rows;

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( $affected > 0 ) {
			return true;
		}

		$exists = $dbh->query( "SELECT option_id FROM {$table} WHERE option_name = '{$name_s}' LIMIT 1" );

		if ( ! $exists ) {
			return false;
		}

		$found = (bool) $exists->fetch_row();
		$exists->free();

		// Insert nur im ausdruecklich erwarteten Zustand "Option fehlt"
		// und nur wenn der Aufrufer ihn zulaesst (Lock-Heartbeat: nein).
		if ( $found || ! $allow_insert ) {
			return false;
		}

		return $this->cas_insert_option( $name, $new );
	}

	/**
	 * Legt eine fehlende Option an.
	 *
	 * @param string $name Optionsname.
	 * @param mixed  $new  Neuer Wert.
	 *
	 * @return bool
	 */
	private function cas_insert_option( $name, $new ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return false;
		}

		$name_s = $dbh->real_escape_string( $name );
		$new_s  = $dbh->real_escape_string( maybe_serialize( $new ) );

		$inserted = $dbh->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('{$name_s}', '{$new_s}', 'no')" );

		if ( false === $inserted ) {
			return false;
		}

		$affected = (int) $dbh->affected_rows;

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return $affected > 0;
	}

	/**
	 * Einzelnen Job mergen und speichern.
	 *
	 * @param string $job_id Job-ID.
	 * @param array  $data   Zu mergende Felder.
	 *
	 * @return bool
	 */
	private function update_job( $job_id, $data ) {
		return $this->mutate_jobs(
			function ( $jobs ) use ( $job_id, $data ) {
				if ( ! isset( $jobs[ $job_id ] ) ) {
					return null;
				}

				$jobs[ $job_id ] = array_merge( $jobs[ $job_id ], $data );

				return $jobs;
			}
		);
	}

	/**
	 * Job per ID suchen.
	 *
	 * @param string $id Job-ID.
	 *
	 * @return array|null
	 */
	private function find_job( $id ) {
		$jobs = self::get_jobs();

		return isset( $jobs[ $id ] ) ? $jobs[ $id ] : null;
	}

	/**
	 * JSON-Darstellung eines Jobs (ohne interne Pfade).
	 *
	 * @param array $job Job.
	 *
	 * @return array
	 */
	public static function job_to_response( $job ) {
		$file = isset( $job['file'] ) ? $job['file'] : '';

		return array(
			'id'          => $job['id'],
			'status'      => $job['status'],
			'format'      => $job['format'] ?? 'zip',
			'file_name'   => $file ? basename( $file ) : null,
			'bytes'       => isset( $job['bytes'] ) ? (int) $job['bytes'] : 0,
			'checksum'    => isset( $job['checksum'] ) ? $job['checksum'] : null,
			'created_at'  => isset( $job['created_at'] ) ? (int) $job['created_at'] : 0,
			'started_at'  => isset( $job['started_at'] ) ? (int) $job['started_at'] : 0,
			'finished_at' => isset( $job['finished_at'] ) ? (int) $job['finished_at'] : 0,
			'error'       => isset( $job['error'] ) ? $job['error'] : null,
		);
	}

	/* ---------------------------------------------------------------------
	 * Lock
	 * ------------------------------------------------------------------- */

	/**
	 * Haelt der Lock einen anderen (noch lebenden) Job?
	 *
	 * Ein lebender Worker wird nicht allein nach Zeitablauf geloest:
	 * entscheidet der frische "running"-Status des Halterjobs.
	 *
	 * @param array  $lock   Lock-Wert.
	 * @param string $job_id Eigene Job-ID.
	 * @param string $token  Eigener Worker-Token.
	 * @param int    $now    Zeitstempel.
	 *
	 * @return bool
	 */
	private function lock_holds_another( $lock, $job_id, $token, $now ) {
		if ( empty( $lock['job'] ) ) {
			return false;
		}

		if ( $lock['job'] === $job_id ) {
			// Gleicher Job, anderer Worker: nur der Token-Eigentuemer
			// darf ihn uebernehmen.
			if ( isset( $lock['token'] ) && $lock['token'] === $token ) {
				return false;
			}
		}

		return $this->holder_job_alive( $lock, $now );
	}

	/**
	 * Laeuft der Halterjob noch?
	 *
	 * Ein Holder gilt als lebendig, solange seit dem letzten Nachweis
	 * (Lock-Heartbeat, notfalls Startzeit) die Schonfrist verstrichen
	 * ist – das Alter des Locks allein gibt ihn nicht her. Ein Worker
	 * mit laufendem Heartbeat wird daher nie ueberholt.
	 *
	 * @param array $lock Lock-Wert.
	 * @param int   $now  Zeitstempel.
	 *
	 * @return bool
	 */
	private function holder_job_alive( $lock, $now ) {
		$jobs   = self::get_jobs();
		$holder = isset( $jobs[ $lock['job'] ] ) ? $jobs[ $lock['job'] ] : null;

		if ( ! $holder ) {
			return false;
		}

		if ( 'running' === $holder['status'] ) {
			return $this->worker_alive( $lock, $holder, $now );
		}

		if ( 'pending' === $holder['status'] ) {
			// Fenster vor running: ein frisch erworbener Lock haelt den
			// Halter, solange der Lock Nachweis liefert.
			$evidence = ! empty( $lock['ts'] ) ? (int) $lock['ts'] : 0;

			return $evidence && ( $now - $evidence ) < self::LOCK_TTL;
		}

		return false;
	}

	/**
	 * Laeuft der Worker zum Halterjob tatsaechlich?
	 *
	 * Die Ausfuehrungssperre (flock im Speicherverzeichnis) entscheidet:
	 * haelt ein Runner den Handle, laeuft ein Worker – auch nach
	 * RUNNING_GRACE und bei blockierenden close()/hash_file()-Aufrufen.
	 * Stirbt der Prozess, gibt das OS den Lock frei. Ohne gehaltene
	 * Sperre: Nachweis-frische Schonfrist; das tatsaechliche Ende
	 * signalisiert der Statuswechsel.
	 *
	 * @param array $lock Lock-Wert.
	 * @param array $job  Halterjob.
	 * @param int   $now  Zeitstempel.
	 *
	 * @return bool
	 */
	private function worker_alive( $lock, $job, $now ) {
		// Ausfuehrungssperre (gemeinschaftlich pro Website): 'held' mit
		// passender Ausfuehrungs-Identität = Worker laeuft (unabhaengig
		// von PID-Wiederverwendung, Host oder Lock-Alter, auch bei
		// blockierenden close()/hash_file()-Aufrufen). 'error' = nicht
		// pruefbar → keine Übernahme. 'free' = kein Worker aktiv →
		// Nachweis-Schonfrist; das tatsaechliche Ende signalisiert der
		// Statuswechsel.
		$probe = $this->probe_execution_lock();

		if ( 'error' === $probe ) {
			return true;
		}

		if ( 'held' === $probe ) {
			$holder = $this->execution_lock_holder();

			if ( is_array( $holder ) && isset( $holder['job'] ) && isset( $job['id'] ) && $holder['job'] === $job['id'] ) {
				return true;
			}

			// Andere Ausfuehrung haelt die Sperre: dieser Worker laeuft
			// nicht mehr; Schonfrist als Ersatznachweis.
		}

		$is_ours = is_array( $lock )
			&& isset( $lock['job'] )
			&& isset( $job['id'] )
			&& $lock['job'] === $job['id'];

		$evidence = $is_ours && ! empty( $lock['ts'] )
			? (int) $lock['ts']
			: ( isset( $job['started_at'] ) ? (int) $job['started_at'] : 0 );

		return $evidence && ( $now - $evidence ) < self::RUNNING_GRACE;
	}

	/**
	 * Lock atomar fuer einen Job mit eindeutigem Worker-Token setzen.
	 *
	 * Liest den Lock frisch, prueft ihn und schreibt ihn per CAS –
	 * ein zwischenzeitlich gesetzter Lock wird nie ueberschrieben.
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param int    $ts     Zeitstempel.
	 *
	 * @return bool
	 */
	private function try_acquire_lock( $job_id, $token, $ts ) {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			wp_cache_delete( self::OPTION_LOCK, 'options' );

			$lock = $this->lock_read();

			if ( ! is_array( $lock ) ) {
				$lock = array();
			}

			if ( $this->lock_holds_another( $lock, $job_id, $token, $ts ) ) {
				return false;
			}

			if (
				$this->cas_option(
					self::OPTION_LOCK,
					$lock,
					array(
						'job'   => $job_id,
						'token' => $token,
						'ts'    => $ts,
						'host'  => self::host_name(),
						'pid'   => getmypid(),
					)
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Host-Kennung fuer die Prozess-Lebendigkeitspruefung.
	 *
	 * @return string
	 */
	private static function host_name() {
		return function_exists( 'php_uname' ) ? php_uname( 'n' ) : '';
	}

	/**
	 * Lock nur freigeben, wenn dieser Worker der Eigentümer ist –
	 * eine einzige atomare, tokengebundene Operation, damit ein
	 * zwischenzeitlich uebernommener Lock nicht verloren geht.
	 *
	 * @param string $token Worker-Token.
	 */
	private function release_lock( $token ) {
		$lock = $this->lock_read();

		if ( ! is_array( $lock ) || empty( $lock['token'] ) || $lock['token'] !== $token ) {
			return;
		}

		$this->cas_delete_option( self::OPTION_LOCK, $lock );
	}

	/**
	 * Lock-Heartbeat: Laengert die Frist des eigenen Locks, damit ein
	 * tatsaechlich laufender Worker nicht allein nach Zeitablauf
	 * ueberholt wird.
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param string|null $phase Neue Phase, falls sie sich aendert.
	 *
	 * @return bool false, wenn die Ownership verloren ging.
	 */
	private function touch_lock( $job_id, $token, $phase = null ) {
		$lock = $this->lock_read();

		if ( ! is_array( $lock ) || empty( $lock['token'] ) || $lock['token'] !== $token ) {
			return false;
		}

		// Laufzaehler 'n': bei zwei Erneuerungen in derselben Sekunde
		// bliebe der Wert sonst identisch und der CAS liefe ins Leere.
		// Host/Pid bleiben erhalten (Prozess-Lebendigkeitspruefung).
		$next = array(
			'job'   => $job_id,
			'token' => $token,
			'ts'    => time(),
			'n'     => ( isset( $lock['n'] ) ? (int) $lock['n'] : 0 ) + 1,
			'host'  => isset( $lock['host'] ) ? $lock['host'] : self::host_name(),
			'pid'   => isset( $lock['pid'] ) ? $lock['pid'] : getmypid(),
		);

		$phase = $phase ?? ( $lock['phase'] ?? null );
		if ( null !== $phase ) {
			$next['phase'] = $phase;
		}

		// Geloeschter Lock wird nicht per INSERT wieder angelegt.
		return $this->cas_option( self::OPTION_LOCK, $lock, $next, false );
	}

	/* ---------------------------------------------------------------------
	 * Backup-Start / Runner
	 * ------------------------------------------------------------------- */

	/**
	 * Startet ein Backup oder liefert das laufende/offene zurueck
	 * (idempotent). Verwaiste Jobs werden nachgeplant oder auf failed
	 * gesetzt.
	 *
	 * @return array|null{job:array,created:bool}|null bei Speicherfehler.
	 */
	public function start_backup( $format = 'zip' ) {
		$now            = time();
		$outcome        = null;
		$schedule_id    = null;
		$needs_schedule = false;

		$mutated = $this->mutate_jobs(
			function ( $jobs ) use ( $now, $format, &$outcome, &$schedule_id, &$needs_schedule ) {
				foreach ( $jobs as $id => $job ) {
					$status = isset( $job['status'] ) ? $job['status'] : '';
					if ( 'packages' === ( $job['format'] ?? '' ) ) {
						if ( in_array( $status, array( 'pending', 'running' ), true )
							|| ( 'packages' === $format && 'completed' === $status && empty( $job['transfer_cleanup_finished'] ) ) ) {
							$outcome = array( 'job' => $job, 'created' => false );
							return null;
						}
						continue;
					}

					if ( 'pending' === $status ) {
						$created = isset( $job['created_at'] ) ? (int) $job['created_at'] : $now;
						$age     = $now - $created;

						if ( $age < self::PENDING_FRESH ) {
							$outcome = array(
								'job'     => $job,
								'created' => false,
							);
							return null;
						}

						if ( $age < self::PENDING_STALE ) {
							// Vermutlich hat der Loopback/Cron nicht gegriffen:
							// separater Nachplanungs-Zeitstempel (created_at
							// bleibt fuer die 24-Stunden-Grenze massgeblich).
							$jobs[ $id ]['rescheduled_at'] = $now;
							$schedule_id                   = $id;
							$needs_schedule                = true;
							$outcome                       = array(
								'job'     => $job,
								'created' => false,
							);
							return $jobs;
						}

						$jobs[ $id ]['status']      = 'failed';
						$jobs[ $id ]['error']       = __( 'Backup wurde nie gestartet (WP-Cron/Loopback fehlgeschlagen).', 'wp-backup-api' );
						$jobs[ $id ]['finished_at'] = $now;
						continue;
					}

					if ( 'running' === $status ) {
						// Wiederaufnahme an das tatsaechliche Ende des
						// Halters gekoppelt: Prozess-Lebendigkeitspruefung
						// auf demselben Host, sonst Nachweis-Schonfrist.
						$lock = $this->lock_read();

						if ( $this->worker_alive( $lock, $job, $now ) ) {
							$outcome = array(
								'job'     => $job,
								'created' => false,
							);
							return null;
						}

						$jobs[ $id ]['status']      = 'failed';
						$jobs[ $id ]['error']       = __( 'Backup-Lauf unterbrochen (kein aktiver Runner).', 'wp-backup-api' );
						$jobs[ $id ]['finished_at'] = $now;
					}
				}

				$job_id           = wp_generate_uuid4();
				$jobs[ $job_id ]  = array(
					'id'             => $job_id,
					'status'         => 'pending',
					'format'         => $format,
					'file'           => '',
					'bytes'          => 0,
					'checksum'       => '',
					'created_at'     => $now,
					'rescheduled_at' => 0,
					'started_at'     => 0,
					'finished_at'    => 0,
					'error'          => '',
				);
				if ( 'packages' === $format ) {
					$jobs[ $job_id ]['wordpress_version'] = get_bloginfo( 'version' );
					$jobs[ $job_id ]['php_version']       = PHP_VERSION;
				}

				$schedule_id    = $job_id;
				$needs_schedule = 'zip' === $format;
				$outcome        = array(
					'job'     => $jobs[ $job_id ],
					'created' => true,
				);

				return $jobs;
			}
		);

		if ( ! $mutated || null === $outcome ) {
			return null;
		}

		$this->evict_to_limit();

		if ( $needs_schedule && $schedule_id ) {
			$scheduled = wp_schedule_single_event( $now, self::CRON_HOOK, array( $schedule_id ) );

			// Kein Event und kein bestehendes Event: der Start waere
			// aussichtslos – Job nachvollziehbar fehlgehen lassen.
			if ( ! $scheduled && ! wp_next_scheduled( self::CRON_HOOK, array( $schedule_id ) ) ) {
				$this->update_job(
					$schedule_id,
					array(
						'status'      => 'failed',
						'error'       => __( 'Cron-Event konnte nicht geplant werden.', 'wp-backup-api' ),
						'finished_at' => $now,
					)
				);

				return null;
			}

			$this->kick_cron();
		}

		if ( ! wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
			wp_schedule_event( $now + HOUR_IN_SECONDS, 'weekly', self::CLEANUP_CRON_HOOK );
		}

		return $outcome;
	}

	/**
	 * Stoesst einen nicht-blockierenden WP-Cron-Lauf an, damit das
	 * Backup ohne weiteren Seitenaufruf startet. Schlaegt der Loopback
	 * fehl, greift der reguläre WP-Cron (siehe README).
	 */
	private function kick_cron() {
		wp_remote_post(
			site_url( 'wp-cron.php' ),
			array(
				'blocking'  => false,
				'timeout'   => 0.01,
				'sslverify' => apply_filters( 'https_local_ssl_verify', true ),
			)
		);
	}

	/**
	 * Fuehrt ein geplantes Backup aus (WP-Cron-Handler).
	 *
	 * @param string $job_id Job-ID.
	 */
	public function run_job( $job_id ) {
		$job = $this->find_job( $job_id );

		if ( ! $job || 'pending' !== $job['status'] || 'packages' === ( $job['format'] ?? '' ) ) {
			return;
		}

		$now   = time();
		$token = bin2hex( random_bytes( 8 ) );

		// Ausfuehrungssperre (flock, pro Job-Datei) an die konkrete
		// Prozessausfuehrung binden: Start nur mit tatsächlich
		// gehaltenem Handle, Freigabe per finally – bei Prozessabbruch
		// gibt das OS den Lock frei.
		$handle = $this->open_execution_lock( $job_id, $token );

		if ( ! $handle ) {
			if ( null === $handle ) {
				error_log( 'WP Backup API: Ausfuehrungssperre fuer Job ' . $job_id . ' nicht verfuegbar (Speicherpfad).' );
			}

			$this->reschedule_job( $job_id, 60 );
			return;
		}

		$this->execution_lock = $handle;
		$this->execution_job  = $job_id;

		try {
			$this->run_job_locked( $job_id, $token, $now );
		} finally {
			$this->release_execution_lock();
		}

		// Abgleich erst NACH der Freigabe: sonst blockiert die eigene
		// Dateisperre den Reconcile und alle Vormerkungen würden
		// uebersprungen.
		$this->run_cleanup();
	}

	/**
	 * Runner-Body unter gehaltener Ausfuehrungssperre.
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param int    $now    Zeitstempel.
	 */
	private function run_job_locked( $job_id, $token, $now ) {
		if ( ! $this->try_acquire_lock( $job_id, $token, $now ) ) {
			$this->reschedule_job( $job_id, 60 );
			return;
		}

		// pending -> running erst NACH dem Lock-Erwerb, atomar und
		// token-gebunden: ein verzögerter zweiter Callback darf einen
		// abgeschlossenen Job nicht wieder auf running setzen. Bestaetigt
		// wird der Übergang nur ueber den anschließend gelesenen
		// Zustand (nicht ueber einen im Mutator gesetzten Marker).
		$moved = $this->mutate_jobs(
			function ( $jobs ) use ( $job_id, $token, $now ) {
				if ( ! isset( $jobs[ $job_id ] ) || 'pending' !== $jobs[ $job_id ]['status'] ) {
					return null;
				}

				$jobs[ $job_id ] = array_merge(
					$jobs[ $job_id ],
					array(
						'status'     => 'running',
						'started_at' => $now,
						'worker'     => $token,
					)
				);

				return $jobs;
			}
		);

		$after = $this->find_job( $job_id );

		if (
			! $moved
			|| ! $after
			|| 'running' !== $after['status']
			|| ! isset( $after['worker'] )
			|| $after['worker'] !== $token
		) {
			$this->release_lock( $token );
			return;
		}

		$heartbeat = function ( $phase ) use ( $job_id, $token ) {
			$jobs = $this->read_array_option( self::OPTION_JOBS );
			if ( ! empty( $jobs[ $job_id ]['cancel_requested'] ) ) {
				throw new RuntimeException( __( 'Backup im WordPress-Admin abgebrochen.', 'wp-backup-api' ) );
			}

			if ( ! $this->touch_lock( $job_id, $token, $phase ) ) {
				throw new RuntimeException( 'Lock-Ownership verloren – Runner stoppt.' );
			}
		};

		try {
			$archiver = new WP_Backup_Api_Archiver();
			$result   = $archiver->create( $job_id, $heartbeat );

			$completed = array(
				'status'      => 'completed',
				'file'        => $result['file'],
				'bytes'       => $result['bytes'],
				'checksum'    => $result['checksum'],
				'finished_at' => time(),
				'error'       => '',
			);

			// Exklusivitaet gilt bis zur Veroeffentlichung: Abgleich
			// wird VOR dem Versuch dauerhaft vorgemerkt, der Abschluss
			// atomar gegen den Lock veroeffentlicht.
			$published = $this->publish_with_reconcile( $job_id, $token, $completed );

			if ( false === $published ) {
				$jobs = $this->read_array_option( self::OPTION_JOBS );
				if ( ! empty( $jobs[ $job_id ]['cancel_requested'] ) ) {
					throw new RuntimeException( __( 'Backup im WordPress-Admin abgebrochen.', 'wp-backup-api' ) );
				}

				throw new RuntimeException( 'Veroeffentlichung sicher fehlgeschlagen – Archiv verworfen.' );
			}

			if ( null === $published ) {
				error_log( 'WP Backup API: Commit-Ausgang fuer Job ' . $job_id . ' weiterhin unklar – Abgleich bleibt vorgemerkt.' );
			}
		} catch ( Throwable $e ) {
			$published = $this->publish_with_reconcile(
				$job_id,
				$token,
				array(
					'status'      => 'failed',
					'finished_at' => time(),
					'error'       => $e->getMessage(),
				)
			);

			if ( true !== $published ) {
				error_log( 'WP Backup API: Abschlusstransition (failed) unklar oder fehlgeschlagen fuer Job ' . $job_id );
			}
		}

		$this->release_lock( $token );
	}

	/**
	 * Veroeffentlicht einen Abschluss mit dauerhaftem Abgleich:
	 * vormerken (pro Job UND Worker), veroeffentlichen, bei unklarem
	 * Commit nur den Abgleich wiederholen, danach den Abgleich-Datensatz
	 * aufloesen oder das Archiv gezielt entfernen. (Schreibvorgang wird
	 * bestaetigt.)
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param array  $data   Abschlussspalten.
	 *
	 * @return bool|null true/false/null wie publish_job().
	 */
	private function publish_with_reconcile( $job_id, $token, $data ) {
		$name = $this->pending_option( self::pending_key( $job_id, $token ) );

		// Ohne bestaetigte Vormerkung kein Commit-Versuch.
		$record = $this->mark_pending_publish( $name, $job_id, $token, $data );

		if ( false === $record ) {
			if ( ! empty( $data['file'] ) ) {
				try {
					$archiver = new WP_Backup_Api_Archiver();
					$archiver->delete_archive( $data['file'] );
				} catch ( Throwable $e ) {
					error_log( 'WP Backup API: Vorzeitige Loeschung fehlgeschlagen: ' . $e->getMessage() );
				}
			}

			return false;
		}

		$published = $this->publish_job( $job_id, $token, $data );

		// Weiterhin unklar: NUR den Abgleich wiederholen (nachsichtig –
		// ein spater eintreffender Commit darf nicht als Fehlschlag
		// gewertet werden).
		for ( $retry = 0; null === $published && $retry < 2; $retry++ ) {
			$published = $this->verify_published( $job_id, $token, $data, true );
		}

		if ( true === $published ) {
			// Verwaistes Archivpfad eines gescheiterten Laufs: Vormerkung
			// bleibt bis zur bestaetigten Dateilöschung bestehen.
			$orphan = 'failed' === ( isset( $data['status'] ) ? $data['status'] : '' )
				&& is_array( $record )
				&& ! empty( $record['file'] );

			if ( ! $orphan ) {
				$this->clear_pending_publish( $name );
			}

			return true;
		}

		if ( false === $published ) {
			// Archivpfad auch dann beruecksichtigen, wenn er nur im
			// gemergten Abgleich-Datensatz steht (failed nach
			// fehlgeschlagenem Loeschversuch).
			$file = ! empty( $data['file'] )
				? $data['file']
				: ( is_array( $record ) && ! empty( $record['file'] ) ? $record['file'] : '' );

			if ( '' !== $file ) {
				try {
					$archiver = new WP_Backup_Api_Archiver();
					$removed  = $archiver->delete_archive( $file );

					if ( 'deleted' !== $removed && 'missing' !== $removed ) {
						error_log( 'WP Backup API: Verworfen-Archiv nicht geloescht (' . $removed . '): ' . $file );
						return false; // Datensatz bewahrt den Archivpfad.
					}
				} catch ( Throwable $e ) {
					error_log( 'WP Backup API: Verworfen-Loeschung fehlgeschlagen: ' . $e->getMessage() );
					return false;
				}
			}

			$this->clear_pending_publish( $name );
			return false;
		}

		// null: Datensatz und Archiv bleiben fuer den spaeteren Abgleich.
		return null;
	}

	/**
	 * Schluessel des Abgleich-Datensatzes (pro Job und Worker).
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 *
	 * @return string
	 */
	private static function pending_key( $job_id, $token ) {
		return $job_id . '|' . $token;
	}

	/**
	 * Optionsname eines Abgleich-Datensatzes.
	 *
	 * @param string $key Schluessel.
	 *
	 * @return string
	 */
	private function pending_option( $key ) {
		return self::OPTION_PENDING_PUBLISH . $key;
	}

	/**
	 * Merkelt den offenen Abgleich dauerhaft VOR dem Veroeffentlichungs-
	 * versuch – atomar pro Schluessel (eigene Option). Bei unvollstaendiger
	 * Vormerkung bleibt ein bereits gespeicherter Archivpfad erhalten.
	 *
	 * @param string $name    Optionsname.
	 * @param string $job_id  Job-ID.
	 * @param string $token   Worker-Token.
	 * @param array  $data    Abschlussspalten.
	 *
	 * @return array|false Datensatz bei bestaetigter Vormerkung, sonst false.
	 */
	private function mark_pending_publish( $name, $job_id, $token, $data ) {
		$record = array(
			'job'        => $job_id,
			'token'      => $token,
			'status'     => isset( $data['status'] ) ? $data['status'] : '',
			'file'       => isset( $data['file'] ) ? $data['file'] : '',
			'bytes'      => isset( $data['bytes'] ) ? (int) $data['bytes'] : 0,
			'checksum'   => isset( $data['checksum'] ) ? $data['checksum'] : '',
			'error'      => isset( $data['error'] ) ? $data['error'] : '',
			'created_at' => time(),
		);

		$existing = get_option( $name, null );

		// Archivpfad bis zur bestaetigten Loeschung erhalten.
		if ( is_array( $existing ) && ! empty( $existing['file'] ) && empty( $record['file'] ) ) {
			$record['file']     = $existing['file'];
			$record['bytes']    = isset( $existing['bytes'] ) ? (int) $existing['bytes'] : 0;
			$record['checksum'] = isset( $existing['checksum'] ) ? $existing['checksum'] : '';
		}

		$saved = update_option( $name, $record, false );

		if ( false === $saved ) {
			error_log( 'WP Backup API: Abgleich-Datensatz fuer Job ' . $job_id . ' konnte nicht gespeichert werden.' );
			return false;
		}

		return $record;
	}

	/**
	 * Entfernt genau einen Abgleich-Datensatz.
	 *
	 * @param string $name Optionsname.
	 */
	private function clear_pending_publish( $name ) {
		delete_option( $name );
	}

	/**
	 * Liest alle Abgleich-Datensätze (funktionsuebergreifend, frische
	 * Verbindung).
	 *
	 * @return array<string,array> Optionsname => Datensatz.
	 */
	private function pending_records() {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return array();
		}

		$prefix  = str_replace( '_', '\\_', $this->pending_option( '' ) );
		$res     = $dbh->query( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '{$prefix}%'" );
		$records = array();

		if ( $res ) {
			while ( $row = $res->fetch_row() ) {
				$value = maybe_unserialize( $row[1] );

				if ( is_array( $value ) && ! empty( $value['job'] ) ) {
					$records[ $row[0] ] = $value;
				}
			}

			$res->free();
		}

		return $records;
	}

	/* ---------------------------------------------------------------------
	 * Ausfuehrungssperre (flock)
	 * ------------------------------------------------------------------- */

	/**
	 * Pfad der Ausfuehrungssperre – EIN stabiler, gemeinsamer Pfad pro
	 * Website (Garantie "maximal ein paralleles Backup"), unabhaengig
	 * vom Archivverzeichnis: Konstante WP_BACKUP_API_LOCK_PATH, sonst
	 * gespeicherter Pfad, sonst WP_CONTENT_DIR. Ist der Pfad nicht
	 * erreichbar, dient kein anderer als Ersatz.
	 *
	 * @return string
	 */
	private function execution_lock_path() {
		if ( defined( 'WP_BACKUP_API_LOCK_PATH' ) ) {
			return untrailingslashit( (string) WP_BACKUP_API_LOCK_PATH );
		}

		$saved = get_option( 'wp_backup_api_lock_path', '' );

		if ( $saved ) {
			return untrailingslashit( $saved );
		}

		$path = WP_CONTENT_DIR . '/wp-backup-api.lock';

		update_option( 'wp_backup_api_lock_path', $path );

		return $path;
	}

	/**
	 * Uebernimmt die Ausfuehrungssperre (LOCK_EX | LOCK_NB) und schreibt
	 * die Ausfuehrungs-Identität (Job, Token) in die Sperre-Datei. Der
	 * Lock ist an die konkrete Prozessausfuehrung gebunden:
	 * PID-Wiederverwendung egal, Fremdhost ueber gemeinsames Dateisystem,
	 * blockierende Aufrufe gehalten bis einschliesslich Veroeffentlichung.
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 *
	 * @return resource|false|null Handle | belegt | nicht pruefbar.
	 */
	private function open_execution_lock( $job_id, $token ) {
		$path = $this->execution_lock_path();

		$handle = @fopen( $path, 'c' );

		if ( ! $handle ) {
			return null;
		}

		$would_block = null;

		if ( ! flock( $handle, LOCK_EX | LOCK_NB, $would_block ) ) {
			fclose( $handle );

			// PHP setzt $would_block bei echter Belegung auf 1; andere
			// Fehlschlaege sind nicht pruefbar.
			return 1 === (int) $would_block ? false : null;
		}

		// Identität der laufenden Ausfuehrungablesen.
		$contents = array(
			'job'   => $job_id,
			'token' => $token,
			'ts'    => time(),
		);

		ftruncate( $handle, 0 );
		fputs( $handle, (string) json_encode( $contents ) );
		fflush( $handle );

		return $handle;
	}

	/**
	 * Gibt die Ausfuehrungssperre frei.
	 */
	private function release_execution_lock() {
		if ( is_resource( $this->execution_lock ) ) {
			flock( $this->execution_lock, LOCK_UN );
			fclose( $this->execution_lock );
		}

		$this->execution_lock = null;
		$this->execution_job  = null;
	}

	/**
	 * Drei-Zustands-Pruefung der Ausfuehrungssperre: 'held' (echte
	 * Belegung, ueber $would_block unterschieden), 'free' (frei) oder
	 * 'error' (nicht pruefbar).
	 *
	 * @return string
	 */
	private function probe_execution_lock() {
		$path = $this->execution_lock_path();

		$handle = @fopen( $path, 'c' );

		if ( ! $handle ) {
			return 'error';
		}

		$would_block = null;
		$free        = flock( $handle, LOCK_EX | LOCK_NB, $would_block );

		if ( $free ) {
			flock( $handle, LOCK_UN );
			fclose( $handle );
			return 'free';
		}

		fclose( $handle );

		return 1 === (int) $would_block ? 'held' : 'error';
	}

	/**
	 * Liest die Identität der Sperre-Inhaber (Job/Token), wenn die
	 * Sperre belegt ist.
	 *
	 * @return array|false
	 */
	private function execution_lock_holder() {
		$path = $this->execution_lock_path();

		$handle = @fopen( $path, 'r' );

		if ( ! $handle ) {
			return false;
		}

		$would_block = null;

		if ( ! flock( $handle, LOCK_EX | LOCK_NB, $would_block ) ) {
			if ( 1 !== (int) $would_block ) {
				fclose( $handle );
				return false;
			}

			$contents = stream_get_contents( $handle );
			fclose( $handle );

			$parsed = json_decode( (string) $contents, true );

			return is_array( $parsed ) ? $parsed : false;
		}

		flock( $handle, LOCK_UN );
		fclose( $handle );

		return false;
	}

	/**
	 * Veroeffentlicht einen Job-Abschluss (completed/failed) atomar
	 * gegen den Lock: Lock-Eigentum (SELECT … FOR UPDATE) und der
	 * CAS-Schreibvorgang auf den Job-Store laufen in EINER
	 * Transaktion. Bei verlorenem Lock oder fremdem Worker wird nichts
	 * geschrieben.
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param array  $data   Zu mergende Felder.
	 *
	 * @return bool|null true bestaetigt, false sicher nicht gespeichert,
	 *                   null weiterhin unklar.
	 */
	private function publish_job( $job_id, $token, $data ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return false;
		}

		$options = $wpdb->options;
		$name_l  = $dbh->real_escape_string( self::OPTION_LOCK );
		$name_j  = $dbh->real_escape_string( self::OPTION_JOBS );

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$started_txn = $dbh->query( 'START TRANSACTION' );

			if ( false === $started_txn ) {
				// Ohne bestaetigten Transaktionsstart ist die Sperrwirkung
				// von FOR UPDATE nicht garantiert (InnoDB-Voraussetzung
				// siehe README).
				return false;
			}

			$lock_res = $dbh->query( "SELECT option_value FROM {$options} WHERE option_name = '{$name_l}' LIMIT 1 FOR UPDATE" );
			$lock     = array();

			if ( $lock_res ) {
				$row = $lock_res->fetch_row();
				$lock_res->free();

				if ( $row ) {
					$lock = maybe_unserialize( $row[0] );

					if ( ! is_array( $lock ) ) {
						$lock = array();
					}
				}
			}

			$ours = ! empty( $lock['token'] ) && $lock['token'] === $token;

			$jobs_res = $dbh->query( "SELECT option_value FROM {$options} WHERE option_name = '{$name_j}' LIMIT 1" );
			$jobs     = array();

			if ( $jobs_res ) {
				$row = $jobs_res->fetch_row();
				$jobs_res->free();

				if ( $row ) {
					$jobs = maybe_unserialize( $row[0] );

					if ( ! is_array( $jobs ) ) {
						$jobs = array();
					}
				}
			}

			if (
				! $ours
				|| ! isset( $jobs[ $job_id ] )
				|| 'running' !== $jobs[ $job_id ]['status']
				|| ! isset( $jobs[ $job_id ]['worker'] )
				|| $jobs[ $job_id ]['worker'] !== $token
				|| ( 'completed' === $data['status'] && ! empty( $jobs[ $job_id ]['cancel_requested'] ) )
			) {
				$dbh->query( 'ROLLBACK' );
				return false;
			}

			$new = $jobs;
			$new[ $job_id ] = array_merge( $new[ $job_id ], $data );

			$old_s = $dbh->real_escape_string( maybe_serialize( $jobs ) );
			$new_s = $dbh->real_escape_string( maybe_serialize( $new ) );

			$updated = $dbh->query( "UPDATE {$options} SET option_value = '{$new_s}' WHERE option_name = '{$name_j}' AND BINARY option_value = '{$old_s}'" );

			if ( false === $updated || 1 !== (int) $dbh->affected_rows ) {
				$dbh->query( 'ROLLBACK' );
				continue; // CAS-Konflikt: erneut versuchen.
			}

			$committed = $dbh->query( 'COMMIT' );

			if ( false === $committed ) {
				// Transaktion schliessen, damit die FOR-UPDATE-Sperre
				// faellt; dann Zustand auf frischer Verbindung pruefen.
				$dbh->query( 'ROLLBACK' );

				return $this->verify_published( $job_id, $token, $data, true );
			}

			wp_cache_delete( self::OPTION_JOBS, 'options' );
			wp_cache_delete( self::OPTION_LOCK, 'options' );
			wp_cache_delete( 'notoptions', 'options' );

			return true;
		}

		return false;
	}

	/**
	 * Prueft nach einem unklaren Commit-Ausgang, ob der Abschluss auf
	 * einer frischen Verbindung tatsaechlich gespeichert wurde.
	 *
	 * Drei Ausgaenge: true = bestaetigt gespeichert; false = sicher
	 * nicht gespeichert; null = weiterhin unklar (Kontrollabfrage
	 * selbst fehlgeschlagen).
	 *
	 * @param string $job_id Job-ID.
	 * @param string $token  Worker-Token.
	 * @param array  $data   Gespeicherte Abschlussspalten.
	 * @param bool   $lenient Bei unklarem Commit: Abweichung als 'null'
	 *                        (weiterhin unklar) statt 'false' werten.
	 *
	 * @return bool|null
	 */
	private function verify_published( $job_id, $token, $data, $lenient = false ) {
		if ( $this->cas_connection instanceof mysqli ) {
			$this->cas_connection->close();
			$this->cas_connection = null;
		}

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return null;
		}

		global $wpdb;

		$name_j = $dbh->real_escape_string( self::OPTION_JOBS );
		$res    = $dbh->query( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '{$name_j}' LIMIT 1" );

		if ( ! $res ) {
			return null;
		}

		$row  = $res->fetch_row();
		$jobs = array();

		$res->free();

		if ( $row ) {
			$jobs = maybe_unserialize( $row[0] );

			if ( ! is_array( $jobs ) ) {
				$jobs = array();
			}
		}

		wp_cache_delete( self::OPTION_JOBS, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( ! isset( $jobs[ $job_id ] ) ) {
			return false;
		}

		$job = $jobs[ $job_id ];

		$matches = isset( $data['status'] )
			&& $job['status'] === $data['status']
			&& isset( $job['worker'] )
			&& $job['worker'] === $token;

		// Ein bereits gespeicherter Abschluss desselben Workers fuer
		// dasselbe Archiv zaehlt als Erfolg.
		if ( $matches && isset( $data['file'] ) ) {
			$matches = isset( $job['file'] ) && $job['file'] === $data['file'];
		}

		if ( $matches ) {
			return true;
		}

		// Nach verlorenem Commit-Ergebnis kann eine frische SELECT-Abfrage
		// den alten Zustand sehen, waehrend der Server den Commit noch
		// abschliest – dann unklar statt Fehlschlag.
		return $lenient ? null : false;
	}

	/**
	 * Plant einen Pending-Job erneut.
	 *
	 * @param string $job_id Job-ID.
	 * @param int    $delay  Verzoegerung in Sekunden.
	 */
	private function reschedule_job( $job_id, $delay ) {
		if ( ! wp_schedule_single_event( time() + $delay, self::CRON_HOOK, array( $job_id ) ) ) {
			error_log( 'WP Backup API: Nachplanung fuer Job ' . $job_id . ' fehlgeschlagen.' );
		}
	}

	/**
	 * Gleicht alle ausstehenden Veroeffentlichungen ab (pro Job und
	 * Worker): bestaetigen (Eintrag verwerfen), sonst das Archiv gezielt
	 * entfernen und den Eintrag nur bei bestaetigter Loeschung werfen;
	 * weiterhin unklare Eintraege bleiben bestehen.
	 */
	private function reconcile_pending_publish() {
		$records = $this->pending_records();

		if ( empty( $records ) ) {
			return;
		}

		foreach ( $records as $name => $record ) {
			if ( ! is_array( $record ) || empty( $record['job'] ) ) {
				continue;
			}

			// Destruktiver Abgleich: Sperre erwerben und bis nach dem
			// frischen Lesen, der Löschung und dem Entfernen der
			// Vormerkung halten. Belegt = Worker arbeitet weiter; nicht
			// pruefbar = Eintrag behalten.
			$handle = $this->open_execution_lock( $record['job'], 'reconcile' );

			if ( ! $handle ) {
				continue;
			}

			try {
				$this->reconcile_record( $name, $record );
			} finally {
				$this->close_foreign_execution_lock( $handle );
			}
		}
	}

	/**
	 * Gleicht EINEN Abgleich-Datensatz in einer InnoDB-Transaktion ab:
	 * `SELECT … FOR UPDATE` auf der Job-Store-Zeile synchronisiert mit
	 * einer noch laufenden Veroeffentlichungstransaktion; die
	 * Loeschentscheidung (Archiv + Vormerkung) faellt unter demselben
	 * Hold. Bei Timeout/Lesefehler bleiben Archiv und Vormerkung
	 * erhalten.
	 *
	 * @param string $name   Optionsname der Vormerkung.
	 * @param array  $record Datensatz.
	 */
	private function reconcile_record( $name, $record ) {
		global $wpdb;

		$dbh = $this->cas_dbh();

		if ( ! $dbh ) {
			return;
		}

		$options  = $wpdb->options;
		$name_j   = $dbh->real_escape_string( self::OPTION_JOBS );
		$name_rec = $dbh->real_escape_string( $name );

		if ( false === $dbh->query( 'START TRANSACTION' ) ) {
			return;
		}

		$res = $dbh->query( "SELECT option_value FROM {$options} WHERE option_name = '{$name_j}' LIMIT 1 FOR UPDATE" );

		if ( ! $res ) {
			$dbh->query( 'ROLLBACK' );
			return;
		}

		$row  = $res->fetch_row();
		$res->free();

		$jobs = array();

		if ( $row ) {
			$jobs = maybe_unserialize( $row[0] );

			if ( ! is_array( $jobs ) ) {
				$jobs = array();
			}
		}

		// Vormerkung UNTER der Sperre erneut lesen: sie kann sich
		// zwischen Auflisten und Sperrerwerb geaendert oder geloescht
		// haben. Fehlt sie, wird nichts veroeffentlicht oder geloescht.
		$rec_res = $dbh->query( "SELECT option_value FROM {$options} WHERE option_name = '{$name_rec}' LIMIT 1 FOR UPDATE" );

		if ( ! $rec_res ) {
			$dbh->query( 'ROLLBACK' );
			return;
		}

		$rec_row = $rec_res->fetch_row();
		$rec_res->free();

		if ( ! $rec_row ) {
			// Vormerkung zwischenzeitlich geloescht: Transaktion
			// schliessen, damit die FOR-UPDATE-Sperre faellt.
			$dbh->query( 'ROLLBACK' );
			return;
		}

		$fresh = maybe_unserialize( $rec_row[0] );

		if ( ! is_array( $fresh ) || empty( $fresh['job'] ) ) {
			$dbh->query( 'ROLLBACK' );
			return;
		}

		$record = $fresh;

		$token  = isset( $record['token'] ) ? $record['token'] : '';
		$status = isset( $record['status'] ) ? $record['status'] : '';
		$file   = isset( $record['file'] ) ? $record['file'] : '';

		$job = isset( $jobs[ $record['job'] ] ) ? $jobs[ $record['job'] ] : null;

		// Veroeffentlichung ausstehend ODER Worker verschwunden: Wir
		// halten die Ausfuehrungssperre, ein aktiver Worker dieser
		// Ausfuehrung koennte sie also nicht halten – den offenen
		// Abschluss hier aufloesen (veroeffentlichen bzw. failed
		// setzen) statt ihn dauerhaft offen zu lassen.
		if (
			$job
			&& 'running' === $job['status']
			&& isset( $job['worker'] )
			&& '' !== $token
			&& $job['worker'] === $token
		) {
			if ( 'failed' === $status && '' !== $file ) {
				if ( ! $this->delete_archive_quietly( $file ) ) {
					$dbh->query( 'ROLLBACK' );
					return;
				}
			}

			// Vor jedem completed einen gueltigen Pfad verlangen und
			// pruefen, dass das Archiv im freigegebenen Speicher liegt
			// und Groesse sowie SHA-256 zur Vormerkung passen.
			if ( 'completed' === $status ) {
				$check = '' !== $file ? $this->verify_archive_file( $file, $record ) : false;

				if ( null === $check ) {
					// Voruebergehend nicht pruefbar: Vormerkung behalten.
					$dbh->query( 'ROLLBACK' );
					return;
				}

				if ( false === $check ) {
					// Nachweislich fehlend oder beschaedigt: Job sofort
					// auf failed setzen; Vormerkung mit Pfad bleibt fuer
					// spaetere Loeschversuche, wird erst bei bestaetigter
					// Dateilöschung entfernt.
					$error = '' === $file
						? __( 'Archivpfad fehlt in der Vormerkung.', 'wp-backup-api' )
						: __( 'Archiv fehlend oder beschaedigt (Groesse/SHA-256 weichend).', 'wp-backup-api' );

					$jobs[ $record['job'] ] = array_merge(
						$jobs[ $record['job'] ],
						array(
							'status'      => 'failed',
							'finished_at' => time(),
							'error'       => $error,
						)
					);

					$new_s = $dbh->real_escape_string( maybe_serialize( $jobs ) );

					if ( false === $dbh->query( "UPDATE {$options} SET option_value = '{$new_s}' WHERE option_name = '{$name_j}'" ) ) {
						$dbh->query( 'ROLLBACK' );
						return;
					}

					$removed = '' !== $file ? $this->delete_archive_quietly( $file ) : true;

					if ( $removed ) {
						if ( false === $dbh->query( "DELETE FROM {$options} WHERE option_name = '{$name_rec}'" ) ) {
							$dbh->query( 'ROLLBACK' );
							return;
						}
					}

					if ( ! $this->commit_transaction( $dbh ) ) {
						return;
					}

					$this->invalidate_pending_cache( $name );
					wp_cache_delete( self::OPTION_JOBS, 'options' );
					wp_cache_delete( 'notoptions', 'options' );
					return;
				}
			}

			$publish = array(
				'status'      => $status,
				'finished_at' => time(),
				'error'       => isset( $record['error'] ) ? $record['error'] : '',
			);

			if ( 'completed' === $status ) {
				$publish['file']     = $file;
				$publish['bytes']    = isset( $record['bytes'] ) ? (int) $record['bytes'] : 0;
				$publish['checksum'] = isset( $record['checksum'] ) ? $record['checksum'] : '';
			}

			$jobs[ $record['job'] ] = array_merge( $jobs[ $record['job'] ], $publish );

			$new_s = $dbh->real_escape_string( maybe_serialize( $jobs ) );

			if ( false === $dbh->query( "UPDATE {$options} SET option_value = '{$new_s}' WHERE option_name = '{$name_j}'" ) ) {
				$dbh->query( 'ROLLBACK' );
				return;
			}

			if ( false === $dbh->query( "DELETE FROM {$options} WHERE option_name = '{$name_rec}'" ) ) {
				$dbh->query( 'ROLLBACK' );
				return;
			}

			if ( ! $this->commit_transaction( $dbh ) ) {
				return;
			}

			$this->invalidate_pending_cache( $name );
			wp_cache_delete( self::OPTION_JOBS, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return;
		}

		$matches = $job
			&& isset( $job['status'] )
			&& $job['status'] === $status
			&& isset( $job['worker'] )
			&& '' !== $token
			&& $job['worker'] === $token;

		if ( $matches && '' !== $file ) {
			$matches = isset( $job['file'] ) && $job['file'] === $file;
		}

		if ( ! $matches ) {
			// Sicher nicht gespeichert (oder Job verschwunden): Archiv
			// gezielt entfernen, Vormerkung erst nach bestaetigter
			// Loeschung.
			if ( '' !== $file ) {
				if ( ! $this->delete_archive_quietly( $file ) ) {
					$dbh->query( 'ROLLBACK' );
					return;
				}
			}

			if ( false === $dbh->query( "DELETE FROM {$options} WHERE option_name = '{$name_rec}'" ) ) {
				$dbh->query( 'ROLLBACK' );
				return;
			}

			if ( ! $this->commit_transaction( $dbh ) ) {
				return; // Commit unklar: naechster Lauf prueft erneut.
			}

			$this->invalidate_pending_cache( $name );
			return;
		}

		// Bestaetigt gespeichert: verwaistes Archiv des gescheiterten
		// Laufs erst nach bestaetigter Loeschung freigeben.
		if ( 'failed' === $status && '' !== $file ) {
			if ( ! $this->delete_archive_quietly( $file ) ) {
				$dbh->query( 'ROLLBACK' );
				return;
			}
		}

		if ( false === $dbh->query( "DELETE FROM {$options} WHERE option_name = '{$name_rec}'" ) ) {
			$dbh->query( 'ROLLBACK' );
			return;
		}

		if ( ! $this->commit_transaction( $dbh ) ) {
			return;
		}

		$this->invalidate_pending_cache( $name );
	}

	/**
	 * Schliest eine Transaktion mit COMMIT ab; bei Fehlschlag oder
	 * unklarem Ergebnis wird zurueckgerollt, damit keine FOR-UPDATE-
	 * Sperre offen bleibt.
	 *
	 * @param object $dbh mysqli-Handle.
	 *
	 * @return bool true bei bestaetigtem Commit.
	 */
	private function commit_transaction( $dbh ) {
		$committed = $dbh->query( 'COMMIT' );

		if ( false === $committed ) {
			$dbh->query( 'ROLLBACK' );
			return false;
		}

		return true;
	}

	/**
	 * Prueft ein Archiv gegen seine Vormerkung: liegt es im
	 * freigegebenen Speicher und stimmen Groesse sowie SHA-256 ueberein?
	 *
	 * @param string $file   Pfad.
	 * @param array  $record Vormerkung mit bytes/checksum.
	 *
	 * @return bool|null true passend, false fehlend/beschaedigt,
	 *                   null voruebergehend nicht pruefbar.
	 */
	private function verify_archive_file( $file, $record ) {
		try {
			$archiver = new WP_Backup_Api_Archiver();
			$dir      = $archiver->storage_dir();
		} catch ( Throwable $e ) {
			return null;
		}

		$real_dir = realpath( $dir );

		if ( ! $real_dir ) {
			// Archivverzeichnis selbst nicht aufloesbar: nicht pruefbar.
			return null;
		}

		$real = realpath( $file );

		if ( $real ) {
			// Eindeutig fremder Pfad (Archivverzeichnis verlasst).
			if ( 0 !== strpos( $real, $real_dir . '/' ) ) {
				return false;
			}
		} else {
			// Aufloesung fehlgeschlagen: Fehlen erst bestaetigen, wenn
			// das Elternverzeichnis erfolgreich GELESEN wurde und der
			// Dateiname nicht darin vorkommt. Suchrechte oder
			// Dateisystemfehler lassen den Fall offen.
			$parent = realpath( dirname( $file ) );

			if ( ! $parent ) {
				return null;
			}

			$entries = @scandir( $parent );

			if ( false === $entries ) {
				return null;
			}

			return in_array( basename( $file ), $entries, true ) ? null : false;
		}

		if ( ! is_file( $real ) ) {
			return false;
		}

		$size = @filesize( $real );

		if ( false === $size ) {
			// Lesefehler: nicht pruefbar, nicht beschaedigt.
			return null;
		}

		$size = (int) $size;

		if ( $size !== (int) ( isset( $record['bytes'] ) ? $record['bytes'] : -1 ) ) {
			return false;
		}

		$checksum = @hash_file( 'sha256', $real );

		if ( false === $checksum || '' === $checksum ) {
			// Lesefehler: nicht pruefbar.
			return null;
		}

		if ( $checksum !== ( isset( $record['checksum'] ) ? $record['checksum'] : '' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Invalidiert den Options-Cache fuer eine Vormerkung.
	 *
	 * @param string $name Optionsname.
	 */
	private function invalidate_pending_cache( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Loescht ein Archiv und meldet nur die bestaetigten Ausgaenge
	 * 'deleted' und 'missing'.
	 *
	 * @param string $file Pfad.
	 *
	 * @return bool
	 */
	private function delete_archive_quietly( $file ) {
		try {
			$archiver = new WP_Backup_Api_Archiver();
			$removed  = $archiver->delete_archive( $file );

			if ( 'deleted' !== $removed && 'missing' !== $removed ) {
				error_log( 'WP Backup API: Reconcile-Archiv nicht geloescht (' . $removed . '): ' . $file );
				return false;
			}
		} catch ( Throwable $e ) {
			error_log( 'WP Backup API: Reconcile-Loeschung fehlgeschlagen: ' . $e->getMessage() );
			return false;
		}

		return true;
	}

	/**
	 * Schliest eine in reconcile erworbene Fremdsperre (nicht das
	 * eigene Ausfuehrungs-Handle).
	 *
	 * @param resource $handle Handle.
	 */
	private function close_foreign_execution_lock( $handle ) {
		if ( is_resource( $handle ) ) {
			flock( $handle, LOCK_UN );
			fclose( $handle );
		}
	}

	/** Gleicht unklare Archiv-Veroeffentlichungen ab. */
	public function run_cleanup() {
		$this->reconcile_pending_publish();
	}

	/* ---------------------------------------------------------------------
	 * REST-Routen
	 * ------------------------------------------------------------------- */

	/**
	 * Registriert die Endpunkte.
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/backups',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'route_start' ),
					'permission_callback' => array( $this, 'permission_callback' ),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'route_list' ),
					'permission_callback' => array( $this, 'permission_callback' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups/(?P<id>[A-Za-z0-9\-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'route_status' ),
					'permission_callback' => array( $this, 'permission_callback' ),
					'args'                => array(
						'id' => array(
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'route_delete' ),
					'permission_callback' => array( $this, 'permission_callback' ),
					'args'                => array(
						'id' => array(
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups/(?P<id>[A-Za-z0-9\-]+)/download',
			array(
				'methods'             => array( WP_REST_Server::READABLE, 'HEAD' ),
				'callback'            => array( $this, 'route_download' ),
				'permission_callback' => array( $this, 'permission_callback' ),
				'args'                => array(
					'id' => array(
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		$package_route = '/backups/(?P<id>[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})';
		foreach (
			array(
				'/step'                                              => array( WP_REST_Server::CREATABLE, 'route_package_step' ),
				'/confirm'                                           => array( WP_REST_Server::CREATABLE, 'route_package_confirm' ),
				'/parts/(?P<name>manifest\.json|database\.sql|part-[0-9]{6}\.bin)' => array( array( WP_REST_Server::READABLE, 'HEAD' ), 'route_package_download' ),
			) as $suffix => $route
		) {
			register_rest_route(
				self::REST_NAMESPACE,
				$package_route . $suffix,
				array(
					'methods'             => $route[0],
					'callback'            => array( $this, $route[1] ),
					'permission_callback' => array( $this, 'permission_callback' ),
				)
			);
		}
	}

	/**
	 * POST /backups
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_start( $request ) {
		$format = $request->get_param( 'format' ) ?? 'zip';
		if ( ! in_array( $format, array( 'zip', 'packages' ), true ) ) {
			return new WP_Error( 'wp_backup_api_format', __( 'Unbekanntes Backup-Format.', 'wp-backup-api' ), array( 'status' => 400 ) );
		}

		$result = $this->start_backup( $format );

		if ( null === $result ) {
			return new WP_Error(
				'wp_backup_api_store_busy',
				__( 'Job-Store konnte nicht geschrieben werden – bitte erneut versuchen.', 'wp-backup-api' ),
				array( 'status' => 500 )
			);
		}

		if ( $format !== ( $result['job']['format'] ?? 'zip' ) ) {
			return new WP_Error( 'wp_backup_api_format_busy', __( 'Ein Backup in einem anderen Format läuft bereits.', 'wp-backup-api' ), array( 'status' => 409 ) );
		}

		return new WP_REST_Response(
			array(
				'backup'  => self::job_to_response( $result['job'] ),
				'created' => $result['created'],
			),
			$result['created'] ? 201 : 200
		);
	}

	/**
	 * GET /backups (max. LIST_LIMIT Einträge, newest first).
	 *
	 * @return WP_REST_Response
	 */
	public function route_list() {
		$jobs = self::get_jobs();

		uasort(
			$jobs,
			function ( $a, $b ) {
				return ( isset( $b['created_at'] ) ? (int) $b['created_at'] : 0 )
					- ( isset( $a['created_at'] ) ? (int) $a['created_at'] : 0 );
			}
		);

		return new WP_REST_Response(
			array( 'backups' => array_values( array_map( array( __CLASS__, 'job_to_response' ), array_slice( $jobs, 0, self::LIST_LIMIT ) ) ) ),
			200
		);
	}

	/**
	 * GET /backups/{id}
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_status( $request ) {
		$url_params = $request->get_url_params();
		$id         = isset( $url_params['id'] ) ? sanitize_key( $url_params['id'] ) : '';
		$job        = $id ? $this->find_job( $id ) : null;

		if ( ! $job ) {
			return new WP_Error(
				'wp_backup_api_not_found',
				__( 'Backup nicht gefunden.', 'wp-backup-api' ),
				array( 'status' => 404 )
			);
		}

		$backup             = self::job_to_response( $job );
		$backup['progress'] = $this->job_progress( $job );

		return new WP_REST_Response(
			array( 'backup' => $backup ),
			200,
			array( 'Cache-Control' => 'private, no-store' )
		);
	}

	/**
	 * Liefert nur das Fortschrittssignal des zum Job passenden Workers.
	 *
	 * @param array $job Job.
	 * @return array|null
	 */
	private function job_progress( $job ) {
		if ( 'packages' === ( $job['format'] ?? '' ) && isset( $job['progress'] )
			&& in_array( $job['status'], array( 'pending', 'running' ), true ) ) {
			return $job['progress'];
		}

		if ( 'running' !== $job['status'] ) {
			return null;
		}

		$lock = $this->lock_read();
		if ( ( $lock['job'] ?? '' ) !== $job['id'] || empty( $lock['ts'] ) ) {
			return null;
		}

		return array(
			'phase'             => $lock['phase'] ?? null,
			'last_heartbeat_at' => (int) $lock['ts'],
		);
	}

	/**
	 * DELETE /backups/{id}
	 *
	 * Entfernt Archiv und Job-Eintrag eines abgeschlossenen Backups.
	 * n8n ruft dies nach gepruefter Ablage des Downloads auf der NAS auf.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_delete( $request ) {
		$url_params = $request->get_url_params();
		$id         = isset( $url_params['id'] ) ? sanitize_key( $url_params['id'] ) : '';
		$job        = $id ? $this->find_job( $id ) : null;

		if ( ! $job ) {
			return new WP_Error(
				'wp_backup_api_not_found',
				__( 'Backup nicht gefunden.', 'wp-backup-api' ),
				array( 'status' => 404 )
			);
		}

		if ( 'packages' === ( $job['format'] ?? '' ) ) {
			return new WP_Error( 'wp_backup_api_confirm_required', __( 'Paket-Backups erfordern eine Bestätigung der geprüften Übertragung.', 'wp-backup-api' ), array( 'status' => 409 ) );
		}

		if ( in_array( $job['status'], array( 'pending', 'running' ), true ) ) {
			return new WP_Error(
				'wp_backup_api_not_ready',
				__( 'Backup laeuft noch – geloescht werden kann erst nach Abschluss.', 'wp-backup-api' ),
				array( 'status' => 409 )
			);
		}

		$file        = isset( $job['file'] ) ? $job['file'] : '';
		$file_result = 'missing';

		if ( $file ) {
			try {
				$archiver    = new WP_Backup_Api_Archiver();
				$file_result = $archiver->delete_archive( $file );
			} catch ( Throwable $e ) {
				return new WP_Error(
					'wp_backup_api_delete_failed',
					__( 'Archiv konnte nicht geloescht werden.', 'wp-backup-api' ),
					array( 'status' => 500 )
				);
			}

			if ( 'deleted' !== $file_result && 'missing' !== $file_result ) {
				return new WP_Error(
					'wp_backup_api_delete_failed',
					__( 'Archiv konnte nicht geloescht werden (' . $file_result . ').', 'wp-backup-api' ),
					array( 'status' => 500 )
				);
			}
		}

		$removed = $this->mutate_jobs(
			function ( $jobs ) use ( $id ) {
				if ( ! isset( $jobs[ $id ] ) ) {
					return null;
				}
				unset( $jobs[ $id ] );
				return $jobs;
			}
		);

		if ( false === $removed ) {
			return new WP_Error(
				'wp_backup_api_store_busy',
				__( 'Job-Store konnte nicht geschrieben werden – bitte erneut versuchen.', 'wp-backup-api' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response(
			array(
				'deleted'     => true,
				'id'          => $id,
				'file_result' => $file_result,
			),
			200
		);
	}

	/**
	 * POST /backups/{id}/step — ein wiederholbarer Paket-Schritt.
	 */
	public function route_package_step( $request ) {
		$id   = $request->get_url_params()['id'];
		$lock = $this->open_execution_lock( $id, '' );
		if ( ! is_resource( $lock ) ) {
			return new WP_Error( 'wp_backup_api_worker_busy', __( 'Ausführungssperre nicht verfügbar.', 'wp-backup-api' ), array( 'status' => 503 ) );
		}

		try {
			$job = $this->read_array_option( self::OPTION_JOBS )[ $id ] ?? null;
			if ( 'packages' !== ( $job['format'] ?? '' ) ) {
				return new WP_Error( 'wp_backup_api_not_found', __( 'Paket-Backup nicht gefunden.', 'wp-backup-api' ), array( 'status' => 404 ) );
			}
			if ( in_array( $job['status'], array( 'pending', 'running' ), true ) ) {
				$this->advance_package_job( $id, $job );
			}

			return $this->route_status( $request );
		} catch ( Throwable $error ) {
			error_log( 'WP Backup API: Paket-Schritt für ' . $id . ' fehlgeschlagen: ' . $error->getMessage() );
			return new WP_Error( 'wp_backup_api_package_step_failed', __( 'Paket-Schritt fehlgeschlagen. Fertige Teile bleiben erhalten.', 'wp-backup-api' ), array( 'status' => 500 ) );
		} finally {
			fclose( $lock );
		}
	}

	/**
	 * Fuehrt einen Schritt bei gehaltener Dateisperre aus.
	 */
	private function advance_package_job( $id, $job ) {
		$moved = $this->mutate_jobs(
			function ( $jobs ) use ( $id ) {
				if ( ! in_array( $jobs[ $id ]['status'] ?? '', array( 'pending', 'running' ), true ) ) {
					return null;
				}
				$jobs[ $id ]['status']     = 'running';
				$jobs[ $id ]['started_at'] = $jobs[ $id ]['started_at'] ?: time();
				return $jobs;
			}
		);
		$current = $this->read_array_option( self::OPTION_JOBS )[ $id ] ?? null;
		if ( ! $moved || 'running' !== ( $current['status'] ?? '' ) ) {
			return;
		}

		$last = null;
		$heartbeat = function ( $phase ) use ( $id, &$last ) {
			$now = time();
			if ( ( $last['phase'] ?? null ) === $phase && $now - $last['last_heartbeat_at'] < 5 ) {
				return;
			}

			$current = $this->read_array_option( self::OPTION_JOBS )[ $id ] ?? null;
			if ( 'running' !== ( $current['status'] ?? '' ) || ! empty( $current['cancel_requested'] ) ) {
				throw new RuntimeException( 'Paket-Backup wurde abgebrochen.' );
			}
			$last = array( 'phase' => $phase, 'last_heartbeat_at' => $now );
			$this->update_job( $id, array( 'progress' => $last ) );
		};

		$result = null;
		$error  = null;
		try {
			$backup = new WP_Backup_API_Package_Backup( new WP_Backup_Api_Archiver(), $id );
			$result = $backup->step(
				$job['wordpress_version'] ?? '',
				$job['php_version'] ?? PHP_VERSION,
				$heartbeat
			);
		} catch ( Throwable $exception ) {
			$error = $exception;
		}

		$saved = $this->mutate_jobs(
			function ( $jobs ) use ( $id, $result ) {
				if ( 'running' !== ( $jobs[ $id ]['status'] ?? '' ) ) {
					return null;
				}

				$job = &$jobs[ $id ];
				if ( ! empty( $job['cancel_requested'] ) ) {
					$job['status']      = 'failed';
					$job['finished_at'] = time();
					$job['error']       = __( 'Backup im WordPress-Admin abgebrochen.', 'wp-backup-api' );
				} elseif ( ! empty( $result['finished'] ) ) {
					$job['status']      = 'completed';
					$job['finished_at'] = time();
					$job['checksum']    = $result['checksum'];
				} else {
					$job['status'] = 'pending';
				}
				return $jobs;
			}
		);

		if ( ! $saved ) {
			throw new RuntimeException( 'Paket-Status konnte nicht gespeichert werden.' );
		}
		if ( $error && empty( $this->read_array_option( self::OPTION_JOBS )[ $id ]['cancel_requested'] ) ) {
			throw $error;
		}
	}

	/**
	 * GET|HEAD /backups/{id}/parts/{name}
	 */
	public function route_package_download( $request ) {
		$params = $request->get_url_params();
		$job    = $this->find_job( $params['id'] );
		if ( 'packages' !== ( $job['format'] ?? '' ) || 'completed' !== $job['status'] || ! empty( $job['transfer_confirmed'] ) ) {
			return new WP_Error( 'wp_backup_api_not_found', __( 'Paket-Backup nicht zum Download verfügbar.', 'wp-backup-api' ), array( 'status' => 404 ) );
		}

		try {
			$backup = new WP_Backup_API_Package_Backup( new WP_Backup_Api_Archiver(), $params['id'] );
			$part   = $backup->download( $params['name'] );
			if ( ! $part || ! is_file( $part['path'] ) || is_link( $part['path'] )
				|| $part['path'] !== realpath( $part['path'] ) ) {
				return new WP_Error( 'wp_backup_api_not_found', __( 'Backup-Teil nicht gefunden.', 'wp-backup-api' ), array( 'status' => 404 ) );
			}

			if ( 'database.sql' === $params['name'] && $request->has_param( 'db_offset' ) ) {
				return $this->prepare_database_chunk( $request, $part );
			}

			return $this->prepare_download( $request, $part['path'], $params['name'], $part['sha256'], $part['type'], $part['bytes'] );
		} catch ( Throwable $error ) {
			return new WP_Error( 'wp_backup_api_storage', __( 'Backup-Teil konnte nicht gelesen werden.', 'wp-backup-api' ), array( 'status' => 500 ) );
		}
	}

	private function prepare_database_chunk( $request, $part ) {
		$query  = $request->get_query_params();
		$value  = $query['db_offset'] ?? null;
		$offset = is_string( $value ) ? filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) : false;
		if ( false === $offset || $offset >= $part['bytes'] ) {
			return new WP_Error( 'wp_backup_api_invalid_offset', __( 'Ungültige Position im Datenbankexport.', 'wp-backup-api' ), array( 'status' => 400 ) );
		}

		$handle = fopen( $part['path'], 'rb' );
		if ( ! $handle ) {
			throw new RuntimeException( 'Datenbankexport konnte nicht geöffnet werden.' );
		}
		try {
			$length = min( 4 * 1024 * 1024, $part['bytes'] - $offset );
			$stat   = fstat( $handle );
			if ( false === $stat || $stat['size'] !== $part['bytes'] || 0 !== fseek( $handle, $offset ) ) {
				throw new RuntimeException( 'Datenbankexport passt nicht zum Manifest.' );
			}
			$data = stream_get_contents( $handle, $length );
			if ( false === $data || strlen( $data ) !== $length ) {
				throw new RuntimeException( 'Datenbankteil konnte nicht vollständig gelesen werden.' );
			}
		} finally {
			fclose( $handle );
		}

		$this->download_stream = array(
			'name'     => 'database.sql',
			'type'     => $part['type'],
			'size'     => $length,
			'checksum' => $part['sha256'],
			'request'  => spl_object_id( $request ),
			'chunk'    => $data,
			'offset'   => $offset,
		);
		add_filter( 'rest_pre_serve_request', array( $this, 'stream_download_response' ), 10, 4 );
		return new WP_REST_Response( '', 200 );
	}

	/**
	 * POST /backups/{id}/confirm — bestaetigtes Manifest berechtigt zum Loeschen.
	 */
	public function route_package_confirm( $request ) {
		$id   = $request->get_url_params()['id'];
		$hash = $request->get_param( 'manifest_sha256' );
		if ( ! is_string( $hash ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $hash ) ) {
			return new WP_Error( 'wp_backup_api_manifest_required', __( 'SHA-256 des gespeicherten Manifests erforderlich.', 'wp-backup-api' ), array( 'status' => 400 ) );
		}
		$lock = $this->open_execution_lock( $id, '' );
		if ( ! is_resource( $lock ) ) {
			return new WP_Error( 'wp_backup_api_worker_busy', __( 'Ausführungssperre nicht verfügbar.', 'wp-backup-api' ), array( 'status' => 503 ) );
		}

		try {
			$job = $this->read_array_option( self::OPTION_JOBS )[ $id ] ?? null;
			if ( 'packages' !== ( $job['format'] ?? '' ) || 'completed' !== $job['status']
				|| ! hash_equals( $job['checksum'], $hash ) ) {
				return new WP_Error( 'wp_backup_api_manifest_mismatch', __( 'Kein abgeschlossenes Paket-Backup mit dieser Manifest-Prüfsumme.', 'wp-backup-api' ), array( 'status' => 409 ) );
			}
			if ( ! empty( $job['transfer_cleanup_finished'] ) ) {
				return new WP_REST_Response( array( 'confirmed' => true, 'id' => $id ), 200 );
			}
			if ( empty( $job['transfer_confirmed'] ) && ! $this->update_job( $id, array( 'transfer_confirmed' => time() ) ) ) {
				throw new RuntimeException( 'Transferbestaetigung konnte nicht gespeichert werden.' );
			}

			$backup = new WP_Backup_API_Package_Backup( new WP_Backup_Api_Archiver(), $id );
			$backup->discard();
			if ( ! $this->update_job( $id, array( 'transfer_cleanup_finished' => time() ) ) ) {
				throw new RuntimeException( 'Loeschung konnte nicht im Job-Store bestaetigt werden.' );
			}
			return new WP_REST_Response( array( 'confirmed' => true, 'id' => $id ), 200 );
		} catch ( Throwable $error ) {
			error_log( 'WP Backup API: Paket-Loeschung für ' . $id . ' fehlgeschlagen: ' . $error->getMessage() );
			return new WP_Error( 'wp_backup_api_package_confirm_failed', __( 'Lokales Backup konnte nicht vollständig entfernt werden. Bestätigung erneut senden.', 'wp-backup-api' ), array( 'status' => 500 ) );
		} finally {
			fclose( $lock );
		}
	}

	/**
	 * GET|HEAD /backups/{id}/download
	 *
	 * Prueft Job und Datei und markiert die Response; die Bytes werden
	 * erst in der rest_pre_serve_request-Phase nach den Headern
	 * gestreamt (siehe stream_download_response()).
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_download( $request ) {
		$url_params = $request->get_url_params();
		$id         = isset( $url_params['id'] ) ? sanitize_key( $url_params['id'] ) : '';
		$job        = $id ? $this->find_job( $id ) : null;

		if ( ! $job ) {
			return new WP_Error(
				'wp_backup_api_not_found',
				__( 'Backup nicht gefunden.', 'wp-backup-api' ),
				array( 'status' => 404 )
			);
		}

		if ( 'completed' !== $job['status'] ) {
			return new WP_Error(
				'wp_backup_api_not_ready',
				__( 'Backup ist noch nicht abgeschlossen.', 'wp-backup-api' ),
				array( 'status' => 409 )
			);
		}

		$file = isset( $job['file'] ) ? $job['file'] : '';

		if ( ! $file ) {
			return new WP_Error(
				'wp_backup_api_not_found',
				__( 'Backup-Datei nicht gefunden.', 'wp-backup-api' ),
				array( 'status' => 404 )
			);
		}

		try {
			$archiver = new WP_Backup_Api_Archiver();
			$dir      = $archiver->storage_dir();
		} catch ( Throwable $e ) {
			return new WP_Error(
				'wp_backup_api_storage',
				$e->getMessage(),
				array( 'status' => 500 )
			);
		}

		$real_dir = realpath( $dir );
		$real     = realpath( $file );

		if ( ! $real || ! $real_dir || ! is_file( $real ) || 0 !== strpos( $real, $real_dir . '/' ) ) {
			return new WP_Error(
				'wp_backup_api_not_found',
				__( 'Backup-Datei nicht gefunden.', 'wp-backup-api' ),
				array( 'status' => 404 )
			);
		}

		return $this->prepare_download( $request, $real, basename( $real ), $job['checksum'] ?? '' );
	}

	private function prepare_download( $request, $path, $name, $checksum, $type = 'application/zip', $expected_size = null ) {
		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return new WP_Error(
				'wp_backup_api_unreadable',
				__( 'Backup-Datei ist nicht lesbar.', 'wp-backup-api' ),
				array( 'status' => 500 )
			);
		}

		$stat = fstat( $handle );

		if ( false === $stat || ( null !== $expected_size && $stat['size'] !== $expected_size ) ) {
			fclose( $handle );

			return new WP_Error(
				'wp_backup_api_unreadable',
				__( 'Backup-Datei ist nicht lesbar (fstat fehlgeschlagen).', 'wp-backup-api' ),
				array( 'status' => 500 )
			);
		}

		// Optionaler Base64-Transport: ?encoding=base64 (fuer Proxys, die
		// Binary-Bodies veraendern, z. B. WorldSpace).
		$base64 = 'base64' === strtolower( (string) $request->get_param( 'encoding' ) );

		$this->download_stream = array(
			'handle'   => $handle,
			'size'     => (int) $stat['size'],
			'name'     => $name,
			'checksum' => $checksum,
			'type'     => $type,
			'request'  => spl_object_id( $request ),
			'base64'   => $base64,
		);

		add_filter( 'rest_pre_serve_request', array( $this, 'stream_download_response' ), 10, 4 );

		return new WP_REST_Response( '', 200 );
	}

	/**
	 * Streamt markierte Downloads nach dem Header-Versand und
	 * unterbindet die JSON-Ausgabe.
	 *
	 * @param false|mixed    $served  Ob bereits ausgeliefert wurde.
	 * @param mixed          $result  REST-Ergebnis.
	 * @param WP_REST_Request $request Request.
	 * @param WP_REST_Server $server  Server.
	 *
	 * @return true|false
	 */
	public function stream_download_response( $served, $result, $request, $server ) {
		if ( null === $this->download_stream || $served ) {
			return $served;
		}

		if ( ! ( $result instanceof WP_REST_Response ) || 200 !== (int) $result->get_status() ) {
			$this->download_stream = null;
			return $served;
		}

		$stream = $this->download_stream;

		// Nur der konkrete Request dieser Download-Response consumes den Stream.
		if ( isset( $stream['request'] ) && $stream['request'] !== spl_object_id( $request ) ) {
			return $served;
		}

		$this->download_stream = null;

		header( 'Content-Type: ' . $stream['type'] );
		header( 'Content-Disposition: attachment; filename="' . $stream['name'] . '"' );

		if ( ! empty( $stream['base64'] ) ) {
			header( 'X-WP-Backup-Transfer: base64' );
			header( 'Content-Length: ' . ( (int) ceil( $stream['size'] / 3 ) * 4 ) );
		} else {
			header( 'Content-Length: ' . $stream['size'] );
		}

		header( 'Cache-Control: private, no-store' );

		if ( $stream['checksum'] ) {
			header( 'X-WP-Backup-Sha256: ' . $stream['checksum'] );
		}

		if ( isset( $stream['chunk'] ) ) {
			header( 'X-WP-Backup-Offset: ' . $stream['offset'] );
			header( 'X-WP-Backup-Chunk-Sha256: ' . hash( 'sha256', $stream['chunk'] ) );
			if ( 'HEAD' !== $request->get_method() ) {
				echo $stream['chunk']; // phpcs:ignore WordPress.WP.AlternativeFunctions -- Streaming.
			}
			return true;
		}

		$handle = $stream['handle'];

		if ( 'HEAD' === $request->get_method() ) {
			fclose( $handle );
			return true;
		}

		$read = 0;
		// Base64 braucht 3-Byte-Blöcke, damit keine Padding-Inseln entstehen.
		$block = empty( $stream['base64'] ) ? 262144 : 262143;

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, $block ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread -- Streaming.

			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$read += strlen( $chunk );
			if ( ! empty( $stream['base64'] ) ) {
				$chunk = base64_encode( $chunk );
			}

			echo $chunk; // phpcs:ignore WordPress.WP.AlternativeFunctions -- Streaming.
			flush();
		}

		if ( $read !== $stream['size'] ) {
			error_log(
				sprintf(
					'WP Backup API: Download unvollständig (%d von %d Bytes): %s',
					$read,
					$stream['size'],
					$stream['name']
				)
			);
		}

		fclose( $handle );

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Admin-Oberflaeche
	 * ------------------------------------------------------------------- */

	/**
	 * Bricht geplante oder nicht mehr laufende Jobs ab und fordert bei
	 * gehaltener Sperre den Abbruch durch den Worker an.
	 *
	 * @param string $job_id Job-ID.
	 * @return string Feedback-Schluessel fuer die Admin-Seite.
	 */
	private function cancel_job( $job_id ) {
		$lock = $this->open_execution_lock( $job_id, '' );

		try {
			$saved = $this->mutate_jobs(
				function ( $jobs ) use ( $job_id, $lock ) {
					$status = $jobs[ $job_id ]['status'] ?? '';

					if ( 'pending' !== $status && 'running' !== $status ) {
						return null;
					}

					if ( 'running' === $status && null === $lock ) {
						return null; // Ausfuehrungssperre nicht pruefbar.
					}

					if ( 'running' === $status && false === $lock && ! empty( $jobs[ $job_id ]['cancel_requested'] ) ) {
						return null; // Anfrage wurde bereits gespeichert.
					}

					$jobs[ $job_id ]['cancel_requested'] = true;

					if ( 'pending' === $status || is_resource( $lock ) ) {
						$jobs[ $job_id ]['status']      = 'failed';
						$jobs[ $job_id ]['finished_at'] = time();
						$jobs[ $job_id ]['error']       = __( 'Backup im WordPress-Admin abgebrochen.', 'wp-backup-api' );
					}

					return $jobs;
				}
			);
		} finally {
			if ( is_resource( $lock ) ) {
				fclose( $lock );
			}
		}

		$job = $this->find_job( $job_id );
		if ( ! $saved || empty( $job['cancel_requested'] ) ) {
			return 'job-cancel-failed';
		}

		if ( 'failed' === $job['status'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $job_id ) );
			return 'job-cancelled';
		}

		return 'running' === $job['status'] ? 'job-cancel-requested' : 'job-cancel-failed';
	}

	/**
	 * Admin-Handler fuer Schluessel- und Job-Aktionen.
	 */
	public function handle_admin_post() {
		if ( ! is_admin() || wp_doing_ajax() || empty( $_POST['action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['action'] ) );

		if ( 0 !== strpos( $action, 'wp_backup_api_' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'wp-backup-api' ) );
		}

		check_admin_referer( 'wp-backup-api' );

		// Die Seite traegt den Einmal-Schluessel im Body: kein Caching.
		if ( isset( $_GET['page'] ) && 'wp-backup-api' === $_GET['page'] ) {
			header( 'Cache-Control: no-store, must-revalidate' );
		}

		$redirect = admin_url( 'options-general.php?page=wp-backup-api' );

		switch ( $action ) {
			case 'wp_backup_api_generate':
				$key = $this->generate_key();

				// Klartext nur im Body dieser Antwort (kein Redirect,
				// keine URL, kein Browser-Verlauf).
				$this->admin_feedback = array(
					'msg'    => $key ? 'key-generated' : 'key-error',
					'newkey' => $key,
				);

				return;

			case 'wp_backup_api_revoke':
				$this->revoke_key();
				$redirect .= '&msg=key-revoked';
				break;

			case 'wp_backup_api_cancel_job':
				$job_id    = isset( $_POST['job_id'] ) && is_string( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
				$redirect .= '&msg=' . ( $job_id ? $this->cancel_job( $job_id ) : 'job-cancel-failed' );
				break;

			case 'wp_backup_api_delete_job':
				$job_id         = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
				$selected       = $this->find_job( $job_id );
				if ( 'packages' === ( $selected['format'] ?? '' ) && empty( $selected['transfer_cleanup_finished'] ) ) {
					$redirect .= '&msg=job-delete-package';
					break;
				}
				$deleted        = false;
				$blocked_active = false;

				try {
					$archiver = new WP_Backup_Api_Archiver();

					// Phase 1: Eintrag reservieren (laufende Backups
					// werden nicht nebenher geloescht).
					$this->mutate_jobs(
						function ( $jobs ) use ( $job_id, &$blocked_active ) {
							if ( ! isset( $jobs[ $job_id ] ) ) {
								return null;
							}

							if ( in_array( $jobs[ $job_id ]['status'], array( 'pending', 'running' ), true ) ) {
								$blocked_active = true;
								return null;
							}

							if ( ! empty( $jobs[ $job_id ]['purging'] ) ) {
								return null; // Bereits reserviert.
							}

							$jobs[ $job_id ]['purging'] = time();

							return $jobs;
						}
					);

					// Phase 2: Datei und Eintrag loeschen (wiederholbar).
					$this->mutate_jobs(
						function ( $jobs ) use ( $job_id, $archiver ) {
							if ( ! isset( $jobs[ $job_id ] ) || empty( $jobs[ $job_id ]['purging'] ) ) {
								return null;
							}

							$file   = ! empty( $jobs[ $job_id ]['file'] ) ? $jobs[ $job_id ]['file'] : '';
							$result = $file ? $archiver->delete_archive( $file ) : 'missing';

							if ( 'deleted' !== $result && 'missing' !== $result ) {
								error_log( 'WP Backup API: Archiv konnte nicht geloescht (' . $result . '): ' . $file );
								return $jobs; // Bleibt reserviert; Retry moeglich.
							}

							unset( $jobs[ $job_id ] );

							return $jobs;
						}
					);

					// Erfolg erst nach Bestaetigung: der Eintrag muss
					// tatsaechlich entfernt sein.
					$deleted = ! $blocked_active && null === $this->find_job( $job_id );
				} catch ( Throwable $e ) {
					error_log( 'WP Backup API: Job-Löschung fehlgeschlagen: ' . $e->getMessage() );
				}

				if ( $blocked_active ) {
					$redirect .= '&msg=job-delete-active';
				} else {
					$redirect .= $deleted ? '&msg=job-deleted' : '&msg=job-delete-failed';
				}
				break;
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Admin-Seite registrieren.
	 */
	public function register_admin_page() {
		add_options_page(
			__( 'WP Backup API', 'wp-backup-api' ),
			__( 'WP Backup API', 'wp-backup-api' ),
			'manage_options',
			'wp-backup-api',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Laedt die Live-Anzeige nur auf der Plugin-Einstellungsseite.
	 *
	 * @param string $hook Aktuelle Admin-Seite.
	 */
	public function enqueue_admin_progress( $hook ) {
		if ( 'settings_page_wp-backup-api' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'wp-backup-api-progress',
			plugins_url( 'assets/admin-progress.js', WP_BACKUP_API_PLUGIN_FILE ),
			array(),
			WP_BACKUP_API_VERSION,
			true
		);
	}

	/**
	 * Statusabfrage fuer angemeldete Administratoren.
	 */
	public function ajax_admin_progress() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		check_ajax_referer( 'wp-backup-api-progress' );
		wp_send_json_success( $this->admin_progress_text( self::get_jobs() ) );
	}

	/**
	 * Zeigt vorzugsweise einen aktiven Job, sonst den zuletzt gestarteten.
	 *
	 * @param array $jobs Job-Liste.
	 * @return string
	 */
	private function admin_progress_text( $jobs ) {
		$current = null;
		foreach ( $jobs as $job ) {
			$active         = in_array( $job['status'], array( 'pending', 'running' ), true );
			$current_active = $current && in_array( $current['status'], array( 'pending', 'running' ), true );
			if (
				! $current || ( $active && ! $current_active )
				|| ( $active === $current_active && (int) $job['created_at'] > (int) $current['created_at'] )
			) {
				$current = $job;
			}
		}

		if ( ! $current ) {
			return __( 'Noch keine Backups vorhanden.', 'wp-backup-api' );
		}

		$labels = $this->status_labels();
		$status = $current['status'];
		$lines  = array(
			sprintf( __( 'Backup %1$s – %2$s', 'wp-backup-api' ), substr( $current['id'], 0, 8 ), $labels[ $status ] ?? $status ),
		);

		$progress = $this->job_progress( $current );
		if ( 'running' === $status || ( 'pending' === $status && $progress ) ) {
			$phases = array(
				'preparing'   => __( 'Backup vorbereiten', 'wp-backup-api' ),
				'database'    => __( 'Datenbank exportieren', 'wp-backup-api' ),
				'uploads'     => __( 'Medien sammeln', 'wp-backup-api' ),
				'plugins'     => __( 'Plugins sammeln', 'wp-backup-api' ),
				'themes'      => __( 'Themes sammeln', 'wp-backup-api' ),
				'compressing' => __( 'ZIP komprimieren', 'wp-backup-api' ),
				'checksum'    => __( 'SHA-256 berechnen', 'wp-backup-api' ),
				'publishing'  => __( 'Archiv zum Download bereitstellen', 'wp-backup-api' ),
			);
			if ( 'packages' === ( $current['format'] ?? '' ) ) {
				$phases = array(
					'database'   => __( 'Datenbank exportieren', 'wp-backup-api' ),
					'checksum'   => __( 'SQL-Snapshot prüfen', 'wp-backup-api' ),
					'packaging'  => __( 'Dateien paketweise sichern', 'wp-backup-api' ),
					'publishing' => __( 'Manifest zum Download bereitstellen', 'wp-backup-api' ),
				);
			}
			$phase   = $progress['phase'] ?? '';
			$index   = array_search( $phase, array_keys( $phases ), true );
			$lines[] = false === $index
				? __( 'Noch keine Phase gemeldet.', 'wp-backup-api' )
				: sprintf( __( 'Phase %1$d von %2$d: %3$s', 'wp-backup-api' ), $index + 1, count( $phases ), $phases[ $phase ] );

			if ( ! empty( $progress['last_heartbeat_at'] ) ) {
				$lines[] = sprintf( __( 'Letztes Lebenszeichen: %s', 'wp-backup-api' ), wp_date( 'd.m.Y H:i:s', $progress['last_heartbeat_at'] ) );
			}
		}

		if ( ! empty( $current['started_at'] ) ) {
			$end      = (int) ( $current['finished_at'] ?? 0 ) ?: time();
			$elapsed  = max( 0, $end - (int) $current['started_at'] );
			$duration = sprintf( '%02d:%02d:%02d', intdiv( $elapsed, 3600 ), intdiv( $elapsed % 3600, 60 ), $elapsed % 60 );
			$lines[]  = sprintf( __( 'Laufzeit: %s', 'wp-backup-api' ), $duration );
		}

		if ( 'running' === $status && ! empty( $current['cancel_requested'] ) ) {
			$lines[] = __( 'Abbruch angefordert.', 'wp-backup-api' );
		} elseif ( 'failed' === $status && ! empty( $current['error'] ) ) {
			$lines[] = $current['error'];
		}

		return implode( "\n", $lines );
	}

	/**
	 * Admin-Notices (Aktivierungsfehler auf der Einstellungsseite).
	 */
	public function render_admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && 'settings_page_wp-backup-api' !== $screen->id ) {
			return;
		}

		$notice = get_transient( 'wp_backup_api_activation_notice' );

		if ( $notice ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'WP Backup API:', 'wp-backup-api' ),
				esc_html( $notice )
			);
		}
	}

	/**
	 * Deutsche Statusbeschriftungen fuer die Admin-Tabelle.
	 * (REST-Werte bleiben englisch.)
	 *
	 * @return array<string,string>
	 */
	private function status_labels() {
		return array(
			'pending'   => __( 'Geplant', 'wp-backup-api' ),
			'running'   => __( 'Läuft', 'wp-backup-api' ),
			'completed' => __( 'Abgeschlossen', 'wp-backup-api' ),
			'failed'    => __( 'Fehlgeschlagen', 'wp-backup-api' ),
		);
	}

	/**
	 * Admin-Seite rendern.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$hash      = get_option( self::OPTION_KEY_HASH, '' );
		$jobs      = self::get_jobs();
		$labels    = $this->status_labels();

		$messages = array(
			'key-generated'      => __( 'API-Schluessel wurde erzeugt bzw. rotiert.', 'wp-backup-api' ),
			'key-error'          => __( 'API-Schluessel konnte nicht gespeichert werden.', 'wp-backup-api' ),
			'key-revoked'        => __( 'API-Schluessel wurde widerrufen.', 'wp-backup-api' ),
			'job-deleted'        => __( 'Backup wurde geloescht.', 'wp-backup-api' ),
			'job-delete-active'  => __( 'Laufendes oder geplantes Backup kann nicht geloescht werden.', 'wp-backup-api' ),
			'job-delete-failed'  => __( 'Backup konnte nicht geloescht werden (Archiv oder Eintrag nicht gefunden).', 'wp-backup-api' ),
			'job-delete-package' => __( 'Paket-Backups bleiben bis zur Bestätigung der geprüften Übertragung erhalten.', 'wp-backup-api' ),
			'job-cancelled'      => __( 'Backup wurde abgebrochen.', 'wp-backup-api' ),
			'job-cancel-requested' => __( 'Abbruch angefordert. Der Worker stoppt am nächsten Prüfpunkt. Falls er bereits beendet wurde, Seite neu laden und erneut auf Abbrechen klicken.', 'wp-backup-api' ),
			'job-cancel-failed'  => __( 'Backup konnte nicht abgebrochen werden. Es ist nicht mehr aktiv oder die Ausführungssperre konnte nicht geprüft werden.', 'wp-backup-api' ),
		);

		$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		$newkey = '';

		// Der Klartext-Schluessel kommt ausschliesslich aus der Body-Antwort
		// derselben Aktion (kein URL-Pfad).
		if ( is_array( $this->admin_feedback ) ) {
			if ( ! empty( $this->admin_feedback['msg'] ) ) {
				$msg = sanitize_key( $this->admin_feedback['msg'] );
			}

			$newkey = isset( $this->admin_feedback['newkey'] ) ? $this->admin_feedback['newkey'] : '';
		}

		uasort(
			$jobs,
			function ( $a, $b ) {
				return ( isset( $b['created_at'] ) ? (int) $b['created_at'] : 0 )
					- ( isset( $a['created_at'] ) ? (int) $a['created_at'] : 0 );
			}
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WP Backup API', 'wp-backup-api' ); ?></h1>
			<?php do_action( 'wp_backup_api_admin_settings' ); ?>

			<?php if ( $msg && isset( $messages[ $msg ] ) ) : ?>
				<div class="notice <?php echo 'job-cancel-failed' === $msg ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $messages[ $msg ] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $newkey ) : ?>
				<div class="notice notice-success">
					<p>
						<strong><?php esc_html_e( 'Neuer API-Schluessel – jetzt kopieren (wird nicht erneut angezeigt):', 'wp-backup-api' ); ?></strong><br>
						<code style="font-size:13px;"><?php echo esc_html( $newkey ); ?></code>
					</p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'API-Schluessel', 'wp-backup-api' ); ?></h2>

			<?php if ( $hash ) : ?>
				<p>
					<?php esc_html_e( 'Aktiv – Aufrufe mit "Authorization: Bearer &lt;Schlüssel&gt;" über HTTPS sind erlaubt.', 'wp-backup-api' ); ?>
				</p>
				<form method="post">
					<?php wp_nonce_field( 'wp-backup-api' ); ?>
					<button class="button" name="action" value="wp_backup_api_generate">
						<?php esc_html_e( 'Schlüssel neu erzeugen (rotieren)', 'wp-backup-api' ); ?>
					</button>
					<button class="button button-secondary" name="action" value="wp_backup_api_revoke"
							onclick="return confirm('<?php echo esc_js( __( 'Schlüssel widerrufen? n8n kann dann keine Aufrufe mehr starten.', 'wp-backup-api' ) ); ?>');">
						<?php esc_html_e( 'Widerrufen', 'wp-backup-api' ); ?>
					</button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'Kein Schlüssel aktiv – die API lehnt derzeit alle Aufrufe ab (401).', 'wp-backup-api' ); ?></p>
				<form method="post">
					<?php wp_nonce_field( 'wp-backup-api' ); ?>
					<button class="button button-primary" name="action" value="wp_backup_api_generate">
						<?php esc_html_e( 'Schlüssel erzeugen', 'wp-backup-api' ); ?>
					</button>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Backups', 'wp-backup-api' ); ?></h2>
			<div id="wp-backup-api-progress"
				 data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp-backup-api-progress' ) ); ?>"
				 style="white-space:pre-line;"
				 role="status"><?php echo esc_html( $this->admin_progress_text( $jobs ) ); ?></div>
			<p id="wp-backup-api-progress-error" hidden><?php esc_html_e( 'Live-Status konnte nicht geladen werden. Die letzte Anzeige bleibt sichtbar.', 'wp-backup-api' ); ?></p>

			<?php if ( empty( $jobs ) ) : ?>
				<p><?php esc_html_e( 'Noch keine Backups vorhanden.', 'wp-backup-api' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'ID', 'wp-backup-api' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wp-backup-api' ); ?></th>
							<th><?php esc_html_e( 'Erstellt', 'wp-backup-api' ); ?></th>
							<th><?php esc_html_e( 'Datei', 'wp-backup-api' ); ?></th>
							<th><?php esc_html_e( 'Größe', 'wp-backup-api' ); ?></th>
							<th><?php esc_html_e( 'SHA-256', 'wp-backup-api' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $jobs as $job ) : ?>
							<?php
							$response = self::job_to_response( $job );
							$status   = isset( $labels[ $response['status'] ] ) ? $labels[ $response['status'] ] : $response['status'];
							$active   = in_array( $response['status'], array( 'pending', 'running' ), true );
							if ( $active && ! empty( $job['cancel_requested'] ) ) {
								$status = __( 'Abbruch angefordert', 'wp-backup-api' );
							}
							?>
							<tr>
								<td><code><?php echo esc_html( substr( $job['id'], 0, 8 ) ); ?></code></td>
								<td><?php echo esc_html( $status ); ?></td>
								<td><?php echo esc_html( wp_date( 'd.m.Y H:i', $response['created_at'] ) ); ?></td>
								<td><?php echo esc_html( $response['file_name'] ? $response['file_name'] : '–' ); ?></td>
								<td><?php echo esc_html( size_format( $response['bytes'] ) ); ?></td>
								<td><code style="font-size:11px;"><?php echo esc_html( $response['checksum'] ? substr( $response['checksum'], 0, 16 ) . '…' : '–' ); ?></code></td>
								<td>
									<?php if ( 'failed' === $response['status'] && $response['error'] ) : ?>
										<em><?php echo esc_html( $response['error'] ); ?></em>
									<?php endif; ?>
									<form method="post" style="display:inline;">
										<?php wp_nonce_field( 'wp-backup-api' ); ?>
										<input type="hidden" name="job_id" value="<?php echo esc_attr( $job['id'] ); ?>" />
										<?php if ( $active ) : ?>
											<button class="button-link-delete" name="action" value="wp_backup_api_cancel_job"
													onclick="return confirm('<?php echo esc_js( __( 'Dieses Backup abbrechen?', 'wp-backup-api' ) ); ?>');">
												<?php esc_html_e( 'Abbrechen', 'wp-backup-api' ); ?>
											</button>
										<?php else : ?>
											<button class="button-link-delete" name="action" value="wp_backup_api_delete_job"
												onclick="return confirm('<?php echo esc_js( __( 'Backup löschen?', 'wp-backup-api' ) ); ?>');">
												<?php esc_html_e( 'Löschen', 'wp-backup-api' ); ?>
											</button>
										<?php endif; ?>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'n8n-Hinweis', 'wp-backup-api' ); ?></h2>
			<p>
				<code><?php echo esc_html( rest_url( self::REST_NAMESPACE . '/backups' ) ); ?></code><br>
				<?php esc_html_e( 'n8n-Workflow aus n8n/wp-backup-workflow.json importieren, Workflow-Variable WP_BASE_URL setzen und ein Header-Auth-Credential (Name: Authorization, Wert: Bearer <Schlüssel>) fuer die drei HTTP-Nodes zuordnen.', 'wp-backup-api' ); ?>
			</p>
		</div>
		<?php
	}
}
