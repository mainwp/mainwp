<?php
/**
 * Regression coverage for custom date formats in the activity table.
 *
 * @package MainWP/Dashboard
 */

use MainWP\Dashboard\Module\Log\Log_Events_List_Table;

class Test_Activity_Date_Tooltip extends WP_UnitTestCase {

	public function test_stored_child_format_is_rendered_as_one_tooltip_value(): void {
		require_once dirname( __DIR__ ) . '/modules/logs/includes/functions.php';
		require_once dirname( __DIR__ ) . '/modules/logs/classes/class-log-record.php';
		require_once dirname( __DIR__ ) . '/modules/logs/classes/class-log-events-list-table.php';

		$table = new Log_Events_List_Table( null );
		$table->sites_opts[7]['site_info']['format_datetime'] = array(
			'date_format'     => 'Y "Q" & m',
			'time_format'     => 'H:i',
			'timezone_string' => 'UTC',
		);
		$record = (object) array(
			'site_id' => 7,
			'created' => 1704067200000000,
		);

		$html = new WP_HTML_Tag_Processor( $table->column_default( $record, 'created' ) );
		$this->assertTrue( $html->next_tag( 'span' ) );
		$this->assertSame( 'Child Site time: 2024 "Q" & 01 00:00', $html->get_attribute( 'data-tooltip' ) );
		$this->assertTrue( $html->next_tag( 'time' ) );
		$this->assertSame( '2024-01-01T00:00:00+0000', $html->get_attribute( 'datetime' ) );
	}
}
