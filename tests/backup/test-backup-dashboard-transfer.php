<?php
/**
 * Dashboard completion requires the saved snapshot, beyond Child or copy completion.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Backup_Read_Model;
use MainWP\Dashboard\MainWP_DB_Backup;

require_once __DIR__ . '/class-mainwp-backup-read-fixtures.php';

/** Class MainWP_Backup_Dashboard_Transfer_Test. */
class MainWP_Backup_Dashboard_Transfer_Test extends MainWP_Abilities_Test_Case {
	use Backup_Read_Fixtures;

	/**
	 * A completed Child and a validated download cannot close the on-demand run.
	 *
	 * @return void
	 */
	public function test_snapshot_is_the_completion_boundary() {
		$this->seed_read_fixtures();
		try {
			MainWP_DB_Backup::instance()->update_backup_task_with_values(
				987672,
				array(
					'completed'     => 0,
					'backup_errors' => '',
				)
			);
			MainWP_DB_Backup::instance()->update_backup_task_progress(
				987672,
				$this->site_id,
				array(
					'child_phase'            => 'completed',
					'bytes_downloaded'       => 100,
					'bytes_expected'         => 100,
					'downloadedFULLComplete' => 1,
				)
			);
			$response = MainWP_Backup_Read_Model::get_site_backup_progress( $this->site_id, 1700000000 );
			$this->assertSame( 'running', $response['status'] );
			$this->assertSame( 'Copying backup to Dashboard', $response['label'] );
			$this->assertNull( $response['percent'] );
			$ability = wp_get_ability( 'mainwp/get-site-backup-progress-v1' );
			$this->assertNotNull( $ability );
			$value = $ability->execute(
				array(
					'site_id_or_domain' => $this->site_id,
					'since'             => 1700000000,
				)
			);
			$this->assertIsArray( $value, is_wp_error( $value ) ? $value->get_error_message() : '' );
			$this->assertTrue( rest_validate_value_from_schema( $value, $ability->get_output_schema() ) );
			$this->assertSame( 'running', $value['on_demand']['status'] );
			$this->assertSame( 100, $value['on_demand']['child_bytes_done'] );
			$this->assertSame( 0, $value['on_demand']['dashboard_transfer']['bytes_done'] );
			$this->assertSame( 'uploading', $value['on_demand']['progress_phase'] );
			MainWP_DB_Backup::instance()->update_backup_task_with_values( 987672, array( 'completed' => 1700000001 ) );
			$this->assertSame( 'failed', MainWP_Backup_Read_Model::get_site_backup_progress( $this->site_id, 1700000000 )['status'] );
			$this->insert_read_fixture(
				'wp_backup_snapshot',
				array(
					'site_id'  => $this->site_id,
					'task_id'  => 987672,
					'created'  => 1700000001,
					'type'     => 'full',
					'archives' => '[]',
					'status'   => 'complete',
				)
			);
			$this->assertSame( 'completed', MainWP_Backup_Read_Model::get_site_backup_progress( $this->site_id, 1700000000 )['status'] );
		} finally {
			$this->clear_read_fixtures();
		}
	}

