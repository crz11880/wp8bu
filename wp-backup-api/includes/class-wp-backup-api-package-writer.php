<?php
/**
 * Schreibt begrenzte Dateipakete mit atomarem Wiederaufnahmepunkt.
 *
 * @package WpBackupApi
 */

defined( 'ABSPATH' ) || exit;

final class WP_Backup_API_Package_Writer {

	const MAX_BYTES   = 16 * 1024 * 1024;
	const MAX_STEPS   = 256;
	const FORMAT      = 'wp-backup-api/parts-v1';

	/**
	 * Schreibt das naechste Dateipaket. Nutzdaten und Wiederaufnahmepunkt
	 * werden gemeinsam sichtbar. Der Aufrufer haelt die Ausfuehrungssperre
	 * und uebergibt ein privates, bereits vorbereitetes Job-Verzeichnis.
	 *
	 * @param string        $directory Privates Job-Verzeichnis.
	 * @param array         $roots     Archivpraefix => absoluter Quellpfad.
	 * @param callable|null $heartbeat Callback ohne Argumente.
	 * @return array|null Metadaten des neuen Pakets oder null am Ende.
	 */
	public function write_next( $directory, $roots, ?callable $heartbeat = null ) {
		$packages  = $this->package_paths( $directory );
		$source_id = hash( 'sha256', json_encode( $roots, JSON_THROW_ON_ERROR ) );
		$previous  = $packages ? $this->read_checkpoint( end( $packages ) ) : null;
		if ( $previous && $previous['source_id'] !== $source_id ) {
			throw new RuntimeException( 'Quellverzeichnisse haben sich seit Beginn des Backups geaendert.' );
		}
		if ( $previous && $previous['done'] ) {
			return null;
		}

		$state  = $previous['state'] ?? array(
			'root'  => 0,
			'stack' => array( array( 'path' => '', 'after' => null ) ),
			'file'  => null,
		);
		$number = ( $previous['number'] ?? 0 ) + 1;
		if ( $number > 999999 ) {
			throw new RuntimeException( 'Paketnummer liegt ausserhalb des unterstuetzten Bereichs.' );
		}

		$name    = sprintf( 'part-%06d', $number );
		$staging = $directory . '/' . $name . '.tmp';
		$this->discard_staging( $staging );
		if ( ! mkdir( $staging, 0700 ) ) {
			throw new RuntimeException( 'Arbeitsverzeichnis fuer das Dateipaket konnte nicht erstellt werden.' );
		}

		$payload = $staging . '/data.bin';
		try {
			$handle = fopen( $payload, 'xb' );
			if ( ! $handle ) {
				throw new RuntimeException( 'Dateipaket konnte nicht geoeffnet werden.' );
			}

			try {
				$entries = $this->write_payload( $handle, $roots, $state, $heartbeat );
				$bytes   = ftell( $handle );
				if ( false === $bytes || ! fflush( $handle ) ) {
					throw new RuntimeException( 'Dateipaket konnte nicht sauber geschrieben werden.' );
				}
			} finally {
				$closed = fclose( $handle );
			}

			$checksum = hash_file( 'sha256', $payload );
			if ( ! $closed || false === $checksum ) {
				throw new RuntimeException( 'Dateipaket konnte nicht abgeschlossen werden.' );
			}

			$checkpoint = array(
				'format'    => self::FORMAT,
				'source_id' => $source_id,
				'number'    => $number,
				'bytes'     => $bytes,
				'sha256'    => $checksum,
				'entries'   => $entries,
				'done'      => $state['root'] >= count( $roots ),
				'state'     => $state,
			);
			$json = json_encode( $checkpoint, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
			if ( strlen( $json ) !== file_put_contents( $staging . '/checkpoint.json', $json ) ) {
				throw new RuntimeException( 'Wiederaufnahmepunkt konnte nicht gespeichert werden.' );
			}

			if ( $heartbeat ) {
				$heartbeat();
			}

			if ( ! rename( $staging, $directory . '/' . $name ) ) {
				throw new RuntimeException( 'Dateipaket konnte nicht veroeffentlicht werden.' );
			}

			return $checkpoint;
		} catch ( Throwable $error ) {
			$this->discard_staging( $staging );
			throw $error;
		}
	}

	/**
	 * Liefert das oeffentliche Manifest erst fuer einen vollstaendigen Satz.
	 * Ausschliesslich Metadaten fuer Download und Restore, keine internen
	 * Pfade oder Wiederaufnahme-Daten.
	 *
	 * @param string $directory         Privates Job-Verzeichnis.
	 * @param string $wordpress_version WordPress-Version aus dem Job-Start.
	 * @param string $php_version     PHP-Version aus dem Job-Start.
	 * @param array  $database          Bytezahl und SHA-256 des SQL-Snapshots.
	 * @return array|null
	 */
	public function manifest( $directory, $wordpress_version, $php_version, $database ) {
		$paths = $this->package_paths( $directory );
		if ( ! $paths || ! $this->read_checkpoint( end( $paths ) )['done'] ) {
			return null;
		}

		$database_file = $directory . '/database.sql';
		if ( ! is_file( $database_file ) || is_link( $database_file )
			|| empty( $database['bytes'] ) || $database['bytes'] !== filesize( $database_file )
			|| ! preg_match( '/\A[0-9a-f]{64}\z/', $database['sha256'] ?? '' ) ) {
			throw new RuntimeException( 'SQL-Snapshot fehlt oder ist unvollstaendig.' );
		}

		$parts = array();
		foreach ( $paths as $index => $path ) {
			$checkpoint = $this->read_checkpoint( $path );
			$number     = $index + 1;
			$file       = $path . '/data.bin';
			if ( basename( $path ) !== sprintf( 'part-%06d', $number ) || $number !== $checkpoint['number']
				|| ! is_file( $file ) || is_link( $file ) || $checkpoint['bytes'] !== filesize( $file ) ) {
				throw new RuntimeException( 'Dateipaket fehlt oder ist unvollstaendig.' );
			}

			$parts[] = array(
				'name'    => basename( $path ) . '.bin',
				'bytes'   => $checkpoint['bytes'],
				'sha256'  => $checkpoint['sha256'],
				'entries' => $checkpoint['entries'],
			);
		}

		return array(
			'format'            => self::FORMAT,
			'wordpress_version' => $wordpress_version,
			'php_version'       => $php_version,
			'database'          => array(
				'name'   => 'database.sql',
				'bytes'  => $database['bytes'],
				'sha256' => $database['sha256'],
			),
			'parts'             => $parts,
		);
	}

	private function package_paths( $directory ) {
		$paths = glob( $directory . '/part-[0-9][0-9][0-9][0-9][0-9][0-9]' );
		if ( false === $paths ) {
			throw new RuntimeException( 'Paketverzeichnis konnte nicht gelesen werden.' );
		}

		return $paths;
	}

	/**
	 * Schreibt Ausschnitte von Dateien in einen Nutzdaten-Stream.
	 */
	private function write_payload( $handle, $roots, &$state, $heartbeat ) {
		$entries  = array();
		$prefixes = array_keys( $roots );
		$scans    = array();
		$bytes    = 0;

		for ( $steps = 0; $steps < self::MAX_STEPS && $bytes < self::MAX_BYTES && $state['root'] < count( $roots ); ++$steps ) {
			$prefix = $prefixes[ $state['root'] ];
			$root   = $roots[ $prefix ];

			if ( null === $state['file'] ) {
				$directory = $this->advance( $root, $state, $scans );
				if ( null !== $directory ) {
					$entries[] = array( 'type' => 'directory', 'path' => $prefix . '/' . $directory );
				}
				continue;
			}

			$file   = &$state['file'];
			$path   = $this->source_path( $root, $file['path'] );
			$length = min( self::MAX_BYTES - $bytes, $file['size'] - $file['offset'] );
			$this->copy_range( $path, $file, $handle, $length );
			$entries[] = array(
				'type'        => 'file',
				'path'        => $prefix . '/' . $file['path'],
				'file_size'   => $file['size'],
				'file_offset' => $file['offset'],
				'part_offset' => $bytes,
				'bytes'       => $length,
			);
			$bytes          += $length;
			$file['offset'] += $length;
			unset( $file );

			if ( $state['file']['offset'] === $state['file']['size'] ) {
				$state['file'] = null;
			}
			if ( $heartbeat ) {
				$heartbeat();
			}
		}

		return $entries;
	}

	/**
	 * Geht einen Schritt durch den Baum; speichert Dateiname statt
	 * numerischem Verzeichnisindex, damit Retry dieselbe Position kennt.
	 */
	private function advance( $root, &$state, &$scans ) {
		if ( ! $state['stack'] ) {
			++$state['root'];
			$state['stack'][] = array( 'path' => '', 'after' => null );
			return;
		}

		$frame = &$state['stack'][ count( $state['stack'] ) - 1 ];
		$dir   = $this->source_path( $root, $frame['path'] );
		if ( ! isset( $scans[ $dir ] ) ) {
			$names = scandir( $dir, SCANDIR_SORT_NONE );
			if ( false === $names ) {
				throw new RuntimeException( 'Quellverzeichnis konnte nicht gelesen werden.' );
			}
			sort( $names, SORT_STRING );
			$scans[ $dir ] = array(
				'names'  => $names,
				'offset' => 0,
			);
		}

		$scan = &$scans[ $dir ];
		while ( isset( $scan['names'][ $scan['offset'] ] ) ) {
			$name = $scan['names'][ $scan['offset']++ ];
			if ( '.' === $name || '..' === $name || ( null !== $frame['after'] && strcmp( $name, $frame['after'] ) <= 0 ) ) {
				continue;
			}

			$frame['after'] = $name;
			if ( false !== strpos( $name, '\\' ) || 1 !== preg_match( '//u', $name ) ) {
				throw new RuntimeException( 'Nicht unterstuetzter Dateiname im Backup-Baum.' );
			}
			$relative = '' === $frame['path'] ? $name : $frame['path'] . '/' . $name;
			$path     = $dir . '/' . $name;
			if ( is_link( $path ) ) {
				return;
			}
			if ( is_dir( $path ) ) {
				$state['stack'][] = array( 'path' => $relative, 'after' => null );
				return $relative;
			} elseif ( is_file( $path ) ) {
				$stat = stat( $path );
				if ( false === $stat ) {
					throw new RuntimeException( 'Quelldatei konnte nicht geprueft werden.' );
				}
				$state['file'] = array(
					'path'   => $relative,
					'offset' => 0,
					'size'   => $stat['size'],
					'mtime'  => $stat['mtime'],
				);
			}
			return;
		}

		unset( $scans[ $dir ] );
		array_pop( $state['stack'] );
	}

	private function copy_range( $path, $file, $output, $length ) {
		$input = fopen( $path, 'rb' );
		if ( ! $input ) {
			throw new RuntimeException( 'Quelldatei konnte nicht geoeffnet werden.' );
		}

		try {
			$stat = fstat( $input );
			if ( ! $stat || $file['size'] !== $stat['size'] || $file['mtime'] !== $stat['mtime']
				|| ( $length > 0 && $length !== stream_copy_to_stream( $input, $output, $length, $file['offset'] ) ) ) {
				throw new RuntimeException( 'Quelldatei wurde waehrend des Backups geaendert oder konnte nicht gelesen werden.' );
			}
			$after = fstat( $input );
			if ( ! $after || $file['size'] !== $after['size'] || $file['mtime'] !== $after['mtime'] ) {
				throw new RuntimeException( 'Quelldatei wurde waehrend des Kopierens geaendert.' );
			}
		} finally {
			fclose( $input );
		}
	}

	private function source_path( $root, $relative ) {
		clearstatcache( true );
		$base = realpath( $root );
		$path = $base && '' !== $relative ? $base . '/' . $relative : $base;
		$real = $path ? realpath( $path ) : false;
		if ( ! $real || $real !== $path ) {
			throw new RuntimeException( 'Quellpfad hat sich geaendert oder ist nicht erreichbar.' );
		}

		return $real;
	}

	private function read_checkpoint( $path ) {
		$checkpoint = $path . '/checkpoint.json';
		if ( is_link( $path ) || is_link( $checkpoint ) ) {
			throw new RuntimeException( 'Wiederaufnahmepunkt darf kein symbolischer Link sein.' );
		}

		$json = file_get_contents( $checkpoint );
		if ( false === $json ) {
			throw new RuntimeException( 'Wiederaufnahmepunkt konnte nicht gelesen werden.' );
		}
		$data = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		if ( ( $data['format'] ?? '' ) !== self::FORMAT || ! isset( $data['source_id'], $data['state'], $data['done'], $data['number'] ) ) {
			throw new RuntimeException( 'Ungueltiger Wiederaufnahmepunkt.' );
		}
		return $data;
	}

	private function discard_staging( $directory ) {
		if ( is_link( $directory ) ) {
			throw new RuntimeException( 'Paket-Arbeitsverzeichnis ist ein symbolischer Link.' );
		}
		if ( ! is_dir( $directory ) ) {
			return;
		}

		foreach ( array( 'data.bin', 'checkpoint.json' ) as $name ) {
			$path = $directory . '/' . $name;
			if ( ( is_file( $path ) || is_link( $path ) ) && ! unlink( $path ) ) {
				throw new RuntimeException( 'Unvollstaendiges Paket konnte nicht verworfen werden.' );
			}
		}
		if ( ! rmdir( $directory ) ) {
			throw new RuntimeException( 'Paket-Arbeitsverzeichnis konnte nicht entfernt werden.' );
		}
	}
}
