<?php
/**
 * MainWP Backup Task Delete Outcome Tests
 *
 * The Delete confirmation lists what it removes, including totals past the
 * 500-row list limit. A delete that outlasts its browser request keeps
 * running on the server; a reload shows whether it is still running,
 * stopped early or failed, and a second Delete cannot start a parallel
 * purge while the first request still owns the task.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Backup_Error_Codes;
use MainWP\Dashboard\MainWP_Backup_List_View;
use MainWP\Dashboard\MainWP_Backup_Operations;
use MainWP\Dashboard\MainWP_Backup_Snapshots;
use MainWP\Dashboard\MainWP_DB;
use MainWP\Dashboard\MainWP_DB_Backup;
use MainWP\Dashboard\MainWP_Manage_Backups_Handler;
use MainWP\Dashboard\MainWP_Backup_Storage_Destinations;
use MainWP\Dashboard\MainWP_Backup_Upload_Job_Store;

/**
 * Class MainWP_Backup_Task_Delete_Outcome_Test
 */
class MainWP_Backup_Task_Delete_Outcome_Test extends MainWP_Abilities_Test_Case {

	/**
	 * Second database connection that holds a task's deletion lock, standing
	 * in for another request still deleting the task.
	 *
	 * @var \wpdb|null
	 */
	private $other = null;

