<?php
/**
 * Byte ranges on signed Dashboard downloads.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_System_Handler;

require_once __DIR__ . '/backup/fixtures/download-range-probe.php';

/** Exercise production range resolution, response headers and bounded file reads. */
class Test_Dashboard_Download_Ranges extends \WP_UnitTestCase {
	/**
	 * Test-owned archive path.
	 *
	 * @var string
	 */
	private $file;
	/**
	 * Original server request.
	 *
	 * @var array
	 */
	private $server;

	/** Capture transport output so the reader can run inside PHPUnit. */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		Download_Range_Fixture::load();
	}

	/** Create a small archive with distinguishable bytes. */
	public function setUp(): void {
		parent::setUp();
		$this->file = tempnam( get_temp_dir(), 'mainwp-range-' );
		file_put_contents( $this->file, '0123456789' );
		$this->server = $_SERVER;
	}

	/** Restore the request and remove the owned archive. */
	public function tearDown(): void {
		unlink( $this->file );
		$_SERVER = $this->server;
		parent::tearDown();
	}

	/**
	 * The emitted status, headers and bytes describe the same interval.
	 *
	 * @dataProvider ranges
	 * @param mixed       $range         Request header.
	 * @param int         $status        Expected HTTP status.
	 * @param string      $body          Expected archive bytes.
	 * @param string|null $content_range Expected Content-Range value.
	 * @param string      $if_range      Request validator.
	 */
	public function test_range_headers_and_bytes( $range, $status, $body, $content_range, $if_range = '' ) {
		$_SERVER['HTTP_IF_RANGE'] = $if_range;
		if ( null === $range ) {
			unset( $_SERVER['HTTP_RANGE'] );
		} else {
			$_SERVER['HTTP_RANGE'] = $range;
		}
		Download_Range_Probe::$headers = array();
		Download_Range_Probe::$status  = 200;
		ob_start();
		try {
			( new Download_Range_Probe() )->upload_file( $this->file );
		} catch ( \RuntimeException $exit ) {
			// The production handler terminates after sending the response.
		} finally {
			$actual = ob_get_clean();
		}
		$this->assertSame( $status, Download_Range_Probe::$status );
		$this->assertSame( $body, $actual );
		$this->assertContains( 'Accept-Ranges: bytes', Download_Range_Probe::$headers );
		$this->assertContains( 'Content-Length: ' . strlen( $body ), Download_Range_Probe::$headers );
		$headers = array_values( preg_grep( '/^Content-Range:/', Download_Range_Probe::$headers ) );
		$this->assertSame( null === $content_range ? array() : array( 'Content-Range: ' . $content_range ), $headers );
		if ( 200 === $status || 206 === $status ) {
			$cache_control = array_values( preg_grep( '/^Cache-Control:/i', Download_Range_Probe::$headers ) );
			$this->assertSame( array( 'Cache-Control: private, no-store' ), $cache_control );
			$this->assertSame( array(), preg_grep( '/^Pragma:/i', Download_Range_Probe::$headers ) );
		}
	}

	/**
	 * Supported intervals and full-response fallbacks.
	 *
	 * @return array Response cases.
	 */
	public static function ranges() {
		return array(
			'closed'       => array( 'bytes=2-5', 206, '2345', 'bytes 2-5/10' ),
			'open'         => array( 'bytes=7-', 206, '789', 'bytes 7-9/10' ),
			'suffix'       => array( 'bytes=-3', 206, '789', 'bytes 7-9/10' ),
			'clamped'      => array( 'bytes=8-99', 206, '89', 'bytes 8-9/10' ),
			'large suffix' => array( 'bytes=-9999999999999999999999', 206, '0123456789', 'bytes 0-9/10' ),
			'first byte'   => array( 'bytes=0-0', 206, '0', 'bytes 0-0/10' ),
			'past end'     => array( 'bytes=10-', 416, '', 'bytes */10' ),
			'huge start'   => array( 'bytes=9999999999999999999999-', 416, '', 'bytes */10' ),
			'zero suffix'  => array( 'bytes=-0', 416, '', 'bytes */10' ),
			'reversed'     => array( 'bytes=5-2', 416, '', 'bytes */10' ),
			'absent'       => array( null, 200, '0123456789', null ),
			'multiple'     => array( 'bytes=0-1,4-5', 200, '0123456789', null ),
			'malformed'    => array( 'bytes=foo-bar', 200, '0123456789', null ),
			'empty'        => array( 'bytes=-', 200, '0123456789', null ),
			'wrong unit'   => array( 'items=0-1', 200, '0123456789', null ),
			'wrong type'   => array( array( 'bytes=0-1' ), 200, '0123456789', null ),
			'if range'     => array( 'bytes=2-5', 200, '0123456789', null, '"old-validator"' ),
		);
	}

	/** Bounded reads stop within a chunk; the original unbounded reader still completes at EOF. */
	public function test_interval_crosses_chunks_and_default_reader_keeps_full_file() {
		// Larger than two 64 KiB reads so the interval ends partway through a third.
		$bytes = str_repeat( "archive\0bytes\xff", 16384 );
		file_put_contents( $this->file, $bytes );
		$this->test_range_headers_and_bytes( 'bytes=1023-151022', 206, substr( $bytes, 1023, 150000 ), 'bytes 1023-151022/' . strlen( $bytes ) );
		ob_start();
		try {
			$result = ( new Download_Range_Probe() )->readfile_chunked( $this->file );
		} finally {
			$body = ob_get_clean();
		}
		$this->assertTrue( $result );
		$this->assertSame( $bytes, $body );
	}

	/** Offsets remain integers above 2 GiB; empty files have no satisfiable interval. */
	public function test_parser_handles_large_offsets_and_empty_files() {
		$method = new \ReflectionMethod( MainWP_System_Handler::class, 'parse_download_range' );
		$method->setAccessible( true );
		$this->assertSame( array( 3221225472, 4030296063 ), $method->invoke( null, 'bytes=3221225472-4294967295', 4030296064 ) );
		$this->assertFalse( $method->invoke( null, 'bytes=0-', 0 ) );
		$this->assertNull( $method->invoke( null, '', 0 ) );
	}
}
