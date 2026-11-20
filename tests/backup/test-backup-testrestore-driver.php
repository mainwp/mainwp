<?php
/**
 * Test-restore (Level-5 verified restore) driver tests.
 *
 * The driver reuses the real resolve -> stage pipeline to land decrypted,
 * hash-verified artifacts, then applies them into a throwaway sandbox - a
 * scratch database and a temp directory that never touch the live site. A
 * good snapshot passes its assertions and records a pass on the snapshot row;
 * an encrypted snapshot proves the staged-decrypt path end to end; a corrupt
 * dump records a fail without disturbing live data; and the sandbox is always
 * torn down, on pass and on fail alike.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

require_once __DIR__ . '/trait-backup-private-root-fixture.php';

use MainWP\Dashboard\MainWP_Backup_Encryption;
use MainWP\Dashboard\MainWP_Backup_Error_Codes;
use MainWP\Dashboard\MainWP_Backup_Restore_Transfer_Driver;
use MainWP\Dashboard\MainWP_Backup_Snapshots;
use MainWP\Dashboard\MainWP_Backup_Storage_Destinations;
use MainWP\Dashboard\MainWP_Backup_Storage_Local;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Driver;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Sandbox;
use MainWP\Dashboard\MainWP_DB;
use MainWP\Dashboard\MainWP_Keys_Manager;

/**
 * Restore transfer driver that serves remote objects from a pinned base path,
 * mirroring the seam the decryption tests use.
 */
class TestRestore_Remote_Transfer_Driver extends MainWP_Backup_Restore_Transfer_Driver {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- test double.

	/**
	 * Base path the stub provider serves objects from.
	 *
	 * @var string
	 */
	public $remote_base = '';

	/**
	 * Serve remote objects from the pinned base via the real local provider.
	 *
	 * @param int $snapshot_id Snapshot id.
	 *
	 * @return \MainWP\Dashboard\MainWP_Backup_Storage_Provider|null
	 */
	protected function provider_for_snapshot( int $snapshot_id ): ?\MainWP\Dashboard\MainWP_Backup_Storage_Provider {
		if ( '' === $this->remote_base ) {
			return null;
		}
		return new MainWP_Backup_Storage_Local( array( 'base_path' => $this->remote_base ) );
	}
}

/**
 * Transfer driver whose staging never finishes within budget: it returns
 * the neutral not-done outcome (done=false, error=null) the real driver
 * produces at a mid-flight deadline or a pending chunk reassembly, so the
 * caller's handling of an unfinished-but-not-failed staging can be exercised.
 */
class TestRestore_Incomplete_Staging_Driver extends MainWP_Backup_Restore_Transfer_Driver {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- test double.

	/**
	 * Never finish staging, and report no error (a budget miss, not a failure).
	 *
	 * @param int   $job_id   Staging job id.
	 * @param array $plan     Plan entries (by reference).
	 * @param float $deadline Slice deadline.
	 *
	 * @return array
	 */
	public function stage_artifacts( int $job_id, array &$plan, float $deadline ): array {
		return array(
			'done'  => false,
			'error' => null,
		);
	}
}

/**
 * Test-restore driver with the transfer driver pinned, so an encrypted
 * snapshot can be staged from a local stand-in for cloud storage.
 */
class Testable_TestRestore_Driver extends MainWP_Backup_TestRestore_Driver {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- test double above.

	/**
	 * Pinned transfer driver, or null for the real one.
	 *
	 * @var MainWP_Backup_Restore_Transfer_Driver|null
	 */
	public $driver = null;

	/**
	 * Pinned sandbox.
	 *
	 * @var MainWP_Backup_TestRestore_Sandbox|null
	 */
	public $sandbox = null;

	/**
	 * Exercise the interleaving seam.
	 *
	 * @return MainWP_Backup_TestRestore_Sandbox Sandbox seam.
	 */
	protected function make_sandbox(): MainWP_Backup_TestRestore_Sandbox {
		return $this->sandbox ?? parent::make_sandbox();
	}

	/**
	 * Pinned driver seam.
	 *
	 * @return MainWP_Backup_Restore_Transfer_Driver
	 */
	protected function transfer_driver(): MainWP_Backup_Restore_Transfer_Driver {
		return null !== $this->driver ? $this->driver : parent::transfer_driver();
	}
}

/**
 * Class MainWP_Backup_TestRestore_Driver_Test
 */
class MainWP_Backup_TestRestore_Driver_Test extends MainWP_Abilities_Test_Case {

	use Backup_Cancel_Transport_Guard;

	use Backup_Private_Root_Fixture;

	/**
	 * Scratch dir for fixtures.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Test site id.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Recorded snapshot ids to clean up.
	 *
	 * @var int[]
	 */
	private $snapshot_ids = array();