	/**
	 * Enable native backups so no unrelated kill switch interferes.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'mainwp_enableNativeBackups', 1 );
	}

	/**
	 * Release the other connection and clean fixture rows.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		global $wpdb;
		if ( null !== $this->other ) {
			$this->other->close();
			$this->other = null;
		}
		$backup_table   = MainWP_DB::instance()->get_table_name( 'wp_backup' );
		$snapshot_table = MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' );
		$ids            = $wpdb->get_col( "SELECT id FROM {$backup_table} WHERE name LIKE 'Delete outcome test%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test cleanup.
		foreach ( $ids as $id ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$snapshot_table} WHERE task_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test cleanup.
			delete_option( MainWP_Manage_Backups_Handler::TASK_DELETION_OPTION . $id );
		}
		$wpdb->query( "DELETE FROM {$backup_table} WHERE name LIKE 'Delete outcome test%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test cleanup.
		delete_option( 'mainwp_enableNativeBackups' );
		parent::tearDown();
	}

	/**
	 * Log in an administrator who owns one site and a task over it.
	 *
	 * @return array{0: int, 1: object} Site id and task row.
	 */
	private function task_fixture() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$site_id = $this->create_test_site(
			array(
				'userid' => $user,
				'name'   => 'Shop <b>&</b> Co',
			)
		);
		$task    = MainWP_DB_Backup::instance()->add_backup_task( $user, 'Delete outcome test ' . uniqid(), 'daily', 'full', '', (string) $site_id, '', '', '', 0, 0, 0, 0, 0, 'site', 0, 1, 150, 0, 0 );
		$this->assertNotFalse( $task, 'Precondition: the task row must insert.' );
		return array( $site_id, $task );
	}

	/**
	 * Record complete database snapshots without files; each one is its own retention unit.
	 *
	 * @param int $task_id Task id.
	 * @param int $site_id Site id.
	 * @param int $count   Number of snapshots.
	 * @return int[] Snapshot ids.
	 */
	private function record_snapshots( $task_id, $site_id, $count ) {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
				MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ),
				array(
					'task_id'  => $task_id,
					'site_id'  => $site_id,
					'type'     => 'db',
					'created'  => time() - $i,
					'archives' => wp_json_encode( array() ),
					'status'   => 'complete',
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * Run the Delete preview AJAX handler and return the decoded response.
	 *
	 * @param int $task_id          Task id.
	 * @param int $delete_snapshots 1 to preview a purge, 0 to keep the snapshots.
	 * @return array|null Decoded response.
	 */
	private function post_preview( $task_id, $delete_snapshots ) {
		$_POST = array(
			'id'               => (string) $task_id,
			'dry_run'          => '1',
			'delete_snapshots' => (string) $delete_snapshots,
		);
		$throw = static function () {
			return static function () {
				throw new \RuntimeException( 'wp_die' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $throw );
		ob_start();
		try {
			MainWP_Manage_Backups_Handler::remove_backup();
		} catch ( \RuntimeException $e ) {
			unset( $e ); // wp_send_json ended the request as designed.
		} finally {
			$raw = ob_get_clean();
			remove_filter( 'wp_die_ajax_handler', $throw );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST = array();
		}
		return json_decode( $raw, true );
	}

	/**
	 * Hold the task's deletion lock from a second connection.
	 *
	 * @param int $task_id Task id.
	 * @return void
	 */
	private function hold_lock_elsewhere( $task_id ) {
		global $wpdb;
		$this->other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name        = 'mainwp-backup-delete-' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . (int) $task_id );
		$this->assertSame( '1', (string) $this->other->get_var( $this->other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ), 'Precondition: the other connection takes the lock.' );
	}

	/**
	 * Render the list's Last Run cell for the task.
	 *
	 * @param int $task_id Task id.
	 * @return string Cell markup.
	 */
	private function details_cell( $task_id ) {
		return ( new MainWP_Backup_List_View() )->column_details( MainWP_DB_Backup::instance()->get_backup_task_by_id( $task_id ) );
	}

	/**
	 * A preview past the list limit reports the full totals, lists the first
	 * 500 snapshots with their site, and deletes nothing.
	 *
	 * @return void
	 */
	public function test_preview_states_full_scope_past_the_list_limit() {
		list( $site_id, $task ) = $this->task_fixture();
		$ids                    = $this->record_snapshots( (int) $task->id, $site_id, 501 );

		$response = $this->post_preview( (int) $task->id, 1 );

		$this->assertArrayNotHasKey( 'error', $response, wp_json_encode( $response ) );
		$this->assertStringStartsWith( 'This also deletes 501 snapshots.', $response['summary'][0] );
		$this->assertContains( 'The list shows the first 500 of 501 snapshots.', $response['summary'] );
		$this->assertCount( 500, $response['snapshots'] );
		$this->assertSame( 'Shop <b>&</b> Co', $response['snapshots'][0]['site'], 'Names are sent raw; the dialog sets them as text.' );
		$this->assertSame( 'Database', $response['snapshots'][0]['type'] );
		$this->assertContains( 'The preview lists up to 500 snapshots and 500 cloud copies. Confirmation deletes the full selection.', $response['warnings'] );
		$this->assertNotNull( MainWP_DB_Backup::instance()->get_backup_task_by_id( $task->id ), 'A preview never deletes.' );
		$this->assertSame( 'complete', MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $ids[500] )->status );
	}

	/**
	 * Past 500 cloud copies the preview names the destinations it read and
	 * says the column can be incomplete.
	 *
	 * @return void
	 */
	public function test_preview_states_cloud_copy_limit() {
		list( $site_id, $task ) = $this->task_fixture();
		MainWP_DB_Backup::instance()->update_backup_task_with_values( (int) $task->id, array( 'delete_cloud_copies' => 1 ) );
		$ids         = $this->record_snapshots( (int) $task->id, $site_id, 501 );
		$destination = MainWP_Backup_Storage_Destinations::instance()->add_destination(
			array(
				'provider' => 's3',
				'name'     => 'Offsite & S3',
				'settings' => array(),
			)
		);
		$this->assertGreaterThan( 0, $destination, 'Precondition: the destination row must insert.' );
		foreach ( $ids as $id ) {
			MainWP_Backup_Upload_Job_Store::instance()->enqueue_for_snapshot( $id, array( $destination ) );
		}

		$response = $this->post_preview( (int) $task->id, 1 );

		$this->assertSame( 'This also deletes 501 snapshots. Their 501 cloud uploads are removed from the storage destinations too, including any upload that has not finished.', $response['summary'][0] );
		$this->assertContains( 'The Cloud copies column can be incomplete because the preview reads only the first 500 cloud copies.', $response['summary'] );
		$this->assertSame( 'Offsite & S3', $response['snapshots'][0]['cloud'] );
	}

	/**
	 * Small and keep-snapshots previews say what happens without a truncation line.
	 *
	 * @return void
	 */
	public function test_preview_small_and_keep_choices() {
		list( $site_id, $task ) = $this->task_fixture();
		$this->record_snapshots( (int) $task->id, $site_id, 2 );

		MainWP_DB_Backup::instance()->update_backup_task_with_values( (int) $task->id, array( 'delete_cloud_copies' => 1 ) );
		$small = $this->post_preview( (int) $task->id, 1 );
		$this->assertSame( array( 'This also deletes 2 snapshots.' ), $small['summary'], 'No cloud sentence when there are no cloud copies.' );
		$this->assertCount( 2, $small['snapshots'] );

		MainWP_DB_Backup::instance()->update_backup_task_with_values( (int) $task->id, array( 'delete_cloud_copies' => 0 ) );
		$local = $this->post_preview( (int) $task->id, 1 );
		$this->assertSame( array( 'This also deletes 2 snapshots. Their cloud copies are kept because the task does not have Remove cloud copies too turned on.' ), $local['summary'] );

		$keep = $this->post_preview( (int) $task->id, 0 );
		$this->assertSame( array( 'The snapshots are kept.' ), $keep['summary'] );
		$this->assertSame( array(), $keep['snapshots'] );
	}

	/**
	 * While another request owns the deletion, a second Delete is refused
	 * before any purge, the preview refuses too, and the list says Deleting.
	 *
	 * @return void
	 */
	public function test_second_delete_is_refused_while_the_first_runs() {
		list( $site_id, $task ) = $this->task_fixture();
		$ids                    = $this->record_snapshots( (int) $task->id, $site_id, 3 );
		update_option(
			MainWP_Manage_Backups_Handler::TASK_DELETION_OPTION . $task->id,
			array(
				'status'  => 'running',
				'started' => time() - 600,
			),
			false
		);
		$this->hold_lock_elsewhere( (int) $task->id );

		$this->assertSame( 'running', MainWP_Manage_Backups_Handler::task_deletion_status( (int) $task->id )['status'] );
		$this->assertStringContainsString( 'Deleting', $this->details_cell( (int) $task->id ) );

		$response = MainWP_Manage_Backups_Handler::remove_backup_result( $task->id );
		$this->assertSame( 'This backup task is already being deleted. Check back later to see whether it finished.', $response['error'] ?? null );
		$this->assertTrue( $response['deleting'] );
		$this->assertNotNull( MainWP_DB_Backup::instance()->get_backup_task_by_id( $task->id ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'complete', MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $id )->status, 'The refused request must not purge.' );
		}

		$operation = MainWP_Backup_Operations::delete_task( (int) $task->id, true, 'ui' );
		$this->assertWPError( $operation );
		$this->assertSame( MainWP_Backup_Error_Codes::ERR_ALREADY_RUNNING, $operation->get_error_code(), 'Abilities and CLI get a conflict, not an upstream failure.' );

		$preview = $this->post_preview( (int) $task->id, 1 );
		$this->assertSame( 'This backup task is already being deleted. Check back later to see whether it finished.', $preview['error'] ?? null );
	}

	/**
	 * A deletion whose request ended before finishing reads as stopped, and
	 * deleting again finishes the job and clears the state.
	 *
	 * @return void
	 */
	public function test_stopped_deletion_can_be_finished() {
		list( $site_id, $task ) = $this->task_fixture();
		$ids                    = $this->record_snapshots( (int) $task->id, $site_id, 2 );
		update_option(
			MainWP_Manage_Backups_Handler::TASK_DELETION_OPTION . $task->id,
			array(
				'status'  => 'running',
				'started' => time() - 600,
			),
			false
		);

		$this->assertSame( 'stopped', MainWP_Manage_Backups_Handler::task_deletion_status( (int) $task->id )['status'], 'No request holds the lock.' );
		$this->assertStringContainsString( 'Deletion stopped', $this->details_cell( (int) $task->id ) );

		$response = MainWP_Manage_Backups_Handler::remove_backup_result( $task->id );
		$this->assertSame( 'SUCCESS', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertNull( MainWP_DB_Backup::instance()->get_backup_task_by_id( $task->id ) );
		$this->assertSame( 'pruned', MainWP_Backup_Snapshots::instance()->get_snapshot_by_id( $ids[0] )->status );
		$this->assertNull( MainWP_Manage_Backups_Handler::task_deletion_status( (int) $task->id ) );
	}

	/**
	 * A failed purge keeps the task and records why, so a reload shows it.
	 *
	 * @return void
	 */
	public function test_failed_deletion_is_reported_after_reload() {
		global $wpdb;
		list( $site_id, $task ) = $this->task_fixture();
		$outside                = sys_get_temp_dir() . '/mainwp-delete-outcome-' . uniqid() . '.tar';
		file_put_contents( $outside, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ),
			array(
				'task_id'  => (int) $task->id,
				'site_id'  => $site_id,
				'type'     => 'full',
				'created'  => time(),
				'archives' => wp_json_encode( array( array( 'file' => 'outside.tar', 'size' => 1, 'role' => 'full', 'path' => $outside ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- compact fixture.
				'status'   => 'complete',
			)
		);
		try {
			$response = MainWP_Manage_Backups_Handler::remove_backup_result( $task->id );
			$this->assertArrayHasKey( 'error', $response );
			$state = MainWP_Manage_Backups_Handler::task_deletion_status( (int) $task->id );
			$this->assertSame( 'failed', $state['status'] );
			$this->assertSame( $response['error'], $state['message'] );
			$cell = $this->details_cell( (int) $task->id );
			$this->assertStringContainsString( 'Deletion failed', $cell );
			$this->assertStringContainsString( 'Some of this task&#039;s backups could not be removed', $cell, 'The stored message is escaped once.' );
			$this->assertFileExists( $outside );
		} finally {
			unlink( $outside ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test cleanup.
		}
	}

	/**
	 * A refused caller never records deletion state.
	 *
	 * @return void
	 */
	public function test_restricted_user_leaves_no_deletion_state() {
		$this->skip_when_capabilities_bypassed();
		list( $site_id, $task ) = $this->task_fixture();
		$deny                   = static function ( $allowed, $cap_type, $cap ) use ( $site_id ) {
			return 'site' === $cap_type && (int) $cap === (int) $site_id ? false : $allowed;
		};
		add_filter( 'mainwp_currentusercan', $deny, 10, 3 );
		try {
			$response = MainWP_Manage_Backups_Handler::remove_backup_result( $task->id );
		} finally {
			remove_filter( 'mainwp_currentusercan', $deny, 10 );
		}
		$this->assertArrayHasKey( 'error', $response );
		$this->assertFalse( get_option( MainWP_Manage_Backups_Handler::TASK_DELETION_OPTION . $task->id ) );
		$this->assertStringNotContainsString( 'Delet', wp_strip_all_tags( $this->details_cell( (int) $task->id ) ) );
	}

	/**
	 * A normal delete leaves no deletion state behind.
	 *
	 * @return void
	 */
	public function test_successful_delete_clears_state() {
		list( $site_id, $task ) = $this->task_fixture();
		$this->record_snapshots( (int) $task->id, $site_id, 1 );
		$this->assertSame( 'SUCCESS', MainWP_Manage_Backups_Handler::remove_backup_result( $task->id )['result'] ?? null );
		$this->assertFalse( get_option( MainWP_Manage_Backups_Handler::TASK_DELETION_OPTION . $task->id ) );
	}
}
