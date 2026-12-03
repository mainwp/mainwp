<?php
/**
 * MainWP Backup Artifact Download Tests
 *
 * Tests for the token-authorized artifact download: capability gating,
 * one-time token request and refresh, sha256 integrity verification, and
 * the token-less legacy path for older child sites.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

require_once __DIR__ . '/trait-backup-private-root-fixture.php';

use MainWP\Dashboard\MainWP_Backup_Error_Codes;
use MainWP\Dashboard\MainWP_Backup_File_Manager;
use MainWP\Dashboard\MainWP_DB;
use MainWP\Dashboard\MainWP_Exception;
use MainWP\Dashboard\MainWP_System_Utility;

/**
 * Class MainWP_Backup_Artifact_Download_Test
 */
class MainWP_Backup_Artifact_Download_Test extends MainWP_Abilities_Test_Case {

	use Backup_Private_Root_Fixture;

	/**
	 * The manual AJAX workflow must carry its known archive size to the downloader.
	 *
	 * @dataProvider manual_download_sizes
	 * @param mixed     $reported_size Posted size, null when omitted.
	 * @param int|false $expected_size Expected transfer size.
	 * @return void
	 */
	public function test_manual_ajax_passes_reported_size_to_download( $reported_size, $expected_size ) {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$website        = $this->make_site( false );
		$before_post    = $_POST;
		$before_request = $_REQUEST;
		$_POST          = array(
			'site_id'  => $website->id,
			'type'     => 'full',
			'url'      => 'backup.tar.gz',
			'local'    => $this->local_file( $website ),
			'size'     => $reported_size,
			'security' => wp_create_nonce( 'mainwp_backup_download_file' ),
		);
		if ( null === $reported_size ) {
			unset( $_POST['size'] );
		}
		$_REQUEST = $_POST;
		$seen     = null;
		$capture  = static function ( $pre, $url, $file, $size, $renew ) use ( &$seen ) {
			$seen = array( $size, is_callable( $renew ) );
			throw new \RuntimeException( 'download-size-observed' );
		};
		add_filter( 'mainwp_download_to_file_pre', $capture, 10, 5 );
		try {
			\MainWP\Dashboard\MainWP_Post_Backup_Handler::instance()->ajax_mainwp_backup_download_file();
			$this->fail( 'The manual handler did not reach the downloader.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'download-size-observed', $error->getMessage() );
		} finally {
			remove_filter( 'mainwp_download_to_file_pre', $capture, 10 );
			$_POST    = $before_post;
			$_REQUEST = $before_request;
		}
		$this->assertSame( array( $expected_size, true ), $seen );
	}

	/**
	 * Legacy callers and invalid values retain the existing unknown-size behavior.
	 *
	 * @return array
	 */
	public static function manual_download_sizes() {
		return array(
			'known large archive' => array( '3251657114', 3251657114 ),
			'legacy omitted size' => array( null, false ),
			'zero'                => array( '0', false ),
			'negative'            => array( '-1', false ),
			'malformed'           => array( '3251657114junk', false ),
			'array'               => array( array( '3251657114' ), false ),
		);
	}

	/**
	 * Isolate native writes.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->set_up_private_root();
	}


	/**
	 * Local files created during a test.
	 *
	 * @var string[]
	 */
	private $local_files = array();

	/**
	 * Clean up local files.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		foreach ( $this->local_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
			foreach ( array( '.downloading.writer', '.downloading.reclaim' ) as $sidecar ) {
				if ( file_exists( $file . $sidecar ) ) {
					unlink( $file . $sidecar );
				}
			}
			// The token-flow test nests its file in a per-run test-dl-* dir; left behind, those pile up under the reused site ids and trip other suites' teardowns.
			$dir = dirname( $file );
			if ( str_contains( $dir, '/test-dl-' ) && is_dir( $dir ) ) {
				if ( file_exists( $dir . '/index.php' ) ) {
					unlink( $dir . '/index.php' ); // The sink's directory guard.
				}
				rmdir( $dir );
			}
		}
		$this->local_files = array();
		$this->tear_down_private_root();
		parent::tearDown();
	}

	/**
	 * Build a local download target path.
	 *
	 * @param object $website Site owning the destination.
	 * @return string Path (file does not exist yet).
	 */
	private function local_file( $website ) {
		$path                = \MainWP\Dashboard\MainWP_Backup_Private_Root::site_dir( (int) $website->id ) . 'mainwp-test-artifact-' . wp_rand( 1000, 999999 ) . '.bin';
		$this->local_files[] = $path;
		return $path;
	}

	/** Cached verification must exclude a contender even when its marker becomes stale. */
	public function test_cached_hash_holds_writer_through_stale_marker_check() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$bytes   = 'cached archive';
		file_put_contents( $local, $bytes );
		$this->assertTrue( MainWP_Backup_File_Manager::acquire_download_lock( $local, (int) $website->id, 7 ) );
		$progress = function () use ( $local, $website ) {
			$contender = fopen( $local . '.downloading.writer', 'c+b' );
			$acquired  = flock( $contender, LOCK_EX | LOCK_NB );
			fclose( $contender );
			$this->assertFalse( $acquired, 'Cached hashing must hold the same writer guard as transfer.' );
			$marker            = json_decode( file_get_contents( $local . '.downloading' ), true );
			$marker['started'] = time() - 601;
			file_put_contents( $local . '.downloading', wp_json_encode( $marker ) );
			$this->assertFalse( MainWP_Backup_File_Manager::acquire_download_lock( $local, (int) $website->id, 8 ) );
			$this->assertSame( $marker['token'], json_decode( file_get_contents( $local . '.downloading' ), true )['token'] );
		};
		add_action( 'mainwp_backup_hash_progress', $progress );
		try {
			$this->assertTrue( MainWP_Backup_File_Manager::matches_sha256( $local, hash( 'sha256', $bytes ) ) );
		} finally {
			remove_action( 'mainwp_backup_hash_progress', $progress );
			MainWP_Backup_File_Manager::release_download_lock( $local );
		}
		$this->assertSame( $bytes, file_get_contents( $local ) );
		$guard = fopen( $local . '.downloading.writer', 'c+b' );
		$this->assertTrue( flock( $guard, LOCK_EX | LOCK_NB ), 'Cached verification must release its descriptor.' );
		fclose( $guard );
	}

