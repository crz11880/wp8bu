<?php
/**
 * Archiver: erstellt ZIP-Backups (DB-Export + uploads/plugins/themes),
 * berechnet SHA-256-Prüfsummen und räumt abgelaufene Archive auf.
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WP_Backup_Api_Archiver
 */
class WP_Backup_Api_Archiver {

	/**
	 * Maximale Zeilen pro INSERT-Statement im SQL-Export.
	 *
	 * @var int
	 */
	const ROWS_PER_INSERT = 200;

	/**
	 * Maximale Byte-Größe pro INSERT-Statement im SQL-Export.
	 *
	 * @var int
	 */
	const MAX_INSERT_BYTES = 1048576;

	/**
	 * Option mit dem gewählten Speicherpfad.
	 *
	 * @var string
	 */
	const OPTION_STORAGE_DIR = 'wp_backup_api_storage_dir';

	/**
	 * Option mit dem zuletzt in bekanntem Web-Root-Kontext verifizierten
	 * Speicherpfad – EIN Datensatz aus Pfad und Fallback-Abhängigkeit:
	 * array( 'path' => string, 'fallback' => bool ). Erlaubnis fuer
	 * CLI/Cron-Kontexte ohne DOCUMENT_ROOT; unvollstaendige Datensaetze
	 * werden abgelehnt.
	 *
	 * @var string
	 */
	const OPTION_STORAGE_VERIFIED = 'wp_backup_api_storage_verified';

	/**
	 * Temporäre Dateien, die erst nach ZipArchive::close() gelöscht
	 * werden (addFile() liest die Datei beim Schließen).
	 *
	 * @var string[]
	 */
	private $temp_files = array();

	/**
	 * Zeitstempel des letzten Heartbeat (Drosselung).
	 *
	 * @var float
	 */
	private $last_beat = 0.0;

