<?php
namespace MainWP\Dashboard\Tests;

use MainWP\Dashboard\MainWP_Updates_Overview;

class Test_Translation_Count_Reproduction extends MainWP_Abilities_Test_Case {
    private $site_id;
    private $auth;
    private $auth_user;
    private $previous_user;
    private $priority;
    private $previous_server;
    private $registry;
    private $property;
    private $abilities;
    private $translation = array( 'slug' => 'akismet', 'name' => 'Akismet', 'language' => 'fr_FR', 'version' => '1.0', 'new_version' => '2.0' );

    public function setUp(): void {
        parent::setUp();
        $user_id = $this->set_current_user_as_admin();
        $this->auth = \MainWP_REST_Authentication::get_instance();
        $this->auth_user = new \ReflectionProperty( $this->auth, 'user' );
        $this->auth_user->setAccessible( true );
        $this->previous_user = $this->auth_user->getValue( $this->auth );
        $this->priority = has_filter( 'rest_pre_dispatch', array( $this->auth, 'check_user_permissions' ) );
        if ( false !== $this->priority ) {
            remove_filter( 'rest_pre_dispatch', array( $this->auth, 'check_user_permissions' ), $this->priority );
        }
        $this->auth_user->setValue( $this->auth, (object) array( 'user_id' => $user_id, 'permissions' => 'read_write' ) );
        $this->previous_server = $GLOBALS['wp_rest_server'];
        $GLOBALS['wp_rest_server'] = new \WP_REST_Server();
        do_action( 'rest_api_init' );
        ( new \MainWP_Rest_Updates_Controller() )->register_routes();
        $this->site_id = $this->create_test_site( array( 'url' => 'https://translations.example/', 'name' => 'Translations' ) );
        $this->set_site_translation_upgrades( $this->site_id, array( $this->translation ) );
        $this->registry = \WP_Abilities_Registry::get_instance();
        $this->property = new \ReflectionProperty( $this->registry, 'registered_abilities' );
        $this->property->setAccessible( true );
        $this->abilities = $this->property->getValue( $this->registry );
        $this->assertArrayHasKey( 'mainwp/list-updates-v1', $this->abilities );
    }

    public function tearDown(): void {
        $this->property->setValue( $this->registry, $this->abilities );
        $this->auth_user->setValue( $this->auth, $this->previous_user );
        if ( false !== $this->priority ) {
            add_filter( 'rest_pre_dispatch', array( $this->auth, 'check_user_permissions' ), $this->priority, 3 );
        }
        $GLOBALS['wp_rest_server'] = $this->previous_server;
        parent::tearDown();
    }

    public static function response_cases(): array {
        $cases = array();
        foreach ( array( 'connected', 'sync_error', 'ignored' ) as $fixture ) {
            foreach ( array( 'ability', 'legacy' ) as $path ) {
                foreach ( array( 'absent', 'false', 'true' ) as $parameter ) {
                    $cases[ "$fixture-$path-$parameter" ] = array( $fixture, $path, $parameter );
                }
            }
        }
        return $cases;
    }

