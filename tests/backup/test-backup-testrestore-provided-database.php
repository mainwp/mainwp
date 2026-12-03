<?php
/**
 * Test Restore in a database the user created and named in the settings.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Backup_Settings;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Driver;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Sandbox;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Scheduler;
use MainWP\Dashboard\MainWP_Exception;

/**
 * Class MainWP_Backup_TestRestore_Provided_Database_Test
 */
class MainWP_Backup_TestRestore_Provided_Database_Test extends \WP_UnitTestCase {

	use Backup_Private_Root_Fixture;

	/**
	 * Fixture database standing in for one created in cPanel.
	 *
	 * @var string
	 */
	private $database = '';

	/**
	 * Connection used to set up and inspect the fixture database.
	 *
	 * @var \mysqli|null
	 */
	private $admin = null;

	/**
	 * Sandboxes brought up by a test, torn down even when an assertion fails.
	 *
	 * @var MainWP_Backup_TestRestore_Sandbox[]
	 */
	private $sandboxes = array();

	/**
	 * SQL dump fixtures written by this test, removed in tear-down.
	 *
	 * @var string[]
	 */
	private $dumps = array();

	/**
	 * Create an empty fixture database and name it in the settings.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->set_up_private_root();
		$this->admin = $this->connect();
		// The test account may create databases only under mainwp_tr_.
		$this->database = 'mainwp_tr_fx' . strtolower( wp_generate_password( 10, false ) );
		if ( ! $this->admin->query( 'CREATE DATABASE `' . $this->database . '`' ) ) {
			$this->fail( 'The test database account needs CREATE on mainwp\\_tr\\_% to stand in for a cPanel database: ' . $this->admin->error );
		}
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, $this->database );
	}

	/**
	 * Drop the fixture database.
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( $this->sandboxes as $sandbox ) {
			$sandbox->tear_down();
		}
		if ( $this->admin instanceof \mysqli ) {
			$this->admin->query( 'DROP DATABASE IF EXISTS `' . $this->database . '`' );
			$this->admin->close();
		}
		delete_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION );
		if ( $this->committing ) {
			global $wpdb;
			delete_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION );
			foreach ( array_unique( array_merge( array( $this->database ), $this->record_databases ) ) as $database ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $this->record_option( $database ) ) );
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
			$this->committing = false;
		}
		foreach ( $this->dumps as $path ) {
			wp_delete_file( $path );
		}
		$this->tear_down_private_root();
		parent::tear_down();
	}

	/**
	 * Let this test's $wpdb writes commit at once, as they do outside the test suite, so another connection sees them.
	 *
	 * @return void
	 */
	private function commit_immediately(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		$this->committing = true;
	}

	/**
	 * Whether commit_immediately() is in effect.
	 *
	 * @var bool
	 */
	private $committing = false;

	/**
	 * Other databases whose record option this test wrote, for tear-down.
	 *
	 * @var string[]
	 */
	private $record_databases = array();

	/**
	 * An empty setting keeps the per-run mainwp_tr_ database.
	 */
	public function test_empty_setting_creates_and_drops_its_own_database(): void {
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, '' );
		$sandbox = $this->sandbox();
		$this->assertMatchesRegularExpression( '/^mainwp_tr_[a-z0-9]+$/', $sandbox->db_name() );
		$this->assertNotSame( $this->database, $sandbox->db_name() );