	/**
	 * Set up site and scratch dir.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->set_up_private_root();
		$this->site_id = $this->create_test_site();
		$this->dir     = sys_get_temp_dir() . '/mainwp-testrestore-' . uniqid();
		mkdir( $this->dir );
	}

	/**
	 * Drop recorded snapshots, clean scratch, clear encryption state.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wpdb;
		if ( ! empty( $this->snapshot_ids ) ) {
			$ids = implode( ',', array_map( 'intval', $this->snapshot_ids ) );
			$wpdb->query( 'DELETE FROM ' . MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ) . " WHERE id IN ( {$ids} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test cleanup.
		}
		$this->rrmdir( $this->dir );

		$enc = MainWP_Backup_Encryption::instance();
		MainWP_Keys_Manager::instance()->delete_key_file( $enc->kek_filename() );
		delete_option( MainWP_Backup_Encryption::ENABLED_OPTION );
		delete_option( MainWP_Backup_Encryption::RECOVERY_OPTION );
		delete_option( 'mainwp_testrestore_canary' );

		$this->tear_down_private_root();
		parent::tear_down();
	}

	/**
	 * Recursive cleanup.
	 *
	 * @param string $dir Directory.
	 *
	 * @return void
	 */
	private function rrmdir( $dir ) {
		if ( is_link( $dir ) ) {
			unlink( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_link( $path ) ) {
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				$this->rrmdir( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * Arm encryption: toggle on and set a recovery passphrase (creates the KEK).
	 *
	 * @return MainWP_Backup_Encryption
	 */
	private function arm() {
		$enc = MainWP_Backup_Encryption::instance();
		update_option( MainWP_Backup_Encryption::ENABLED_OPTION, '1' );
		$enc->set_recovery_passphrase( 'test restore passphrase' );
		return $enc;
	}

	/**
	 * Whether a database exists on the server.
	 *
	 * @param string $name Database name.
	 *
	 * @return bool
	 */
	private function db_exists( $name ) {
		// Not through $wpdb: it runs inside the test transaction, and MySQL 8 hides databases created after its snapshot.
		$admin  = $this->connect();
		$result = $admin->query( "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . $admin->real_escape_string( $name ) . "'" );
		$found  = $result instanceof \mysqli_result && 1 === $result->num_rows;
		$admin->close();
		return $found;
	}

	/**
	 * Write a gzipped SQL dump fixture and return its path.
	 *
	 * @param string $name Basename (e.g. db.sql.gz).
	 * @param string $sql  SQL body.
	 *
	 * @return string Absolute path.
	 */
	private function write_db_dump( $name, $sql ) {
		$path = $this->dir . '/' . $name;
		file_put_contents( $path, gzencode( $sql ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		return $path;
	}

	/**
	 * Build a gzipped tar containing a single sentinel file and return its path.
	 *
	 * @param string $name     Basename (e.g. files.tar.gz).
	 * @param string $relative Path inside the archive.
	 * @param string $content  Sentinel content.
	 *
	 * @return string Absolute path to the .tar.gz.
	 */
	private function write_files_archive( $name, $relative, $content ) {
		$tar  = $this->dir . '/' . preg_replace( '/\.gz$/', '', $name );
		$phar = new \PharData( $tar );
		$phar->addFromString( $relative, $content );
		$phar->compress( \Phar::GZ );
		unset( $phar );
		\Phar::unlinkArchive( $tar );
		return $this->dir . '/' . $name;
	}

	/**
	 * A large but highly compressible SQL body: the sentinel plus a run of
	 * identical comment lines. It compresses to a few KB yet decompresses to
	 * about a megabyte, so a cap set between the two proves the guard measures
	 * the decompressed size, not the on-disk footprint.
	 *
	 * @return string
	 */
	private function inflated_sql() {
		return $this->sentinel_sql()
			. str_repeat( "-- filler comment line kept identical so it compresses to almost nothing\n", 15000 );
	}

	/**
	 * Write a bzip2-compressed SQL dump fixture and return its path.
	 *
	 * @param string $name Basename (e.g. db.sql.bz2).
	 * @param string $sql  SQL body.
	 *
	 * @return string Absolute path.
	 */
	private function write_bz2_dump( $name, $sql ) {
		$path = $this->dir . '/' . $name;
		file_put_contents( $path, bzcompress( $sql ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		return $path;
	}

	/**
	 * Write a zip carrying a single db.sql member and return the zip path.
	 *
	 * @param string $name Basename (e.g. db.sql.zip).
	 * @param string $sql  SQL body.
	 *
	 * @return string Absolute path.
	 */
	private function write_zip_dump( $name, $sql ) {
		$path = $this->dir . '/' . $name;
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$zip->addFromString( 'db.sql', $sql );
		$zip->close();
		return $path;
	}

	/**
	 * Write a gzipped tar carrying a single db.sql member and return its path.
	 *
	 * @param string $name Basename (e.g. db.sql.tar.gz).
	 * @param string $sql  SQL body.
	 *
	 * @return string Absolute path.
	 */
	private function write_tar_dump( $name, $sql ) {
		$tar  = $this->dir . '/' . preg_replace( '/\.gz$/', '', $name );
		$phar = new \PharData( $tar );
		$phar->addFromString( 'db.sql', $sql );
		$phar->compress( \Phar::GZ );
		unset( $phar );
		\Phar::unlinkArchive( $tar );
		return $this->dir . '/' . $name;
	}

	/**
	 * A sentinel SQL body that creates a table with two rows.
	 *
	 * @return string
	 */
	private function sentinel_sql() {
		return "CREATE TABLE wp_tr_sentinel (\n"
			. "  id INT NOT NULL,\n"
			. "  name VARCHAR(50) NOT NULL,\n"
			. "  PRIMARY KEY (id)\n"
			. ");\n"
			. "INSERT INTO wp_tr_sentinel (id, name) VALUES (1, 'alpha'), (2, 'beta');\n";
	}

	/**
	 * Record a snapshot over the given archives and remember it for cleanup.
	 *
	 * @param string $type     Snapshot type.
	 * @param array  $archives Archive entries.
	 *
	 * @return int Snapshot id.
	 */
	private function record( $type, array $archives ) {
		$id                   = MainWP_Backup_Snapshots::instance()->record_snapshot(
			array(
				'task_id'       => 0,
				'site_id'       => $this->site_id,
				'type'          => $type,
				'parent_id'     => null,
				'archives'      => $archives,
				'manifest_path' => '',
			)
		);
		$this->snapshot_ids[] = $id;
		return $id;
	}

	/**
	 * A local full snapshot stages from disk, imports its dump into a scratch
	 * database, extracts its files into a temp dir, passes the assertions, and
	 * records a pass with a timestamp on the snapshot row.
	 *
	 * @return void
	 */
	public function test_local_full_snapshot_passes_and_records() {
		$dump    = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$archive = $this->write_files_archive( 'files.tar.gz', 'wp-content/uploads/sentinel.txt', 'sentinel-bytes' );

		$snapshot_id = $this->record(
			'full',
			array(
				array(
					'file' => 'files.tar.gz',
					'size' => filesize( $archive ),
					'role' => 'full',
					'path' => $archive,
				),
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		$this->assertSame( 'pass', $result['state'], 'A good local snapshot must pass: ' . (string) $result['error'] );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'pass', (string) $snapshot->test_restore_state, 'The pass result must be recorded on the snapshot.' );
		$this->assertGreaterThan( 0, (int) $snapshot->test_restore_at, 'The test-restore time must be recorded.' );

		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must be dropped.' );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'], 'The sandbox temp dir must be removed.' );
		$this->assertNull( \MainWP\Dashboard\MainWP_Backup_Restore_Job_Store::instance()->get_live_test_restore_for_site( $this->site_id ) );
	}

	/** The shared staging driver must mark damage before a sandbox imports bytes. */
	public function test_testrestore_mismatch_marks_damaged() {
		$dump   = $this->write_db_dump( 'damaged.sql.gz', $this->sentinel_sql() );
		$id     = $this->record(
			'db',
			array(
				array(
					'file'   => 'damaged.sql.gz',
					'size'   => filesize( $dump ),
					'role'   => 'db',
					'path'   => $dump,
					'sha256' => hash( 'sha256', 'different bytes' ),
				),
			)
		);
		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $id );
		$this->assertSame( 'fail', $result['state'] );
		$this->assertSame( 'mainwp_restore_local_archive_hash_mismatch', $result['error_code'] );
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id );
		$this->assertSame( $result['error_code'], $snapshot->archives[0]['damaged']['code'] );
		$this->assertSame( 'complete', $snapshot->status );
		$this->assertSame( 'fail', $snapshot->test_restore_state );
		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ) );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'] );
	}

	/** Test restore must refuse before replaying a changed local dump. */
	public function test_n1_testrestore_refuses_local_size_mismatch() {
		$dump   = $this->write_db_dump( 'changed.sql.gz', $this->sentinel_sql() );
		$id     = $this->record(
			'db',
			array(
				array(
					'file' => 'changed.sql.gz',
					'size' => filesize( $dump ) + 1,
					'role' => 'db',
					'path' => $dump,
				),
			)
		);
		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $id );
		$this->assertSame( 'fail', $result['state'] );
		$this->assertSame( 'mainwp_restore_local_archive_size_mismatch', $result['error_code'] );
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id );
		$this->assertSame( $result['error_code'], $snapshot->archives[0]['damaged']['code'] );
		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ) );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'] );
	}