    private function fixture( string $fixture ): int {
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'mainwp_wp_sync', array( 'sync_errors' => 'sync_error' === $fixture ? 'Stored sync failure' : '' ), array( 'wpid' => $this->site_id ) );
        $this->set_site_option( $this->site_id, 'ignored_trans_updates', 'ignored' === $fixture ? '1' : '0' );
        $overview = MainWP_Updates_Overview::prepare_update_data( 'trans', 0 );
        $expected = 'connected' === $fixture ? 1 : 0;
        $this->assertSame( $expected, $overview['total_translation_upgrades'] );
        return $expected;
    }

    private function select_path( string $path ): void {
        if ( 'legacy' === $path ) {
            $selected = $this->abilities;
            unset( $selected['mainwp/list-updates-v1'] );
            $this->property->setValue( $this->registry, $selected );
            $this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
        }
    }

    private function request( array $params ): \WP_REST_Response {
        $request = new \WP_REST_Request( 'GET', '/mainwp/v2/updates' );
        $request->set_query_params( $params );
        return rest_get_server()->dispatch( $request );
    }

    private function expected_body( string $fixture, string $path, bool $connected ): array {
        if ( $connected && 'sync_error' === $fixture ) {
            return array( 'success' => 1, 'data' => array() );
        }
        if ( 'legacy' === $path ) {
            return array( 'success' => 1, 'data' => array( $this->site_id => array( 'wp' => array(), 'plugins' => null, 'themes' => null, 'translations' => 'ignored' === $fixture ? array() : array( $this->translation ) ) ) );
        }
        return array(
            'success' => 1,
            'data' => 'ignored' === $fixture ? array() : array(
                array( 'site_id' => $this->site_id, 'site_url' => 'https://translations.example/', 'site_name' => 'Translations', 'type' => 'translation', 'slug' => 'akismet', 'name' => 'Akismet', 'current_version' => '1.0', 'new_version' => '2.0' ),
            ),
        );
    }

    /** @dataProvider response_cases */
    public function test_counts_and_complete_responses( string $fixture, string $path, string $parameter ): void {
        $overview = $this->fixture( $fixture );
        $this->select_path( $path );
        $params = 'absent' === $parameter ? array() : array( 'connected' => 'true' === $parameter );
        $response = $this->request( $params );
        $this->assertSame( 200, $response->get_status() );
        $body = $response->get_data();
        $this->assertSame( wp_json_encode( $this->expected_body( $fixture, $path, 'true' === $parameter ) ), wp_json_encode( $body ) );
        $count = 'ability' === $path ? count( $body['data'] ) : count( $body['data'][$this->site_id]['translations'] ?? array() );
        $this->assertSame( 'true' === $parameter ? $overview : ( 'ignored' === $fixture ? 0 : 1 ), $count );
    }

    public static function validation_paths(): array {
        return array( 'ability' => array( 'ability' ), 'legacy' => array( 'legacy' ) );
    }

    /** @dataProvider validation_paths */
    public function test_rest_boolean_validation( string $path ): void {
        $this->fixture( 'sync_error' );
        $this->select_path( $path );
        foreach ( array( true, 1, 'true', '1' ) as $value ) {
            $response = $this->request( array( 'connected' => $value ) );
            $this->assertSame( 200, $response->get_status() );
            $this->assertSame( array( 'success' => 1, 'data' => array() ), $response->get_data() );
        }
        foreach ( array( false, 0, 'false', '0' ) as $value ) {
            $response = $this->request( array( 'connected' => $value ) );
            $this->assertSame( 200, $response->get_status() );
            $this->assertSame( $this->expected_body( 'sync_error', $path, false ), $response->get_data() );
        }
        foreach ( array( 'yes', 'unknown', 2, array( 'true' ) ) as $value ) {
            $response = $this->request( array( 'connected' => $value ) );
            $this->assertSame( 400, $response->get_status() );
            $this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
        }
    }

    public function test_registered_ability_filters_all_and_selected_sites(): void {
        $ability = wp_get_ability( 'mainwp/list-updates-v1' );
        foreach ( array( 'connected', 'sync_error', 'ignored' ) as $fixture ) {
            $overview = $this->fixture( $fixture );
            foreach ( array( array(), array( $this->site_id ) ) as $ids ) {
                $input = array( 'site_ids_or_domains' => $ids );
                $default = $ability->execute( $input );
                $this->assertNotWPError( $default );
                $this->assertSame( 'ignored' === $fixture ? 0 : 1, $default['summary']['translations'] );
                $this->assertSame( wp_json_encode( $default ), wp_json_encode( $ability->execute( $input + array( 'connected' => false ) ) ) );
                $connected = $ability->execute( $input + array( 'connected' => true ) );
                $this->assertNotWPError( $connected );
                $this->assertSame( $overview, $connected['summary']['translations'] );
            }
        }
        $this->assertWPError( $ability->execute( array( 'connected' => 'unknown' ) ) );
    }

    public static function loader_branches(): array {
        return array( 'all sites' => array( false ), 'selected sites' => array( true ) );
    }

    public static function pagination_cases(): array {
        return array( '51 default' => array( 51, false ), '51 connected' => array( 51, true ), '205 default' => array( 205, false ), '205 connected' => array( 205, true ), '1005 default' => array( 1005, false ), '1005 connected' => array( 1005, true ) );
    }

    /** @dataProvider pagination_cases */
    public function test_rest_returns_every_ability_page( int $count, bool $connected ): void {
        $translations = array();
        $expected = array();
        for ( $i = 0; $i < $count; ++$i ) {
            $translation = array( 'slug' => 'translation-' . $i, 'name' => 'Translation ' . $i, 'version' => '1.0', 'new_version' => '2.0' );
            $translations[] = $translation;
            $expected[] = array( 'site_id' => $this->site_id, 'site_url' => 'https://translations.example/', 'site_name' => 'Translations', 'type' => 'translation', 'slug' => $translation['slug'], 'name' => $translation['name'], 'current_version' => '1.0', 'new_version' => '2.0' );
        }
        $this->set_site_translation_upgrades( $this->site_id, $translations );
        $disconnected = $this->create_test_site( array( 'url' => 'https://zz-disconnected.example/', 'name' => 'Disconnected', 'sync_errors' => 'Stored sync failure' ) );
        $this->set_site_translation_upgrades( $disconnected, array_fill( 0, 5, $this->translation ) );
        if ( ! $connected ) {
            for ( $i = 0; $i < 5; ++$i ) {
                $expected[] = array( 'site_id' => $disconnected, 'site_url' => 'https://zz-disconnected.example/', 'site_name' => 'Disconnected', 'type' => 'translation', 'slug' => 'akismet', 'name' => 'Akismet', 'current_version' => '1.0', 'new_version' => '2.0' );
            }
        }
        $default = wp_get_ability( 'mainwp/list-updates-v1' )->execute( array( 'types' => array( 'translations' ) ) );
        $this->assertNotWPError( $default );
        $this->assertSame( 50, $default['per_page'] );
        $this->assertCount( 50, $default['updates'] );
        $this->assertSame( $count + 5, $default['total'] );
        $params = array( 'type' => 'translations' );
        if ( $connected ) {
            $params['connected'] = true;
        }
        $response = $this->request( $params );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( array( 'success' => 1, 'data' => $expected ), $response->get_data() );
    }

    public function test_ability_accepts_one_thousand_updates_per_page(): void {
        $ability = wp_get_ability( 'mainwp/list-updates-v1' );
        $this->set_site_translation_upgrades( $this->site_id, array_fill( 0, 1005, $this->translation ) );
        $result = $ability->execute( array( 'per_page' => 1000 ) );
        $this->assertNotWPError( $result );
        $this->assertSame( 1000, $result['per_page'] );
        $this->assertCount( 1000, $result['updates'] );
        $this->assertSame( 1005, $result['total'] );
        $this->assertWPError( $ability->execute( array( 'per_page' => 1001 ) ) );
    }

    public function test_rest_excludes_sites_and_preserves_a_flat_list(): void {
        $this->set_site_translation_upgrades( $this->site_id, array_fill( 0, 5, $this->translation ) );
        $other = $this->create_test_site( array( 'url' => 'https://other.example/' ) );
        $last = $this->create_test_site( array( 'url' => 'https://zz-last.example/' ) );
        $this->set_site_translation_upgrades( $other, array_fill( 0, 3, $this->translation ) );
        $this->set_site_translation_upgrades( $last, array_fill( 0, 4, $this->translation ) );
        $response = $this->request( array( 'exclude' => array( $this->site_id ) ) );
        $this->assertSame( 200, $response->get_status() );
        $data = $response->get_data()['data'];
        $this->assertCount( 7, $data );
        $this->assertSame( range( 0, 6 ), array_keys( $data ) );
        $counts = array_count_values( array_column( $data, 'site_id' ) );
        $this->assertArrayNotHasKey( $this->site_id, $counts );
        $this->assertSame( 3, $counts[ $other ] );
        $this->assertSame( 4, $counts[ $last ] );
        $this->assertIsArray( json_decode( wp_json_encode( $response->get_data() ) )->data );
    }

    public function test_empty_connected_result_names_the_filter(): void {
        $this->fixture( 'sync_error' );
        $ability = wp_get_ability( 'mainwp/list-updates-v1' );
        $result = $ability->execute( array( 'connected' => true ) );
        $this->assertNotWPError( $result );
        $this->assertSame( 0, $result['total'] );
        $this->assertArrayHasKey( 'note', $result );
        $this->assertStringContainsString( '(connected)', $result['note'] );
        foreach ( array( array(), array( 'connected' => false ) ) as $input ) {
            $result = $ability->execute( $input );
            $this->assertNotWPError( $result );
            $this->assertSame( 1, $result['total'] );
            $this->assertArrayNotHasKey( 'note', $result );
        }
    }

    public static function pagination_end_cases(): array {
        return array( 'missing total' => array( 'missing', 1 ), 'empty second page' => array( 'empty', 2 ), 'second page error' => array( 'error', 2 ) );
    }

    /** @dataProvider pagination_end_cases */
    public function test_rest_pagination_terminates_or_returns_the_page_error( string $case, int $expected_calls ): void {
        if ( version_compare( $GLOBALS['wp_version'], '7.1', '<' ) ) {
            $this->markTestSkipped( 'Pagination-end responses require the wp_pre_execute_ability hook added in WordPress 7.1.' );
        }
        $calls = array();
        $row = array( 'site_id' => $this->site_id, 'type' => 'translation', 'slug' => 'akismet' );
        $page_result = static function ( $pre, $name, $input ) use ( &$calls, $case, $expected_calls, $row ) {
            if ( 'mainwp/list-updates-v1' !== $name ) {
                return $pre;
            }
            $calls[] = $input;
            if ( count( $calls ) > $expected_calls ) {
                throw new \RuntimeException( 'REST pagination did not terminate.' );
            }
            if ( 2 === $input['page'] ) {
                return 'error' === $case ? new \WP_Error( 'pagination_failed', 'Page failed.', array( 'status' => 503 ) ) : array( 'updates' => array(), 'total' => 401 );
            }
            return 'missing' === $case ? array( 'updates' => array( $row ) ) : array( 'updates' => array( $row ), 'total' => 401 );
        };
        add_filter( 'wp_pre_execute_ability', $page_result, 10, 3 );
        try {
            $response = $this->request( array() );
        } finally {
            remove_filter( 'wp_pre_execute_ability', $page_result, 10 );
        }
        $this->assertCount( $expected_calls, $calls );
        foreach ( $calls as $index => $input ) {
            $this->assertSame( $index + 1, $input['page'] );
            $this->assertSame( 1000, $input['per_page'] );
        }
        $this->assertSame( 'error' === $case ? 503 : 200, $response->get_status() );
        if ( 'error' === $case ) {
            $this->assertSame( 'pagination_failed', $response->get_data()['code'] );
        } else {
            $this->assertSame( array( 'success' => 1, 'data' => array( $row ) ), $response->get_data() );
        }
    }

    /** @dataProvider loader_branches */
    public function test_direct_filter_preserves_scope_without_another_site_query( bool $selected ): void {
        global $wpdb;
        $this->fixture( 'sync_error' );
        $outside = $this->create_test_site();
        $this->set_site_translation_upgrades( $outside, array( $this->translation ) );
        $site_id = $this->site_id;
        $scope = static function () use ( $site_id ) {
            return array( $site_id );
        };
        $queries = array();
        $capture = static function ( $sql ) use ( &$queries, $wpdb ) {
            if ( false !== strpos( $sql, $wpdb->prefix . 'mainwp_wp wp' ) && false !== strpos( $sql, $wpdb->prefix . 'mainwp_wp_sync' ) ) {
                $queries[] = $sql;
            }
            return $sql;
        };
        add_filter( 'mainwp_currentuserallowedaccesssites', $scope );
        add_filter( 'query', $capture );
        $site_queries = array();
        try {
            foreach ( array( 'absent' => array(), 'false' => array( 'connected' => false ), 'string false' => array( 'connected' => 'false' ), 'true' => array( 'connected' => true ) ) as $case => $input ) {
                if ( $selected ) {
                    $input['site_ids_or_domains'] = array( $this->site_id, $outside );
                }
                $queries = array();
                $result = \MainWP\Dashboard\MainWP_Abilities_Updates::execute_list_updates( $input );
                $site_queries[ $case ] = $queries;
                $this->assertNotWPError( $result );
                $this->assertSame( 'true' === $case ? 0 : 1, $result['summary']['translations'], $case );
                $this->assertSame( 'true' === $case ? array() : array( $this->site_id ), array_column( $result['updates'], 'site_id' ), $case );
            }
        } finally {
            remove_filter( 'query', $capture );
            remove_filter( 'mainwp_currentuserallowedaccesssites', $scope );
        }
        if ( $selected ) {
            $this->assertNotEmpty( $site_queries['absent'], 'The capture must observe the real site loader.' );
        }
        foreach ( array( 'false', 'string false', 'true' ) as $case ) {
            $this->assertSame( $site_queries['absent'], $site_queries[ $case ], 'Filtering must reuse the loaded sites: ' . $case );
        }
    }
}