	/**
	 * Erstellt ein Backup-Archiv für einen Job.
	 *
	 * @param string        $job_id    Job-ID.
	 * @param callable|null $heartbeat Worker-Heartbeat mit optionaler neuer Phase.
	 *
	 * @return array{file:string,name:string,bytes:int,checksum:string}
	 *
	 * @throws RuntimeException wenn das Archiv nicht vollständig erstellt werden kann.
	 */
	public function create( $job_id, ?callable $heartbeat = null ) {
		$this->beat( $heartbeat, true, 'preparing' );

		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'PHP-Erweiterung ZipArchive ist nicht verfügbar.' );
		}

		// Multisite: Tabellen- UND Upload-Abgrenzung sind noch nicht sauber;
		// uploads/sites/ der Hauptsite enthielte sonst fremde Sites.
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			throw new RuntimeException( 'Multisite-Installationen werden bisher nicht unterstuetzt.' );
		}

		$dir     = $this->storage_dir();
		$tmp_dir = trailingslashit( $dir ) . 'tmp';

		if ( ! is_dir( $tmp_dir ) && ! wp_mkdir_p( $tmp_dir ) ) {
			throw new RuntimeException( 'Temporäres Verzeichnis konnte nicht angelegt werden: ' . $tmp_dir );
		}

		if ( is_link( $tmp_dir ) ) {
			throw new RuntimeException( 'Temporäres Verzeichnis ist ein Symlink: ' . $tmp_dir );
		}

		$real_dir = realpath( $dir );
		$real_tmp = realpath( $tmp_dir );

		if ( ! $real_tmp || ! $real_dir || 0 !== strpos( $real_tmp, $real_dir . '/' ) ) {
			throw new RuntimeException( 'Temporäres Verzeichnis liegt nicht im Archivverzeichnis: ' . $tmp_dir );
		}

		if ( ! is_writable( $real_tmp ) ) {
			throw new RuntimeException( 'Temporäres Verzeichnis ist nicht beschreibbar: ' . $real_tmp );
		}

		$name = $this->archive_name( $job_id );
		$file = trailingslashit( $dir ) . $job_id . '-' . $name;

		$zip = new ZipArchive();

		if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'ZIP-Archiv konnte nicht geoeffnet werden: ' . $file );
		}

		$zip_open = true;
		try {
			$this->add_root_dirs( $zip );
			$this->beat( $heartbeat, true, 'database' );
			$this->add_database( $zip, $real_tmp, $heartbeat );

			$this->beat( $heartbeat, true, 'uploads' );
			$uploads = wp_get_upload_dir();

			if ( ! empty( $uploads['error'] ) ) {
				throw new RuntimeException( 'Uploads-Verzeichnis gemeldet: ' . $uploads['error'] );
			}

			if ( ! empty( $uploads['basedir'] ) ) {
				$this->add_directory( $zip, $uploads['basedir'], 'uploads', $heartbeat );
			}

			$this->beat( $heartbeat, true, 'plugins' );
			$this->add_directory( $zip, WP_PLUGIN_DIR, 'plugins', $heartbeat );

			$this->beat( $heartbeat, true, 'themes' );
			$this->add_directory( $zip, get_theme_root(), 'themes', $heartbeat );

			$this->beat( $heartbeat, true, 'compressing' );
			if ( true !== $zip->close() ) {
				throw new RuntimeException( 'ZIP-Archiv konnte nicht geschlossen werden: ' . $file );
			}
			$zip_open = false;

			// Kompression kann laenger als die Lock-Frist dauern:
			// Ownership direkt nach close() bestaetigen.
			$this->beat( $heartbeat, true, 'checksum' );
			$this->discard_temp_files();

			$bytes = (int) filesize( $file );
			if ( $bytes < 1 ) {
				throw new RuntimeException( 'ZIP-Archiv ist leer: ' . $file );
			}

			$checksum = hash_file( 'sha256', $file );
			if ( ! is_string( $checksum ) || '' === $checksum ) {
				throw new RuntimeException( 'SHA-256-Prüfsumme konnte nicht berechnet werden: ' . $file );
			}

			// Hashing kann laenger als die Lock-Frist dauern.
			$this->beat( $heartbeat, true, 'publishing' );
		} catch ( Throwable $e ) {
			if ( $zip_open ) {
				$this->close_quietly( $zip );
			}
			$this->discard_temp_files();
			$this->unlink_file( $file );
			throw $e;
		}

		return array(
			'file'     => $file,
			'name'     => $name,
			'bytes'    => $bytes,
			'checksum' => $checksum,
		);
	}

	/**
	 * Speicherort fuer Backups: bevorzugt neben dem WP-Root (nicht im
	 * Web-Root erreichbar), Fallback in wp-content. Beide werden mit
	 * .htaccess/index.php gegen direkten Webzugriff abgesichert; der
	 * gewählte Pfad muss kanonisch innerhalb der WP-Wurzeln liegen.
	 *
	 * @return string Absoluter Pfad.
	 *
	 * @throws RuntimeException wenn kein geeigneter, geschuetzter Pfad existiert.
	 */
	public function storage_dir() {
		$saved = get_option( self::OPTION_STORAGE_DIR, '' );

		$candidates = array_values(
			array_filter(
				array(
					$saved,
					dirname( ABSPATH ) . '/wp-backup-api',
					WP_CONTENT_DIR . '/wp-backup-api',
				)
			)
		);

		$docroot     = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) : false;
		$fallback_ok = defined( 'WP_BACKUP_API_STORAGE_FALLBACK_OK' ) && WP_BACKUP_API_STORAGE_FALLBACK_OK;

		foreach ( $candidates as $dir ) {
			$dir = untrailingslashit( $dir );

			// Vor der Entscheidung vollstaendig aufloesen: Symlinks im
			// letzten Pfadsegment gehoeren zur Pruefung.
			if ( is_link( $dir ) || is_dir( $dir ) ) {
				$target = realpath( $dir );

				if ( ! $target ) {
					continue;
				}
			} else {
				$real_parent = realpath( dirname( $dir ) );

				if ( ! $real_parent ) {
					continue;
				}

				$target = $real_parent . '/' . basename( $dir );
			}

			// Den Web-Root selbst immer ausschliessen.
			if ( $docroot && $target === $docroot ) {
				continue;
			}

			if ( $docroot ) {
				// Nachweislich privat: kein Unterverzeichnis des Web-Roots.
				$private = 0 !== strpos( $target . '/', $docroot . '/' );
			} else {
				// Web-Root unbekannt (z. B. CLI/Cron): ausschliesslich der
				// frueher verifizierte, VOLLSTAENDIGE Datensatz (Pfad +
				// Fallback-Abhaengigkeit als Bool). Haengt die Freigabe
				// vom Fallback-Schalter ab, muss der Schalter gesetzt
				// sein; unvollstaendige Datensätze werden im Web-Kontext
				// neu verifiziert.
				$meta = get_option( self::OPTION_STORAGE_VERIFIED, null );

				if (
					! is_array( $meta )
					|| ! isset( $meta['path'] )
					|| $meta['path'] !== $target
					|| ! isset( $meta['fallback'] )
					|| ! is_bool( $meta['fallback'] )
				) {
					continue;
				}

				$private = ! $meta['fallback'] || $fallback_ok;
			}

			if ( ! $private && ! $fallback_ok ) {
				continue;
			}

			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				continue;
			}

			if ( ! is_writable( $dir ) ) {
				continue;
			}

			$real = realpath( $dir );

			if ( ! $real || ! $this->is_inside_wp_root( $real ) ) {
				continue;
			}

			$this->protect_dir( $real );

			if ( $docroot ) {
				// Pfad und Fallback-Abhaengigkeit als EINEN Wert
				// speichern, damit kein Zwischenzustand lesbar ist.
				$meta = array(
					'path'     => $real,
					'fallback' => ! $private && $fallback_ok,
				);

				if ( $meta !== get_option( self::OPTION_STORAGE_VERIFIED, null ) ) {
					update_option( self::OPTION_STORAGE_VERIFIED, $meta );
				}
			}

			if ( $real !== $saved ) {
				update_option( self::OPTION_STORAGE_DIR, $real );
			}

			return $real;
		}

		throw new RuntimeException(
			'Kein geschuetztes, schreibbares Backup-Verzeichnis gefunden (getestet: ' . implode( ', ', $candidates ) .
			'). Innerhalb des Document-Roots: WP_BACKUP_API_STORAGE_FALLBACK_OK definieren oder Webserver-Sperre nachweisen (nginx: location deny).'
		);
	}

	/**
	 * Loescht ein Archiv, begrenzt auf das freigegebene
	 * Archivverzeichnis (kanonischer Pfadinside).
	 *
	 * @param string $file Pfad.
	 *
	 * @return string 'deleted'|'missing'|'failed'|'outside'
	 */
	public function delete_archive( $file ) {
		if ( ! $file ) {
			return 'missing';
		}

		$dir      = $this->storage_dir();
		$real_dir = realpath( $dir );
		$real     = realpath( $file );

		if ( $real ) {
			if ( ! $real_dir || 0 !== strpos( $real, $real_dir . '/' ) ) {
				return 'outside';
			}

			if ( ! is_file( $real ) ) {
				return 'missing';
			}

			return @unlink( $real ) ? 'deleted' : 'failed';
		}

		// Pfad nicht aufloesbar: Fehlen erst bestaetigen, wenn das
		// Elternverzeichnis erfolgreich gelesen wurde und der Dateiname
		// nicht darin vorkommt.
		$parent = realpath( dirname( $file ) );

		if ( ! $parent ) {
			return 'failed';
		}

		if ( ! ( $parent === $real_dir || 0 === strpos( $parent, $real_dir . '/' ) ) ) {
			return 'outside';
		}

		$entries = @scandir( $parent );

		if ( false === $entries ) {
			return 'failed';
		}

		return in_array( basename( $file ), $entries, true ) ? 'failed' : 'missing';
	}

	/**
	 * Prueft, ob ein kanonischer Pfad innerhalb der WordPress-Wurzeln
	 * liegt (WP-Root oder wp-content), damit Symlinks nicht nach aussen
	 * fuehren.
	 *
	 * @param string $real Kanonischer Pfad.
	 *
	 * @return bool
	 */
	private function is_inside_wp_root( $real ) {
		$roots = array_filter(
			array(
				realpath( dirname( ABSPATH ) ),
				realpath( WP_CONTENT_DIR ),
			)
		);

		foreach ( $roots as $root ) {
			if ( $real === $root || 0 === strpos( $real, $root . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sichert ein Verzeichnis gegen direkten Webzugriff: Apache-Deny
	 * plus index.php als Fallback fuer Server ohne .htaccess.
	 *
	 * @param string $dir Geschuetztes Verzeichnis.
	 */
	private function protect_dir( $dir ) {
		$htaccess = $dir . '/.htaccess';

		if ( ! is_file( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core>\n\tRequire all denied\n</IfModule>\n" .
				"<IfModule !mod_authz_core>\n\tDeny from all\n</IfModule>\n";

			if ( false === @file_put_contents( $htaccess, $rules ) ) { // phpcs:ignore ---guard.
				error_log( 'WP Backup API: .htaccess konnte nicht geschrieben werden: ' . $htaccess );
			}
		}

		$index = $dir . '/index.php';

		if ( ! is_file( $index ) ) {
			if ( false === @file_put_contents( $index, "<?php\n// Silence is golden.\n" ) ) { // phpcs:ignore --guard.
				error_log( 'WP Backup API: index.php konnte nicht geschrieben werden: ' . $index );
			}
		}
	}

	/**
	 * Datei- und Jobnamen fuer ein Archiv.
	 *
	 * @param string $job_id Job-ID.
	 *
	 * @return string z. B. backup-example-com-20261205-030000.zip
	 */
	private function archive_name( $job_id ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? $host : 'site';
		$slug = sanitize_file_name( preg_replace( '/[^A-Za-z0-9\-]+/', '-', strtolower( $host ) ) );

		return sprintf( 'backup-%s-%s.zip', $slug, gmdate( 'Ymd-His' ) );
	}

	/**
	 * Legt die drei vereinbarten Wurzelverzeichnisse des Archivs an,
	 * auch wenn sie leer sind.
	 *
	 * @param ZipArchive $zip Offenes Archiv.
	 *
	 * @throws RuntimeException wenn ein Verzeichniseintrag fehlschlaegt.
	 */
	private function add_root_dirs( ZipArchive $zip ) {
		foreach ( array( 'uploads', 'plugins', 'themes' ) as $root ) {
			if ( false === $zip->addEmptyDir( $root ) ) {
				throw new RuntimeException( 'ZIP-Verzeichniseintrag fehlgeschlagen: ' . $root );
			}
		}
	}

	/**
	 * Exportiert die Datenbank als database.sql ins Archiv.
	 *
	 * Der Dump laeuft in einer konsistenten Transaktion; Quell- und
	 * Importzeichensatz werden auf den Zeichensatz der Verbindung
	 * festgelegt. Tabellenumfang: Tabellen des eigenen Prefix ohne
	 * weitere Site-Nummerierung; bei unklarem Umfang wird abgebrochen.
	 * Binaelspalten erhalten _binary-Literale.
	 *
	 * @param ZipArchive $zip     Offenes Archiv.
	 * @param string     $tmp_dir Schreibbares temporäres Verzeichnis.
	 *
	 * @throws RuntimeException wenn der Export unvollständig ist.
	 */
	private function add_database( ZipArchive $zip, $tmp_dir, $heartbeat = null ) {
		$tmp = tempnam( $tmp_dir, 'wbp-db' );

		if ( false === $tmp ) {
			throw new RuntimeException( 'Temporaere Datei fuer den DB-Export konnte nicht erstellt werden.' );
		}

		$this->temp_files[] = $tmp;

		$real_tmp_dir = realpath( $tmp_dir );
		$real_tmp     = realpath( $tmp );

		if ( ! $real_tmp || ! $real_tmp_dir || 0 !== strpos( $real_tmp, $real_tmp_dir . '/' ) ) {
			throw new RuntimeException( 'Temporaere Datei liegt nicht im freigegebenen Verzeichnis: ' . $tmp );
		}

		$this->export_database( $real_tmp, $heartbeat );

		if ( false === $zip->addFile( $real_tmp, 'database.sql' ) ) {
			throw new RuntimeException( 'database.sql konnte nicht ins Archiv aufgenommen werden.' );
		}
	}

	/**
	 * Schreibt einen vollstaendigen SQL-Snapshot in eine vom Aufrufer
	 * vorbereitete Datei im privaten Speicher. Der Aufrufer darf die
	 * Datei erst nach erfolgreicher Rueckkehr veroeffentlichen.
	 *
	 * @param string        $file      Absoluter Pfad zur vorbereiteten Datei.
	 * @param callable|null $heartbeat Worker-Heartbeat.
	 */
	public function export_database( $file, ?callable $heartbeat = null ) {
		$handle = fopen( $file, 'wb' );

		if ( ! $handle ) {
			throw new RuntimeException( 'Temporaere Datei fuer den DB-Export ist nicht beschreibbar.' );
		}

		try {
			$this->write_database_snapshot( $handle, $heartbeat );
			if ( ! fflush( $handle ) ) {
				throw new RuntimeException( 'DB-Export konnte nicht sauber geschrieben werden.' );
			}
		} finally {
			$closed = fclose( $handle );
		}

		if ( ! $closed ) {
			throw new RuntimeException( 'DB-Export konnte nicht sauber geschlossen werden.' );
		}
	}

	/**
	 * Schreibt Schema und Daten aus derselben Snapshot-Transaktion.
	 *
	 * @param resource      $handle    Ausgabe-Stream.
	 * @param callable|null $heartbeat Worker-Heartbeat.
	 */
	private function write_database_snapshot( $handle, $heartbeat ) {
		global $wpdb;

		if ( null === $wpdb->dbh ) {
			$wpdb->query( 'SELECT 1' );
		}

		$dbh = $wpdb->dbh;

		if ( ! $dbh ) {
			throw new RuntimeException( 'Keine Datenbankverbindung fuer den Export.' );
		}

		$charset = $dbh->character_set_name() ?: 'utf8mb4';

		$this->write(
			$handle,
			"-- WP Backup API\n" .
			'-- Erstellt: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n" .
			'-- Host: ' . home_url() . "\n\n" .
			'SET NAMES ' . $charset . ";\n" .
			"SET FOREIGN_KEY_CHECKS=0;\n" .
			"SET sql_mode='NO_AUTO_VALUE_ON_ZERO';\n\n"
		);

		// Sämtliche Abfragen (Schema UND Zeilen) laufen auf DERSELBEN
		// Verbindung, damit ein Verbindungsabbruch den Snapshot bricht
		// statt still neu zu verbinden.
		$tables = $this->dbh_col( $dbh, 'SHOW TABLES', 'SHOW TABLES' );

		$prefix = $wpdb->prefix;

		// Site-Grenze: Tabellen des eigenen Prefix, ohne weitere
		// Site-Nummerierung (Multisite: wp_2_* gehört nicht zur Hauptsite).
		$scoped = array_values(
			array_filter(
				$tables,
				function ( $table ) use ( $prefix ) {
					if ( 0 !== strpos( $table, $prefix ) ) {
						return false;
					}

					$rest = substr( $table, strlen( $prefix ) );

					return ! preg_match( '/^\d+_/', $rest );
				}
			)
		);

		if ( empty( $scoped ) ) {
			throw new RuntimeException( 'Keine Tabellen mit Prefix "' . $prefix . '" gefunden – Tabellenumfang unklar.' );
		}

		// Snapshot GARANTIE: konsistenter Snapshot nur unter REPEATABLE READ.
		if (
			false === $dbh->query( "SET SESSION transaction_isolation = 'REPEATABLE-READ'" )
			&& false === $dbh->query( "SET SESSION tx_isolation = 'REPEATABLE-READ'" )
		) {
			throw new RuntimeException( 'Isolation-Level REPEATABLE-READ nicht setzbar: ' . $dbh->error );
		}

		if ( false === $dbh->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' ) ) {
			throw new RuntimeException( 'Konsistenz-Transaktion konnte nicht gestartet werden: ' . $dbh->error );
		}

		try {
			foreach ( $scoped as $table ) {
				$escaped = str_replace( '`', '``', $table );

				$create_result = $dbh->query( "SHOW CREATE TABLE `$escaped`" );
				$create_row    = $create_result ? $create_result->fetch_row() : null;

				if ( $create_result ) {
					$create_result->free();
				}

				if ( ! $create_row || empty( $create_row[1] ) ) {
					throw new RuntimeException( 'SHOW CREATE TABLE fehlgeschlagen fuer Tabelle: ' . $table );
				}

				$this->write( $handle, "DROP TABLE IF EXISTS `$escaped`;\n" . $create_row[1] . ";\n\n" );

				$this->export_table_rows( $handle, $dbh, $escaped, $heartbeat );
				$this->beat( $heartbeat );
			}

			if ( false === $dbh->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'COMMIT fehlgeschlagen: ' . $dbh->error );
			}
		} catch ( Throwable $e ) {
			$dbh->query( 'ROLLBACK' );
			throw $e;
		}

		$this->write( $handle, "SET FOREIGN_KEY_CHECKS=1;\n" );
	}

	/**
	 * Liest eine Spalte einer Abfrage über das gegebene mysqli-Handle.
	 *
	 * @param object $dbh     mysqli-Handle.
	 * @param string $query   Abfrage.
	 * @param string $context Fehlerkontext.
	 *
	 * @return string[] Werte der ersten Spalte.
	 *
	 * @throws RuntimeException bei Fehler.
	 */
	private function dbh_col( $dbh, $query, $context ) {
		$result = $dbh->query( $query );

		if ( ! $result ) {
			throw new RuntimeException( $context . ' fehlgeschlagen: ' . $dbh->error );
		}

		$values = array();

		while ( $row = $result->fetch_row() ) {
			$values[] = $row[0];
		}

		$result->free();

		return $values;
	}

	/**
	 * Schreibt alle Zeilen einer Tabelle als INSERT-Statements.
	 *
	 * Streamt per MYSQLI_USE_RESULT; Batches werden nach Zeilen UND
	 * Bytes begrenzt. Fehler und unvollständige Writes werfen.
	 *
	 * @param resource $handle Offener Datei-Handle.
	 * @param object   $dbh    mysqli-Handle.
	 * @param string   $table  Tabellenname (mit Backticks geescapt).
	 *
	 * @throws RuntimeException bei Fehler oder unvollständigem Write.
	 */
	private function export_table_rows( $handle, $dbh, $table, $heartbeat = null ) {
		$columns = $this->writable_columns( $dbh, $table );

		if ( empty( $columns ) ) {
			throw new RuntimeException( 'Keine schreibbaren Spalten fuer Tabelle ' . $table . '.' );
		}

		$quoted = array();

		foreach ( $columns as $column ) {
			$quoted[] = '`' . str_replace( '`', '``', $column ) . '`';
		}

		$col_list   = implode( ',', $quoted );
		$insert_head = "INSERT INTO `$table` ({$col_list}) VALUES\n";

		$result = $dbh->query( "SELECT {$col_list} FROM `$table`", MYSQLI_USE_RESULT );

		if ( ! $result ) {
			throw new RuntimeException( 'SELECT fehlgeschlagen fuer Tabelle ' . $table . ': ' . $dbh->error );
		}

		try {
			$fields = $result->fetch_fields();
			$binary = array();

			if ( $fields ) {
				foreach ( $fields as $offset => $field ) {
					$binary[ $offset ] = ( $field->flags & MYSQLI_BINARY_FLAG ) === MYSQLI_BINARY_FLAG;
				}
			}

			$buffer     = '';
			$buffer_len = 0;
			$count      = 0;

			while ( $row = $result->fetch_row() ) {
				$values = array();

				foreach ( $row as $offset => $value ) {
					$values[] = $this->sql_value( $value, $dbh, isset( $binary[ $offset ] ) && $binary[ $offset ] );
				}

				$row_sql = '(' . implode( ',', $values ) . ')';

				// Batchgrenze VOR dem Anhaengen einer Zeile pruefen
				// (Zeilen UND Bytes).
				if (
					$count > 0
					&& (
						$count >= self::ROWS_PER_INSERT
						|| ( $buffer_len + 2 + strlen( $row_sql ) ) > self::MAX_INSERT_BYTES
					)
				) {
					$this->write( $handle, $buffer . ";\n\n" );
					$this->beat( $heartbeat );
					$buffer     = '';
					$buffer_len = 0;
					$count      = 0;
				}

				if ( 0 === $count ) {
					$buffer     = $insert_head;
					$buffer_len = strlen( $buffer );
				} else {
					$buffer     .= ",\n";
					$buffer_len += 2;
				}

				$buffer     .= $row_sql;
				$buffer_len += strlen( $row_sql );
				$count++;
			}

			if ( $dbh->errno ) {
				throw new RuntimeException( 'Lesefehler im unbuffered Resultset von ' . $table . ': ' . $dbh->error );
			}

			if ( $count > 0 ) {
				$this->write( $handle, $buffer . ";\n\n" );
			}
		} finally {
			$result->free();
		}
	}

	/**
	 * Listet die schreibbaren Spalten einer Tabelle (ohne generierte
	 * Spalten), damit der Restore-Insert nicht von MySQL zurueckgewiesen
	 * wird.
	 *
	 * @param object $dbh   mysqli-Handle.
	 * @param string $table Tabellenname (ohne Backticks).
	 *
	 * @return string[] Spaltennamen.
	 *
	 * @throws RuntimeException wenn SHOW COLUMNS fehlschlaegt.
	 */
	private function writable_columns( $dbh, $table ) {
		$result = $dbh->query( "SHOW COLUMNS FROM `$table`" );

		if ( ! $result ) {
			throw new RuntimeException( 'SHOW COLUMNS fehlgeschlagen fuer Tabelle ' . $table . ': ' . $dbh->error );
		}

		$columns = array();

		while ( $row = $result->fetch_assoc() ) {
			$extra = isset( $row['Extra'] ) ? strtoupper( $row['Extra'] ) : '';

			if ( preg_match( '/(VIRTUAL|STORED)\s+GENERATED/', $extra ) ) {
				continue;
			}

			$columns[] = $row['Field'];
		}

		$result->free();

		return $columns;
	}

	/**
	 * Escaped einen Wert fuer den SQL-Export.
	 *
	 * Reguläre Werte: real_escape_string() laesst alle uebrigen Bytes
	 * bytegetreu durch. Binaelspalten: bytegetreues Hex-Literal, damit
	 * der Import die Bytes eindeutig interpretiert.
	 *
	 * @param mixed  $value     Rohwert.
	 * @param object $dbh       mysqli-Handle.
	 * @param bool   $is_binary True fuer Binaelspalten.
	 *
	 * @return string SQL-Literal.
	 */
	private function sql_value( $value, $dbh, $is_binary = false ) {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( $is_binary ) {
			// Hex-Literal: auch X'' ist fuer leere Binaerwerte gueltig.
			return "X'" . bin2hex( (string) $value ) . "'";
		}

		return "'" . $dbh->real_escape_string( (string) $value ) . "'";
	}

	/**
	 * Pruefender Write: wirft bei Kurzschluss oder Fehler.
	 *
	 * @param resource $handle Offener Datei-Handle.
	 * @param string   $data   Zu schreibende Daten.
	 *
	 * @throws RuntimeException bei unvollstaendigem Write.
	 */
	private function write( $handle, $data ) {
		$written = @fwrite( $handle, $data );

		if ( false === $written || $written !== strlen( $data ) ) {
			throw new RuntimeException( 'SQL-Export: Write in temporäre Datei unvollständig oder fehlgeschlagen.' );
		}
	}

	/**
	 * Fuegt ein Verzeichnis rekursiv ins Archiv ein.
	 *
	 * Symlinks werden nicht verfolgt (Quelle nie verlassen); Einträge
	 * mit " .. "-Pfadsegmenten werden uebersprungen und protokolliert.
	 *
	 * @param ZipArchive $zip    Offenes Archiv.
	 * @param string     $source Quellverzeichnis.
	 * @param string     $prefix Zielprefix im Archiv (z. B. "uploads").
	 *
	 * @throws RuntimeException wenn ein Dateieintrag fehlschlaegt.
	 */
	private function add_directory( ZipArchive $zip, $source, $prefix, $heartbeat = null ) {
		if ( ! $source || ! is_dir( $source ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		$base       = rtrim( $source, '/\\' );
		$unreadable = array();

		foreach ( $iterator as $item ) {
			if ( ! $item->isFile() || $item->isLink() ) {
				continue;
			}

			if ( ! $item->isReadable() ) {
				$unreadable[] = $item->getPathname();
				continue;
			}

			$path = str_replace( '\\', '/', $item->getPathname() );
			$rel  = substr( $path, strlen( $base ) + 1 );

			if ( ! $this->has_valid_segments( $rel ) ) {
				error_log( 'WP Backup API: Archiv-Eintrag uebersprungen (ungueltige Pfadsegmente): ' . $rel );
				continue;
			}

			$entry = $prefix . '/' . $rel;

			if ( false === $zip->addFile( $item->getPathname(), $entry ) ) {
				throw new RuntimeException( 'ZIP-Eintrag fehlgeschlagen: ' . $entry );
			}

			$this->beat( $heartbeat );
		}

		// Nicht lesbare reguläre Dateien machen den Job erkennbar
		// unvollständig – sie werden nicht still übersprungen.
		if ( ! empty( $unreadable ) ) {
			throw new RuntimeException(
				sprintf(
					'%d Datei(en) in %s nicht lesbar (z. B. %s).',
					count( $unreadable ),
					$prefix,
					$unreadable[0]
				)
			);
		}
	}

	/**
	 * Prueft relative Pfadsegmente auf gueltige Namen (kein ".."-Segment).
	 *
	 * @param string $rel Relativer Pfad.
	 *
	 * @return bool
	 */
	private function has_valid_segments( $rel ) {
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Schliesst ein Archiv ohne Fehlermeldung (Fehlerpfad).
	 *
	 * @param ZipArchive $zip Archiv.
	 */
	private function close_quietly( ZipArchive $zip ) {
		try {
			// Keine vorgemerkten Dateien mehr komprimieren.
			@$zip->unchangeAll();
			@$zip->close();
		} catch ( Throwable $e ) {
			// Ein bereits geschlossenes Archiv nicht nochmals schliessen.
		}
	}

	/**
	 * Ruft den Worker-Heartbeat auf (falls vorhanden); standardmaessig
	 * gedrosselt auf hoechstens einen Aufruf je 15 Sekunden, damit auch lange
	 * Exportphasen die Lock-Exklusivitaet halten.
	 *
	 * @param callable|null $heartbeat Callback.
	 * @param bool          $force     Drosselung umgehen.
	 * @param string|null   $phase     Neue Phase, falls sie sich aendert.
	 */
	private function beat( $heartbeat, $force = false, $phase = null ) {
		if ( ! $heartbeat ) {
			return;
		}

		$now = microtime( true );

		if ( ! $force && ( $now - $this->last_beat ) < 15 ) {
			return;
		}

		$this->last_beat = $now;

		call_user_func( $heartbeat, $phase );
	}

	/**
	 * Loescht alle nach close() noetigen temporären Dateien.
	 */
	private function discard_temp_files() {
		foreach ( $this->temp_files as $tmp ) {
			$this->unlink_file( $tmp );
		}

		$this->temp_files = array();
	}

	/**
	 * Loescht eine Datei, protokolliert Fehler.
	 *
	 * @param string $file Pfad.
	 */
	private function unlink_file( $file ) {
		if ( $file && is_file( $file ) && ! @unlink( $file ) ) {
			error_log( 'WP Backup API: Datei konnte nicht geloescht werden: ' . $file );
		}
	}
}
