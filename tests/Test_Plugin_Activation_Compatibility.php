<?php
/**
 * Unavailable plugin activation controls keep their reasons accessible.
 *
 * @package MainWP\Dashboard\Tests
 */

namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Plugins;

class Test_Plugin_Activation_Compatibility extends \WP_UnitTestCase {

    public static function incompatibilities(): array {
        return array(
            'PHP only'  => array( false, true, 'PHP' ),
            'WP only'   => array( true, false, 'WordPress' ),
            'PHP and WP' => array( false, false, 'WordPress and PHP' ),
        );
    }

    /** @dataProvider incompatibilities */
    public function test_disabled_control_describes_its_matching_reason( bool $php, bool $wp, string $reason ): void {
        $html = MainWP_Plugins::render_incompatible_active( $php, $wp, false );
        $tags = new \WP_HTML_Tag_Processor( $html );
        $this->assertTrue( $tags->next_tag( 'button' ) );
        $this->assertSame( 'button', $tags->get_attribute( 'type' ) );
        $this->assertSame( 'true', $tags->get_attribute( 'aria-disabled' ) );
        $this->assertNull( $tags->get_attribute( 'disabled' ) );
        $this->assertNull( $tags->get_attribute( 'onclick' ) );
        $this->assertTrue( $tags->has_class( 'mainwp-incompatible-activation' ) );
        $this->assertFalse( $tags->has_class( 'mainwp-manage-plugin-activate' ) );
        $description_id = $tags->get_attribute( 'aria-describedby' );
        $this->assertNotEmpty( $description_id );
        $this->assertTrue( $tags->next_tag( 'span' ) );
        $this->assertSame( $description_id, $tags->get_attribute( 'id' ) );
        $this->assertSame( 'tooltip', $tags->get_attribute( 'role' ) );
        $this->assertTrue( $tags->has_class( 'mainwp-activation-compatibility-tooltip' ) );
        $this->assertStringContainsString( 'Cannot Activate', $html );
        $this->assertStringContainsString( $reason, $html );
    }

    public function test_compatible_plugin_has_no_unavailable_control(): void {
        $this->assertSame( '', MainWP_Plugins::render_incompatible_active( true, true, false ) );
    }

    public function test_multiple_controls_have_distinct_description_ids(): void {
        $first = new \WP_HTML_Tag_Processor( MainWP_Plugins::render_incompatible_active( false, true, false ) );
        $second = new \WP_HTML_Tag_Processor( MainWP_Plugins::render_incompatible_active( false, true, false ) );
        $first->next_tag( 'button' );
        $second->next_tag( 'button' );
        $this->assertNotSame( $first->get_attribute( 'aria-describedby' ), $second->get_attribute( 'aria-describedby' ) );
    }

    public function test_echo_mode_preserves_the_renderer_contract(): void {
        ob_start();
        $return = MainWP_Plugins::render_incompatible_active( false, true );
        $html   = ob_get_clean();
        $this->assertSame( '', $return );
        $this->assertStringContainsString( 'mainwp-incompatible-activation', $html );
    }
}
