<?php
/**
 * Capture HTTP output from the Dashboard file reader.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_System_Handler;

/** Preserve production byte selection while intercepting transport side effects. */
class Download_Range_Fixture {

	/** Prevent the real handler from terminating the test process. */
	public static function load(): void {
		if ( class_exists( Download_Range_Probe::class, false ) ) {
			return;
		}
		$code = '';
		foreach ( array( 'upload_file', 'readfile_chunked', 'parse_download_range' ) as $name ) {
			$method = new \ReflectionMethod( MainWP_System_Handler::class, $name );
			$lines  = file( $method->getFileName() );
			$source = "<?php\n" . implode( '', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
			foreach ( token_get_all( $source ) as $token ) {
				if ( ! is_array( $token ) ) {
					$code .= $token;
				} elseif ( T_OPEN_TAG !== $token[0] ) {
					if ( T_EXIT === $token[0] ) {
						$code .= 'throw new \\RuntimeException';
					} elseif ( T_STRING === $token[0] && in_array( $token[1], array( 'header', 'status_header', 'ob_get_level', 'ob_get_length' ), true ) ) {
						$code .= 'self::capture_' . $token[1];
					} else {
						$code .= $token[1];
					}
				}
			}
		}
		eval(
			'namespace MainWP\\Dashboard\\Tests; class Download_Range_Probe {
            public static $headers = array();
            public static $status = 200;
            public static function capture_header($header) { self::$headers[] = $header; }
            public static function capture_status_header($status) { self::$status = $status; }
            public static function capture_ob_get_level() { return 0; }
            public static function capture_ob_get_length() { return false; }
            ' . $code . ' }'
		);
	}
}