	/** Neither entrypoint may touch an archive held by a competing writer. */
	public function test_artifact_and_cached_hash_refuse_competing_writer() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$bytes   = 'owned archive';
		file_put_contents( $local, $bytes );
		$this->assertTrue( MainWP_Backup_File_Manager::acquire_download_lock( $local, (int) $website->id, 7 ) );
		$guard = fopen( $local . '.downloading.writer', 'c+b' );
		$this->assertTrue( flock( $guard, LOCK_EX | LOCK_NB ) );
		try {
			$this->assertFalse( MainWP_Backup_File_Manager::matches_sha256( $local, 'invalid' ) );
			foreach ( array( 'artifact', 'cached' ) as $entrypoint ) {
				try {
					if ( 'artifact' === $entrypoint ) {
						MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup.zip', $local, strlen( $bytes ), null, null, false, hash( 'sha256', $bytes ) );
					} else {
						MainWP_Backup_File_Manager::matches_sha256( $local, hash( 'sha256', $bytes ) );
					}
					$this->fail( $entrypoint . ' accepted a competing writer.' );
				} catch ( MainWP_Exception $error ) {
					$this->assertSame( MainWP_Backup_Error_Codes::ERR_ALREADY_RUNNING, $error->get_message_error_code() );
				}
				$this->assertSame( $bytes, file_get_contents( $local ) );
			}
		} finally {
			fclose( $guard );
			MainWP_Backup_File_Manager::release_download_lock( $local );
		}
	}

	/** A recoverable interruption releases its writer and keeps the resumable prefix. */
	public function test_interrupted_artifact_releases_writer_for_next_continuation() {
		$website  = $this->make_site( false );
		$local    = $this->local_file( $website );
		$attempt  = 0;
		$bytes    = 'partial archive completed';
		$download = function () use ( $local, &$attempt, $bytes ) {
			$contender = fopen( $local . '.downloading.writer', 'c+b' );
			$this->assertFalse( flock( $contender, LOCK_EX | LOCK_NB ) );
			fclose( $contender );
			if ( 1 === ++$attempt ) {
				file_put_contents( $local, 'partial archive' );
				throw new MainWP_Exception( 'Interrupted transfer', '', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR );
			}
			$this->assertSame( 'partial archive', file_get_contents( $local ) );
			file_put_contents( $local, ' completed', FILE_APPEND );
			return true;
		};
		add_filter( 'mainwp_download_to_file_pre', $download );
		try {
			for ( $run = 0; $run < 2; ++$run ) {
				$this->assertTrue( MainWP_Backup_File_Manager::acquire_download_lock( $local, (int) $website->id, 7 ) );
				try {
					MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup.zip', $local, strlen( $bytes ), null, null, false, hash( 'sha256', $bytes ) );
					$this->assertSame( 1, $run );
				} catch ( MainWP_Exception $error ) {
					$this->assertSame( 0, $run );
					$this->assertSame( MainWP_Backup_Error_Codes::ERR_HTTP_ERROR, $error->get_message_error_code() );
				} finally {
					MainWP_Backup_File_Manager::release_download_lock( $local );
				}
			}
		} finally {
			remove_filter( 'mainwp_download_to_file_pre', $download );
		}
		$this->assertSame( 2, $attempt );
		$this->assertSame( $bytes, file_get_contents( $local ) );
		$this->assertFileDoesNotExist( $local . '.downloading' );
	}

	/**
	 * Create a site, optionally advertising download token support.
	 *
	 * @param bool $supports_token Whether the child supports tokens.
	 *
	 * @return object Website.
	 */
	private function make_site( $supports_token ) {
		$site_id = $this->create_test_site();
		$this->give_site_real_privkey( $site_id );
		$website = MainWP_DB::instance()->get_website_by_id( $site_id );
		if ( $supports_token ) {
			MainWP_DB::instance()->update_website_option( $website, 'download_token_support', '1' );
		}
		return MainWP_DB::instance()->get_website_by_id( $site_id );
	}

	/**
	 * Give a test site a real RSA private key so download URL signing works.
	 *
	 * @param int $site_id Site ID.
	 *
	 * @return void
	 */
	private function give_site_real_privkey( $site_id ) {
		global $wpdb;
		$key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		openssl_pkey_export( $key, $privkey_pem );
		// The connect layer base64-decodes the stored key before signing.
		$wpdb->update( $wpdb->prefix . 'mainwp_wp', array( 'privkey' => base64_encode( $privkey_pem ) ), array( 'id' => $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions -- test fixture.
	}

	/**
	 * Mock the backup_download_token callable.
	 *
	 * @param mixed $responses Single response array or list of per-call responses.
	 * @param array $calls     By-ref call log: each entry is the request params.
	 *
	 * @return void
	 */
	private function mock_token_callable( $responses, &$calls ) {
		if ( isset( $responses['token'] ) || isset( $responses['error'] ) ) {
			$responses = array( $responses );
		}
		add_filter(
			'mainwp_fetch_url_authed_pre',
			function ( $result, $website, $what, $params ) use ( $responses, &$calls ) {
				unset( $website );
				if ( 'backup_download_token' !== $what ) {
					return $result;
				}
				$index   = count( $calls );
				$calls[] = $params;
				return isset( $responses[ $index ] ) ? $responses[ $index ] : end( $responses );
			},
			10,
			4
		);
	}

	/**
	 * Mock download_to_file with per-call outcomes.
	 *
	 * @param array $outcomes Per-call: a string writes that content to the
	 *                        target file, a MainWP_Exception is thrown by
	 *                        the transfer layer. The last outcome repeats.
	 * @param array $urls     By-ref list of requested URLs.
	 *
	 * @return void
	 */
	private function mock_download( $outcomes, &$urls ) {
		add_filter(
			'mainwp_download_to_file_pre',
			function ( $pre, $url, $file ) use ( $outcomes, &$urls ) {
				unset( $pre );
				$index   = count( $urls );
				$urls[]  = $url;
				$outcome = isset( $outcomes[ $index ] ) ? $outcomes[ $index ] : end( $outcomes );
				if ( $outcome instanceof MainWP_Exception ) {
					return $outcome;
				}
				file_put_contents( $file, $outcome ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture write.
				return true;
			},
			10,
			3
		);
	}

	/**
	 * A child without the capability downloads over the token-less path:
	 * no token callable, no dltoken param, no hash verification, and the
	 * download action reports hash_verified false.
	 *
	 * @return void
	 */
	public function test_legacy_child_downloads_without_token() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable( array( 'error' => 'must never be called' ), $calls );
		$this->mock_download( array( 'legacy-bytes-with-no-hash-check' ), $urls );

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-legacy.zip', $local, false, null, null );

		$this->assertCount( 0, $calls, 'The token callable must not be invoked for a legacy child.' );
		$this->assertCount( 1, $urls );
		$this->assertStringNotContainsString( 'dltoken=', $urls[0] );
		$this->assertStringContainsString( 'fdl=', $urls[0] );
		$this->assertCount( 1, $events );
		$this->assertFalse( $events[0]['hash_verified'] );
		$this->assertSame( (int) $website->id, $events[0]['site_id'] );
	}

	/**
	 * A token-capable child gets a token request, the download URL carries
	 * the token, and a matching hash fires the action as verified.
	 *
	 * @return void
	 */
	public function test_token_download_verifies_hash_and_fires_action() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$content = 'verified-artifact-bytes';
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token'      => str_repeat( 'a', 32 ),
				'hash'       => hash( 'sha256', $content ),
				'size'       => strlen( $content ),
				'expires_in' => HOUR_IN_SECONDS,
			),
			$calls
		);
		$this->mock_download( array( $content ), $urls );

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-token.zip', $local, false, null, null );

		$this->assertCount( 1, $calls );
		$this->assertSame( 'backup-token.zip', $calls[0]['file'] );
		$this->assertCount( 1, $urls );
		$this->assertStringContainsString( 'dltoken=' . str_repeat( 'a', 32 ), $urls[0] );
		$this->assertCount( 1, $events );
		$this->assertTrue( $events[0]['hash_verified'] );
	}

	/**
	 * A hash mismatch removes the local file and throws the coded exception.
	 *
	 * @return void
	 */
	public function test_hash_mismatch_deletes_local_file_and_throws() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'b', 32 ),
				'hash'  => hash( 'sha256', 'what-the-child-hashed' ),
				'size'  => 100,
			),
			$calls
		);
		$this->mock_download( array( 'tampered-bytes' ), $urls );

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-tampered.zip', $local, false, null, null );
			$this->fail( 'Expected a hash mismatch exception.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HASH_MISMATCH, $e->get_message_error_code() );
		}
		$this->assertFileDoesNotExist( $local );
	}

	/**
	 * A token-issue failure on a capability-advertising child throws and
	 * never falls back to a token-less download.
	 *
	 * @return void
	 */
	public function test_token_issue_failure_throws_without_fallback() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'error'      => 'The requested backup file was not found on the child site.',
				'error_code' => 'mainwp_backup_dl_file_not_found',
			),
			$calls
		);
		$this->mock_download( array( 'never-downloaded' ), $urls );

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-missing.zip', $local, false, null, null );
			$this->fail( 'Expected the child error to propagate.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( 'mainwp_backup_dl_file_not_found', $e->get_message_error_code() );
		}
		$this->assertCount( 0, $urls, 'A failed token request must not fall back to a token-less download.' );
	}

	/**
	 * A token response missing the token or hash is rejected.
	 *
	 * @return void
	 */
	public function test_invalid_token_response_throws() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => '',
				'hash'  => '',
			),
			$calls
		);
		$this->mock_download( array( 'never-downloaded' ), $urls );

		$this->expectException( MainWP_Exception::class );
		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-bad-response.zip', $local, false, null, null );
	}

	/**
	 * A 403 from the child (consumed token) triggers a fresh token request
	 * and the retried download succeeds.
	 *
	 * @return void
	 */
	public function test_token_rejection_triggers_fresh_token_retry() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$content = 'retried-artifact-bytes';
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				array(
					'token' => str_repeat( 'c', 32 ),
					'hash'  => hash( 'sha256', $content ),
					'size'  => strlen( $content ),
				),
				array(
					'token' => str_repeat( 'd', 32 ),
					'hash'  => hash( 'sha256', $content ),
					'size'  => strlen( $content ),
				),
			),
			$calls
		);
		$this->mock_download(
			array(
				new MainWP_Exception( 'unexpected response', 'HTTP 403', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR ),
				$content,
			),
			$urls
		);

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-retry.zip', $local, false, null, null );

		$this->assertCount( 2, $calls, 'A rejected token must trigger one fresh token request.' );
		$this->assertCount( 2, $urls );
		$this->assertStringContainsString( 'dltoken=' . str_repeat( 'c', 32 ), $urls[0] );
		$this->assertStringContainsString( 'dltoken=' . str_repeat( 'd', 32 ), $urls[1] );
	}

	/**
	 * Persistent token rejection stops after the retry bound and the last
	 * exception propagates.
	 *
	 * @return void
	 */
	public function test_persistent_token_rejection_exhausts_retries() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'e', 32 ),
				'hash'  => hash( 'sha256', 'never-arrives' ),
				'size'  => 13,
			),
			$calls
		);
		$this->mock_download(
			array( new MainWP_Exception( 'unexpected response', 'HTTP 401', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR ) ),
			$urls
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-always-401.zip', $local, false, null, null );
			$this->fail( 'Expected the exhausted retry to propagate the exception.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HTTP_ERROR, $e->get_message_error_code() );
		}
		$this->assertCount( 3, $calls, 'Initial token plus two refreshes.' );
		$this->assertCount( 3, $urls, 'Three download attempts in total.' );
	}

	/**
	 * backup_download_file() routes through the token flow for a capable
	 * child.
	 *
	 * @return void
	 */
	public function test_backup_download_file_uses_token_flow() {
		$website = $this->make_site( true );
		// The sink confines its target to the site's own backup dir.
		$local               = \MainWP\Dashboard\MainWP_Backup_Private_Root::site_dir( (string) $website->id ) . 'test-dl-' . wp_rand( 1000, 999999 ) . '/backup-file.tar.gz';
		$this->local_files[] = $local;
		$content             = "\x1f\x8b\x08" . str_repeat( 'z', 64 );
		$calls               = array();
		$urls                = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'h', 32 ),
				'hash'  => hash( 'sha256', $content ),
				'size'  => strlen( $content ),
			),
			$calls
		);
		$this->mock_download( array( $content ), $urls );

		MainWP_Backup_File_Manager::backup_download_file( (int) $website->id, 'full', 'backup-remote.tar.gz', $local );

		$this->assertCount( 1, $calls );
		$this->assertSame( 'backup-remote.tar.gz', $calls[0]['file'] );
		$this->assertCount( 1, $urls );
		$this->assertStringContainsString( 'dltoken=' . str_repeat( 'h', 32 ), $urls[0] );
	}

	/**
	 * A root that becomes read-only between browser requests must fail before HTTP.
	 *
	 * @return void
	 */
	public function test_backup_download_file_refuses_read_only_root_before_http() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root can write read-only directories.' );
		}
		$website  = $this->make_site( false );
		$local    = $this->local_file( $website );
		$requests = 0;
		$download = function ( $pre, $url, $file ) use ( &$requests ) {
			unset( $pre, $url, $file );
			++$requests;
			return new MainWP_Exception( 'blocked' );
		};
		$fetch    = function ( $result, $website, $what, $params ) use ( &$requests ) {
			unset( $result, $website, $what, $params );
			++$requests;
			return array( 'error' => 'blocked' );
		};
		add_filter( 'mainwp_download_to_file_pre', $download, 10, 3 );
		add_filter( 'mainwp_fetch_url_authed_pre', $fetch, 10, 4 );
		try {
			$this->assertTrue( chmod( $this->private_root, 0500 ) );
			$caught = null;
			try {
				MainWP_Backup_File_Manager::backup_download_file( (int) $website->id, 'full', 'backup-remote.tar.gz', $local );
			} catch ( MainWP_Exception $e ) {
				$caught = $e;
			}
			$this->assertInstanceOf( MainWP_Exception::class, $caught );
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE, $caught->get_message_error_code() );
			$this->assertSame( 0, $requests );
		} finally {
			chmod( $this->private_root, 0700 );
			remove_filter( 'mainwp_download_to_file_pre', $download, 10 );
			remove_filter( 'mainwp_fetch_url_authed_pre', $fetch, 10 );
		}
	}

	/**
	 * A 401 on the tokenless path means the child has ratcheted onto
	 * tokens while the dashboard's capability flag is empty - a fresh
	 * dashboard install reconnected to a ratcheted child. The download
	 * escalates to the token path and a success stamps the capability,
	 * healing the flag without waiting for the next preflight.
	 *
	 * @return void
	 */
	public function test_tokenless_401_escalates_to_token_path_and_stamps_capability() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$content = 'ratcheted-child-bytes';
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'g', 32 ),
				'hash'  => hash( 'sha256', $content ),
				'size'  => strlen( $content ),
			),
			$calls
		);
		$this->mock_download(
			array(
				new MainWP_Exception( 'unexpected response', 'HTTP 401', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR ),
				$content,
			),
			$urls
		);

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-ratcheted.zip', $local, false, null, null );

		$this->assertCount( 1, $calls, 'The 401 must trigger exactly one token request.' );
		$this->assertCount( 2, $urls );
		$this->assertStringNotContainsString( 'dltoken=', $urls[0] );
		$this->assertStringContainsString( 'dltoken=' . str_repeat( 'g', 32 ), $urls[1] );
		$this->assertSame( $content, file_get_contents( $local ) );

		$website = MainWP_DB::instance()->get_website_by_id( (int) $website->id );
		$this->assertSame( '1', MainWP_DB::instance()->get_website_option( $website, 'download_token_support' ), 'The successful token download must stamp the capability.' );
	}

	/**
	 * A non-auth failure on the tokenless path propagates unchanged - a
	 * timeout or server error says nothing about token enforcement.
	 *
	 * @return void
	 */
	public function test_tokenless_non_auth_failure_propagates_without_escalation() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable( array( 'error' => 'must never be called' ), $calls );
		$this->mock_download(
			array( new MainWP_Exception( 'unexpected response', 'HTTP 500', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR ) ),
			$urls
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-legacy-500.zip', $local, false, null, null );
			$this->fail( 'Expected the transfer failure to propagate.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HTTP_ERROR, $e->get_message_error_code() );
		}
		$this->assertCount( 0, $calls, 'A non-auth failure must not escalate to the token path.' );
		$this->assertCount( 1, $urls );
	}

	/**
	 * A non-token transfer failure propagates immediately without a token
	 * refresh.
	 *
	 * @return void
	 */
	public function test_non_token_failure_propagates_without_refresh() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'f', 32 ),
				'hash'  => hash( 'sha256', 'irrelevant' ),
				'size'  => 10,
			),
			$calls
		);
		$this->mock_download(
			array( new MainWP_Exception( 'unexpected response', 'HTTP 500', MainWP_Backup_Error_Codes::ERR_HTTP_ERROR ) ),
			$urls
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-500.zip', $local, false, null, null );
			$this->fail( 'Expected the transfer failure to propagate.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HTTP_ERROR, $e->get_message_error_code() );
		}
		$this->assertCount( 1, $calls, 'A non-token failure must not request a fresh token.' );
		$this->assertCount( 1, $urls );
	}

	/**
	 * A tokenless transfer that returns without landing a local file is a
	 * failed download, not a success: the child can serve an empty response
	 * while its artifact is not yet servable, and reporting that as a
	 * downloaded backup poisons the resume state.
	 *
	 * @return void
	 */
	public function test_tokenless_download_with_no_local_file_throws_before_event() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$calls   = array();
		$this->mock_token_callable( array( 'error' => 'must never be called' ), $calls );

		add_filter(
			'mainwp_download_to_file_pre',
			function ( $pre ) {
				unset( $pre );
				return true; // The transfer layer returns without writing a file.
			}
		);

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-ghost.zip', $local, false, null, null );
			$this->fail( 'A transfer that landed no file must throw, not report success.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_DL_FILE_NOT_FOUND, $e->get_message_error_code() );
		}
		$this->assertCount( 0, $events, 'No download event may fire for a transfer that landed no file.' );
	}

	/**
	 * A tokenless transfer that lands a zero-byte file is the child's
	 * not-ready window, not a backup: the empty leftover is removed and the
	 * failure surfaces as retryable instead of a vacuous success event.
	 *
	 * @return void
	 */
	public function test_tokenless_download_with_empty_file_throws_and_removes_leftover() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable( array( 'error' => 'must never be called' ), $calls );
		$this->mock_download( array( '' ), $urls );

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-empty.zip', $local, false, null, null );
			$this->fail( 'A zero-byte download must throw, not report success.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_DL_FILE_NOT_FOUND, $e->get_message_error_code() );
		}
		$this->assertCount( 0, $events, 'No download event may fire for a zero-byte file.' );
		$this->assertFileDoesNotExist( $local, 'The empty leftover must be removed so the retry starts clean.' );
	}

	/**
	 * The token path refuses a transfer that landed no file instead of
	 * skipping the hash check and firing a hash-verified success event for
	 * bytes that do not exist.
	 *
	 * @return void
	 */
	public function test_token_download_with_no_local_file_throws_instead_of_vacuous_event() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'c', 32 ),
				'hash'  => hash( 'sha256', 'expected-bytes' ),
				'size'  => 14,
			),
			$calls
		);

		add_filter(
			'mainwp_download_to_file_pre',
			function ( $pre ) {
				unset( $pre );
				return true; // The transfer layer returns without writing a file.
			}
		);

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-token-ghost.zip', $local, false, null, null );
			$this->fail( 'A transfer that landed no file must throw, not report a hash-verified success.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_DL_FILE_NOT_FOUND, $e->get_message_error_code() );
		}
		$this->assertCount( 0, $events, 'The vacuous hash-verified event for a missing file must not fire.' );
	}

	/**
	 * The token path treats a zero-byte file as a failed transfer before
	 * the hash comparison: the not-ready window surfaces under its own
	 * code, not as a misleading hash mismatch.
	 *
	 * @return void
	 */
	public function test_token_download_with_empty_file_throws_before_hash_check() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'd', 32 ),
				'hash'  => hash( 'sha256', 'expected-bytes' ),
				'size'  => 14,
			),
			$calls
		);
		$this->mock_download( array( '' ), $urls );

		$events = array();
		add_action(
			'mainwp_backup_downloaded',
			function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-token-empty.zip', $local, false, null, null );
			$this->fail( 'A zero-byte download must throw, not reach the hash comparison.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_DL_FILE_NOT_FOUND, $e->get_message_error_code() );
		}
		$this->assertCount( 0, $events );
		$this->assertFileDoesNotExist( $local, 'The empty leftover must be removed so the retry starts clean.' );
	}

	/**
	 * Child hashes must hold even when the transfer hash matches.
	 *
	 * @dataProvider child_hash_download_cases
	 * @param bool   $token Use a download token.
	 * @param string $expected Expected digest or legacy input.
	 * @param bool   $matches Whether the download should pass.
	 */
	public function test_child_hash_download_comparison( $token, $expected, $matches ) {
		$website = $this->make_site( $token );
		$local   = $this->local_file( $website );
		$content = 'downloaded-content';
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				'token' => str_repeat( 'a', 32 ),
				'hash'  => hash( 'sha256', $content ),
			),
			$calls
		);
		$this->mock_download( array( $content ), $urls );
		$events = array();
		$hashes = 0;
		add_action(
			'mainwp_backup_hash_progress',
			static function () use ( &$hashes ) {
				++$hashes;
			}
		);
		add_action(
			'mainwp_backup_downloaded',
			static function ( $event ) use ( &$events ) {
				$events[] = $event;
			}
		);
		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'archive.zip', $local, false, null, null, false, $expected );
			$this->assertTrue( $matches, 'A Child mismatch must throw.' );
			$this->assertFileExists( $local );
			$this->assertCount( 1, $events );
			$this->assertSame( $token || hash( 'sha256', $content ) === $expected, $events[0]['hash_verified'] );
		} catch ( MainWP_Exception $e ) {
			$this->assertFalse( $matches );
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HASH_MISMATCH, $e->get_message_error_code() );
			$this->assertStringContainsString( 'hash the child site recorded', $e->get_message_extra( false ) );
			$this->assertFileDoesNotExist( $local );
			$this->assertCount( 0, $events );
		}
		$this->assertSame( $token || ( is_string( $expected ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $expected ) ) ? 1 : 0, $hashes );
	}

	/**
	 * Download contracts.
	 *
	 * @return array Test cases.
	 */
	public static function child_hash_download_cases() {
		$cases = array();
		foreach ( array( false, true ) as $token ) {
			foreach ( array(
				'match'     => hash( 'sha256', 'downloaded-content' ),
				'mismatch'  => str_repeat( 'a', 64 ),
				'absent'    => null,
				'invalid'   => 'NOT-A-DIGEST',
				'uppercase' => str_repeat( 'A', 64 ),
			) as $name => $expected ) {
				$cases[ ( $token ? 'token ' : 'legacy ' ) . $name ] = array( $token, $expected, 'mismatch' !== $name );
			}
		}
		return $cases;
	}
	/**
	 * Invalid digests and unbounded skip strings cannot become hash evidence.
	 */
	public function test_child_artifact_hash_evidence_validation() {
		foreach ( array( 'bad', str_repeat( 'A', 64 ), str_repeat( 'a', 64 ) . "\n", 12, array() ) as $digest ) {
			$this->assertSame( array(), MainWP_Backup_File_Manager::artifact_hash_evidence( array( 'sha256' => $digest ) ) );
		}
		$this->assertSame( array( 'sha256' => str_repeat( 'a', 64 ) ), MainWP_Backup_File_Manager::artifact_hash_evidence( array( 'sha256' => str_repeat( 'a', 64 ) ) ) );
		$this->assertSame(
			array( 'hash_skipped' => str_repeat( 'a', 32 ) ),
			MainWP_Backup_File_Manager::artifact_hash_evidence(
				array(
					'hash_skipped' => str_repeat( 'A', 40 ) . '<>',
					'sha256'       => str_repeat( 'a', 64 ),
				)
			)
		);
	}

	/**
	 * Stand-in for a segmented transfer: the first part uses the given URL,
	 * every later part asks the caller's renewer for a fresh one.
	 *
	 * @param string $content Archive bytes.
	 * @param int    $parts   Number of parts.
	 * @param array  $urls    By-ref list of requested URLs.
	 * @return void
	 */
	private function mock_segmented_download( $content, $parts, &$urls ) {
		add_filter(
			'mainwp_download_to_file_pre',
			function ( $pre, $url, $file, $size, $next_url = null ) use ( $content, $parts, &$urls ) {
				unset( $pre, $size );
				$length = (int) ceil( strlen( $content ) / $parts );
				$urls[] = $url;
				file_put_contents( $file, substr( $content, 0, $length ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture write.
				for ( $part = 1; $part < $parts; $part++ ) {
					$urls[] = $next_url();
					file_put_contents( $file, substr( $content, $part * $length, $length ), FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture write.
				}
				return true;
			},
			10,
			5
		);
	}

	/**
	 * MWP-2183: every part of a token download carries its own single-use token.
	 *
	 * @return void
	 */
	public function test_token_download_renews_token_per_segment() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$content = str_repeat( 'segmented-artifact-', 30 );
		$calls   = array();
		$urls    = array();
		$tokens  = array();
		foreach ( array( 'a', 'b', 'c' ) as $letter ) {
			$tokens[] = array(
				'token' => str_repeat( $letter, 32 ),
				'hash'  => hash( 'sha256', $content ),
				'size'  => strlen( $content ),
			);
		}
		$this->mock_token_callable( $tokens, $calls );
		$this->mock_segmented_download( $content, 3, $urls );

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-parts.zip', $local, strlen( $content ), null, null );

		$this->assertCount( 3, $calls, 'One token per part.' );
		$this->assertCount( 3, $urls );
		foreach ( array( 'a', 'b', 'c' ) as $index => $letter ) {
			$this->assertStringContainsString( 'dltoken=' . str_repeat( $letter, 32 ), $urls[ $index ] );
			$this->assertSame( 'backup-parts.zip', $calls[ $index ]['file'] );
		}
		$this->assertSame( $content, file_get_contents( $local ) );
	}

	/**
	 * MWP-2183: a renewed token that reports a different digest means the
	 * Child archive changed between parts; the mixed partial is removed.
	 *
	 * @return void
	 */
	public function test_archive_changed_between_segments_deletes_partial() {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$content = str_repeat( 'changing-artifact-', 30 );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable(
			array(
				array(
					'token' => str_repeat( 'a', 32 ),
					'hash'  => hash( 'sha256', $content ),
					'size'  => strlen( $content ),
				),
				array(
					'token' => str_repeat( 'b', 32 ),
					'hash'  => hash( 'sha256', 'rewritten' ),
					'size'  => strlen( $content ),
				),
			),
			$calls
		);
		$this->mock_segmented_download( $content, 3, $urls );

		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-changing.zip', $local, strlen( $content ), null, null );
			$this->fail( 'A part from a rewritten archive was accepted.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HASH_MISMATCH, $e->get_message_error_code() );
		}
		$this->assertCount( 2, $calls, 'No token may be requested after the change is seen.' );
		$this->assertCount( 1, $urls );
		clearstatcache( true, $local );
		$this->assertFileDoesNotExist( $local );
	}

	/**
	 * MWP-2183: a tokenless Child gets a freshly signed URL for every part.
	 *
	 * @return void
	 */
	public function test_tokenless_download_signs_each_segment() {
		$website = $this->make_site( false );
		$local   = $this->local_file( $website );
		$content = str_repeat( 'legacy-parts-', 30 );
		$calls   = array();
		$urls    = array();
		$this->mock_token_callable( array( 'error' => 'must never be called' ), $calls );
		$this->mock_segmented_download( $content, 3, $urls );

		MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-legacy-parts.zip', $local, strlen( $content ), null, null );

		$this->assertCount( 0, $calls );
		$this->assertCount( 3, $urls );
		$nonces = array();
		foreach ( $urls as $url ) {
			$this->assertStringContainsString( 'fdl=', $url );
			$this->assertStringNotContainsString( 'dltoken=', $url );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$nonces[] = $query['nonce'] ?? '';
		}
		$this->assertCount( 3, array_unique( array_filter( $nonces ) ), 'Each part needs its own signed nonce.' );
		$this->assertSame( $content, file_get_contents( $local ) );
	}

	/**
	 * An auth retry must not join bytes from an archive with a different digest.
	 *
	 * @dataProvider rejected_token_statuses
	 * @param int $status Rejected download status.
	 * @return void
	 */
	public function test_retry_token_hash_change_deletes_partial_before_another_get( $status ) {
		$website = $this->make_site( true );
		$local   = $this->local_file( $website );
		$content = str_repeat( 'retry-artifact-', 30 );
		$calls   = array();
		$urls    = array();
		$tokens  = array();
		foreach ( array( 'a', 'b', 'c' ) as $letter ) {
			$tokens[] = array(
				'token' => str_repeat( $letter, 32 ),
				'hash'  => hash( 'sha256', 'c' === $letter ? 'changed-archive' : $content ),
				'size'  => strlen( $content ),
			);
		}
		$this->mock_token_callable( $tokens, $calls );
		add_filter(
			'mainwp_download_to_file_pre',
			static function ( $pre, $url, $file, $size, $next_url = null ) use ( &$urls, $content, $status ) {
				unset( $pre, $size );
				$urls[] = $url;
				file_put_contents( $file, substr( $content, 0, 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture write.
				$urls[] = $next_url();
				return new MainWP_Exception( 'Token rejected.', 'HTTP ' . $status, MainWP_Backup_Error_Codes::ERR_HTTP_ERROR );
			},
			10,
			5
		);
		try {
			MainWP_Backup_File_Manager::download_backup_artifact( $website, 'backup-retry-changing.zip', $local, strlen( $content ), null, null );
			$this->fail( 'The retry accepted a changed archive.' );
		} catch ( MainWP_Exception $error ) {
			$this->assertSame( MainWP_Backup_Error_Codes::ERR_HASH_MISMATCH, $error->get_message_error_code() );
		}
		$this->assertCount( 3, $calls );
		$this->assertCount( 2, $urls, 'The changed token must not authorize another GET.' );
		clearstatcache( true, $local );
		$this->assertFileDoesNotExist( $local );
	}

	/**
	 * Both authentication refusals enter the outer token retry.
	 *
	 * @return array
	 */
	public static function rejected_token_statuses() {
		return array(
			'unauthorized' => array( 401 ),
			'forbidden'    => array( 403 ),
		);
	}
}