	/**
	 * Local verification works without child restore-create idempotency.
	 *
	 * @return void
	 */
	public function test_verify_snapshot_allows_reported_missing_create_idempotency() {
		$this->set_site_option( $this->site_id, 'restore_create_idempotency_support', '0' );
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		$this->assertSame( 'pass', $result['state'] );
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'pass', (string) $snapshot->test_restore_state );
		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ) );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'] );
	}

	/**
	 * An encrypted snapshot uploaded through the real seal path test-restores
	 * through the resolve -> stage decrypt pipeline: the sandbox imports the
	 * decrypted dump, proving the AAD round-trip holds at this layer too.
	 *
	 * @return void
	 */
	public function test_encrypted_snapshot_test_restores_via_staged_decrypt() {
		$this->arm();

		$base    = $this->dir . '/dest';
		$dest_id = MainWP_Backup_Storage_Destinations::instance()->add_destination(
			array(
				'provider' => 'local',
				'name'     => 'test restore enc',
				'settings' => array( 'base_path' => $base ),
			)
		);

		$dump = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );

		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		\MainWP\Dashboard\MainWP_Backup_Upload_Job_Store::instance()->enqueue_for_snapshot( $snapshot_id, array( $dest_id ) );
		\MainWP\Dashboard\MainWP_Backup_Upload_Driver::instance()->process_pending_jobs( 240 );

		// Drop the local source so resolve picks the remote, staged-decrypt path.
		unlink( $dump );

		$driver                = new Testable_TestRestore_Driver();
		$transfer              = new TestRestore_Remote_Transfer_Driver();
		$transfer->remote_base = $base;
		$driver->driver        = $transfer;

		$result = $driver->verify_snapshot( $snapshot_id );

		$this->assertSame( 'pass', $result['state'], 'An encrypted snapshot must test-restore through the staged-decrypt path: ' . (string) $result['error'] );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'pass', (string) $snapshot->test_restore_state, 'The pass result must be recorded.' );

		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must be dropped.' );
	}

	/**
	 * A corrupt dump fails the assertions and records a fail, and the live
	 * database is untouched: a canary option set before the run survives.
	 *
	 * @return void
	 */
	public function test_corrupt_artifact_fails_without_touching_live() {
		update_option( 'mainwp_testrestore_canary', 'intact' );

		$dump = $this->write_db_dump( 'db.sql.gz', "CREATE TABLE oops ( this is not valid sql ;;;\n" );

		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		$this->assertSame( 'fail', $result['state'], 'A corrupt dump must fail.' );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'fail', (string) $snapshot->test_restore_state, 'The fail result must be recorded.' );

		$this->assertSame( 'intact', get_option( 'mainwp_testrestore_canary' ), 'The live database must be untouched by a failed test-restore.' );
		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must be dropped even on failure.' );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'], 'The sandbox temp dir must be removed even on failure.' );
	}

	/**
	 * A dump whose decompressed size exceeds the configured cap is refused
	 * before it is loaded into memory: the run records unsupported (an
	 * environment limitation, not a bad backup), and the scratch resources
	 * are gone afterward same as any other run.
	 *
	 * @return void
	 */
	public function test_oversized_dump_refuses_and_records_unsupported() {
		$cap = static function () {
			return 10; // Below the tiny sentinel fixture's decompressed size.
		};
		add_filter( 'mainwp_testrestore_max_sql_dump_bytes', $cap );

		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		remove_filter( 'mainwp_testrestore_max_sql_dump_bytes', $cap );

		$this->assertSame( 'unsupported', $result['state'], 'A dump over the cap must record unsupported, not fail.' );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DUMP_TOO_LARGE, $result['error_code'] );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'unsupported', (string) $snapshot->test_restore_state, 'The unsupported result must be recorded on the snapshot.' );

		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must not linger after a refusal.' );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'], 'The sandbox temp dir must not linger after a refusal.' );
	}

	/**
	 * The cap covers every compressed format the sandbox reads, not just gzip.
	 * A bzip2, zip, or tar dump whose compressed footprint sits under the cap
	 * but whose decompressed body sits over it must still be refused before
	 * import_database() buffers it, or the cap is trivially bypassable.
	 *
	 * @dataProvider oversized_compressed_dump_provider
	 *
	 * @param string $writer Fixture writer method name.
	 * @param string $name   Dump basename with its real extension.
	 *
	 * @return void
	 */
	public function test_oversized_compressed_dump_refuses_by_decompressed_size( $writer, $name ) {
		// The window that discriminates decompressed-size measurement from the
		// on-disk footprint: well above the few-KB compressed fixture, well
		// below its ~1MB decompressed body.
		$cap = static function () {
			return 256 * 1024;
		};
		add_filter( 'mainwp_testrestore_max_sql_dump_bytes', $cap );

		$dump = $this->{$writer}( $name, $this->inflated_sql() );
		$this->assertLessThan( 256 * 1024, filesize( $dump ), 'The compressed fixture must sit under the cap, so only the decompressed size can trip it.' );

		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => $name,
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		remove_filter( 'mainwp_testrestore_max_sql_dump_bytes', $cap );

		$this->assertSame( 'unsupported', $result['state'], $name . ' over the cap must record unsupported, not import.' );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DUMP_TOO_LARGE, $result['error_code'] );
		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must not linger after a refusal.' );
	}

	/**
	 * Fixtures for the compressed-format cap: writer method and basename whose
	 * real extension routes it down each of read_sql_dump's decode paths.
	 *
	 * @return array[]
	 */
	public function oversized_compressed_dump_provider() {
		return array(
			'bzip2' => array( 'write_bz2_dump', 'db.sql.bz2' ),
			'zip'   => array( 'write_zip_dump', 'db.sql.zip' ),
			'tar'   => array( 'write_tar_dump', 'db.sql.tar.gz' ),
		);
	}

	/**
	 * The gzip decompressed-size measurement counts the true body size from the
	 * decompressed stream, not the much smaller compressed footprint and not the
	 * 32-bit ISIZE trailer: a few-KB gzip of a ~1MB body must measure the ~1MB,
	 * so the cap sees what import_database() would actually buffer. With the
	 * ceiling out of reach the count runs to the end and equals the whole body.
	 *
	 * @return void
	 */
	public function test_gzip_decompressed_size_reads_true_body_size() {
		$sql  = $this->inflated_sql();
		$path = $this->dir . '/body.sql.gz';
		file_put_contents( $path, gzencode( $sql ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.

		$this->assertLessThan( strlen( $sql ), filesize( $path ), 'The fixture must compress well, so the on-disk size is not the body size.' );

		$size = ( new MainWP_Backup_TestRestore_Sandbox() )->decompressed_sql_dump_bytes( $path, PHP_INT_MAX );

		$this->assertSame( strlen( $sql ), $size, 'Counting the decompressed stream must report the true body size.' );
	}

	/**
	 * A highly compressible gzip whose decompressed body runs past the ceiling
	 * is measured by counting the stream, not by trusting the 32-bit ISIZE
	 * trailer. ISIZE wraps modulo 2^32 for bodies over 4 GB and would read far
	 * too small, so a multi-gigabyte dump compressed to a few megabytes used to
	 * slip under the cap and hit gzdecode() whole. Counting stops the moment the
	 * running total passes the ceiling, so the full body is never buffered: the
	 * measurement reads over the ceiling yet well under the whole decompressed
	 * body, proving the count short-circuited instead of inflating everything.
	 *
	 * @return void
	 */
	public function test_gzip_over_ceiling_counts_stream_without_buffering_body() {
		// A body far larger than one read chunk so an early stop is unambiguous:
		// millions of identical lines compress to a few KB yet inflate to ~14MB.
		$sql  = $this->sentinel_sql() . str_repeat( "-- identical filler line that compresses to almost nothing\n", 240000 );
		$path = $this->dir . '/wrapped.sql.gz';
		file_put_contents( $path, gzencode( $sql ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.

		$ceiling = 256 * 1024;
		$this->assertLessThan( $ceiling, filesize( $path ), 'The compressed fixture must sit under the ceiling, so only the counted body can trip it.' );
		$this->assertGreaterThan( 4 * 1024 * 1024, strlen( $sql ), 'The body must exceed several read chunks so a short-circuited count is provably smaller than the whole body.' );

		$size = ( new MainWP_Backup_TestRestore_Sandbox() )->decompressed_sql_dump_bytes( $path, $ceiling );

		$this->assertGreaterThan( $ceiling, $size, 'A body over the ceiling must read as over it.' );
		$this->assertLessThan( strlen( $sql ), $size, 'The count must stop past the ceiling without buffering the whole decompressed body.' );
	}

	/**
	 * A gzip whose compressed footprint already exceeds the cap is refused on
	 * that alone, without trusting the ISIZE footer: for a multi-GB dump the
	 * 32-bit ISIZE has wrapped and would read too small.
	 *
	 * @return void
	 */
	public function test_gzip_compressed_over_ceiling_reads_as_over_ceiling() {
		$path = $this->dir . '/dense.sql.gz';
		file_put_contents( $path, gzencode( $this->sentinel_sql() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.

		$ceiling = 4; // Below even the compressed footprint.
		$size    = ( new MainWP_Backup_TestRestore_Sandbox() )->decompressed_sql_dump_bytes( $path, $ceiling );

		$this->assertGreaterThan( $ceiling, $size, 'A gzip already larger than the ceiling must read as over it.' );
	}

	/**
	 * A deadline that has already passed by the time staging finishes stops
	 * the run before the sandbox applies the plan: no terminal state is
	 * recorded, so the caller's own backoff (not a mislabeled fail) is what
	 * lands on the snapshot.
	 *
	 * @return void
	 */
	public function test_deadline_expired_after_staging_returns_non_terminal_outcome() {
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id, array( 'deadline' => microtime( true ) - 1 ) );

		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEADLINE_EXCEEDED, $result['error_code'], 'An already-expired deadline must report the deadline-exceeded error code.' );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( '', (string) $snapshot->test_restore_state, 'A deadline miss must not record a terminal state; the caller stamps its own backoff.' );

		$this->assertFalse( $this->db_exists( $result['sandbox']['db_name'] ), 'The scratch database must not linger after a deadline miss.' );
		$this->assertDirectoryDoesNotExist( $result['sandbox']['temp_dir'], 'The sandbox temp dir must not linger after a deadline miss.' );
	}

	/**
	 * Staging that runs out of budget mid-flight returns a neutral not-done
	 * outcome (done=false, no error), not a failure. The driver must report a
	 * deadline miss the scheduler re-samples later, never a failed test-restore
	 * recorded against a healthy snapshot.
	 *
	 * @return void
	 */
	public function test_incomplete_staging_reports_deadline_not_failure() {
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$driver         = new Testable_TestRestore_Driver();
		$driver->driver = new class() extends TestRestore_Incomplete_Staging_Driver {
			/**
			 * Observe ownership before the early return.
			 *
			 * @var object|null
			 */
			public $reservation;

			/**
			 * Capture the live reader while staging holds it.
			 *
			 * @param int   $job_id Staging id.
			 * @param array $plan Plan.
			 * @param float $deadline Deadline.
			 * @return array Staging outcome.
			 */
			public function stage_artifacts( int $job_id, array &$plan, float $deadline ): array {
				$snapshot          = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( (int) $plan[0]['snapshot_id'] );
				$this->reservation = \MainWP\Dashboard\MainWP_Backup_Restore_Job_Store::instance()->get_live_test_restore_for_site( (int) $snapshot->site_id );
				return parent::stage_artifacts( $job_id, $plan, $deadline );
			}
		};

		$result = $driver->verify_snapshot( $snapshot_id );

		// The scheduler keys off the deadline-exceeded code (which it treats as
		// unavailable, not failed) and re-samples later; the mislabeled
		// staging-failed code and a recorded fail on a healthy snapshot are the
		// regression this guards against.
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEADLINE_EXCEEDED, $result['error_code'], 'Staging that ran out of budget must report the deadline-exceeded code, not a staging failure.' );
		$this->assertNotSame( 'mainwp_testrestore_staging_failed', $result['error_code'], 'A budget miss must not be mislabeled as a staging failure.' );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( '', (string) $snapshot->test_restore_state, 'A staging budget miss must not record a terminal state on a healthy snapshot.' );
		$this->assertNotNull( $driver->driver->reservation );
		$this->assertSame( $snapshot_id, (int) $driver->driver->reservation->snapshot_id );
		$this->assertNull( \MainWP\Dashboard\MainWP_Backup_Restore_Job_Store::instance()->get_live_test_restore_for_site( $this->site_id ), 'An early return without a result releases the running badge.' );
	}

	/**
	 * A full staging disk is an environment limit rather than failed snapshot verification.
	 *
	 * @return void
	 */
	public function test_staging_disk_full_records_unsupported() {
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$driver         = new Testable_TestRestore_Driver();
		$driver->driver = new class() extends MainWP_Backup_Restore_Transfer_Driver {
			/**
			 * Report the transfer driver's disk-space failure.
			 *
			 * @param int   $job_id Job id.
			 * @param array $plan Plan entries.
			 * @param float $deadline Deadline.
			 * @return array
			 */
			public function stage_artifacts( int $job_id, array &$plan, float $deadline ): array {
				return array(
					'done'       => false,
					'error'      => 'Staging disk is full.',
					'error_code' => MainWP_Backup_Error_Codes::ERR_RESTORE_DISK_FULL,
				);
			}
		};

		$result   = $driver->verify_snapshot( $snapshot_id );
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::STATE_UNSUPPORTED, $result['state'], 'A full staging disk must not fail snapshot verification.' );
		$this->assertSame( MainWP_Backup_Error_Codes::ERR_RESTORE_DISK_FULL, $result['error_code'] );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::STATE_UNSUPPORTED, $snapshot->test_restore_state, 'The recorded verification state must be unsupported.' );
	}

	/**
	 * A generous deadline does not regress the happy path: staging and the
	 * sandbox apply both have ample budget and the run still passes.
	 *
	 * @return void
	 */
	public function test_verify_with_generous_deadline_still_passes() {
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id, array( 'deadline' => microtime( true ) + 300 ) );

		$this->assertSame( 'pass', $result['state'], 'A generous deadline must not regress the happy path: ' . (string) $result['error'] );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'pass', (string) $snapshot->test_restore_state, 'The pass result must still be recorded with a deadline opt supplied.' );
	}

	/**
	 * Save failures preserve the driver's verdict and leave recorded state unchanged.
	 *
	 * @return void
	 */
	public function test_save_failure_does_not_escape_the_driver_or_change_the_verdict() {
		$dump   = $this->write_db_dump( 'save-fail.sql.gz', $this->sentinel_sql() );
		$id     = $this->record(
			'db',
			array(
				array(
					'file' => 'save-fail.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);
		$filter = 'pre_update_option_mainwp_testrestore_result_' . $id;
		add_filter( $filter, '__return_false' );
		try {
			$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $id );
			$this->assertSame( 'pass', $result['state'] );
			$this->assertSame( '', MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id )->test_restore_state );
		} finally {
			remove_filter( $filter, '__return_false' );
		}
	}

	/** Scratch databases and directories are removed after passing and failing runs. */
	public function test_sandbox_torn_down_on_pass_and_fail() {
		// Pass run.
		$dump_ok = $this->write_db_dump( 'ok.sql.gz', $this->sentinel_sql() );
		$pass_id = $this->record(
			'db',
			array(
				array(
					'file' => 'ok.sql.gz',
					'size' => filesize( $dump_ok ),
					'role' => 'db',
					'path' => $dump_ok,
				),
			)
		);
		$pass    = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $pass_id );
		$this->assertSame( 'pass', $pass['state'] );
		$this->assertFalse( $this->db_exists( $pass['sandbox']['db_name'] ) );
		$this->assertDirectoryDoesNotExist( $pass['sandbox']['temp_dir'] );

		// Fail run.
		$dump_bad = $this->write_db_dump( 'bad.sql.gz', "NOT SQL AT ALL ;;;\n" );
		$fail_id  = $this->record(
			'db',
			array(
				array(
					'file' => 'bad.sql.gz',
					'size' => filesize( $dump_bad ),
					'role' => 'db',
					'path' => $dump_bad,
				),
			)
		);
		$fail     = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $fail_id );
		$this->assertSame( 'fail', $fail['state'] );
		$details = MainWP_Backup_Snapshots::instance()->get_test_restore_details( MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $fail_id ) );
		$this->assertSame( $fail['error_code'], $details['error_code'] );
		$this->assertNotEmpty( $details['error'] );
		$this->assertFalse( $this->db_exists( $fail['sandbox']['db_name'] ) );
		$this->assertDirectoryDoesNotExist( $fail['sandbox']['temp_dir'] );
	}

	/**
	 * Unavailable private storage leaves snapshot health unchanged.
	 */
	public function test_private_root_failure_does_not_record_snapshot_verdict() {
		$dump        = $this->write_db_dump( 'db.sql.gz', $this->sentinel_sql() );
		$snapshot_id = $this->record(
			'db',
			array(
				array(
					'file' => 'db.sql.gz',
					'size' => filesize( $dump ),
					'role' => 'db',
					'path' => $dump,
				),
			)
		);

		add_filter( 'mainwp_backup_private_root', '__return_false', 99 );
		\MainWP\Dashboard\MainWP_Backup_Private_Root::reset();
		$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $snapshot_id );

		$this->assertSame( \MainWP\Dashboard\MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE, $result['error_code'] );
		$this->assertSame( '', $result['sandbox']['temp_dir'] );

		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( '', (string) $snapshot->test_restore_state, 'An environment failure must not record snapshot health.' );
		$driver         = new Testable_TestRestore_Driver();
		$driver->driver = new class() extends MainWP_Backup_Restore_Transfer_Driver {
			/**
			 * Let the sandbox report its own private-root failure.
			 *
			 * @param int   $job_id Job id.
			 * @param array $plan Plan entries.
			 * @param float $deadline Deadline.
			 * @return array
			 */
			public function stage_artifacts( int $job_id, array &$plan, float $deadline ): array {
				return array(
					'done'  => true,
					'error' => null,
				);
			}
		};
		$result         = $driver->verify_snapshot( $snapshot_id );
		$this->assertSame( \MainWP\Dashboard\MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE, $result['error_code'] );
		$this->assertSame( '', $result['sandbox']['temp_dir'] );
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( '', (string) $snapshot->test_restore_state );
	}

	/**
	 * Prune cannot delete a test restore's source at either read seam, even past TTL.
	 *
	 * @dataProvider x1_restore_prune_interleavings
	 * @param string $phase Read seam.
	 * @param string $caller Prune entry point.
	 */
	public function test_x1_test_restore_blocks_every_prune_caller_through_import( string $phase, string $caller ) {
		global $wpdb;
		$site_dir = \MainWP\Dashboard\MainWP_Backup_Private_Root::site_dir( $this->site_id );
		wp_mkdir_p( $site_dir );
		$path = $site_dir . 'test.sql.gz';
		file_put_contents( $path, gzencode( $this->sentinel_sql() ) );
		$id = $this->record(
			'full',
			array(
				array(
					'file' => 'test.sql.gz',
					'size' => filesize( $path ),
					'role' => 'db',
					'path' => $path,
				),
			)
		);
		$wpdb->update( MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ), array( 'created' => time() - 2 * DAY_IN_SECONDS ), array( 'id' => $id ) );
		if ( 'retention' === $caller ) {
			copy( $path, $site_dir . 'newer.sql.gz' );
			$this->record(
				'full',
				array(
					array(
						'file' => 'newer.sql.gz',
						'size' => filesize( $path ),
						'role' => 'db',
						'path' => $site_dir . 'newer.sql.gz',
					),
				)
			);
		}
		$reports                 = array();
		$pause                   = function () use ( $id, $caller, &$reports, $wpdb ) {
			$wpdb->update(
				MainWP_DB::instance()->get_table_name( 'wp_backup_restore_job' ),
				array( 'locked_until' => time() - 1 ),
				array(
					'site_id' => $this->site_id,
					'status'  => 'reserved',
				)
			);
			$executor = \MainWP\Dashboard\MainWP_Backup_Retention_Executor::instance();
			$task     = (object) array(
				'id'                   => 0,
				'retention_count'      => 0,
				'retention_days'       => 1,
				'retention_storage_mb' => 0,
				'delete_cloud_copies'  => 0,
			);
			if ( 'retention' === $caller ) {
				$reports[] = \MainWP\Dashboard\MainWP_Backup_Retention_Scheduler::instance()->run_retention_for_pair( $task, $this->site_id );
			} elseif ( 'cleanup' === $caller ) {
				$reports[] = $executor->cleanup_site_backups( $this->site_id );
			} elseif ( 'task_delete' === $caller ) {
				$reports[] = $executor->purge_snapshots_for_task( 0, false );
			} else {
				$reports[] = $executor->run_prune(
					array(
						array(
							'snapshot_ids' => array( $id ),
							'reason'       => 'age',
						),
					),
					$task
				);
			}
		};
		$transfer                = new class() extends MainWP_Backup_Restore_Transfer_Driver {
			/**
			 * Stage interleaving.
			 *
			 * @var callable|null
			 */
			public $pause = null;
			/**
			 * Cleanup interleaving.
			 *
			 * @var callable|null
			 */
			public $cleanup_pause = null;
			/**
			 * Exercise the interleaving seam.
			 *
			 * @param int   $job_id Job.
			 * @param array $plan Plan.
			 * @param float $deadline Budget.
			 * @return array Staged.
			 */
			public function stage_artifacts( int $job_id, array &$plan, float $deadline ): array {
				$outcome = parent::stage_artifacts( $job_id, $plan, $deadline );
				if ( null !== $this->pause ) {
					( $this->pause )();
				}
				return $outcome;
			}
			/**
			 * Exercise the interleaving seam.
			 *
			 * @param int $job_id Job.
			 */
			public function cleanup_staging( int $job_id ): void {
				( $this->cleanup_pause )();
				parent::cleanup_staging( $job_id );
			}
		};
		$sandbox                 = new class() extends MainWP_Backup_TestRestore_Sandbox {
			/**
			 * Import interleaving.
			 *
			 * @var callable|null
			 */
			public $pause = null;
			/**
			 * Exercise the interleaving seam.
			 *
			 * @param string $dump_path Dump read in place.
			 */
			public function import_database( string $dump_path ): void {
				if ( null !== $this->pause ) {
					( $this->pause )();
				}
				parent::import_database( $dump_path );
			}
		};
		$transfer->pause         = 'staged' === $phase ? $pause : null;
		$transfer->cleanup_pause = $pause;
		$sandbox->pause          = 'import' === $phase ? $pause : null;
		$driver                  = new Testable_TestRestore_Driver();
		$driver->driver          = $transfer;
		$driver->sandbox         = $sandbox;
		$result                  = $driver->verify_snapshot( $id );
		$this->assertCount( 2, $reports, 'Both the read and final staging cleanup must be protected.' );
		foreach ( $reports as $report ) {
			$this->assertSame( 0, $report['snapshots_pruned'], $caller . ' at ' . $phase );
			$this->assertSame( array( $id ), $report['remaining_ids'] );
		}
		$this->assertSame( 'pass', $result['state'], $result['error'] ?? '' );
		$this->assertFileExists( $path );
		$this->assertSame( 'complete', MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id )->status );
		$this->assertFalse( \MainWP\Dashboard\MainWP_Backup_Restore_Job_Store::instance()->site_is_reserved( $this->site_id ) );
		$after = \MainWP\Dashboard\MainWP_Backup_Retention_Executor::instance()->purge_snapshots_for_task( 0, false );
		$this->assertContains( $id, $after['deleted_ids'], 'Cleanup releases the reservation for later prune.' );
	}

	/**
	 * Exercise the interleaving seam.
	 *
	 * @return array Read phases crossed with all shared callers.
	 */
	public static function x1_restore_prune_interleavings(): array {
		$cases = array();
		foreach ( array( 'staged', 'import' ) as $phase ) {
			foreach ( array( 'retention', 'cleanup', 'task_delete', 'direct' ) as $caller ) {
				$cases[ $phase . '-' . $caller ] = array( $phase, $caller );
			}
		}
		return $cases;
	}

	/** A occupied site defers verification without consuming its cadence stamp. */
	public function test_x1_reserved_site_defers_test_restore_without_consuming_cadence() {
		$id    = $this->record( 'full', array() );
		$store = \MainWP\Dashboard\MainWP_Backup_Restore_Job_Store::instance();
		$hold  = $store->reserve_site( $this->site_id );
		update_option( 'mainwp_enableNativeBackups', 1 );
		update_option(
			\MainWP\Dashboard\MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION,
			array(
				'capable'    => true,
				'checked_at' => time(),
			)
		);
		try {
			$result = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $id );
			$this->assertSame( 'deferred', $result['state'] );
			\MainWP\Dashboard\MainWP_Backup_TestRestore_Scheduler::instance()->process_pending_jobs();
			$row = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id );
			$this->assertSame( 0, (int) $row->test_restore_at );
			$this->assertSame( '', $row->test_restore_state );
		} finally {
			$store->release_reservation( $hold );
			delete_option( 'mainwp_enableNativeBackups' );
			delete_option( \MainWP\Dashboard\MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION );
		}
	}

	/**
	 * A dump that fails inside LOCK TABLES still leaves the named database empty, so the next run can use it.
	 */
	public function test_failed_import_inside_table_lock_leaves_named_database_empty(): void {
		$admin    = $this->connect();
		$database = 'mainwp_tr_fx' . strtolower( wp_generate_password( 10, false ) );
		$this->assertTrue( $admin->query( 'CREATE DATABASE `' . $database . '`' ), (string) $admin->error );
		update_option( \MainWP\Dashboard\MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, $database );
		try {
			$bad = $this->write_db_dump(
				'locked.sql.gz',
				$this->sentinel_sql()
				// The locked table sorts after the sentinel: dropping the locked table first would end the lock and hide the failure.
				. "CREATE TABLE wp_tr_zlocked (id INT NOT NULL);\n"
				. "LOCK TABLES wp_tr_zlocked WRITE;\n"
				. "INSERT INTO wp_tr_zlocked (no_such_column) VALUES (1);\n"
				. "UNLOCK TABLES;\n"
			);
			$failed = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $this->record_db( 'locked.sql.gz', $bad ) );
			$this->assertSame( 'fail', $failed['state'] );
			$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_APPLY, $failed['error_code'], 'The import error is reported as-is when cleanup worked.' );
			$this->assertSame( 0, (int) $admin->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $database . "'" )->fetch_row()[0], 'Both imported tables are dropped although the dump stopped inside its table lock.' );

			$good   = $this->write_db_dump( 'good.sql.gz', $this->sentinel_sql() );
			$passed = MainWP_Backup_TestRestore_Driver::instance()->verify_snapshot( $this->record_db( 'good.sql.gz', $good ) );
			$this->assertSame( 'pass', $passed['state'], 'The next run uses the same database: ' . (string) $passed['error'] );
			$this->assertSame( $database, $passed['sandbox']['db_name'] );
			$this->assertTrue( $this->db_exists( $database ) );
		} finally {
			$admin->query( 'DROP DATABASE IF EXISTS `' . $database . '`' );
			$admin->close();
			delete_option( \MainWP\Dashboard\MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION );
		}
	}

	/**
	 * A run whose tear-down left tables never reports pass, and keeps the import error it had.
	 *
	 * @dataProvider cleanup_failures
	 * @param string $sql        Dump body.
	 * @param string $cause_code Error code the run had before cleanup failed, '' for none.
	 */
	public function test_cleanup_failure_fails_the_run( string $sql, string $cause_code ): void {
		$driver          = new Testable_TestRestore_Driver();
		$driver->sandbox = new class() extends MainWP_Backup_TestRestore_Sandbox {
			/**
			 * Report tables left behind.
			 *
			 * @return string
			 */
			public function cleanup_error(): string {
				return 'Test Restore could not delete the tables it created in the Test Restore database "acct_tr".';
			}
		};
		$dump            = $this->write_db_dump( 'cleanup.sql.gz', $sql );
		$snapshot_id     = $this->record_db( 'cleanup.sql.gz', $dump );

		$result = $driver->verify_snapshot( $snapshot_id );

		$this->assertSame( 'fail', $result['state'] );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_CLEANUP_FAILED, $result['error_code'] );
		$this->assertStringStartsWith( 'Test Restore could not delete the tables', wp_specialchars_decode( $result['error'], ENT_QUOTES ) );
		if ( '' === $cause_code ) {
			$this->assertArrayNotHasKey( 'cause_error_code', $result );
		} else {
			$this->assertSame( $cause_code, $result['cause_error_code'] );
			$this->assertStringContainsString( 'did not import cleanly', $result['error'], 'The import error stays in the message.' );
		}
		$snapshot = MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $snapshot_id );
		$this->assertSame( 'fail', (string) $snapshot->test_restore_state );
	}

	/**
	 * Runs that would pass, and that already failed, before cleanup.
	 *
	 * @return array
	 */
	public function cleanup_failures(): array {
		return array(
			'would pass'    => array( $this->sentinel_sql(), '' ),
			'import failed' => array( "CREATE TABLE oops ( this is not valid sql ;;;\n", MainWP_Backup_TestRestore_Sandbox::ERR_APPLY ),
		);
	}

	/**
	 * Record a database-only snapshot.
	 *
	 * @param string $file Archive basename.
	 * @param string $path Archive path.
	 *
	 * @return int Snapshot id.
	 */
	private function record_db( string $file, string $path ): int {
		return $this->record(
			'db',
			array(
				array(
					'file' => $file,
					'size' => filesize( $path ),
					'role' => 'db',
					'path' => $path,
				),
			)
		);
	}

	/**
	 * A connection outside $wpdb's test transaction, using the sandbox's own DB_HOST parsing.
	 *
	 * @return \mysqli
	 */
	private function connect(): \mysqli {
		$sandbox = ( new \ReflectionClass( MainWP_Backup_TestRestore_Sandbox::class ) )->newInstanceWithoutConstructor();
		$connect = new \ReflectionMethod( $sandbox, 'connect' );
		$connect->setAccessible( true );
		return $connect->invoke( $sandbox );
	}
}