	/**
	 * Scheduled views use the Dashboard stage until the run snapshot exists.
	 *
	 * @return void
	 */
	public function test_task_run_transfer_and_snapshot_stages() {
		$this->seed_read_fixtures();
		try {
			global $wpdb;
			$wpdb->update( \MainWP\Dashboard\MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ), array( 'status' => 'pruned' ), array( 'task_id' => 987671 ) );
			MainWP_DB_Backup::instance()->update_backup_task_with_values(
				987671,
				array(
					'completed'     => 0,
					'backup_errors' => '',
				)
			);
			MainWP_DB_Backup::instance()->update_backup_task_progress(
				987671,
				$this->site_id,
				array(
					'child_phase' => 'completed',
					'fetchResult' => wp_json_encode(
						array(
							'full' => 'archive.zip',
							'size' => 100,
						)
					),
				)
			);
			$task = MainWP_DB_Backup::instance()->get_backup_task_by_id( 987671 );
			$site = MainWP_Backup_Read_Model::get_task_run( $task, 1700000000 )['sites'][0];
			$this->assertSame( 'running', $site['status'] );
			$this->assertSame( 'uploading', $site['progress_phase'] );
			$this->assertSame( 'completed', $site['phase'] );
			$this->assertSame( 0, $site['percent'] );
			$state = MainWP_Backup_Read_Model::site_backup_state( $this->site_id );
			$this->assertSame( 'uploading', $state['scheduled_runs'][0]['progress_phase'] );
			$ability = wp_get_ability( 'mainwp/get-site-backup-progress-v1' );
			$output  = $ability->execute( array( 'site_id_or_domain' => $this->site_id ) );
			$this->assertTrue( rest_validate_value_from_schema( $output, $ability->get_output_schema() ) );
			$this->assertSame( 'uploading', $output['scheduled_runs'][0]['progress_phase'] );
			$run_ability = wp_get_ability( 'mainwp/get-backup-task-run-v1' );
			$run_output  = $run_ability->execute( array( 'task_id' => 987671 ) );
			$this->assertIsArray( $run_output );
			$this->assertTrue( rest_validate_value_from_schema( $run_output, $run_ability->get_output_schema() ) );
			$this->assertSame( 'uploading', $run_output['sites'][0]['progress_phase'] );
			MainWP_DB_Backup::instance()->update_backup_task_with_values( 987671, array( 'completed' => 1700000001 ) );
			$task = MainWP_DB_Backup::instance()->get_backup_task_by_id( 987671 );
			$this->assertSame( 'failed', MainWP_Backup_Read_Model::get_task_run( $task, 1700000000 )['sites'][0]['progress_phase'] );
			$this->insert_read_fixture(
				'wp_backup_snapshot',
				array(
					'site_id'  => $this->site_id,
					'task_id'  => 987671,
					'created'  => 1700000001,
					'type'     => 'full',
					'archives' => '[]',
					'status'   => 'complete',
				)
			);
			$site = MainWP_Backup_Read_Model::get_task_run( $task, 1700000000 )['sites'][0];
			$this->assertSame( 'completed', $site['progress_phase'] );
			$this->assertSame( 100, $site['percent'] );
			MainWP_DB_Backup::instance()->update_backup_task_with_values( 987671, array( 'completed' => 0 ) );
			$state = MainWP_Backup_Read_Model::site_backup_state( $this->site_id );
			$this->assertSame( 'completed', $state['scheduled_runs'][0]['progress_phase'] );
			$this->assertSame( 100, $state['scheduled_runs'][0]['percent'] );
		} finally {
			$this->clear_read_fixtures();
		}
	}

	/**
	 * A waiting site's old archive is not transfer evidence for its new run.
	 *
	 * @return void
	 */
	public function test_previous_run_rows_do_not_supply_transfer_bytes() {
		$this->seed_read_fixtures();
		try {
			global $wpdb;
			$wpdb->update( \MainWP\Dashboard\MainWP_DB::instance()->get_table_name( 'wp_backup_snapshot' ), array( 'created' => 1699999999 ), array( 'task_id' => 987671 ) );
			foreach ( array( 987671, 987672 ) as $id ) {
				MainWP_DB_Backup::instance()->update_backup_task_with_values( $id, array( 'completed' => 0 ) );
				MainWP_DB_Backup::instance()->update_backup_task_progress(
					$id,
					$this->site_id,
					array(
						'dtsFetched'  => 1699999999,
						'child_phase' => 'completed',
						'fetchResult' => wp_json_encode(
							array(
								'full' => 'old.zip',
								'size' => 100,
							)
						),
					)
				);
			}
			$state = MainWP_Backup_Read_Model::site_backup_state( $this->site_id, 1700000000 );
			$this->assertArrayNotHasKey( 'dashboard_transfer', $state['on_demand'] );
			$this->assertNull( $state['on_demand']['percent'] );
			$this->assertNull( $state['scheduled_runs'][0]['phase'] );
			$this->assertNull( $state['scheduled_runs'][0]['percent'] );
		} finally {
			$this->clear_read_fixtures();
		}
	}
}