		$sandbox->bring_up();
		$this->assertTrue( $this->database_exists( $sandbox->db_name() ) );
		$sandbox->tear_down();
		$this->assertFalse( $this->database_exists( $sandbox->db_name() ) );
		$this->assertSame( array(), $this->tables(), 'The named database is not touched when the setting is empty.' );
	}

	/**
	 * A run imports, reads and empties the named database, and leaves the database itself.
	 */
	public function test_run_uses_named_database_and_keeps_it(): void {
		$sandbox = $this->sandbox();
		$this->assertSame( $this->database, $sandbox->db_name() );

		$sandbox->bring_up();
		$sandbox->import_database(
			$this->dump(
				"CREATE TABLE `wp_posts` (`ID` bigint PRIMARY KEY, `post_title` text) ENGINE=InnoDB;\n"
				. "INSERT INTO `wp_posts` VALUES (1,'Hello'),(2,'World');\n"
				. "CREATE TABLE `wp_postmeta` (`meta_id` bigint PRIMARY KEY, `post_id` bigint, FOREIGN KEY (`post_id`) REFERENCES `wp_posts` (`ID`)) ENGINE=InnoDB;\n"
				. "INSERT INTO `wp_postmeta` VALUES (1,1);\n"
				. "CREATE TABLE `wp_tmp` (`a` int);\n"
				. "ALTER TABLE `wp_tmp` RENAME TO `wp_renamed`;\n"
			)
		);
		$this->assertSame( 3, $sandbox->table_count() );
		$this->assertTrue( $sandbox->has_table_rows() );

		$sandbox->tear_down();
		$this->assertTrue( $this->database_exists( $this->database ), 'Tear-down must never drop a database the user created.' );
		$this->assertSame( array(), $this->tables(), 'Tear-down removes the tables the run created, including renamed and referenced ones.' );

		$again = $this->sandbox();
		$again->bring_up();
		$this->assertSame( 0, $again->table_count(), 'The next run starts from the same empty database.' );
	}

	/**
	 * A database with tables is refused before anything is written, and its tables stay.
	 */
	public function test_refuses_database_that_has_tables(): void {
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`keep_me` (`a` int)' ) );
		$this->assertTrue( $this->admin->query( 'INSERT INTO `' . $this->database . '`.`keep_me` VALUES (7)' ) );

		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED, $caught->get_message_error_code() );
		$this->assertStringContainsString( 'already has tables', $caught->getMessage() );
		$this->assertStringContainsString( $this->database, $caught->getMessage() );
		$this->assertStringContainsString( 'phpMyAdmin', $caught->getMessage() );

		$this->assertSame( array( 'keep_me' ), $this->tables() );
		$this->assertSame( '7', $this->admin->query( 'SELECT `a` FROM `' . $this->database . '`.`keep_me`' )->fetch_row()[0] );

		$probe = MainWP_Backup_TestRestore_Sandbox::probe_capability();
		$this->assertFalse( $probe['capable'] );
		$this->assertStringContainsString( 'already has tables', $probe['reason'] );
		$this->assertSame( array( 'keep_me' ), $this->tables(), 'The capability probe leaves the tables too.' );
	}

	/**
	 * The live Dashboard database is refused under any letter case, before a connection opens.
	 *
	 * @dataProvider dashboard_database_names
	 * @param string $fold strtolower or strtoupper.
	 */
	public function test_refuses_dashboard_database( string $fold ): void {
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, $fold( DB_NAME ) );
		$this->assertNotSame( '', MainWP_Backup_Settings::test_restore_database_error( $fold( DB_NAME ) ) );

		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED, $caught->get_message_error_code() );
		$this->assertStringContainsString( 'Dashboard database', $caught->getMessage() );
		$this->assertSame( 'test restore database name', $caught->get_message_extra( false ) );
	}

	/**
	 * Letter cases of DB_NAME.
	 *
	 * @return array
	 */
	public static function dashboard_database_names(): array {
		return array(
			'lower' => array( 'strtolower' ),
			'upper' => array( 'strtoupper' ),
		);
	}

	/**
	 * Names that are not plain identifiers are refused at save time and again at run time.
	 *
	 * @dataProvider database_names
	 * @param string $name  Database name.
	 * @param bool   $valid Whether the name is accepted.
	 */
	public function test_database_name_validation( string $name, bool $valid ): void {
		$error   = MainWP_Backup_Settings::test_restore_database_error( $name );
		$trimmed = trim( $name );
		$this->assertSame( $valid, '' === $error, $name );
		if ( $valid || $trimmed !== $name ) {
			return; // The stored value is trimmed before use, like the form input.
		}
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, $name );
		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED, $caught->get_message_error_code() );
		$this->assertStringContainsString( 'letters, numbers and underscores', $caught->getMessage() );
	}

	/**
	 * Accepted and refused names.
	 *
	 * @return array
	 */
	public static function database_names(): array {
		return array(
			'cpanel prefix' => array( 'acct_testrestore', true ),
			'digits'        => array( 'A1_2', true ),
			'64 characters' => array( str_repeat( 'a', 64 ), true ),
			'65 characters' => array( str_repeat( 'a', 65 ), false ),
			'hyphen'        => array( 'acct-tr', false ),
			'backtick'      => array( 'acct`tr', false ),
			'statement'     => array( 'acct;DROP', false ),
			'space'         => array( 'acct tr', false ),
			'trailing LF'   => array( "acct_tr\n", false ),
			'schema dot'    => array( 'acct.tr', false ),
			'percent'       => array( 'acct_%', false ),
			'multibyte'     => array( 'acct_tré', false ),
		);
	}

	/**
	 * A missing database is reported with what to do, and the run does not create it.
	 */
	public function test_missing_database_is_reported_not_created(): void {
		$missing = 'mainwp_tr_missing' . strtolower( wp_generate_password( 8, false ) );
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, $missing );

		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED, $caught->get_message_error_code() );
		$message = wp_specialchars_decode( $caught->getMessage(), ENT_QUOTES );
		$this->assertStringContainsString( 'cannot open the Test Restore database "' . $missing . '"', $message );
		$this->assertStringContainsString( '"' . DB_USER . '"', $message );
		$this->assertStringContainsString( 'All Privileges', $message );
		$this->assertStringStartsWith( 'select database:', $caught->get_message_extra( false ) );
		$this->assertFalse( $this->database_exists( $missing ), 'Even with CREATE rights the run must not create the named database.' );
	}

	/**
	 * Only one run holds the database; a second one defers instead of failing, and the probe is not cached.
	 */
	public function test_one_run_at_a_time(): void {
		$first = $this->sandbox();
		$first->bring_up();

		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEFERRED, $caught->get_message_error_code() );

		delete_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION );
		$probe = MainWP_Backup_TestRestore_Sandbox::probe_capability();
		$this->assertFalse( $probe['capable'] );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEFERRED, $probe['error_code'] );
		$ensure = new \ReflectionMethod( MainWP_Backup_TestRestore_Scheduler::class, 'ensure_capable' );
		$ensure->setAccessible( true );
		$this->assertFalse( $ensure->invoke( MainWP_Backup_TestRestore_Scheduler::instance(), time() ) );
		$this->assertFalse( get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION ), 'A busy database must not be cached as an incapable host.' );

		$first->tear_down();
		$this->assertTrue( $ensure->invoke( MainWP_Backup_TestRestore_Scheduler::instance(), time() ) );
		$this->assertTrue( get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION )['capable'] );
		$this->assertTrue( $this->database_exists( $this->database ) );
	}

	/**
	 * Dump statements stay inside the named database.
	 */
	public function test_dump_cannot_reach_dashboard_database(): void {
		global $wpdb;
		$this->assertTrue( $this->admin->query( 'CREATE TABLE IF NOT EXISTS `' . DB_NAME . '`.`mwp2188_canary` (`v` varchar(20))' ) );
		$this->assertTrue( $this->admin->query( 'DELETE FROM `' . DB_NAME . '`.`mwp2188_canary`' ) );
		$this->assertTrue( $this->admin->query( 'INSERT INTO `' . DB_NAME . "`.`mwp2188_canary` VALUES ('live')" ) );
		try {
			$sandbox = $this->sandbox();
			$sandbox->bring_up();
			foreach ( array(
				'INSERT INTO `' . DB_NAME . '`.`' . $wpdb->options . "` (`option_name`) VALUES ('mwp2188');\n",
				'DROP TABLE `' . DB_NAME . "`.`mwp2188_canary`;\n",
			) as $sql ) {
				try {
					$sandbox->import_database( $this->dump( $sql ) );
					$this->fail( 'A cross-schema statement must be refused: ' . $sql );
				} catch ( MainWP_Exception $e ) {
					$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_APPLY, $e->get_message_error_code() );
					$this->assertStringContainsString( 'cross-schema', $e->get_message_extra( false ) );
				}
			}
			$this->assertSame( 'live', $this->admin->query( 'SELECT `v` FROM `' . DB_NAME . '`.`mwp2188_canary`' )->fetch_row()[0] );
		} finally {
			$this->admin->query( 'DROP TABLE IF EXISTS `' . DB_NAME . '`.`mwp2188_canary`' );
		}
	}

	/**
	 * A table another program creates during the run is left alone by the dump and by tear-down.
	 */
	public function test_tables_created_by_another_connection_survive(): void {
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`other_posts` (`a` int)' ) );
		$this->assertTrue( $this->admin->query( 'INSERT INTO `' . $this->database . '`.`other_posts` VALUES (5)' ) );
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`other_after` (`a` int)' ) );

		$sandbox->import_database(
			$this->dump(
				"DROP TABLE IF EXISTS `other_after`;\n"
				. "DROP TABLE IF EXISTS `wp_posts`;\n"
				. "CREATE TABLE `wp_posts` (`ID` bigint PRIMARY KEY);\n"
				. "INSERT INTO `wp_posts` VALUES (1);\n"
			)
		);
		try {
			$sandbox->import_database( $this->dump( "DROP TABLE IF EXISTS `other_posts`;\nCREATE TABLE IF NOT EXISTS `other_posts` (`a` int);\n" ) );
			$this->fail( 'Creating over a table this run did not create must stop the import.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_APPLY, $e->get_message_error_code() );
			$this->assertSame( 'table not created by this run: other_posts', $e->get_message_extra( false ) );
		}
		try {
			$sandbox->import_database( $this->dump( "ALTER TABLE `other_posts` RENAME TO `wp_options`;\n" ) );
			$this->fail( 'Altering a table this run did not create must stop the import.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_APPLY, $e->get_message_error_code() );
		}

		$sandbox->tear_down();
		$tables = $this->tables();
		sort( $tables );
		$this->assertSame( array( 'other_after', 'other_posts' ), $tables, 'Only the table this run created is dropped.' );
		$this->assertSame( '5', $this->admin->query( 'SELECT `a` FROM `' . $this->database . '`.`other_posts`' )->fetch_row()[0] );
	}

	/**
	 * A lost connection leaves the imported tables behind, and tear-down says so instead of staying quiet.
	 */
	public function test_cleanup_failure_is_reported(): void {
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$sandbox->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\n" ) );
		$this->assertSame( '', $sandbox->cleanup_error() );

		$property = new \ReflectionProperty( MainWP_Backup_TestRestore_Sandbox::class, 'mysqli' );
		$property->setAccessible( true );
		$this->assertTrue( $this->admin->query( 'KILL ' . (int) $property->getValue( $sandbox )->thread_id ) );

		$sandbox->tear_down();
		$message = $sandbox->cleanup_error();
		$this->assertStringContainsString( 'could not delete tables it created in the Test Restore database "' . $this->database . '"', $message );
		$this->assertStringContainsString( 'Tables left: wp_posts.', $message );
		$this->assertStringContainsString( 'save the Built-In Backups settings', $message );
		$this->assertSame( array( 'wp_posts' ), $this->tables(), 'The table really was left behind.' );
	}

	/**
	 * Tear-down drops by the name the dump used, so a server that folds case differently from PHP still empties the database.
	 */
	public function test_teardown_drops_by_recorded_name(): void {
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$sandbox->import_database( $this->dump( "CREATE TABLE `wp_Événements` (`id` int);\n" ) );

		// Stand in for lower_case_table_names=1, where the server's spelling and PHP's strtolower() key disagree for non-ASCII letters.
		$owned = new \ReflectionProperty( MainWP_Backup_TestRestore_Sandbox::class, 'owned_tables' );
		$owned->setAccessible( true );
		$owned->setValue( $sandbox, array( 'key-that-matches-no-listed-name' => 'wp_Événements' ) );

		$sandbox->tear_down();
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( '', $sandbox->cleanup_error() );
	}

	/**
	 * A run that stopped without tear-down (time limit, killed process) is cleaned up when the next run starts, which then continues.
	 */
	public function test_next_run_clears_tables_an_interrupted_run_recorded(): void {
		$this->commit_immediately();
		$first = $this->sandbox();
		$first->bring_up();
		$first->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\nCREATE TABLE `wp_options` (`option_id` int);\n" ) );
		$this->interrupt( $first );
		$this->assertSame( array( 'wp_options', 'wp_posts' ), $this->sorted_tables() );

		$next = $this->sandbox();
		$next->bring_up();
		$this->assertSame( array(), $this->tables(), 'The recorded tables are dropped before the run goes on.' );
		$this->assertSame( array(), $this->recorded() );
		$next->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\nINSERT INTO `wp_posts` VALUES (1);\n" ) );
		$this->assertTrue( $next->has_table_rows() );
		$next->tear_down();
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( array(), $this->recorded() );
		$this->assertSame( '', $next->cleanup_error() );
	}

	/**
	 * Tables the record does not list still stop the run, and the message names them; recorded ones are cleared.
	 */
	public function test_unlisted_tables_still_refuse_and_are_named(): void {
		$this->commit_immediately();
		$first = $this->sandbox();
		$first->bring_up();
		$first->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\n" ) );
		$this->interrupt( $first );
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`keep_me` (`a` int)' ) );

		$caught  = $this->bring_up_error( $this->sandbox() );
		$message = wp_specialchars_decode( $caught->getMessage(), ENT_QUOTES );
		$this->assertSame( MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED, $caught->get_message_error_code() );
		$this->assertStringContainsString( 'already has tables that Test Restore did not create: keep_me.', $message );
		$this->assertStringNotContainsString( 'wp_posts', $message );
		$this->assertSame( array( 'keep_me' ), $this->tables() );
		$this->assertSame( array(), $this->recorded() );
	}

	/**
	 * Each name is saved before its CREATE runs, so a failure at or right after the CREATE still leaves it on the record.
	 */
	public function test_table_is_recorded_before_create(): void {
		$this->commit_immediately();
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		try {
			$sandbox->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\nINSERT INTO `wp_posts` (`no_such_column`) VALUES (1);\n" ) );
			$this->fail( 'The INSERT after the CREATE must fail.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( array( 'wp_posts' ), $this->recorded(), 'Recorded while the table exists and before any cleanup.' );
		}
		try {
			$sandbox->import_database( $this->dump( "CREATE TABLE `wp_never` ( this is not sql;\n" ) );
			$this->fail( 'The CREATE must fail.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertContains( 'wp_never', $this->recorded(), 'The record is written before the CREATE runs.' );
		}
		$sandbox->tear_down();
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( array(), $this->recorded() );
	}

	/**
	 * The record belongs to one server and database; another database's entry is never used or changed.
	 */
	public function test_record_is_scoped_to_its_database(): void {
		$this->commit_immediately();
		$other = 'mainwp_tr_some_other_database';
		$this->write_record_elsewhere( $other, array( 'keep_me' ) );
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`keep_me` (`a` int)' ) );

		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertStringContainsString( 'did not create: keep_me.', wp_specialchars_decode( $caught->getMessage(), ENT_QUOTES ) );
		$this->assertSame( array( 'keep_me' ), $this->tables() );
		$this->assertSame( array( 'keep_me' ), $this->recorded( $other ), "Another database's record is left as it was." );
		$this->assertSame( array(), $this->recorded() );
	}

	/**
	 * A record another worker committed is seen although this request's options cache predates it.
	 */
	public function test_record_is_read_past_a_stale_options_cache(): void {
		$this->commit_immediately();
		$this->assertFalse( get_option( $this->record_option( $this->database ) ), 'Caches the record as absent in this request.' );
		// Another worker: creates a table, records it, and dies.
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`wp_posts` (`ID` bigint)' ) );
		$this->write_record_elsewhere( $this->database, array( 'wp_posts' ) );

		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$this->assertSame( array(), $this->tables(), "The other worker's recorded table is cleared, not refused as unknown." );
		$this->assertSame( array(), $this->recorded() );
	}

	/**
	 * A recorded table that cannot be dropped is a cleanup failure that names it, is never called foreign,
	 * and does not switch Test Restore off.
	 */
	public function test_failed_recovery_drop_is_a_cleanup_failure(): void {
		$this->commit_immediately();
		$undroppable = str_repeat( 'x', 65 ); // Longer than any identifier the server accepts, so its DROP always fails.
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`wp_posts` (`ID` bigint)' ) );
		$this->write_record_elsewhere( $this->database, array( 'wp_posts', $undroppable ) );

		$caught  = $this->bring_up_error( $this->sandbox() );
		$message = wp_specialchars_decode( $caught->getMessage(), ENT_QUOTES );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_CLEANUP_FAILED, $caught->get_message_error_code() );
		$this->assertStringContainsString( 'could not delete tables it created in the Test Restore database "' . $this->database . '"', $message );
		$this->assertStringContainsString( 'Tables left: ' . $undroppable . '.', $message );
		$this->assertStringContainsString( 'Empty that database', $message );
		$this->assertStringNotContainsString( 'did not create', $message );
		$this->assertSame( array(), $this->tables(), 'The droppable recorded table is still dropped.' );
		$this->assertSame( array( $undroppable ), $this->recorded(), 'Only the failed name stays on the record.' );

		delete_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION );
		$ensure = new \ReflectionMethod( MainWP_Backup_TestRestore_Scheduler::class, 'ensure_capable' );
		$ensure->setAccessible( true );
		$this->assertTrue( $ensure->invoke( MainWP_Backup_TestRestore_Scheduler::instance(), time() ), 'The run goes ahead and reports the failure on the snapshot.' );
		$this->assertFalse( get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION ), 'A cleanup failure is never cached as a host that cannot run Test Restore.' );
	}

	/**
	 * A record that cannot be cleared after tear-down is reported, since the next run would otherwise misjudge those names.
	 */
	public function test_failed_record_clear_is_a_cleanup_failure(): void {
		$this->commit_immediately();
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$sandbox->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\n" ) );
		$option = $this->record_option( $this->database );
		$break  = static function ( string $query ) use ( $option ): string {
			return ( 0 === strpos( ltrim( $query ), 'DELETE' ) && false !== strpos( $query, $option ) ) ? 'SELECT * FROM `mwp2188_no_such_table`' : $query;
		};
		global $wpdb;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$sandbox->tear_down();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertSame( array(), $this->tables(), 'The table itself is dropped.' );
		$this->assertStringContainsString( 'wp_posts', $sandbox->cleanup_error() );
	}

	/**
	 * A failed DROP of the probe table, which tear-down then removes, defers the check instead of
	 * marking the host unable to run Test Restore.
	 */
	public function test_failed_probe_drop_is_not_a_capability_result(): void {
		$this->commit_immediately();
		$sandbox = new class() extends MainWP_Backup_TestRestore_Sandbox {
			/**
			 * Probe steps whose DROP names a table that does not exist, so it fails once.
			 *
			 * @return array<string,string>
			 */
			protected function probe_steps(): array {
				$steps               = parent::probe_steps();
				$steps['drop table'] = 'DROP TABLE `mainwp_tr_probe_missing`';
				return $steps;
			}
		};
		$probe   = $sandbox::probe_capability();

		$this->assertFalse( $probe['capable'] );
		$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEFERRED, $probe['error_code'], 'Not ' . MainWP_Backup_TestRestore_Sandbox::ERR_UNSUPPORTED . ', which is cached for a month.' );
		$this->assertSame( array(), $this->tables(), 'Tear-down dropped the probe table.' );
		$this->assertSame( array(), $this->recorded() );
	}

	/**
	 * A failed read of the record stops the run without replacing the names already on it.
	 */
	public function test_failed_record_read_keeps_the_record(): void {
		$this->commit_immediately();
		$sandbox = $this->sandbox();
		$sandbox->bring_up();
		$this->write_record_elsewhere( $this->database, array( 'wp_earlier' ) );
		$option = $this->record_option( $this->database );
		$broken = false;
		$break  = static function ( string $query ) use ( $option, &$broken ): string {
			if ( ! $broken && 0 === strpos( ltrim( $query ), 'SELECT option_value' ) && false !== strpos( $query, $option ) ) {
				$broken = true;
				return 'SELECT * FROM `mwp2188_no_such_table`';
			}
			return $query;
		};
		global $wpdb;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$sandbox->import_database( $this->dump( "CREATE TABLE `wp_posts` (`ID` bigint);\n" ) );
			$this->fail( 'The import must stop when the record cannot be read.' );
		} catch ( MainWP_Exception $e ) {
			$this->assertSame( MainWP_Backup_TestRestore_Driver::ERR_DEFERRED, $e->get_message_error_code() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertSame( array( 'wp_earlier' ), $this->recorded(), 'The earlier name is still on the record.' );
		$this->assertSame( array(), $this->tables(), 'The CREATE did not run.' );
	}

	/**
	 * The cleanup instruction fits the 1,000-byte stored message for long table lists, and both messages show at most ten names.
	 */
	public function test_long_table_lists_keep_the_instruction(): void {
		$names = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$names[] = str_pad( 'wp_table_' . $i . '_', 64, 'x' );
		}
		$sandbox = ( new \ReflectionClass( MainWP_Backup_TestRestore_Sandbox::class ) )->newInstanceWithoutConstructor();
		$db_name = new \ReflectionProperty( MainWP_Backup_TestRestore_Sandbox::class, 'db_name' );
		$db_name->setAccessible( true );
		$db_name->setValue( $sandbox, str_repeat( 'd', 64 ) );
		$set = new \ReflectionMethod( $sandbox, 'set_cleanup_error' );
		$set->setAccessible( true );
		$set->invoke( $sandbox, $names );
		$message = $sandbox->cleanup_error();
		$this->assertLessThanOrEqual( 1000, strlen( $message ) );
		$this->assertStringContainsString( 'Empty that database', $message );
		$this->assertStringContainsString( $names[9] . ' and 30 more.', $message );
		$this->assertStringNotContainsString( $names[10], $message );

		$this->commit_immediately();
		for ( $i = 0; $i < 15; $i++ ) {
			$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`keep_' . sprintf( '%02d', $i ) . '` (`a` int)' ) );
		}
		$caught = $this->bring_up_error( $this->sandbox() );
		$this->assertStringContainsString( 'did not create: keep_00, keep_01, keep_02, keep_03, keep_04, keep_05, keep_06, keep_07, keep_08, keep_09 and 5 more.', wp_specialchars_decode( $caught->getMessage(), ENT_QUOTES ) );
	}

	/**
	 * Write a database's created-tables record from the separate connection, as another worker would.
	 *
	 * @param string   $database Test Restore database name.
	 * @param string[] $names    Table names.
	 *
	 * @return void
	 */
	private function write_record_elsewhere( string $database, array $names ): void {
		global $wpdb;
		$this->record_databases[] = $database;
		$sql                      = sprintf(
			"INSERT INTO `%s`.`%s` (option_name, option_value, autoload) VALUES ('%s', '%s', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
			DB_NAME,
			$wpdb->options,
			$this->admin->real_escape_string( $this->record_option( $database ) ),
			$this->admin->real_escape_string( serialize( $names ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- matches maybe_serialize() for an array.
		);
		$this->assertTrue( $this->admin->query( $sql ), (string) $this->admin->error );
	}

	/**
	 * Name of a database's created-tables record option.
	 *
	 * @param string $database Test Restore database name.
	 *
	 * @return string
	 */
	private function record_option( string $database ): string {
		return MainWP_Backup_TestRestore_Sandbox::CREATED_TABLES_OPTION . '_' . md5( DB_HOST . '|' . $database );
	}

	/**
	 * Drop a sandbox's connection without tear-down, as a time limit or a killed process would.
	 *
	 * @param MainWP_Backup_TestRestore_Sandbox $sandbox Sandbox.
	 *
	 * @return void
	 */
	private function interrupt( MainWP_Backup_TestRestore_Sandbox $sandbox ): void {
		$close = new \ReflectionMethod( $sandbox, 'close_connection' );
		$close->setAccessible( true );
		$close->invoke( $sandbox );
	}

	/**
	 * A database's created-tables record as committed, read over the separate connection.
	 *
	 * @param string $database Test Restore database name; defaults to the fixture database.
	 *
	 * @return string[]
	 */
	private function recorded( string $database = '' ): array {
		global $wpdb;
		$result = $this->admin->query( sprintf( "SELECT option_value FROM `%s`.`%s` WHERE option_name = '%s'", DB_NAME, $wpdb->options, $this->admin->real_escape_string( $this->record_option( '' === $database ? $this->database : $database ) ) ) );
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;
		return null === $row ? array() : (array) maybe_unserialize( $row[0] );
	}

	/**
	 * Tables in the fixture database, sorted.
	 *
	 * @return string[]
	 */
	private function sorted_tables(): array {
		$tables = $this->tables();
		sort( $tables );
		return $tables;
	}

	/**
	 * A cached verdict for one database is not applied to another.
	 */
	public function test_capability_verdict_is_tied_to_its_database(): void {
		$this->assertTrue( $this->admin->query( 'CREATE TABLE `' . $this->database . '`.`keep_me` (`a` int)' ) );
		delete_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION );
		$ensure = new \ReflectionMethod( MainWP_Backup_TestRestore_Scheduler::class, 'ensure_capable' );
		$ensure->setAccessible( true );
		$scheduler = MainWP_Backup_TestRestore_Scheduler::instance();

		$this->assertFalse( $ensure->invoke( $scheduler, time() ) );
		$this->assertSame( $this->database, get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION )['database'] );
		$this->assertStringContainsString( 'already has tables', $scheduler->get_capability_notice() );

		// A save that lands while that probe was running leaves its verdict in place.
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, '' );
		$this->assertSame( '', $scheduler->get_capability_notice() );
		$this->assertTrue( $ensure->invoke( $scheduler, time() ), 'A different database is probed again.' );
		$this->assertSame( '', get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION )['database'] );
	}

	/**
	 * New sandbox, torn down after the test.
	 *
	 * @return MainWP_Backup_TestRestore_Sandbox
	 */
	private function sandbox(): MainWP_Backup_TestRestore_Sandbox {
		$sandbox           = new MainWP_Backup_TestRestore_Sandbox();
		$this->sandboxes[] = $sandbox;
		return $sandbox;
	}

	/**
	 * Bring a sandbox up and return the exception it must throw.
	 *
	 * @param MainWP_Backup_TestRestore_Sandbox $sandbox Sandbox.
	 *
	 * @return MainWP_Exception
	 */
	private function bring_up_error( MainWP_Backup_TestRestore_Sandbox $sandbox ): MainWP_Exception {
		try {
			$sandbox->bring_up();
		} catch ( MainWP_Exception $e ) {
			return $e;
		}
		$this->fail( 'bring_up() was expected to refuse.' );
	}

	/**
	 * Write a plain SQL dump fixture.
	 *
	 * @param string $sql Dump body.
	 *
	 * @return string Path.
	 */
	private function dump( string $sql ): string {
		$path          = trailingslashit( get_temp_dir() ) . 'mwp2188-' . wp_generate_password( 8, false ) . '.sql';
		$this->dumps[] = $path;
		file_put_contents( $path, $sql ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		return $path;
	}

	/**
	 * Tables currently in the fixture database.
	 *
	 * @return string[]
	 */
	private function tables(): array {
		$names  = array();
		$result = $this->admin->query( 'SHOW TABLES FROM `' . $this->database . '`' );
		while ( $row = $result->fetch_row() ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- mysqli row walk.
			$names[] = $row[0];
		}
		return $names;
	}

	/**
	 * Whether a database exists on the test server.
	 *
	 * @param string $name Database name.
	 *
	 * @return bool
	 */
	private function database_exists( string $name ): bool {
		$result = $this->admin->query( "SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . $this->admin->real_escape_string( $name ) . "'" );
		return $result instanceof \mysqli_result && 1 === $result->num_rows;
	}

	/**
	 * A connection on the sandbox's own DB_HOST parsing, separate from $wpdb's test transaction.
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
