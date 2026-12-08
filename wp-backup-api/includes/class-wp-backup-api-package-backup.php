<?php
/**
 * Privater Arbeitsstand fuer paketweise Backups.
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

final class WP_Backup_API_Package_Backup {

	/**
	 * @var WP_Backup_Api_Archiver
	 */
	private $archiver;

	/**
	 * @var string
	 */
	private $job_id;

	public function __construct( WP_Backup_Api_Archiver $archiver, $job_id ) {
		if ( ! preg_match( '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $job_id ) ) {
			throw new InvalidArgumentException( 'Ungueltige Backup-ID.' );
		}
		$this->archiver = $archiver;
		$this->job_id   = $job_id;
	}

	/**
	 * Fuehrt einen Schritt aus. Der Aufrufer haelt die Website-Sperre.
	 *
	 * @param string   $wordpress_version Beim Job-Start gespeicherte WP-Version.
	 * @param string   $php_version     Beim Job-Start gespeicherte PHP-Version.
	 * @param callable $heartbeat       Abbruchpruefung mit aktueller Phase.
	 * @return array Ergebnis; finished ist erst nach Manifest-Publikation wahr.
	 */
	public function step( $wordpress_version, $php_version, callable $heartbeat ) {
		if ( is_multisite() ) {
			throw new RuntimeException( 'Multisite-Installationen werden bisher nicht unterstuetzt.' );
		}

		$directory = $this->directory( true );
		$database  = $directory . '/database.sql';
		$index     = $directory . '/database.json';
		$manifest  = $directory . '/manifest.json';

		if ( ! $this->is_file( $database ) ) {
			$heartbeat( 'database' );
			$temp = $database . '.tmp';
			$this->discard_temp( $temp );
			try {
				$this->archiver->export_database(
					$temp,
					function () use ( $heartbeat ) {
						$heartbeat( 'database' );
					}
				);
				$heartbeat( 'database' );
				if ( ! rename( $temp, $database ) ) {
					throw new RuntimeException( 'SQL-Snapshot konnte nicht veroeffentlicht werden.' );
				}
			} finally {
				$this->discard_temp( $temp );
			}
			return array( 'finished' => false );
		}

		if ( ! $this->is_file( $index ) ) {
			$heartbeat( 'checksum' );
			$this->write_json( $index, $this->file_metadata( $database ) );
			return array( 'finished' => false );
		}

		if ( ! $this->is_file( $manifest ) ) {
			$heartbeat( 'packaging' );
			$writer = new WP_Backup_API_Package_Writer();
			$part   = $writer->write_next(
				$directory,
				$this->roots(),
				function () use ( $heartbeat ) {
					$heartbeat( 'packaging' );
				}
			);
			if ( null !== $part && ! $part['done'] ) {
				return array( 'finished' => false, 'parts' => $part['number'] );
			}

			$heartbeat( 'publishing' );
			$document = $writer->manifest( $directory, $wordpress_version, $php_version, $this->read_json( $index ) );
			if ( null === $document ) {
				throw new RuntimeException( 'Manifest konnte nicht erstellt werden.' );
			}
			$this->write_json( $manifest, $document );
		}

		$metadata = $this->file_metadata( $manifest );
		return array( 'finished' => true, 'checksum' => $metadata['sha256'] );
	}

	/**
	 * Findet ein im Manifest aufgefuehrtes Download-Objekt.
	 *
	 * @param string $name Oeffentlicher Dateiname.
	 * @return array|null Metadaten und interner Pfad.
	 */
	public function download( $name ) {
		$directory = $this->directory( false );
		if ( null === $directory ) {
			return null;
		}
		$manifest = $directory . '/manifest.json';
		if ( ! $this->is_file( $manifest ) ) {
			return null;
		}

		if ( 'manifest.json' === $name ) {
			return $this->file_metadata( $manifest ) + array( 'path' => $manifest, 'type' => 'application/json' );
		}

		$data = $this->read_json( $manifest );
		if ( 'database.sql' === $name ) {
			return $data['database'] + array( 'path' => $directory . '/database.sql', 'type' => 'application/octet-stream' );
		}
		if ( ! preg_match( '/\Apart-([0-9]{6})\.bin\z/', $name, $match ) ) {
			return null;
		}
		$part = $data['parts'][ (int) $match[1] - 1 ] ?? null;
		if ( ! $part || $part['name'] !== $name ) {
			return null;
		}

		return array(
			'bytes'  => $part['bytes'],
			'sha256' => $part['sha256'],
			'path'   => $directory . '/part-' . $match[1] . '/data.bin',
			'type'   => 'application/octet-stream',
		);
	}

	/**
	 * Entfernt nur die zu diesem Paketjob gehoerenden lokalen Daten.
	 * Ausschliesslich nach dauerhaft gespeicherter Transferbestaetigung
	 * oder ausdruecklichem Verwerfen eines gescheiterten Jobs aufrufen.
	 */
	public function discard() {
		$directory = $this->directory( false );
		if ( null === $directory ) {
			return;
		}

		$entries = scandir( $directory );
		if ( false === $entries ) {
			throw new RuntimeException( 'Backup-Verzeichnis konnte nicht gelesen werden.' );
		}
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			$path = $directory . '/' . $entry;
			if ( preg_match( '/\Apart-[0-9]{6}(?:\.tmp)?\z/', $entry ) && is_dir( $path ) && ! is_link( $path ) ) {
				$this->discard_temp( $path . '/data.bin' );
				$this->discard_temp( $path . '/checkpoint.json' );
				if ( ! rmdir( $path ) ) {
					throw new RuntimeException( 'Dateipaket konnte nicht entfernt werden.' );
				}
			} elseif ( preg_match( '/\A(?:database\.(?:sql|json)|manifest\.json)(?:\.tmp)?\z/', $entry ) ) {
				$this->discard_temp( $path );
			} else {
				throw new RuntimeException( 'Unbekannter Eintrag im privaten Backup-Verzeichnis.' );
			}
		}
		if ( ! rmdir( $directory ) ) {
			throw new RuntimeException( 'Backup-Verzeichnis konnte nicht entfernt werden.' );
		}
	}

	private function roots() {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			throw new RuntimeException( 'Uploads-Verzeichnis nicht verfuegbar.' );
		}

		return array_filter(
			array(
				'uploads' => $uploads['basedir'] ?? '',
				'plugins' => WP_PLUGIN_DIR,
				'themes'  => get_theme_root(),
			),
			'is_dir'
		);
	}

	private function directory( $create ) {
		$base = realpath( $this->archiver->storage_dir() );
		if ( ! $base ) {
			throw new RuntimeException( 'Privater Backup-Speicher nicht verfuegbar.' );
		}

		$directory = $base . '/packages-' . $this->job_id;
		if ( is_link( $directory ) ) {
			throw new RuntimeException( 'Backup-Verzeichnis ist ein symbolischer Link.' );
		}
		if ( ! is_dir( $directory ) ) {
			if ( ! $create ) {
				return null;
			}
			if ( ! mkdir( $directory, 0700 ) ) {
				throw new RuntimeException( 'Backup-Verzeichnis konnte nicht erstellt werden.' );
			}
		}
		if ( $directory !== realpath( $directory ) ) {
			throw new RuntimeException( 'Backup-Verzeichnis liegt nicht im privaten Speicher.' );
		}
		return $directory;
	}

	private function is_file( $path ) {
		if ( is_link( $path ) ) {
			throw new RuntimeException( 'Backup-Datei ist ein symbolischer Link.' );
		}
		return is_file( $path );
	}

	private function discard_temp( $path ) {
		if ( ( is_link( $path ) || file_exists( $path ) ) && ! unlink( $path ) ) {
			throw new RuntimeException( 'Backup-Datei konnte nicht entfernt werden.' );
		}
	}

	private function file_metadata( $file ) {
		$size = filesize( $file );
		$hash = hash_file( 'sha256', $file );
		if ( false === $size || false === $hash ) {
			throw new RuntimeException( 'Backup-Datei konnte nicht geprueft werden.' );
		}
		return array( 'bytes' => $size, 'sha256' => $hash );
	}

	private function read_json( $file ) {
		$json = file_get_contents( $file );
		if ( false === $json ) {
			throw new RuntimeException( 'Backup-Metadaten konnten nicht gelesen werden.' );
		}
		return json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}

	private function write_json( $file, $data ) {
		$temp = $file . '.tmp';
		$this->discard_temp( $temp );
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		if ( strlen( $json ) !== file_put_contents( $temp, $json ) || ! rename( $temp, $file ) ) {
			throw new RuntimeException( 'Backup-Metadaten konnten nicht gespeichert werden.' );
		}
	}
}
