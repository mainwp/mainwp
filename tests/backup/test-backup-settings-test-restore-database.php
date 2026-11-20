<?php
/**
 * Test Restore database setting: save and render.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Backup_Settings;
use MainWP\Dashboard\MainWP_Backup_Settings_View;
use MainWP\Dashboard\MainWP_Backup_TestRestore_Scheduler;

/**
 * Class MainWP_Backup_Settings_Test_Restore_Database_Test
 */
class MainWP_Backup_Settings_Test_Restore_Database_Test extends MainWP_Abilities_Test_Case {

	/** Backup settings are saved by an administrator. */
	public function setUp(): void {
		parent::setUp();
		$this->set_current_user_as_admin();
	}

	/** Clear the request and the option. */
	public function tearDown(): void {
		$_POST = array();
		delete_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION );
		parent::tearDown();
	}

	/**
	 * Saving stores a valid name, clears it when empty, and asks the probe to run again.
	 *
	 * @dataProvider accepted_values
	 * @param string $posted Submitted value.
	 * @param string $stored Expected stored value.
	 */
	public function test_save_accepts_name_or_empty( string $posted, string $stored ): void {
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, 'acct_previous' );
		update_option(
			MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION,
			array(
				'capable'    => false,
				'reason'     => 'x',
				'checked_at' => time(),
			)
		);
		$this->post( array( 'mainwp_options_testRestoreDatabase' => $posted ) );

		$this->assertTrue( MainWP_Backup_Settings::handle_settings_post() );
		$this->assertSame( array(), MainWP_Backup_Settings::get_count_errors() );
		$this->assertSame( $stored, MainWP_Backup_Settings::get_test_restore_database() );
		$this->assertFalse( get_option( MainWP_Backup_TestRestore_Scheduler::CAPABILITY_OPTION ), 'A changed database must be probed again.' );
	}

	/**
	 * Accepted submissions.
	 *
	 * @return array
	 */
	public static function accepted_values(): array {
		return array(
			'name'        => array( 'acct_testrestore', 'acct_testrestore' ),
			'padded name' => array( '  acct_testrestore ', 'acct_testrestore' ),
			'empty'       => array( '', '' ),
		);
	}

	/**
	 * A refused name saves nothing from the form and reports why on the field.
	 *
	 * @dataProvider refused_values
	 * @param callable $posted  Returns the submitted value.
	 * @param string   $message Expected error text.
	 */
	public function test_save_refuses_bad_name( callable $posted, string $message ): void {
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, 'acct_previous' );
		update_option( 'mainwp_on_demand_retention_count', 5 );
		$this->post(
			array(
				'mainwp_options_testRestoreDatabase'    => $posted(),
				'mainwp_options_onDemandRetentionCount' => '9',
			)
		);

		$this->assertFalse( MainWP_Backup_Settings::handle_settings_post() );
		$errors = MainWP_Backup_Settings::get_count_errors();
		$this->assertStringContainsString( $message, $errors['mainwp_options_testRestoreDatabase'] ?? '' );
		$this->assertSame( 'acct_previous', MainWP_Backup_Settings::get_test_restore_database() );
		$this->assertSame( 5, MainWP_Backup_Settings::get_on_demand_retention_count(), 'A refused form writes no other setting.' );
	}

	/**
	 * Refused submissions.
	 *
	 * @return array
	 */
	public static function refused_values(): array {
		return array(
			'hyphen'          => array( static fn() => 'acct-tr', 'letters, numbers and underscores' ),
			'markup'          => array( static fn() => 'acct<b>_tr', 'letters, numbers and underscores' ),
			'dashboard db'    => array( static fn() => DB_NAME, 'Dashboard database' ),
			'dashboard upper' => array( static fn() => strtoupper( DB_NAME ), 'Dashboard database' ),
		);
	}

	/** A form without the field leaves the stored name alone. */
	public function test_save_without_field_keeps_name(): void {
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, 'acct_previous' );
		$this->post( array() );
		$this->assertTrue( MainWP_Backup_Settings::handle_settings_post() );
		$this->assertSame( 'acct_previous', MainWP_Backup_Settings::get_test_restore_database() );
	}

	/** The field renders the stored name with its label, help and default indicator. */
	public function test_field_render(): void {
		update_option( 'mainwp_enableNativeBackups', 1 );
		update_option( MainWP_Backup_Settings::TEST_RESTORE_DATABASE_OPTION, 'acct_testrestore' );
		$xpath = $this->render();

		$input = $xpath->query( '//input[@name="mainwp_options_testRestoreDatabase"]' );
		$this->assertSame( 1, $input->length );
		foreach ( array(
			'id'               => 'mainwp-backup-test-restore-database',
			'type'             => 'text',
			'value'            => 'acct_testrestore',
			'maxlength'        => '64',
			'aria-describedby' => 'mainwp-backup-test-restore-database-help',
		) as $attribute => $expected ) {
			$this->assertSame( $expected, $input->item( 0 )->getAttribute( $attribute ), $attribute );
		}
		$this->assertStringContainsString( 'Test Restore database', $xpath->evaluate( 'string(//label[@for="mainwp-backup-test-restore-database"])' ) );
		$help = $xpath->evaluate( 'string(//*[@id="mainwp-backup-test-restore-database-help"])' );
		foreach ( array( 'Leave this empty', 'cPanel', 'All Privileges', 'DB_USER' ) as $text ) {
			$this->assertStringContainsString( $text, $help );
		}
		$indicator = $xpath->query( '//input[@id="mainwp-backup-test-restore-database"]/ancestor::div[@default-indi-value][1]/@default-indi-value' );
		$this->assertSame( 1, $indicator->length, 'The field wrapper carries a default-indi-value attribute.' );
		$this->assertSame( '', $indicator->item( 0 )->nodeValue );
	}

	/** A refused save re-renders the submitted value with the error tied to the field. */
	public function test_field_render_after_refusal(): void {
		update_option( 'mainwp_enableNativeBackups', 1 );
		$this->post( array( 'mainwp_options_testRestoreDatabase' => 'acct-tr' ) );
		$this->assertFalse( MainWP_Backup_Settings::handle_settings_post() );
		$xpath = $this->render();

		$input = $xpath->query( '//input[@id="mainwp-backup-test-restore-database"]' )->item( 0 );
		$this->assertSame( 'acct-tr', $input->getAttribute( 'value' ) );
		$this->assertSame( 'true', $input->getAttribute( 'aria-invalid' ) );
		$this->assertStringContainsString( 'mainwp-backup-test-restore-database-error', $input->getAttribute( 'aria-describedby' ) );
		$this->assertStringContainsString( 'letters, numbers and underscores', $xpath->evaluate( 'string(//*[@id="mainwp-backup-test-restore-database-error"])' ) );
	}

	/**
	 * Fill $_POST with a Backup Settings submission.
	 *
	 * @param array $fields Extra fields.
	 *
	 * @return void
	 */
	private function post( array $fields ): void {
		$_POST = array_merge(
			array(
				'submit'                             => '1',
				'wp_nonce'                           => wp_create_nonce( 'BackupSettings' ),
				'mainwp_options_enableNativeBackups' => '1',
			),
			$fields
		);
	}

	/**
	 * Render the Backup Settings form.
	 *
	 * @return \DOMXPath
	 */
	private function render(): \DOMXPath {
		ob_start();
		try {
			MainWP_Backup_Settings_View::render_settings();
		} finally {
			$output = ob_get_clean();
		}
		$dom = new \DOMDocument();
		@$dom->loadHTML( $output, LIBXML_NONET ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- partial page markup.
		return new \DOMXPath( $dom );
	}
}
