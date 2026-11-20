<?php
/**
 * MainWP Backup Test-Restore Sandbox - the isolation primitive for a
 * Level-5 verified restore.
 *
 * A sandbox is a throwaway target the restore engine can apply staged
 * artifacts into without ever touching the live site: a uniquely named
 * scratch database opened over a dedicated connection (never the live
 * $wpdb), and a temp directory under the Private Root. A SQL dump is
 * decompressed and replayed into the scratch database; file archives are
 * extracted into the temp directory; cheap assertions read back the result;
 * and tear-down drops the database and removes the directory. Tear-down is
 * idempotent and safe to call from a finally block on any outcome.
 *
 * @package MainWP\Dashboard
 */

namespace MainWP\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Class MainWP_Backup_TestRestore_Sandbox
 */
class MainWP_Backup_TestRestore_Sandbox { // phpcs:ignore Generic.Classes.OpeningBraceSameLine.ContentAfterBrace -- NOSONAR.

    /**
     * Validated TAR payload positions, keyed by member name.
     *
     * @var array
     */
    private $tar_payloads = array();

    // Every exception below carries an esc_html__()-wrapped user message plus a
    // debug detail and a stable error code; the latter two are for logging and
    // matching, so the sniff that wants every throw argument escaped does not
    // apply at the throw. probe_capability() is the one place a detail reaches an
    // operator, and the template that renders its reason escapes it there.
    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Error code for an environment that cannot host a sandbox (no
     * CREATE DATABASE privilege, or a missing decompression extension).
     * The driver records this as 'unsupported' rather than a restore fail.
     */
    const ERR_UNSUPPORTED = 'mainwp_sandbox_unsupported';

    /**
     * Bytes of a protection file a deny rule has to appear within. The read takes
     * two bytes more: the first tells a file that ends at the cap from one the
     * cap cut in half, the second is the LF of a CRLF whose CR lands on byte
     * 8193, without which a complete rule ending exactly at the cap is dropped.
     * Those two bytes make the bound nominal rather than exact: a rule whose
     * content ends at 8193 with its newline at 8194 is also read whole and
     * accepted, which is the harmless direction. A deny rule sits near the
     * start of an .htaccess anyone writes; the cap is what keeps a
     * multi-megabyte file from the OOM fatal that leaks a scratch database.
     */
    private const PROTECTION_READ_BYTES = 8192;

    /**
     * Error code for a backup whose bytes will not reconstitute (a dump
     * that fails to decompress or import, an unreadable archive).
     */
    const ERR_APPLY = 'mainwp_sandbox_apply_failed';

    /**
     * Option holding, per Test Restore database, the tables runs created there and have not
     * dropped yet. Saved before each CREATE so it outlives a time limit or a killed process.
     */
    const CREATED_TABLES_OPTION = 'mainwp_testrestore_created_tables';

    /**
     * Scratch database name: mainwp_tr_<token>, or the Test Restore database
     * from the backup settings.
     *
     * @var string
     */
    private $db_name = '';

    /**
     * Whether db_name is a database the user created and named in the settings.
     * The sandbox never creates or drops such a database, only its tables.
     *
     * @var bool
     */
    private $provided_db = false;

    /**
     * Tables this run created in the provided database: ownership key => name as
     * the dump wrote it. Tear-down drops only these: the lock keeps other Test
     * Restore runs out, not other programs using the same database user.
     *
     * @var array<string,string>
     */
    private $owned_tables = array();

    /**
     * Whether the server folds table names to lower case (lower_case_table_names
     * other than 0), so ownership is compared without case.
     *
     * @var bool
     */
    private $fold_table_case = false;

    /**
     * Whether this run holds the Test Restore database lock on its connection.
     *
     * @var bool
     */
    private $holds_lock = false;

    /**
     * Why tear-down left tables in the provided database, or '' when it did not.
     *
     * @var string
     */
    private $cleanup_error = '';

    /**
     * Sandbox temp directory (absolute, trailing slash).
     *
     * @var string|\WP_Error
     */
    private $temp_dir = '';

    /**
     * Dedicated database connection, or null before bring-up / after tear-down.
     *
     * @var \mysqli|null
     */
    private $mysqli = null;

    /**
     * Whether the scratch database has been created (and so must be dropped).
     *
     * @var bool
     */
    private $created_db = false;

    /**
     * Mint the scratch database name and temp dir path. No connection or
     * extraction or database work happens until bring_up().
     */
    public function __construct() {
        $token             = strtolower( preg_replace( '/[^a-z0-9]/i', '', wp_generate_password( 16, false ) ) );
        $token             = '' === $token ? 'x' . substr( (string) md5( uniqid( '', true ) ), 0, 12 ) : substr( $token, 0, 16 );
        $provided          = MainWP_Backup_Settings::get_test_restore_database();
        $this->provided_db = '' !== $provided;
        $this->db_name     = $this->provided_db ? $provided : 'mainwp_tr_' . $token;
        $this->temp_dir    = MainWP_Backup_Private_Root::staging_path( 'test-restore', $token );
    }

    /**
     * Explain the permissions needed by the built-in backup sandbox.
     *
     * @return string Plain text; escape when rendering.
     */
    public static function database_privilege_guidance(): string {
        $user     = defined( 'DB_USER' ) ? (string) DB_USER : '';
        $sql_user = str_replace( array( '\\', "'" ), array( '\\\\', "''" ), $user );
        return sprintf(
            /* translators: %s: Dashboard database username from DB_USER. */
            __( 'The DB_USER account "%s" in the Dashboard wp-config.php needs permission to create and drop its own mainwp_tr_ temporary databases, import backup tables, and read them. Access to the Dashboard database alone is not enough. Ask your hosting provider to grant these permissions. Test Restore stays off until they are available.', 'mainwp' ),
            $user
        ) . "\n\n" . __( 'For built-in backups, your hosting provider can adapt this example to the Dashboard database account and its MySQL account host:', 'mainwp' )
            . "\nGRANT SELECT, INSERT, DELETE, CREATE, DROP, ALTER, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES ON `mainwp\\_tr\\_%`.* TO '" . $sql_user . "'@'account_host';"
            . "\n\n" . __( 'If your host only lets you create databases in its control panel, as cPanel does, create an empty database there, add this user to it with All Privileges, and enter its name in the Test Restore database field in the Built-In Backups settings.', 'mainwp' );
    }

    /**
     * Scratch database name.
     *
     * @return string
     */
    public function db_name(): string {
        return $this->db_name;
    }

    /**
     * Sandbox temp directory (absolute, trailing slash).
     *
     * @return string|\WP_Error
     */
    public function temp_dir(): string|\WP_Error {
        return $this->temp_dir;
    }

    /**
     * Open the dedicated connection, create the scratch database, and create
     * the temp directory.
     *
     * @throws MainWP_Exception When the environment cannot host a sandbox.
     *
     * @return void
     */
    public function bring_up(): void {
        if ( is_wp_error( $this->temp_dir ) ) {
            throw new MainWP_Exception( esc_html( $this->temp_dir->get_error_message() ), null, MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE );
        }
        if ( ! class_exists( '\mysqli' ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the mysqli extension, which is not available.', 'mainwp' ), 'mysqli missing', self::ERR_UNSUPPORTED );
        }

        if ( $this->provided_db ) {
            $invalid = MainWP_Backup_Settings::test_restore_database_error( $this->db_name );
            if ( '' !== $invalid ) {
                throw new MainWP_Exception( esc_html( __( 'The Test Restore database in the Built-In Backups settings cannot be used.', 'mainwp' ) . ' ' . $invalid ), 'test restore database name', self::ERR_UNSUPPORTED );
            }
        }

        $this->mysqli = $this->connect();

        if ( $this->provided_db ) {
            $this->open_provided_database();
        } else {
            try {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.RestrictedClasses.mysql__mysqli_query -- self-generated alnum database name; low-level sandbox connection, not $wpdb.
                $created = @$this->mysqli->query( 'CREATE DATABASE `' . $this->db_name . '` CHARACTER SET utf8mb4' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- privilege probe; failure is handled below.
                $error   = false === $created ? $this->mysqli->error : '';
            } catch ( \mysqli_sql_exception $e ) {
                $created = false;
                $error   = $e->getMessage();
            }
            if ( false === $created ) {
                $this->close_connection();
                throw new MainWP_Exception( esc_html( __( 'The test-restore sandbox could not create a temporary database on the Dashboard server.', 'mainwp' ) . "\n\n" . self::database_privilege_guidance() ), 'create database: ' . $error, self::ERR_UNSUPPORTED );
            }
            $this->created_db = true;
            $this->mysqli->select_db( $this->db_name );
        }
        $this->apply_restore_session();

        $dir = MainWP_Backup_Private_Root::staging_dir( 'test-restore', basename( untrailingslashit( $this->temp_dir ) ) );
        if ( is_wp_error( $dir ) ) {
            $this->tear_down();
            throw new MainWP_Exception( esc_html( $dir->get_error_message() ), null, MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE );
        }
        $this->protect_parent();
    }

    /**
     * Lock, select and check the database named in the settings.
     *
     * Hosts such as cPanel only create databases in their control panel and
     * grant the user rights on that one name, so CREATE DATABASE is not an
     * option there. The lock lives on the dedicated connection and is released
     * when it closes, so a run that dies cannot leave it held. The probe writes
     * and reads a row because cPanel lets a user be granted CREATE and DROP
     * without INSERT or SELECT.
     *
     * @throws MainWP_Exception When the database is busy, unreachable, not empty
     *                          or does not allow table changes.
     *
     * @return void
     */
    private function open_provided_database(): void {
        $user = defined( 'DB_USER' ) ? (string) DB_USER : '';
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.RestrictedClasses.mysql__mysqli_query -- md5 hex lock name; low-level sandbox connection, not $wpdb.
            $locked = $this->mysqli->query( "SELECT GET_LOCK('mainwp_tr_" . md5( strtolower( $this->db_name ) ) . "', 0)" );
            $row    = $locked instanceof \mysqli_result ? $locked->fetch_row() : null;
            $error  = $this->mysqli->error;
        } catch ( \mysqli_sql_exception $e ) {
            $row   = null;
            $error = $e->getMessage();
        }
        if ( isset( $row[0] ) && '0' === (string) $row[0] ) {
            $this->close_connection();
            throw new MainWP_Exception( esc_html__( 'Another Test Restore is using the Test Restore database. This one will try again later.', 'mainwp' ), 'test restore database lock busy', MainWP_Backup_TestRestore_Driver::ERR_DEFERRED );
        }
        if ( ! isset( $row[0] ) || '1' !== (string) $row[0] ) {
            $this->close_connection();
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not lock the Test Restore database.', 'mainwp' ), 'test restore database lock: ' . $error, self::ERR_UNSUPPORTED );
        }
        $this->holds_lock = true;

        /* translators: 1: Dashboard database username from DB_USER, 2: Test Restore database name. */
        $no_access = sprintf( __( 'The database user "%1$s" cannot open the Test Restore database "%2$s". In cPanel, go to Manage My Databases, check that the database exists, and add this user to it with All Privileges. Then save the Built-In Backups settings so Test Restore checks the database again.', 'mainwp' ), $user, $this->db_name );
        try {
            $selected = $this->mysqli->select_db( $this->db_name );
            $error    = $this->mysqli->error;
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            $tables = $selected ? $this->mysqli->query( 'SHOW TABLES' ) : false;
            $error  = $selected ? $this->mysqli->error : $error;
        } catch ( \mysqli_sql_exception $e ) {
            $tables = false;
            $error  = $e->getMessage();
        }
        if ( ! ( $tables instanceof \mysqli_result ) ) {
            $this->tear_down();
            throw new MainWP_Exception( esc_html( $no_access ), 'select database: ' . $error, self::ERR_UNSUPPORTED );
        }
        $count = (int) $tables->num_rows;
        $tables->free();
        // A run stopped by a time limit or a killed process leaves its recorded tables; clear those first.
        try {
            $left = $this->drop_recorded_leftovers();
        } catch ( MainWP_Exception $e ) {
            $this->tear_down();
            throw $e;
        }
        if ( null === $left ) {
            $this->tear_down();
            throw new MainWP_Exception( esc_html( $no_access ), 'list tables after clearing an earlier run', self::ERR_UNSUPPORTED );
        }
        if ( ! empty( $left ) ) {
            $this->tear_down();
            $names = self::table_list( $left );
            /* translators: 1: Test Restore database name, 2: comma-separated table names. */
            throw new MainWP_Exception( esc_html( sprintf( __( 'The Test Restore database "%1$s" already has tables that Test Restore did not create: %2$s. Test Restore needs an empty database that nothing else uses. In cPanel, create a new empty database for Test Restore and enter its name in the Built-In Backups settings, or delete those tables in phpMyAdmin if this database is only for Test Restore. Then save the Built-In Backups settings so Test Restore checks the database again.', 'mainwp' ), $this->db_name, $names ) ), 'test restore database not empty: ' . count( $left ) . ' tables', self::ERR_UNSUPPORTED );
        }

        try {
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            $fold                  = $this->mysqli->query( 'SELECT @@lower_case_table_names' );
            $this->fold_table_case = $fold instanceof \mysqli_result && '0' !== (string) ( $fold->fetch_row()[0] ?? '0' );
        } catch ( \mysqli_sql_exception $e ) {
            $this->fold_table_case = true;
        }

        $failed = '';
        foreach ( $this->probe_steps() as $step => $sql ) {
            if ( 'create table' === $step ) {
                try {
                    $this->remember_table( 'mainwp_tr_probe' );
                } catch ( MainWP_Exception $e ) {
                    $this->tear_down();
                    throw $e;
                }
            }
            try {
                // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- fixed probe statements on the dedicated sandbox connection.
                $result = $this->mysqli->query( $sql );
                $error  = $this->mysqli->error;
            } catch ( \mysqli_sql_exception $e ) {
                $result = false;
                $error  = $e->getMessage();
            }
            if ( false === $result || ( 'select' === $step && ( ! ( $result instanceof \mysqli_result ) || 1 !== $result->num_rows ) ) ) {
                $failed = $step . ': ' . $error;
                break;
            }
            if ( $result instanceof \mysqli_result ) {
                $result->free();
            }
            if ( 'create table' === $step ) {
                $this->owned_tables[ $this->table_key( 'mainwp_tr_probe' ) ] = 'mainwp_tr_probe';
            } elseif ( 'drop table' === $step ) {
                unset( $this->owned_tables[ $this->table_key( 'mainwp_tr_probe' ) ] );
                $recorded = $this->recorded_tables();
                if ( null === $recorded || ! $this->write_record( array_diff( $recorded, array( 'mainwp_tr_probe' ) ) ) ) {
                    $this->tear_down();
                    throw $this->cleanup_exception( array( 'mainwp_tr_probe' ), 'clear probe record' );
                }
            }
        }
        if ( '' !== $failed && 0 === strpos( $failed, 'drop table' ) ) {
            // Creating, filling and reading worked, so a failed DROP is a cleanup problem, never a missing capability.
            $this->tear_down();
            if ( '' !== $this->cleanup_error ) {
                throw new MainWP_Exception( esc_html( $this->cleanup_error ), 'cleanup failed: probe ' . $failed, MainWP_Backup_TestRestore_Driver::ERR_CLEANUP_FAILED );
            }
            throw new MainWP_Exception( esc_html__( 'Test Restore could not finish checking the Test Restore database. It will try again on the next run.', 'mainwp' ), 'probe ' . $failed, MainWP_Backup_TestRestore_Driver::ERR_DEFERRED );
        }
        if ( '' !== $failed ) {
            $this->tear_down();
            /* translators: 1: Dashboard database username from DB_USER, 2: Test Restore database name. */
            throw new MainWP_Exception( esc_html( sprintf( __( 'The database user "%1$s" cannot create, fill and read tables in the Test Restore database "%2$s". In cPanel, go to Manage My Databases and give this user All Privileges on that database. Then save the Built-In Backups settings so Test Restore checks the database again.', 'mainwp' ), $user, $this->db_name ) ), 'probe ' . $failed, self::ERR_UNSUPPORTED );
        }
    }

    /**
     * Statements the capability probe runs in the provided database, in order (test seam).
     *
     * @return array<string,string> Step label => SQL.
     */
    protected function probe_steps(): array {
        return array(
            // Keyed because hosts with sql_require_primary_key (common on managed MySQL) refuse a table without one.
            'create table' => 'CREATE TABLE `mainwp_tr_probe` (`id` int NOT NULL PRIMARY KEY)',
            'insert'       => 'INSERT INTO `mainwp_tr_probe` VALUES (1)',
            'select'       => 'SELECT `id` FROM `mainwp_tr_probe`',
            'drop table'   => 'DROP TABLE `mainwp_tr_probe`',
        );
    }

    /**
     * Ownership key for a table name in the provided database.
     *
     * @param string $name Table name.
     *
     * @return string
     */
    private function table_key( string $name ): string {
        return $this->fold_table_case ? strtolower( $name ) : $name;
    }

    /**
     * Option holding this database's created-tables record. One option per server and database,
     * so a run for a changed setting never rewrites another database's record.
     *
     * @return string
     */
    private function record_option(): string {
        return self::CREATED_TABLES_OPTION . '_' . md5( ( defined( 'DB_HOST' ) ? (string) DB_HOST : '' ) . '|' . $this->db_name );
    }

    /**
     * Tables runs recorded in this database and have not dropped yet, read from the options
     * table itself: the options cache of a long request can predate another run's write.
     *
     * @return string[]|null Names, or null when the record cannot be read.
     */
    private function recorded_tables(): ?array {
        global $wpdb;
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->record_option() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the record must bypass the options cache.
        if ( '' !== $wpdb->last_error ) {
            return null;
        }
        $names = null === $value ? array() : maybe_unserialize( $value );
        return is_array( $names ) ? array_values( array_unique( array_filter( $names, 'is_string' ) ) ) : array();
    }

    /**
     * Replace this database's created-tables record in the options table.
     *
     * @param string[] $names Table names; empty deletes the record.
     *
     * @return bool Whether a fresh read returns exactly these names.
     */
    private function write_record( array $names ): bool {
        global $wpdb;
        $names  = array_values( array_unique( $names ) );
        $option = $this->record_option();
        if ( empty( $names ) ) {
            $wpdb->delete( $wpdb->options, array( 'option_name' => $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the record must bypass the options cache.
        } else {
            $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $option, maybe_serialize( $names ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the record must bypass the options cache.
        }
        wp_cache_delete( $option, 'options' );
        return $this->recorded_tables() === $names;
    }

    /**
     * Add a table to the record before the statement that creates it runs, so a run that dies
     * part way leaves a list the next run can clean up.
     *
     * @param string $name Table name.
     *
     * @throws MainWP_Exception When the record cannot be saved.
     *
     * @return void
     */
    private function remember_table( string $name ): void {
        // Appending to a failed read would replace the record with this one name and lose the others.
        $recorded = $this->recorded_tables();
        if ( null !== $recorded && in_array( $name, $recorded, true ) ) {
            return;
        }
        if ( null === $recorded || ! $this->write_record( array_merge( $recorded, array( $name ) ) ) ) {
            throw new MainWP_Exception( esc_html__( 'Test Restore could not save the list of tables it creates. It will try again on the next run.', 'mainwp' ), 'created-tables record: ' . $name, MainWP_Backup_TestRestore_Driver::ERR_DEFERRED );
        }
    }

    /**
     * Drop tables an earlier run recorded and left behind.
     *
     * Each drop is tried on its own. A name whose drop fails, or a record that cannot be read or
     * cleared, is a cleanup failure, never a table some other program created.
     *
     * @throws MainWP_Exception With the driver's cleanup-failed code when recorded tables or the record remain.
     *
     * @return string[]|null Unrecorded tables still in the database, or null when they cannot be listed.
     */
    private function drop_recorded_leftovers(): ?array {
        $recorded = $this->recorded_tables();
        if ( null === $recorded ) {
            throw $this->cleanup_exception( array(), 'read created-tables record' );
        }
        $failed = array();
        try {
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            @$this->mysqli->query( 'SET FOREIGN_KEY_CHECKS=0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the drops below report their own failures.
        } catch ( \mysqli_sql_exception $e ) {
            unset( $e ); // A dead connection shows up as failed drops below.
        }
        foreach ( $recorded as $name ) {
            try {
                // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- quoted name of a table an earlier run recorded before creating it.
                $dropped = @$this->mysqli->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $name ) . '`' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed drop keeps the name on the record.
            } catch ( \mysqli_sql_exception $e ) {
                $dropped = false;
            }
            if ( false === $dropped ) {
                $failed[] = $name;
            }
        }
        if ( ( $failed !== $recorded && ! $this->write_record( $failed ) ) || ! empty( $failed ) ) {
            throw $this->cleanup_exception( empty( $failed ) ? $recorded : $failed, 'earlier run' );
        }

        try {
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            $tables = $this->mysqli->query( 'SHOW TABLES' );
        } catch ( \mysqli_sql_exception $e ) {
            $tables = false;
        }
        if ( ! ( $tables instanceof \mysqli_result ) ) {
            return null;
        }
        $left = array();
        while ( $row = $tables->fetch_row() ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- standard mysqli row walk.
            $left[] = (string) $row[0];
        }
        $tables->free();
        return $left;
    }

    /**
     * The exception for tables Test Restore created and could not drop, or a record it could not clear.
     *
     * Carries the driver's cleanup-failed code so the scheduler does not cache it as a host that
     * cannot run Test Restore: the next run tries the cleanup again.
     *
     * @param string[] $tables Table names left behind, if known.
     * @param string   $detail Where cleanup failed.
     *
     * @return MainWP_Exception
     */
    private function cleanup_exception( array $tables, string $detail ): MainWP_Exception {
        $this->set_cleanup_error( $tables );
        return new MainWP_Exception( esc_html( $this->cleanup_error ), 'cleanup failed: ' . $detail, MainWP_Backup_TestRestore_Driver::ERR_CLEANUP_FAILED );
    }

    /**
     * Tables a dump statement creates, renames or drops, read from its leading tokens.
     *
     * Only CREATE, ALTER and DROP TABLE change which tables exist; the guard has
     * already refused every other statement that could. Temporary tables are left
     * out because they end with the connection.
     *
     * @param string $statement SQL statement the guard accepted.
     *
     * @return array{verb:string,names:string[],rename:string} verb is '' for a statement that changes no table.
     */
    private static function statement_tables( string $statement ): array {
        $none   = array(
            'verb'   => '',
            'names'  => array(),
            'rename' => '',
        );
        $tokens = array();
        foreach ( self::sql_dump_tokens( $statement, true ) as $token ) {
            if ( empty( $tokens ) && ! in_array( strtoupper( $token ), array( 'CREATE', 'ALTER', 'DROP' ), true ) ) {
                return $none;
            }
            $tokens[] = $token;
            if ( 2 === count( $tokens ) && 'TABLE' !== strtoupper( $token ) ) {
                return $none;
            }
            if ( count( $tokens ) > 4096 ) {
                break;
            }
        }
        if ( count( $tokens ) < 3 ) {
            return $none;
        }

        $verb  = strtoupper( $tokens[0] );
        $index = 2;
        $upper = static function ( int $at ) use ( $tokens ): string {
            return isset( $tokens[ $at ] ) ? strtoupper( $tokens[ $at ] ) : '';
        };
        $read  = static function () use ( $tokens, &$index ): string {
            $name = $tokens[ $index ] ?? '';
            if ( '.' === ( $tokens[ $index + 1 ] ?? '' ) ) {
                $index += 2;
                $name   = $tokens[ $index ] ?? '';
            }
            ++$index;
            return '' !== $name && '`' === $name[0] ? str_replace( '``', '`', substr( $name, 1, -1 ) ) : $name;
        };

        if ( 'IF' === $upper( $index ) ) {
            $index += 'NOT' === $upper( $index + 1 ) ? 3 : 2;
        }
        $names = array( $read() );
        if ( 'DROP' === $verb ) {
            while ( ',' === ( $tokens[ $index ] ?? '' ) ) {
                ++$index;
                $names[] = $read();
            }
        }
        $rename = '';
        if ( 'ALTER' === $verb ) {
            $total = count( $tokens );
            for ( $at = $index; $at < $total; $at++ ) {
                if ( 'RENAME' === $upper( $at ) && ! in_array( $upper( $at + 1 ), array( 'COLUMN', 'INDEX', 'KEY' ), true ) ) {
                    $index  = in_array( $upper( $at + 1 ), array( 'TO', 'AS' ), true ) ? $at + 2 : $at + 1;
                    $rename = $read();
                    break;
                }
            }
        }
        return array(
            'verb'   => $verb,
            'names'  => $names,
            'rename' => $rename,
        );
    }

    /**
     * Whether a table exists in the provided database.
     *
     * @param string $name Table name.
     *
     * @throws MainWP_Exception When the lookup fails.
     *
     * @return bool
     */
    private function table_exists( string $name ): bool {
        // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- both values escaped for the dedicated sandbox connection.
        $result = $this->mysqli->query( "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $this->mysqli->real_escape_string( $this->db_name ) . "' AND TABLE_NAME = '" . $this->mysqli->real_escape_string( $name ) . "'" );
        if ( ! ( $result instanceof \mysqli_result ) ) {
            throw new MainWP_Exception( esc_html__( 'The backup database dump did not import cleanly.', 'mainwp' ), 'table lookup: ' . $this->mysqli->error, self::ERR_APPLY );
        }
        $exists = 0 < $result->num_rows;
        $result->free();
        return $exists;
    }

    /**
     * Run one dump statement in the provided database, keeping table ownership.
     *
     * A table this run did not create is never altered or dropped. A dump's
     * DROP TABLE IF EXISTS for such a table is skipped, and its CREATE TABLE
     * then stops the import, so another program's table keeps its data.
     *
     * @param string $statement SQL statement the guard accepted.
     *
     * @throws MainWP_Exception When the statement would change a table this run does not own.
     *
     * @return \mysqli_result|bool|null Query result, or null when the statement was skipped.
     */
    private function query_owned( string $statement ) {
        $tables = self::statement_tables( $statement );
        $owned  = function ( string $name ): bool {
            return isset( $this->owned_tables[ $this->table_key( $name ) ] );
        };
        if ( 'DROP' === $tables['verb'] && count( array_filter( $tables['names'], $owned ) ) !== count( $tables['names'] ) ) {
            return null;
        }
        $conflict = '';
        if ( 'ALTER' === $tables['verb'] && ! $owned( $tables['names'][0] ) ) {
            $conflict = $tables['names'][0];
        } elseif ( 'CREATE' === $tables['verb'] && ! $owned( $tables['names'][0] ) && $this->table_exists( $tables['names'][0] ) ) {
            $conflict = $tables['names'][0];
        }
        if ( '' !== $conflict ) {
            throw new MainWP_Exception( esc_html__( 'Something other than Test Restore is using the Test Restore database. Enter a database that only Test Restore uses.', 'mainwp' ), 'table not created by this run: ' . $conflict, self::ERR_APPLY );
        }
        if ( 'CREATE' === $tables['verb'] ) {
            $this->remember_table( $tables['names'][0] );
        } elseif ( 'ALTER' === $tables['verb'] && '' !== $tables['rename'] ) {
            $this->remember_table( $tables['rename'] );
        }

        // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- dump statements cannot use placeholders; the guard limits their scope.
        $result = $this->mysqli->query( $statement );
        if ( false === $result || 0 !== $this->mysqli->errno ) {
            return $result;
        }
        if ( 'CREATE' === $tables['verb'] ) {
            $this->owned_tables[ $this->table_key( $tables['names'][0] ) ] = $tables['names'][0];
        } elseif ( 'DROP' === $tables['verb'] ) {
            foreach ( $tables['names'] as $name ) {
                unset( $this->owned_tables[ $this->table_key( $name ) ] );
            }
        } elseif ( 'ALTER' === $tables['verb'] && '' !== $tables['rename'] ) {
            unset( $this->owned_tables[ $this->table_key( $tables['names'][0] ) ] );
            $this->owned_tables[ $this->table_key( $tables['rename'] ) ] = $tables['rename'];
        }
        return $result;
    }

    /**
     * Drop the tables this run created or recorded in the provided database, continuing
     * past a failed drop. A name that fails stays on the record for the next run.
     *
     * @return void
     */
    private function drop_created_tables(): void {
        $left     = array();
        $recorded = $this->recorded_tables();
        $names    = array_values( array_unique( array_merge( array_values( $this->owned_tables ), (array) $recorded ) ) );
        try {
            // A dump that failed between LOCK TABLES and UNLOCK TABLES leaves table locks that refuse DROP for every other table. The GET_LOCK lock is separate and stays held.
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            @$this->mysqli->query( 'UNLOCK TABLES' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort tear-down.
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query -- fixed statement on the dedicated sandbox connection.
            @$this->mysqli->query( 'SET FOREIGN_KEY_CHECKS=0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort tear-down.
        } catch ( \mysqli_sql_exception $e ) {
            unset( $e ); // A dead connection shows up as failed drops below.
        }
        // Drop by the names the dump used: the server folds case with its own rules, which PHP cannot reproduce for non-ASCII names.
        foreach ( $names as $name ) {
            try {
                // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- quoted name of a table this run created.
                $dropped = @$this->mysqli->query( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $name ) . '`' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failures are collected below.
            } catch ( \mysqli_sql_exception $e ) {
                $dropped = false;
            }
            if ( false === $dropped ) {
                $left[] = $name;
            }
        }
        // A record that cannot be cleared would make the next run treat these names as left over, so it counts as a cleanup failure too.
        if ( ( null === $recorded || $recorded !== $left ) && ! $this->write_record( $left ) && empty( $left ) ) {
            $left = $names;
        }
        if ( ! empty( $left ) ) {
            $this->set_cleanup_error( $left );
        }
    }

    /**
     * Record the tables tear-down could not drop.
     *
     * @param string[] $tables Table names left in the provided database.
     *
     * @return void
     */
    private function set_cleanup_error( array $tables ): void {
        MainWP_Logger::instance()->warning( 'Test restore could not drop tables it created in the Test Restore database: ' . implode( ', ', $tables ) );
        if ( empty( $tables ) ) {
            /* translators: %s: Test Restore database name. */
            $this->cleanup_error = sprintf( __( 'Test Restore could not delete the tables it created in the Test Restore database "%s", so this result does not count. Empty that database in phpMyAdmin, then save the Built-In Backups settings so Test Restore checks it again.', 'mainwp' ), $this->db_name );
            return;
        }
        // The instruction comes before the names: the stored result is cut at 1,000 bytes.
        /* translators: 1: Test Restore database name, 2: comma-separated table names. */
        $this->cleanup_error = sprintf( __( 'Test Restore could not delete tables it created in the Test Restore database "%1$s", so this result does not count. Empty that database in phpMyAdmin, then save the Built-In Backups settings so Test Restore checks it again. Tables left: %2$s.', 'mainwp' ), $this->db_name, self::table_list( $tables ) );
    }

    /**
     * Up to ten table names for a message, then how many more there are.
     *
     * @param string[] $tables Table names.
     *
     * @return string
     */
    private static function table_list( array $tables ): string {
        $shown = implode( ', ', array_slice( $tables, 0, 10 ) );
        if ( count( $tables ) <= 10 ) {
            return $shown;
        }
        /* translators: 1: comma-separated table names, 2: number of further tables. */
        return sprintf( __( '%1$s and %2$d more', 'mainwp' ), $shown, count( $tables ) - 10 );
    }

    /**
     * Why the last tear-down left tables in the provided database, or '' when it did not.
     *
     * @return string Plain text; escape when rendering.
     */
    public function cleanup_error(): string {
        return $this->cleanup_error;
    }

    /**
     * Keep extracted files and sibling archive aliases under the same deny rule.
     *
     * Four outcomes, one per matrix row in the sandbox test: write a missing or
     * permissive file the plugin owns, accept a path that already carries a deny
     * rule, skip an unreadable file or an existing index.php, or refuse a path the
     * plugin does not own (symlink, hard link, non-regular file) that does not deny.
     *
     * Refusal also makes probe_capability(), via bring_up(), report the host
     * incapable: the scheduler's ensure_capable() caches that for CAPABILITY_TTL,
     * so an unwritable uploads parent stops verified restores until expiry,
     * rather than marking just one snapshot as unable to test.
     *
     * @throws MainWP_Exception When the parent cannot deny access to backup data.
     *
     * @return void
     */
    private function protect_parent(): void {
        $parent = dirname( untrailingslashit( $this->temp_dir ) );
        wp_mkdir_p( $parent );
        $protection = array(
            '.htaccess' => 'deny from all',
            'index.php' => '',
        );
        foreach ( $protection as $name => $contents ) {
            $file    = $parent . '/' . $name;
            $is_link = is_link( $file );
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing protection file has no stat data.
            $stat    = @stat( $file );
            $exists  = file_exists( $file );
            $regular = is_file( $file );
            $why     = '';
            if ( $is_link ) {
                $why = 'is a symlink';
            } elseif ( $regular && false !== $stat && $stat['nlink'] > 1 ) {
                $why = 'has multiple hard links';
            } elseif ( $exists && ! $regular ) {
                $why = 'is not a regular file';
            }

            if ( 'index.php' === $name && ( $exists || $is_link ) ) {
                continue;
            }
            // The web server enforces protection; unreadability does not prove the rule is missing.
            if ( '.htaccess' === $name && $regular && ! is_readable( $file ) ) {
                continue;
            }
            // Accept foreign paths that already deny: refusal disables the whole lane for CAPABILITY_TTL.
            // Snapshot-style backups give even a legitimate .htaccess a link count above one.
            if ( '.htaccess' === $name && $this->has_protection_rule( $file ) ) {
                continue;
            }
            if ( '' !== $why ) {
                $this->tear_down();
                throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not protect its working directory.', 'mainwp' ), 'sandbox protection: ' . $file . ' ' . $why, self::ERR_UNSUPPORTED );
            }

            error_clear_last();
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- verify deny-rule persistence below; index.php remains best effort.
            @file_put_contents( $file, $contents );
            $write_error = error_get_last();
            if ( '.htaccess' === $name && ! $this->has_protection_rule( $file ) ) {
                $error  = $write_error ?? error_get_last();
                $detail = 'sandbox protection: ' . $parent;
                if ( ! empty( $error['message'] ) ) {
                    $detail .= ': ' . $error['message'];
                }
                $this->tear_down();
                throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not protect its working directory.', 'mainwp' ), $detail, self::ERR_UNSUPPORTED );
            }
        }
    }

    /**
     * Whether a readable regular file carries a deny rule in its first 8 KB.
     *
     * The is_file() gate and the read cap are both load-bearing, for different
     * shapes: the gate is what keeps a FIFO from blocking the request in open()
     * and is also what excludes a device, since is_file() is false for one, and
     * the cap is what bounds a fat regular file. Neither failure is catchable,
     * and both strand the scratch database bring_up() has already created.
     *
     * A match has to be a complete logical line, read the way Apache reads
     * one. The read goes two bytes past the cap so a line the cap cut in half
     * can be dropped: `$` matches end of subject as well as end of line, so a
     * severed "Deny from all-granted" would otherwise read as a whole
     * "Deny from all". One extra byte was not enough: a complete rule whose
     * content ends at byte 8192 has its CRLF at 8193-8194, and a read that
     * stops at the CR finds no newline and drops a valid line.
     *
     * Apache joins a physical line ending in a backslash to the next one, and
     * the join inserts nothing: the backslash and the line ending disappear,
     * whitespace on either side stays. Only a backslash sitting immediately
     * before LF or CRLF continues; one space or tab after it and the line
     * stands on its own. Measured with discriminators rather than inferred,
     * because a syntax check alone cannot tell the two readings apart:
     * `# x \` + `ThisIsNotADirective` parses, so the bogus directive was
     * swallowed into the comment, while `# x \` + a space + the same line
     * reports "Invalid command 'ThisIsNotADirective'"; `ServerTokens \` +
     * `Prod` parses and `ServerTokens \` + a space + `Prod` reports
     * "ServerTokens takes 1 argument". That the join inserts nothing is the
     * `Order \\` + `Deny,Allow` case, which reports "unknown order" where an
     * inserted space would report "takes one argument". The consequences follow
     * from it rather than discriminating on their own: `Deny from all\` +
     * `example.com` is the host `allexample.com`, and `Deny from al\` + `l`
     * denies everything.
     *
     * Apache re-reads the joined buffer after every append, so the unfold runs
     * to a fixed point rather than once: `# x \\` followed by an empty line
     * joins to `# x \`, which still ends in a backslash and swallows the line
     * after it too. Measured: `# x \\` + an empty line + `ThisIsNotADirective`
     * parses, the same with one backslash does not, and a second bogus
     * directive after it still errors, so the swallow is one line rather than
     * an early abort. The loop is bounded by the read: the worst shape that
     * fits, 4097 backslashes then 4097 newlines, converges in 4098 passes and
     * about a millisecond.
     *
     * A continued comment or `Allow` line swallows the deny that follows it,
     * which is what a hand-edit leaves behind, so the text is unfolded before
     * anything else and the sever trim runs on the unfolded text: a logical
     * line whose partner lies outside the window has no newline after it and
     * is dropped whatever its first half says. A backslash on the last line of
     * the file continues nothing and stays a literal token, which the unfold
     * pattern reproduces because it needs a line ending after the backslash.
     *
     * Apache dequotes every token, the directive name included, so
     * `Deny from "all"`, `'Deny' from all` and `Require "all" denied` are the
     * rules they look like (`Require "bogus" denied` fails on the provider
     * `bogus`, which only happens if the quotes are gone before the lookup).
     * Recognised tokens are separated by spaces or tabs and are either bare or
     * wholly quoted. A bare token keeps its quote characters (`al"l"` is a
     * host), a `#` anywhere in the arguments is "No comments are allowed here"
     * even inside quotes, and a quoted token glued to the next word or left
     * unterminated is not matched: Apache reads both, the conservative outcome
     * here is a rewrite of an owned file or a refusal of a foreign one.
     *
     * "Deny from all" takes further host arguments and still denies everything,
     * while a first argument of "all-granted" or "all.example.com" is a host
     * restriction that denies nothing. Apache 2.4's "Require all denied" is
     * accepted too, so the repair does not flatten an operator's 2.4 directive
     * into a 2.2 one.
     *
     * @param string $file Protection path.
     *
     * @return bool
     */
    private function has_protection_rule( string $file ): bool {
        if ( ! is_file( $file ) || ! is_readable( $file ) ) {
            return false;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded local read; failure cannot establish a deny rule.
        $contents = @file_get_contents( $file, false, null, 0, self::PROTECTION_READ_BYTES + 2 );
        if ( ! is_string( $contents ) ) {
            return false;
        }
        $over = strlen( $contents ) > self::PROTECTION_READ_BYTES;
        do {
            $before   = $contents;
            $contents = preg_replace( '/\\\\\r?\n/', '', $contents );
            if ( null === $contents ) {
                return false;
            }
        } while ( $contents !== $before );
        if ( $over ) {
            $last     = strrpos( $contents, "\n" );
            $contents = false === $last ? '' : substr( $contents, 0, $last );
        }
        return 1 === preg_match( '/^[ \t]*(?:(?:deny|"deny"|\'deny\')[ \t]+(?:from|"from"|\'from\')[ \t]+(?:all|"all"|\'all\')(?:[ \t]++[^#\s]++)*+|(?:require|"require"|\'require\')[ \t]+(?:all|"all"|\'all\')[ \t]+(?:denied|"denied"|\'denied\'))[ \t]*\r?$/mi', $contents );
    }

    /**
     * Decompress and replay a SQL dump into the scratch database.
     *
     * @param string $dump_path Staged dump artifact (raw .sql or compressed).
     *
     * @throws MainWP_Exception On a missing extension (unsupported) or a dump
     *                          that will not decompress or import (apply).
     *
     * @return void
     */
    public function import_database( string $dump_path ): void {
        $sql = $this->read_sql_dump( $dump_path );
        if ( '' === trim( $sql ) ) {
            throw new MainWP_Exception( esc_html__( 'The backup database dump was empty after decompression.', 'mainwp' ), 'empty dump: ' . basename( $dump_path ), self::ERR_APPLY );
        }

        try {
            foreach ( self::split_sql_dump( $sql ) as $statement ) {
                self::guard_sql_statement( $statement, $this->db_name );
                if ( $this->provided_db ) {
                    $result = $this->query_owned( $statement );
                    if ( null === $result ) {
                        continue;
                    }
                } else {
                    // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- dump statements cannot use placeholders; the guard limits their scope.
                    $result = $this->mysqli->query( $statement );
                }
                if ( false === $result || 0 !== $this->mysqli->errno ) {
                    throw new MainWP_Exception( esc_html__( 'The backup database dump did not import cleanly.', 'mainwp' ), 'import: ' . $this->mysqli->error, self::ERR_APPLY );
                }
                if ( $result instanceof \mysqli_result ) {
                    $result->free();
                }
            }
        } catch ( \mysqli_sql_exception $e ) {
            throw new MainWP_Exception( esc_html__( 'The backup database dump did not import cleanly.', 'mainwp' ), 'import: ' . $e->getMessage(), self::ERR_APPLY );
        }
    }

    /**
     * Quoted values and comments must not supply statement boundaries or keywords.
     *
     * @param string $sql             SQL bytes.
     * @param bool   $executable_only Exclude whitespace and expand executable comments.
     *
     * @throws MainWP_Exception When a comment or quote is left open or a comment shape is refused.
     *
     * @return \Generator
     */
    private static function sql_dump_tokens( string $sql, bool $executable_only = false ): \Generator {
        $length = strlen( $sql );
        for ( $i = 0; $i < $length; ) {
            $start = $i;
            $char  = $sql[ $i++ ];
            if ( ctype_space( $char ) ) {
                if ( ! $executable_only ) {
                    yield $char;
                }
                continue;
            }
            if ( '#' === $char || ( '-' === $char && $i < $length && '-' === $sql[ $i ] && ( $i + 1 === $length || ord( $sql[ $i + 1 ] ) <= 32 ) ) ) {
                while ( $i < $length && "\n" !== $sql[ $i ] && "\r" !== $sql[ $i ] ) {
                    ++$i;
                }
                if ( ! $executable_only ) {
                    yield substr( $sql, $start, $i - $start );
                }
                continue;
            }
            if ( '/' === $char && $i < $length && '*' === $sql[ $i ] ) {
                $end = strpos( $sql, '*/', $i + 1 );
                if ( false === $end ) {
                    throw self::sql_refusal( 'unterminated comment' );
                }
                $i    = $end + 2;
                $body = self::executable_comment_body( substr( $sql, $start, $i - $start ) );
                if ( ! $executable_only ) {
                    yield substr( $sql, $start, $i - $start );
                } elseif ( null !== $body ) {
                    yield from self::sql_dump_tokens( $body, true );
                }
                continue;
            }
            if ( "'" === $char || '"' === $char || '`' === $char ) {
                $closed = false;
                while ( $i < $length ) {
                    $next = $sql[ $i++ ];
                    if ( '\\' === $next && '`' !== $char && $i < $length ) {
                        ++$i;
                    } elseif ( $char === $next ) {
                        if ( $i < $length && $char === $sql[ $i ] ) {
                            ++$i;
                        } else {
                            $closed = true;
                            break;
                        }
                    }
                }
                if ( ! $closed ) {
                    // The server rejects an open quote; refusing it keeps the guard from reading SQL as string contents.
                    throw self::sql_refusal( 'unterminated quote' );
                }
            } elseif ( ctype_alnum( $char ) || '_' === $char || '$' === $char || ord( $char ) >= 128 ) {
                while ( $i < $length && ( ctype_alnum( $sql[ $i ] ) || '_' === $sql[ $i ] || '$' === $sql[ $i ] || ord( $sql[ $i ] ) >= 128 ) ) {
                    ++$i;
                }
            }
            yield substr( $sql, $start, $i - $start );
        }
    }

    /**
     * The server runs /*! bodies (MySQL and MariaDB) and /*M! bodies (MariaDB), so the guard must read them.
     *
     * A comment always ends at its first raw closer here. The server agrees only when the body
     * lexes cleanly inside that span: an executed body is lexed as SQL, so a quoted closer or a
     * line comment extends it, while a skipped body (version above the server) ends at the first
     * closer and nests one level. Every shape where the two readings differ is refused.
     *
     * @param string $comment Complete block comment, opener and closer included.
     *
     * @throws MainWP_Exception When the comment shape is refused.
     *
     * @return string|null Executable body, or null for an inert comment.
     */
    private static function executable_comment_body( string $comment ): ?string {
        $marker = substr( $comment, 2, 2 );
        if ( '+' === $marker[0] ) {
            // MySQL lexes hints after a leading keyword with a quote-aware scanner, so a quoted closer moves their end.
            throw self::sql_refusal( 'optimizer hint comment' );
        }
        if ( '!' === $marker[0] ) {
            $body = substr( $comment, 3, -2 );
        } elseif ( 'M!' === strtoupper( $marker ) ) {
            // MariaDB matches only an uppercase M; a lowercase one is guarded too because reading more costs nothing.
            $body = substr( $comment, 4, -2 );
        } else {
            return null;
        }
        if ( preg_match( '/^\d+/', $body, $digits ) ) {
            $count = strlen( $digits[0] );
            // MySQL before 8.0.34 reads five version digits and MariaDB reads six, so any other run is read differently.
            if ( ( 5 !== $count && 6 !== $count ) || ( isset( $body[ $count ] ) && ! ctype_space( $body[ $count ] ) ) ) {
                throw self::sql_refusal( 'executable comment version' );
            }
            $body = substr( $body, $count );
        }
        if ( false !== strpos( $body, '/*' ) ) {
            throw self::sql_refusal( 'comment inside an executable comment' );
        }
        foreach ( self::sql_dump_tokens( $body ) as $token ) {
            if ( '#' === $token[0] || 0 === strpos( $token, '--' ) ) {
                throw self::sql_refusal( 'line comment inside an executable comment' );
            }
        }
        return $body;
    }

    /**
     * A refused statement says something about the backup, not about the host, so it fails the
     * restore rather than reporting that the host cannot test.
     *
     * @param string $refused Refusal label naming the statement or shape.
     *
     * @return MainWP_Exception
     */
    private static function sql_refusal( string $refused ): MainWP_Exception {
        return new MainWP_Exception(
            sprintf(
                /* translators: %s: refused SQL statement or comment shape */
                esc_html__( 'The backup database dump contains a statement the test restore will not run: %s.', 'mainwp' ),
                esc_html( $refused )
            ),
            $refused,
            self::ERR_APPLY
        );
    }

    /**
     * Only unquoted semicolons can separate queries sent to the server.
     *
     * @param string $sql Dump bytes.
     *
     * @return \Generator
     */
    private static function split_sql_dump( string $sql ): \Generator {
        $statement = '';
        foreach ( self::sql_dump_tokens( $sql ) as $token ) {
            if ( ';' !== $token ) {
                $statement .= $token;
                continue;
            }
            if ( self::sql_dump_tokens( $statement, true )->valid() ) {
                yield trim( $statement );
            }
            $statement = '';
        }
        if ( self::sql_dump_tokens( $statement, true )->valid() ) {
            yield trim( $statement );
        }
    }

    /**
     * Selecting a scratch database does not restrict the dashboard user's grants.
     *
     * @param string $statement SQL statement.
     * @param string $db_name   Scratch database name.
     *
     * @throws MainWP_Exception When a statement can escape the scratch database.
     *
     * @return void
     */
    private static function guard_sql_statement( string $statement, string $db_name ): void {
        $tokens        = self::sql_dump_tokens( $statement, true );
        $window        = array();
        $leading       = array();
        $refused       = '';
        $refusal_rules = array(
            'INTO'       => array(
                'OUTFILE'  => 'SELECT INTO OUTFILE',
                'DUMPFILE' => 'SELECT INTO DUMPFILE',
            ),
            'DATA'       => array( 'DIRECTORY' => 'DATA DIRECTORY' ),
            'INDEX'      => array( 'DIRECTORY' => 'INDEX DIRECTORY' ),
            'CONNECTION' => array(
                '=' => 'CONNECTION',
                "'" => 'CONNECTION',
                '"' => 'CONNECTION',
            ),
            'LOAD_FILE'  => array( '(' => 'LOAD_FILE' ),
        );
        foreach ( $tokens as $token ) {
            $keyword = strtoupper( $token );
            if ( count( $leading ) < 3 ) {
                $leading[] = $keyword;
            }
            $window[] = $token;
            if ( count( $window ) > 3 ) {
                array_shift( $window );
            }
            $count    = count( $window );
            $previous = $count >= 2 ? strtoupper( $window[ $count - 2 ] ) : '';
            $follower = in_array( $token[0], array( "'", '"' ), true ) ? $token[0] : $keyword;
            $refused  = $refusal_rules[ $previous ][ $follower ] ?? $refused;
            if ( 3 === $count && '.' === $window[1]
                && ! ctype_digit( $window[0] ) && ! ctype_digit( $window[2] )
                && preg_match( '/^(?:`(?:[^`]|``)+`|[a-zA-Z0-9_$\x80-\xff]+)$/D', $window[0] )
                && preg_match( '/^(?:`(?:[^`]|``)+`|[a-zA-Z0-9_$\x80-\xff]+)$/D', $window[2] ) ) {
                $schema = '`' === $window[0][0] ? str_replace( '``', '`', substr( $window[0], 1, -1 ) ) : $window[0];
                if ( $schema !== $db_name ) {
                    // nosec The concatenation builds the refusal label reported to the user, not a query.
                    $refused = $leading[0] . ' cross-schema';
                }
            }
        }
        $first  = $leading[0] ?? '';
        $second = $leading[1] ?? '';
        $third  = $leading[2] ?? '';
        // The connection charset is pinned in connect(); a dump must not change the parser's view of a string.
        $allowed = in_array( $first, array( 'INSERT', 'REPLACE', 'BEGIN', 'COMMIT' ), true )
            || ( in_array( $first, array( 'DROP', 'CREATE' ), true ) && ( 'TABLE' === $second || ( 'TEMPORARY' === $second && 'TABLE' === $third ) ) )
            || ( 'ALTER' === $first && 'TABLE' === $second )
            || ( in_array( $first, array( 'LOCK', 'UNLOCK' ), true ) && 'TABLES' === $second )
            || ( 'START' === $first && 'TRANSACTION' === $second );
        if ( ! $allowed ) {
            $refused = $first;
        }
        if ( '' !== $refused ) {
            throw self::sql_refusal( $refused );
        }
    }

    /**
     * Extract a file archive into the sandbox temp directory.
     *
     * @param string $archive_path Staged file archive (tar/zip family or a
     *                             single gzipped file).
     *
     * @throws MainWP_Exception On a missing extractor (unsupported) or an
     *                          unreadable archive (apply).
     *
     * @return void
     */
    public function extract_files( string $archive_path ): void {
        $ext = MainWP_Backup_File_Manager::get_real_extension( $archive_path );

        if ( '.zip' === $ext || '.sql.zip' === $ext ) {
            $this->extract_zip( $archive_path );
            return;
        }

        if ( '.gz' === $ext || '.bz2' === $ext ) {
            // A lone compressed file rather than a tar container.
            $bytes = $this->decompress_bytes( $archive_path, $ext );
            $name  = preg_replace( '/\.(gz|bz2)$/', '', basename( $archive_path ) );
            $this->write_temp_file( $name, $bytes );
            return;
        }

        $this->extract_tar( $archive_path );
    }

    /**
     * Number of tables in the scratch database.
     *
     * @return int
     */
    public function table_count(): int {
        // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- scratch-database introspection, not $wpdb.
        $result = $this->mysqli->query( 'SHOW TABLES' );
        if ( ! ( $result instanceof \mysqli_result ) ) {
            return 0;
        }
        $count = (int) $result->num_rows;
        $result->free();
        return $count;
    }

    /**
     * Whether at least one table in the scratch database holds a row. Stops at
     * the first non-empty table so a large import stays cheap.
     *
     * @return bool
     */
    public function has_table_rows(): bool {
        // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- scratch-database introspection, not $wpdb.
        $tables = $this->mysqli->query( 'SHOW TABLES' );
        if ( ! ( $tables instanceof \mysqli_result ) ) {
            return false;
        }

        $found = false;
        while ( $row = $tables->fetch_row() ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- standard mysqli row walk.
            // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- table name from SHOW TABLES on the scratch database.
            $count = $this->mysqli->query( 'SELECT COUNT(*) FROM `' . str_replace( '`', '``', $row[0] ) . '`' );
            if ( $count instanceof \mysqli_result ) {
                $value = $count->fetch_row();
                $count->free();
                if ( null !== $value && (int) $value[0] > 0 ) {
                    $found = true;
                    break;
                }
            }
        }
        $tables->free();
        return $found;
    }

    /**
     * Number of regular files extracted into the temp directory.
     *
     * @return int
     */
    public function temp_file_count(): int {
        if ( ! is_dir( $this->temp_dir ) ) {
            return 0;
        }
        $count    = 0;
        $iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->temp_dir, \FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iterator as $file ) {
            if ( $file->isFile() ) {
                ++$count;
            }
        }
        return $count;
    }

    /**
     * Checksum of a sentinel file extracted into the temp directory.
     *
     * @param string $relative Path relative to the temp directory.
     *
     * @return string sha256 hex, or '' when the file is absent.
     */
    public function sentinel_sha256( string $relative ): string {
        $path = $this->temp_dir . ltrim( $relative, '/' );
        if ( ! is_file( $path ) ) {
            return '';
        }
        return (string) hash_file( 'sha256', $path );
    }

    /**
     * Drop the scratch database and remove the temp directory. Idempotent.
     *
     * @return void
     */
    public function tear_down(): void {
        if ( $this->mysqli instanceof \mysqli ) {
            if ( $this->created_db ) {
                // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort drop of the self-named scratch database.
                @$this->mysqli->query( 'DROP DATABASE IF EXISTS `' . $this->db_name . '`' );
                $this->created_db = false;
            }
            // Recorded tables are dropped only under this run's lock.
            $recorded = $this->holds_lock ? $this->recorded_tables() : array();
            if ( $this->holds_lock && ( ! empty( $this->owned_tables ) || null === $recorded || ! empty( $recorded ) ) ) {
                $this->drop_created_tables();
            }
            $this->owned_tables = array();
            $this->holds_lock   = false;
            $this->close_connection();
        }

        if ( is_wp_error( $this->temp_dir ) ) {
            return;
        }
        if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
            $this->remove_dir( $this->temp_dir );
        }
        $alias_dir = untrailingslashit( $this->temp_dir ) . '-phar/';
        if ( '' !== $this->temp_dir && is_dir( $alias_dir ) ) {
            $this->remove_dir( $alias_dir );
        }
    }

    /**
     * Probe whether this host can host a sandbox at all.
     *
     * Brings up and immediately tears down a throwaway sandbox, so the verdict
     * reflects the exact CREATE-database privilege (and decompression
     * extension) checks a real run hits rather than a guess. The sampler caches
     * this so a host the dashboard database user cannot create on - common on
     * managed hosting - is skipped once instead of retried on every snapshot.
     *
     * @return array{capable:bool,reason:string,error_code:string} Whether a sandbox can be hosted,
     *                                            and the operator-facing reason
     *                                            when it cannot.
     */
    public static function probe_capability(): array {
        $sandbox = new static();
        try {
            $sandbox->bring_up();
            return array(
                'capable'    => true,
                'reason'     => '',
                'error_code' => '',
            );
        } catch ( \Throwable $e ) {
            // The reason is cached for CAPABILITY_TTL and shown to the operator, so it
            // carries the debug detail: without it a month-long lockout says only that
            // the working directory could not be protected, naming neither the path nor
            // which shape refused. The one surfacing template escapes what it renders.
            $detail  = $e instanceof MainWP_Exception ? trim( (string) $e->get_message_extra( false ) ) : '';
            $message = wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
            return array(
                'capable'    => false,
                'reason'     => '' === $detail ? $message : $message . ' (' . $detail . ')',
                'error_code' => $e instanceof MainWP_Exception ? (string) $e->get_message_error_code() : '',
            );
        } finally {
            $sandbox->tear_down();
        }
    }

    /**
     * Apply the child restore engine's replay session to the sandbox connection.
     *
     * @throws MainWP_Exception When the replay session cannot be applied.
     *
     * @return void
     */
    private function apply_restore_session(): void {
        // Match the child restore session: strict global modes can reject defaults
        // the real restore accepts, causing a false test-restore failure.
        $session = array(
            "SET SESSION sql_mode = 'ALLOW_INVALID_DATES,NO_AUTO_VALUE_ON_ZERO'",
            'SET FOREIGN_KEY_CHECKS=0',
            'SET UNIQUE_CHECKS=0',
        );
        try {
            foreach ( $session as $sql ) {
                // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli_query, WordPress.DB.PreparedSQL.NotPrepared -- fixed session statements on the dedicated sandbox connection.
                if ( false === $this->mysqli->query( $sql ) ) {
                    $error = $this->mysqli->error;
                    $this->tear_down();
                    throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not apply the restore session.', 'mainwp' ), 'restore session: ' . $error, self::ERR_UNSUPPORTED );
                }
            }
        } catch ( \mysqli_sql_exception $e ) {
            $this->tear_down();
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not apply the restore session.', 'mainwp' ), 'restore session: ' . $e->getMessage(), self::ERR_UNSUPPORTED );
        }
    }

    /**
     * Open the dedicated connection to the same server $wpdb uses.
     *
     * @throws MainWP_Exception When the connection cannot be opened.
     *
     * @return \mysqli
     */
    private function connect(): \mysqli {
        list( $host, $port, $socket ) = $this->parse_host( (string) ( defined( 'DB_HOST' ) ? DB_HOST : 'localhost' ) );

        $mysqli = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- dedicated sandbox connection, never the live $wpdb.
        if ( ! ( $mysqli instanceof \mysqli ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not initialise a database connection.', 'mainwp' ), 'mysqli_init failed', self::ERR_UNSUPPORTED );
        }

        try {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect -- sandbox connection; failure is handled via the return value below.
            $ok = @mysqli_real_connect( $mysqli, $host, defined( 'DB_USER' ) ? DB_USER : '', defined( 'DB_PASSWORD' ) ? DB_PASSWORD : '', '', $port, (string) $socket );
        } catch ( \mysqli_sql_exception $e ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not connect to the database server.', 'mainwp' ), 'connect: ' . $e->getMessage(), self::ERR_UNSUPPORTED );
        }

        if ( false === $ok ) {
            $detail = mysqli_connect_error(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_error -- reading the sandbox connection error string for the log.
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not connect to the database server.', 'mainwp' ), 'connect: ' . $detail, self::ERR_UNSUPPORTED );
        }

        // The tokenizer's escape handling assumes a single-byte-safe charset that the dump must not be able to change.
        try {
            $charset_ok = $mysqli->set_charset( 'utf8mb4' );
        } catch ( \mysqli_sql_exception $e ) {
            $mysqli->close();
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not connect to the database server.', 'mainwp' ), 'set_charset: ' . $e->getMessage(), self::ERR_UNSUPPORTED );
        }
        if ( ! $charset_ok ) {
            $mysqli->close();
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not connect to the database server.', 'mainwp' ), 'set_charset utf8mb4 failed', self::ERR_UNSUPPORTED );
        }

        return $mysqli;
    }

    /**
     * Split a WordPress DB_HOST into host, port, and socket. Handles the
     * common forms: host, host:port, host:/socket, :/socket, host:port:/socket.
     * The socket path may contain spaces, so only the first colon is split.
     *
     * @param string $db_host DB_HOST value.
     *
     * @return array{0:string,1:int,2:string|null}
     */
    private function parse_host( string $db_host ): array {
        $host   = $db_host;
        $port   = 0;
        $socket = null;

        $colon = strpos( $db_host, ':' );
        if ( false !== $colon ) {
            $host = substr( $db_host, 0, $colon );
            $rest = substr( $db_host, $colon + 1 );

            if ( '' !== $rest && '/' === $rest[0] ) {
                $socket = $rest;
            } elseif ( ctype_digit( $rest ) ) {
                $port = (int) $rest;
            } else {
                $inner = strpos( $rest, ':' );
                if ( false !== $inner ) {
                    $maybe_port   = substr( $rest, 0, $inner );
                    $maybe_socket = substr( $rest, $inner + 1 );
                    if ( ctype_digit( $maybe_port ) ) {
                        $port = (int) $maybe_port;
                    }
                    if ( '' !== $maybe_socket && '/' === $maybe_socket[0] ) {
                        $socket = $maybe_socket;
                    }
                }
            }
        }

        if ( '' === $host ) {
            $host = 'localhost';
        }

        return array( $host, $port, $socket );
    }

    /**
     * Decompress and return the SQL body of a dump artifact.
     *
     * @param string $path Dump path.
     *
     * @throws MainWP_Exception On a missing extension or an unreadable dump.
     *
     * @return string
     */
    private function read_sql_dump( string $path ): string {
        $ext = MainWP_Backup_File_Manager::get_real_extension( $path );

        // The child's guard can arrive on a lone dump as well as an archive member.
        if ( '.sql' === $ext || MainWP_Utility::ends_with( $path, '.sql.php' ) ) {
            return $this->strip_sql_dump_guard( $path, (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local staged artifact.
        }

        if ( '.gz' === $ext || '.bz2' === $ext ) {
            return $this->strip_sql_dump_guard( substr( $path, 0, -strlen( $ext ) ), $this->decompress_bytes( $path, $ext ) );
        }

        if ( '.zip' === $ext || '.sql.zip' === $ext ) {
            return $this->read_member_from_zip( $path );
        }

        return $this->read_member_from_tar( $path );
    }

    /**
     * Measure the decompressed byte size of the SQL body read_sql_dump() would
     * load into memory, without buffering the whole dump. import_database()
     * replays the entire decompressed dump from a single in-memory string, so
     * the size that matters for the memory cap is the decompressed size, per
     * format:
     *
     * - .sql   : the file itself (already plain).
     * - .gz    : the stream is decompressed in bounded chunks and counted,
     *            stopping the moment the running total passes the ceiling
     *            (never the whole body at once). The 32-bit ISIZE trailer is
     *            not trusted: it wraps modulo 2^32 for bodies over 4 GB and
     *            would read far too small for the largest, most compressible
     *            dumps this cap exists to refuse.
     * - .bz2   : bzip2 has no size field, so the stream is decompressed in
     *            bounded chunks and counted, stopping the moment the running
     *            total passes the ceiling (never the whole body at once).
     * - zip    : the central directory's uncompressed-size field (no decode).
     * - tar    : the member header's size field after compressed tars are
     *            decompressed to disk and long names are aliased there; the
     *            extra cost is disk space, not whole-dump memory.
     *
     * @param string $path    Staged dump artifact.
     * @param int    $ceiling Size above which the caller will refuse the dump;
     *                        streaming formats stop counting once past it.
     *
     * @throws MainWP_Exception When archive decompression or alias preparation fails.
     *
     * @return int Decompressed size in bytes, or a value above $ceiling when it
     *             cannot be trusted or streaming stopped early.
     */
    public function decompressed_sql_dump_bytes( string $path, int $ceiling ): int {
        $ext = MainWP_Backup_File_Manager::get_real_extension( $path );

        if ( '.sql' === $ext || MainWP_Utility::ends_with( $path, '.sql.php' ) ) {
            return (int) filesize( $path );
        }
        if ( '.gz' === $ext ) {
            return $this->gzip_decompressed_size( $path, $ceiling );
        }
        if ( '.bz2' === $ext ) {
            return $this->bz2_decompressed_size( $path, $ceiling );
        }
        if ( '.zip' === $ext || '.sql.zip' === $ext ) {
            return $this->archive_member_size_zip( $path );
        }
        return $this->archive_member_size_tar( $path );
    }

    /**
     * Count a lone gzip file's decompressed size in bounded chunks, stopping
     * the moment the running total passes the ceiling.
     *
     * The 32-bit ISIZE trailer is deliberately not used: it wraps modulo 2^32
     * once the decompressed body reaches 4 GB, so a highly compressible dump
     * that inflates past 4 GB while its compressed footprint stays in the
     * megabytes reports a small ISIZE and would slip under the cap - exactly
     * the out-of-memory case the cap exists to refuse. Counting the stream is
     * immune to that. A gzip whose compressed bytes already exceed the ceiling
     * is refused up front, since read_sql_dump() loads the compressed file
     * whole before gzdecode() and that alone busts the budget.
     *
     * @param string $path    Gzip path.
     * @param int    $ceiling Refusal ceiling; counting stops once past it.
     *
     * @return int Decompressed bytes counted, or a value above $ceiling when
     *             the compressed footprint alone already exceeds it, or zero
     *             when zlib is unavailable (read_sql_dump then raises
     *             ERR_UNSUPPORTED before import).
     */
    private function gzip_decompressed_size( string $path, int $ceiling ): int {
        // Loading even the compressed bytes into memory (read_sql_dump does,
        // before gzdecode) already busts the budget, so refuse on that alone.
        if ( (int) filesize( $path ) > $ceiling ) {
            return $ceiling + 1;
        }

        if ( ! function_exists( 'gzopen' ) ) {
            return 0;
        }
        $gz = gzopen( $path, 'rb' );
        if ( false === $gz ) {
            return 0;
        }

        $total = 0;
        while ( true ) {
            $chunk = gzread( $gz, 1048576 );
            if ( false === $chunk || '' === $chunk ) {
                break;
            }
            $total += strlen( $chunk );
            if ( $total > $ceiling ) {
                break;
            }
        }
        gzclose( $gz );
        return $total;
    }

    /**
     * Count a bzip2 stream's decompressed size in bounded chunks, stopping the
     * moment the running total passes the ceiling.
     *
     * @param string $path    Bzip2 path.
     * @param int    $ceiling Refusal ceiling; counting stops once past it.
     *
     * @return int Decompressed bytes counted, or zero when bzip2 is unavailable
     *             (read_sql_dump then raises ERR_UNSUPPORTED before import).
     */
    private function bz2_decompressed_size( string $path, int $ceiling ): int {
        if ( ! function_exists( 'bzopen' ) ) {
            return 0;
        }
        $bz = bzopen( $path, 'r' );
        if ( ! is_resource( $bz ) ) {
            return 0;
        }

        $total = 0;
        while ( true ) {
            $chunk = bzread( $bz, 1048576 );
            if ( false === $chunk || '' === $chunk ) {
                break;
            }
            $total += strlen( $chunk );
            if ( $total > $ceiling ) {
                break;
            }
        }
        bzclose( $bz );
        return $total;
    }

    /**
     * Sum the uncompressed sizes of all SQL dump members in the zip directory.
     *
     * @param string $path Zip path.
     *
     * @throws MainWP_Exception When a dump member cannot be sized.
     *
     * @return int Uncompressed size, or zero when the extension is missing or
     *             the archive will not open (read_sql_dump surfaces the real
     *             error at import time). A member the directory cannot size is
     *             refused rather than counted as zero, because zero understates
     *             the archive and lets the memory cap pass on a dump nobody can
     *             measure.
     */
    private function archive_member_size_zip( string $path ): int {
        if ( ! class_exists( '\ZipArchive' ) ) {
            return 0;
        }
        $zip = new \ZipArchive();
        if ( true !== $zip->open( $path ) ) {
            return 0;
        }

        $size = 0;
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $name = (string) $zip->getNameIndex( $i );
            if ( $this->is_sql_dump_member( $name ) ) {
                $stat = $zip->statIndex( $i );
                if ( ! is_array( $stat ) || ! isset( $stat['size'] ) ) {
                    $zip->close();
                    throw new MainWP_Exception( esc_html__( 'A backup archive could not be read.', 'mainwp' ), 'zip stat entry: ' . $name, self::ERR_APPLY );
                }
                $size += (int) $stat['size'];
            }
        }
        $zip->close();
        return $size;
    }

    /**
     * Sum the sizes of all SQL dump members, decompressing tars to disk first.
     *
     * @param string $path Tar path (tar/tar.gz/tar.bz2).
     *
     * @throws MainWP_Exception When the archive cannot be prepared or sized.
     *
     * @return int Member size, or zero when the archive extension is unavailable.
     */
    private function archive_member_size_tar( string $path ): int {
        if ( ! class_exists( '\PharData' ) ) {
            return 0;
        }
        $readable = $this->phar_readable_path( $path );
        $size     = 0;
        try {
            $phar = $this->validated_tar( $readable );
            foreach ( $this->tar_listing( $phar ) as list( $name, $is_dir ) ) {
                if ( ! $is_dir && $this->is_sql_dump_member( basename( $name ) ) ) {
                    $key         = $this->tar_comparison_name( $name, $is_dir );
                    $member_size = $this->tar_payloads[ $key ]['size'];
                    if ( false === $member_size ) {
                        throw new MainWP_Exception( esc_html__( 'A backup archive could not be read.', 'mainwp' ), 'tar stat entry', self::ERR_APPLY );
                    }
                    $size += (int) $member_size;
                }
            }
        } catch ( MainWP_Exception $e ) {
            // The unsizable-member refusal above carries which member failed; the generic wrap below would lose it.
            throw $e;
        } catch ( \Throwable $e ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be read.', 'mainwp' ), 'tar member size', self::ERR_APPLY );
        }
        return $size;
    }

    /**
     * Decompress a lone gzip or bzip2 file into memory.
     *
     * @param string $path Path.
     * @param string $ext  Real extension ('.gz' or '.bz2').
     *
     * @throws MainWP_Exception On a missing extension or corrupt stream.
     *
     * @return string
     */
    private function decompress_bytes( string $path, string $ext ): string {
        $raw = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local staged artifact.

        if ( '.gz' === $ext ) {
            if ( ! function_exists( 'gzdecode' ) ) {
                throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the zlib extension to read this backup.', 'mainwp' ), 'gzdecode missing', self::ERR_UNSUPPORTED );
            }
            $out = gzdecode( $raw );
        } else {
            if ( ! function_exists( 'bzdecompress' ) ) {
                throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the bzip2 extension to read this backup.', 'mainwp' ), 'bzdecompress missing', self::ERR_UNSUPPORTED );
            }
            $out = bzdecompress( $raw );
        }

        if ( ! is_string( $out ) ) {
            throw new MainWP_Exception( esc_html__( 'A backup file could not be decompressed.', 'mainwp' ), 'decompress failed: ' . basename( $path ), self::ERR_APPLY );
        }
        return $out;
    }

    /**
     * Whether an archive member contains plain or guarded SQL.
     *
     * @param string $name Archive member name.
     *
     * @return bool
     */
    private function is_sql_dump_member( string $name ): bool {
        return MainWP_Utility::ends_with( $name, '.sql' ) || MainWP_Utility::ends_with( $name, '.sql.php' );
    }

    /**
     * Remove the child's leading PHP guard, preserving all following bytes.
     *
     * @param string $name Archive member name.
     * @param string $body Member contents.
     *
     * @return string
     */
    private function strip_sql_dump_guard( string $name, string $body ): string {
        $guard = '<?php exit(); ?>';
        if ( MainWP_Utility::ends_with( $name, '.sql.php' ) && 0 === strpos( $body, $guard ) ) {
            return substr( $body, strlen( $guard ) );
        }
        return $body;
    }

    /**
     * Read every SQL dump member in zip archive index order.
     *
     * @param string $path Zip path.
     *
     * @throws MainWP_Exception On a missing extension or unreadable archive.
     *
     * @return string
     */
    private function read_member_from_zip( string $path ): string {
        if ( ! class_exists( '\ZipArchive' ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the zip extension to read this backup.', 'mainwp' ), 'ZipArchive missing', self::ERR_UNSUPPORTED );
        }

        $zip = new \ZipArchive();
        if ( true !== $zip->open( $path ) ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be opened.', 'mainwp' ), 'zip open: ' . basename( $path ), self::ERR_APPLY );
        }

        $sql = '';
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $name = (string) $zip->getNameIndex( $i );
            if ( $this->is_sql_dump_member( $name ) ) {
                $body = $zip->getFromIndex( $i );
                if ( false === $body ) {
                    $zip->close();
                    throw new MainWP_Exception( esc_html__( 'A backup archive member could not be read.', 'mainwp' ), 'zip read: ' . $name, self::ERR_APPLY );
                }
                $body = $this->strip_sql_dump_guard( $name, $body );
                if ( '' !== $body ) {
                    $sql .= ( '' !== $sql && "\n" !== substr( $sql, -1 ) ? "\n" : '' ) . $body;
                }
            }
        }

        $zip->close();
        if ( '' !== $sql ) {
            return $sql;
        }
        throw new MainWP_Exception( esc_html__( 'The backup archive did not contain a database dump.', 'mainwp' ), 'no .sql in ' . basename( $path ), self::ERR_APPLY );
    }

    /**
     * Read every SQL dump member from a tar archive.
     *
     * @param string $path Tar path (tar/tar.gz/tar.bz2).
     *
     * @throws MainWP_Exception On a missing extension or unreadable archive.
     *
     * @return string
     */
    private function read_member_from_tar( string $path ): string {
        if ( ! class_exists( '\PharData' ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the phar extension to read this backup.', 'mainwp' ), 'PharData missing', self::ERR_UNSUPPORTED );
        }

        $readable = $this->phar_readable_path( $path );
        $sql      = '';
        try {
            $phar = $this->validated_tar( $readable );
            foreach ( $this->tar_listing( $phar ) as list( $name, $is_dir ) ) {
                if ( ! $is_dir && $this->is_sql_dump_member( basename( $name ) ) ) {
                    $key     = $this->tar_comparison_name( $name, $is_dir );
                    $payload = $this->tar_payloads[ $key ];
                    $body    = file_get_contents( $readable, false, null, $payload['offset'], $payload['size'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- read only the validated member payload.
                    if ( false === $body || strlen( $body ) !== $payload['size'] ) {
                        throw new MainWP_Exception( esc_html__( 'A backup archive member could not be read.', 'mainwp' ), 'tar payload read', self::ERR_APPLY );
                    }
                    $body = $this->strip_sql_dump_guard( basename( $name ), $body );
                    if ( '' !== $body ) {
                        $sql .= ( '' !== $sql && "\n" !== substr( $sql, -1 ) ? "\n" : '' ) . $body;
                    }
                }
            }
        } catch ( MainWP_Exception $e ) {
            throw $e;
        } catch ( \Throwable $e ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be opened.', 'mainwp' ), 'tar open: ' . $e->getMessage(), self::ERR_APPLY );
        }

        if ( '' !== $sql ) {
            return $sql;
        }
        throw new MainWP_Exception( esc_html__( 'The backup archive did not contain a database dump.', 'mainwp' ), 'no .sql in ' . basename( $path ), self::ERR_APPLY );
    }

    /**
     * Extract a zip archive into the temp directory.
     *
     * @param string $path Zip path.
     *
     * @throws MainWP_Exception On a missing extension or unreadable archive.
     *
     * @return void
     */
    private function extract_zip( string $path ): void {
        if ( ! class_exists( '\ZipArchive' ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the zip extension to read this backup.', 'mainwp' ), 'ZipArchive missing', self::ERR_UNSUPPORTED );
        }

        $zip = new \ZipArchive();
        if ( true !== $zip->open( $path ) ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be opened.', 'mainwp' ), 'zip open: ' . basename( $path ), self::ERR_APPLY );
        }

        $total = 0;
        $free  = function_exists( 'disk_free_space' ) ? disk_free_space( $this->temp_dir ) : false;
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $name = (string) $zip->getNameIndex( $i );
            if ( $this->has_unsafe_entry_name( $name ) ) {
                $zip->close();
                throw new MainWP_Exception( esc_html__( 'A backup archive contains an unsafe file path and cannot be extracted.', 'mainwp' ), 'zip traversal entry: ' . $name, self::ERR_APPLY );
            }
            // ZipArchive::extractTo() normalizes the name (empty and . segments go), then drops every segment up to a
            // directory name ending in a dot, so release../index.php would land on index.php and the test restore would
            // check the wrong tree. Backslash separates segments only on Windows. A directory entry keeps its
            // trailing separator, so its last segment counts too (a./ would become an empty name and fail mid-extraction).
            $segments = preg_split( '\\' === DIRECTORY_SEPARATOR ? '#[\\\\/]#' : '#/#', $name );
            $dirs     = array_diff( $segments, array( '', '.' ) );
            if ( '' !== end( $segments ) ) {
                array_pop( $dirs );
            }
            if ( preg_grep( '#\.$#D', $dirs ) ) {
                $zip->close();
                throw new MainWP_Exception( esc_html__( 'A backup archive could not be extracted.', 'mainwp' ), 'zip entry the extractor would move: ' . $name, self::ERR_APPLY );
            }
            // statIndex() answers false on an entry whose header will not read.
            // Counting that as zero would understate the archive and let the
            // space guard pass on an archive nobody can size, so refuse it.
            $stat = $zip->statIndex( $i );
            if ( ! is_array( $stat ) || ! isset( $stat['size'] ) ) {
                $zip->close();
                throw new MainWP_Exception( esc_html__( 'A backup archive could not be read.', 'mainwp' ), 'zip stat entry: ' . $name, self::ERR_APPLY );
            }
            $total += (int) $stat['size'];
            if ( is_float( $free ) && $free < $total + 64 * MB_IN_BYTES ) {
                $zip->close();
                throw new MainWP_Exception( esc_html__( 'The test-restore sandbox does not have enough free space to extract the archive.', 'mainwp' ), 'zip extract free space: ' . basename( $path ), self::ERR_UNSUPPORTED );
            }
        }

        // A false here is a failed extraction, not a warning: dropping it let the
        // sandbox report a verified restore over an empty directory.
        $extracted = $zip->extractTo( untrailingslashit( $this->temp_dir ) );
        $zip->close();
        if ( ! $extracted ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be extracted.', 'mainwp' ), 'zip extract: ' . basename( $path ), self::ERR_APPLY );
        }
    }

    /**
     * Extract a tar archive into the temp directory.
     *
     * @param string $path Tar path (tar/tar.gz/tar.bz2).
     *
     * @throws MainWP_Exception On a missing extension or unreadable archive.
     *
     * @return void
     */
    private function extract_tar( string $path ): void {
        if ( ! class_exists( '\PharData' ) ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox needs the phar extension to read this backup.', 'mainwp' ), 'PharData missing', self::ERR_UNSUPPORTED );
        }

        $readable = $this->phar_readable_path( $path );
        try {
            $phar  = $this->validated_tar( $readable );
            $total = 0;
            $free  = function_exists( 'disk_free_space' ) ? disk_free_space( $this->temp_dir ) : false;
            foreach ( $this->tar_listing( $phar ) as list( $name, $is_dir ) ) {
                if ( $this->has_unsafe_entry_name( $name ) ) {
                    throw new MainWP_Exception( esc_html__( 'A backup archive contains an unsafe file path and cannot be extracted.', 'mainwp' ), 'tar traversal entry: ' . $name, self::ERR_APPLY );
                }
                $key    = $this->tar_comparison_name( $name, $is_dir );
                $total += $is_dir ? 0 : $this->tar_payloads[ $key ]['size'];
                if ( is_float( $free ) && $free < $total + 64 * MB_IN_BYTES ) {
                    throw new MainWP_Exception( esc_html__( 'The test-restore sandbox does not have enough free space to extract the archive.', 'mainwp' ), 'tar extract free space: ' . basename( $path ), self::ERR_UNSUPPORTED );
                }
            }
            if ( ! $phar->extractTo( untrailingslashit( $this->temp_dir ), null, true ) ) {
                throw new MainWP_Exception( esc_html__( 'A backup archive could not be extracted.', 'mainwp' ), 'tar extract: ' . basename( $path ), self::ERR_APPLY );
            }
        } catch ( MainWP_Exception $e ) {
            throw $e;
        } catch ( \Throwable $e ) {
            throw new MainWP_Exception( esc_html__( 'A backup archive could not be extracted.', 'mainwp' ), 'tar extract: ' . $e->getMessage(), self::ERR_APPLY );
        }
    }

    /**
     * PharData can extract members its iterator never lists, and it reads several header
     * spellings differently from a tar tool, so the two can disagree on where a member starts.
     * Accept only the header shapes the Child writer produces (ustar magic, plain octal numbers,
     * regular files, directories and GNU long names), check every member name, and require the
     * walk and PharData's listing to agree before extraction or SQL member access.
     *
     * @param string $plain Uncompressed archive path.
     * @throws MainWP_Exception On unsafe, malformed, unsupported or unlisted members, or names over the size limit.
     * @return \PharData Archive with a complete, validated listing.
     */
    private function validated_tar( string $plain ): \PharData { // phpcs:ignore Generic.Metrics.CyclomaticComplexity -- one bounded header walk over the accepted shapes.
        $this->tar_payloads = array();
        $unreadable         = new MainWP_Exception( esc_html__( 'A backup archive could not be read.', 'mainwp' ), 'tar malformed, truncated or unsupported header or entry', self::ERR_APPLY );
        $stream             = fopen( $plain, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- inspect headers without extracting members.
        if ( false === $stream ) {
            throw $unreadable;
        }
        // Over the budget is a size limit, not damage, so it must not suggest a new backup that would fail the same way.
        $name_limit = new MainWP_Exception( esc_html__( 'Test restore name size limit exceeded while checking backup archive headers.', 'mainwp' ), 'tar name size limit exceeded', self::ERR_APPLY );
        $limits     = $this->tar_walk_limits();
        $members    = array();
        $prefixed   = array();
        $dirs       = array();
        $ancestors  = array();
        $long_name  = null;
        $count      = 0;
        $name_bytes = 0;
        try {
            $stat = fstat( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- bound every header and payload by the actual file length.
            if ( false === $stat ) {
                throw $unreadable;
            }
            $length = $stat['size'];
            // The Child writer can end at a complete member boundary without zero markers.
            while ( ftell( $stream ) < $length ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- bounded sequential header scan.
                $header = fread( $stream, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- fixed-size tar header.
                if ( false === $header || 512 !== strlen( $header ) ) {
                    throw $unreadable;
                }
                if ( str_repeat( "\0", 512 ) === $header ) {
                    break;
                }
                // The Child restorer's entry limit; here every header counts, long-name records included.
                if ( ++$count > $limits['entries'] ) {
                    throw $unreadable;
                }
                $checksum = $this->tar_header_number( substr( $header, 148, 8 ) );
                $check    = substr_replace( $header, '        ', 148, 8 );
                $unsigned = array_sum( unpack( 'C*', $check ) );
                $signed   = array_sum( unpack( 'c*', $check ) );
                $size     = $this->tar_header_number( substr( $header, 124, 12 ) );
                if ( null === $checksum || ( $checksum !== $unsigned && $checksum !== $signed ) || null === $size || 'ustar' !== substr( $header, 257, 5 ) ) {
                    throw $unreadable;
                }
                $remaining = $length - ftell( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- prevent seeks beyond a truncated payload.
                $padding   = ( 512 - $size % 512 ) % 512;
                // PharData keeps sizes and their 512-byte rounding in 32 bits, so a larger member would be read as a shorter one.
                if ( $size > 4294966784 || $size > $remaining || $padding > $remaining - $size ) {
                    throw $unreadable;
                }
                $type = $header[156];
                if ( 'L' === $type ) {
                    // PharData takes a second long-name record as the member the first one names.
                    if ( null !== $long_name || $size < 1 || $size > 65536 ) {
                        throw $unreadable;
                    }
                    // PharData keeps the whole declared payload, so it is charged before it is read.
                    $name_bytes += $size;
                    if ( $name_bytes > $limits['name_bytes'] ) {
                        throw $name_limit;
                    }
                    $payload = '';
                    $unread  = $size;
                    while ( $unread > 0 ) {
                        $chunk = fread( $stream, min( 8192, $unread ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- only bounded name metadata is read.
                        if ( false === $chunk || '' === $chunk ) {
                            throw $unreadable;
                        }
                        $payload .= $chunk;
                        $unread  -= strlen( $chunk );
                    }
                    // The Child writer declares the name alone and GNU tar adds one NUL. Bytes after an earlier NUL
                    // would sit in PharData's memory behind a shorter name the listing shows.
                    $nul = strpos( $payload, "\0" );
                    if ( false !== $nul && $nul < $size - 1 ) {
                        throw $unreadable;
                    }
                    $long_name = false === $nul ? $payload : substr( $payload, 0, $nul );
                    if ( '' === $long_name ) {
                        throw $unreadable;
                    }
                    $skip = $padding;
                } elseif ( in_array( $type, array( '0', "\0", '5' ), true ) ) {
                    // PharData reads no directory payload, so a declared one would be parsed as headers.
                    if ( '5' === $type && $size > 0 ) {
                        throw $unreadable;
                    }
                    $skip   = $size + $padding;
                    $field  = explode( "\0", substr( $header, 0, 100 ), 2 )[0];
                    $prefix = null === $long_name ? explode( "\0", substr( $header, 345, 155 ), 2 )[0] : '';
                    $name   = null !== $long_name ? $long_name : ( '' === $prefix ? $field : $prefix . '/' . $field );
                    if ( $this->has_unsafe_entry_name( $name ) ) {
                        throw new MainWP_Exception( esc_html__( 'A backup archive contains an unsafe file path and cannot be extracted.', 'mainwp' ), 'tar traversal entry: ' . $name, self::ERR_APPLY );
                    }
                    $is_dir                     = '5' === $type;
                    $key                        = $this->tar_comparison_name( $name, $is_dir );
                    $this->tar_payloads[ $key ] = array(
                        'offset' => ftell( $stream ), // phpcs:ignore WordPress.WP.AlternativeFunctions -- validated payload start.
                        'size'   => $size,
                    );
                    // Charged per header before duplicates merge, as PharData allocates them.
                    if ( null === $long_name ) {
                        $name_bytes += strlen( $name );
                        if ( $name_bytes > $limits['name_bytes'] ) {
                            throw $name_limit;
                        }
                    }
                    // PharData creates every parent a member implies. A parent with its own header, or one already
                    // recorded, has had its parents recorded.
                    $parent = $key;
                    $cut    = strrpos( $parent, '/' );
                    while ( false !== $cut && $cut > 0 ) {
                        $parent = substr( $parent, 0, $cut );
                        if ( isset( $ancestors[ $parent ] ) || isset( $dirs[ $parent ] ) ) {
                            break;
                        }
                        $name_bytes += $cut;
                        if ( $name_bytes > $limits['name_bytes'] ) {
                            throw $name_limit;
                        }
                        $ancestors[ $parent ] = true;
                        $cut                  = strrpos( $parent, '/' );
                    }
                    if ( isset( $members[ $key ] ) ) {
                        // PharData keeps one entry per name, so a file and a directory sharing one would drop a member.
                        if ( isset( $dirs[ $key ] ) !== $is_dir ) {
                            throw $unreadable;
                        }
                        ++$members[ $key ];
                        if ( '' === $prefix ) {
                            unset( $prefixed[ $key ] );
                        }
                    } else {
                        $members[ $key ] = 1;
                        if ( $is_dir ) {
                            $dirs[ $key ] = true;
                        }
                        if ( '' !== $prefix ) {
                            $prefixed[ $key ] = true;
                        }
                    }
                    $long_name = null;
                } else {
                    // Links, pax records and other GNU records: the Child never writes them, and PharData reads several of them differently.
                    throw $unreadable;
                }
                if ( 0 !== fseek( $stream, $skip, SEEK_CUR ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- skip file payloads without reading them.
                    throw $unreadable;
                }
            }
            if ( null !== $long_name ) {
                throw $unreadable;
            }
        } finally {
            fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- paired with the header stream.
        }
        try {
            $phar = new \PharData( $plain );
            foreach ( $this->tar_listing( $phar ) as list( $listed, $is_dir ) ) {
                $key = $this->tar_comparison_name( $listed, $is_dir );
                if ( ! $is_dir && ! isset( $this->tar_payloads[ $key ] ) ) {
                    throw $unreadable;
                }
                // PharData adds the parents of a member itself, so a listed directory without a header must lead to a
                // walked member; every listed file needs a header, and a listed name keeps the walk's kind.
                if ( $is_dir ? ! isset( $dirs[ $key ] ) && ! isset( $ancestors[ $key ] ) : ! isset( $members[ $key ] ) ) {
                    throw $unreadable;
                }
                if ( isset( $members[ $key ] ) && isset( $dirs[ $key ] ) !== $is_dir ) {
                    throw $unreadable;
                }
                unset( $members[ $key ] );
            }
        } catch ( \Throwable $e ) {
            throw $unreadable;
        }
        if ( ! empty( $members ) ) {
            if ( array_diff_key( $members, $prefixed ) ) {
                throw $unreadable;
            }
            $missing = array_sum( $members );
            $first   = (string) array_key_first( $members );
            // Keep a readable label even if a filename contains invalid UTF-8.
            $label = wp_json_encode( $first, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            $label = is_string( $label ) ? substr( $label, 1, -1 ) : '?';
            throw new MainWP_Exception(
                sprintf(
                    /* translators: 1: number of unreadable paths, 2: first unreadable path. */
                    esc_html__( 'This backup was made by an earlier beta and stores %1$s that this version cannot read, so it cannot be test-restored. The first one is %2$s. Backups made from now on are not affected.', 'mainwp' ),
                    1 === $missing ? esc_html__( 'one long path', 'mainwp' ) : esc_html(
                        sprintf(
                            /* translators: %s: number of unreadable paths. */
                            _n( '%s long path', '%s long paths', $missing, 'mainwp' ),
                            number_format_i18n( $missing )
                        )
                    ),
                    esc_html( $label )
                ),
                'tar unlisted members: ' . $missing,
                self::ERR_APPLY
            );
        }
        return $phar;
    }

    /**
     * PharData's listing, parents included, as it would extract the archive.
     *
     * @param \PharData $phar Archive.
     * @throws \RuntimeException When a member name contains a NUL byte.
     * @return \Generator<array{0: string, 1: bool}> Listed path and whether it is a directory.
     */
    protected function tar_listing( \PharData $phar ): \Generator {
        $pathname_only = (bool) preg_grep( '/\?/', array_keys( $this->tar_payloads ) );
        if ( $pathname_only ) {
            $phar->setFlags( ( $phar->getFlags() & ~\FilesystemIterator::CURRENT_MODE_MASK ) | \FilesystemIterator::CURRENT_AS_PATHNAME );
        }
        $iterator = new \RecursiveIteratorIterator( $phar, \RecursiveIteratorIterator::SELF_FIRST );
        foreach ( $iterator as $file ) {
            $name = $iterator->getSubPathname();
            if ( false !== strpos( $name, "\0" ) ) {
                throw new \RuntimeException( 'Unreadable TAR member name.' );
            }
            $info = $pathname_only ? $iterator->getInnerIterator() : $file;
            yield array( $name, $info->isDir() );
        }
    }

    /**
     * Header walk bounds, shared with the Child restore so both accept the same archives: the Child
     * restorer's entry limit, and 256 name bytes per entry (the longest ustar name without a GNU
     * long-name record) for the memory that grows with name length.
     *
     * @return array{entries: int, name_bytes: int}
     */
    protected function tar_walk_limits(): array {
        return array(
            'entries'    => 2000000,
            'name_bytes' => 512000000,
        );
    }

    /**
     * Phar URLs normalize leading dot components, slashes and directory suffixes.
     *
     * @param string $name Archive member name.
     * @param bool   $dir  Whether the member is a directory.
     * @return string Comparable name.
     */
    private function tar_comparison_name( string $name, bool $dir ): string {
        $name = str_replace( '\\', '/', $name );
        while ( 0 === strpos( $name, './' ) ) {
            $name = substr( $name, 2 );
        }
        return $dir ? rtrim( $name, '/' ) : $name;
    }

    /**
     * Read a numeric header field only in the spelling PharData reads the same way: optional
     * leading spaces, octal digits, then NUL or space padding. Base-256 or a leading NUL would be
     * read as a different number by PharData, so the walk and the extractor would disagree on
     * where the next header starts.
     *
     * @param string $field Raw numeric header field.
     * @return int|null Nonnegative value, or null for any other spelling or an overflowing value.
     */
    private function tar_header_number( string $field ): ?int {
        if ( 1 !== preg_match( '/^ *([0-7]+)[ \0]*$/D', $field, $match ) ) {
            return null;
        }
        $number = 0;
        for ( $i = 0, $length = strlen( $match[1] ); $i < $length; ++$i ) {
            $digit = (int) $match[1][ $i ];
            if ( $number > intdiv( PHP_INT_MAX - $digit, 8 ) ) {
                return null;
            }
            $number = $number * 8 + $digit;
        }
        return $number;
    }

    /**
     * Give PharData a short, uncompressed tar path it can read reliably.
     *
     * @param string $path Staged archive path.
     *
     * @throws MainWP_Exception When the host cannot prepare a readable alias.
     *
     * @return string Readable archive path.
     */
    private function phar_readable_path( string $path ): string {
        $basename = basename( $path );
        $gzip     = MainWP_Utility::ends_with( strtolower( $basename ), '.tar.gz' );
        $bzip     = MainWP_Utility::ends_with( strtolower( $basename ), '.tar.bz2' );
        $dot      = strpos( $basename, '.' );

        // Phar scans from the first dot and refuses a tail of 50 or more bytes.
        if ( ! $gzip && ! $bzip && ( ! MainWP_Utility::ends_with( strtolower( $basename ), '.tar' ) || false === $dot || strlen( $basename ) - $dot < 50 ) ) {
            return $path;
        }

        // An alias inside temp_dir would count as a successfully extracted file.
        $alias_dir     = untrailingslashit( $this->temp_dir ) . '-phar/';
        $resolved_path = realpath( $path );
        $alias_key     = wp_normalize_path( false === $resolved_path ? $path : $resolved_path );
        $alias         = $alias_dir . substr( sha1( $alias_key ), 0, 12 ) . '.tar';
        if ( is_file( $alias ) && filesize( $alias ) > 0 ) {
            return $alias;
        }
        $private_alias = MainWP_Backup_Private_Root::staging_dir( 'test-restore', basename( untrailingslashit( $this->temp_dir ) ) . '-phar' );
        if ( is_wp_error( $private_alias ) ) {
            throw new MainWP_Exception( esc_html( $private_alias->get_error_message() ), null, MainWP_Backup_Error_Codes::ERR_PRIVATE_ROOT_UNAVAILABLE );
        }
        $this->protect_parent();

        // Budget each slab separately so decompression leaves the reserve for other uploads.
        $space_reserve = 64 * MB_IN_BYTES;
        $space_slab    = 64 * MB_IN_BYTES;
        if ( ! $gzip && ! $bzip ) {
            if ( @link( $path, $alias ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- filesystems without hard links use the copy fallback.
                return $alias;
            }
            $free = function_exists( 'disk_free_space' ) ? disk_free_space( $alias_dir ) : false;
            if ( is_float( $free ) && $free < filesize( $path ) + $space_reserve ) {
                throw new MainWP_Exception( esc_html__( 'There is not enough free space to test this backup here.', 'mainwp' ), 'tar alias free space: ' . $basename, self::ERR_UNSUPPORTED );
            }
            if ( copy( $path, $alias ) ) {
                return $alias;
            }
            wp_delete_file( $alias );
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not copy this archive.', 'mainwp' ), 'tar alias copy: ' . $basename, self::ERR_UNSUPPORTED );
        }

        // PHP 8.4 can return empty entry streams from compressed PharData tars.
        $open  = $gzip ? 'gzopen' : 'bzopen';
        $read  = $gzip ? 'gzread' : 'bzread';
        $close = $gzip ? 'gzclose' : 'bzclose';
        if ( ! function_exists( $open ) || ! function_exists( $read ) || ! function_exists( $close ) ) {
            throw new MainWP_Exception( $gzip ? esc_html__( 'The test-restore sandbox needs the zlib extension to read this backup.', 'mainwp' ) : esc_html__( 'The test-restore sandbox needs the bzip2 extension to read this backup.', 'mainwp' ), 'tar decompression extension missing: ' . $basename, self::ERR_UNSUPPORTED );
        }
        $free = function_exists( 'disk_free_space' ) ? disk_free_space( $alias_dir ) : false;
        if ( is_float( $free ) && $free < $space_reserve + $space_slab ) {
            throw new MainWP_Exception( esc_html__( 'There is not enough free space to test this backup here.', 'mainwp' ), 'tar alias free space: ' . $basename, self::ERR_UNSUPPORTED );
        }
        $in = $open( $path, 'r' );
        if ( false === $in ) {
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not read this compressed archive.', 'mainwp' ), 'tar alias read: ' . $basename, self::ERR_UNSUPPORTED );
        }
        $out = fopen( $alias . '.tmp', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming decompression keeps archive bytes out of memory.
        if ( false === $out ) {
            $close( $in );
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not write its decompressed archive.', 'mainwp' ), 'tar alias write: ' . $basename, self::ERR_UNSUPPORTED );
        }

        $complete         = false;
        $written          = 0;
        $next_space_check = $space_slab;
        try {
            while ( true ) {
                // Cap the read to the slab remainder so no checkpoint can be stepped over.
                $chunk = $read( $in, min( 262144, $next_space_check - $written ) );
                if ( false === $chunk ) {
                    throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not decompress this archive.', 'mainwp' ), 'tar alias decompress: ' . $basename, self::ERR_APPLY );
                }
                if ( '' === $chunk ) {
                    break;
                }
                if ( strlen( $chunk ) !== fwrite( $out, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- streaming decompression.
                    throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not write its decompressed archive.', 'mainwp' ), 'tar alias write: ' . $basename, self::ERR_UNSUPPORTED );
                }
                $written += strlen( $chunk );
                if ( $written >= $next_space_check ) {
                    $free = function_exists( 'disk_free_space' ) ? disk_free_space( $alias_dir ) : false;
                    if ( is_float( $free ) && $free < $space_reserve + $space_slab ) {
                        throw new MainWP_Exception( esc_html__( 'There is not enough free space to test this backup here.', 'mainwp' ), 'tar alias free space: ' . $basename, self::ERR_UNSUPPORTED );
                    }
                    $next_space_check += $space_slab;
                }
            }
            $complete = true;
        } finally {
            $close( $in );
            fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- paired with the decompression output stream.
            if ( ! $complete ) {
                wp_delete_file( $alias . '.tmp' );
            }
        }

        if ( ! rename( $alias . '.tmp', $alias ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- only complete decompression results may be reused.
            wp_delete_file( $alias . '.tmp' );
            throw new MainWP_Exception( esc_html__( 'The test-restore sandbox could not finish preparing this archive.', 'mainwp' ), 'tar alias rename: ' . $basename, self::ERR_UNSUPPORTED );
        }
        return $alias;
    }

    /**
     * Whether an archive entry name is unsafe to extract: a `..` segment under either separator,
     * a leading separator with or without a drive letter, a NUL byte, or a stream wrapper. PHP's
     * own ZipArchive/PharData extractors already neutralise these on 7.4+; this is a
     * defense-in-depth check at the name level, refusing the whole archive rather than silently
     * skipping the entry. It follows the Child's validate_extract_path(), so a name the Child
     * restores (`jquery..min.js`, `C:notes.txt`) also passes a test restore.
     *
     * @param string $name Archive entry name.
     *
     * @return bool
     */
    private function has_unsafe_entry_name( string $name ): bool {
        if ( '' === $name ) {
            return false;
        }
        if ( false !== strpos( $name, '://' ) || false !== strpos( $name, "\0" ) ) {
            return true;
        }
        if ( 1 === preg_match( '#^([a-z]:)?[\\\\/]#i', $name ) ) {
            return true;
        }
        return in_array( '..', preg_split( '#[\\\\/]#', $name ), true );
    }

    /**
     * Write a single decompressed file into the temp directory.
     *
     * @param string $name  Basename.
     * @param string $bytes Contents.
     *
     * @return void
     */
    private function write_temp_file( string $name, string $bytes ): void {
        $target = $this->temp_dir . sanitize_file_name( $name );
        file_put_contents( $target, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing into the sandbox temp directory.
    }

    /**
     * Close the dedicated connection.
     *
     * @return void
     */
    private function close_connection(): void {
        if ( $this->mysqli instanceof \mysqli ) {
            @$this->mysqli->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- closing a possibly-broken connection.
            $this->mysqli = null;
        }
    }

    /**
     * Recursively remove a directory tree.
     *
     * @param string $dir Directory.
     *
     * @return void
     */
    private function remove_dir( string $dir ): void {
        // A restored archive can carry symlinks; following one would delete
        // files outside the sandbox, so links are removed, never walked.
        if ( is_link( untrailingslashit( $dir ) ) ) {
            wp_delete_file( untrailingslashit( $dir ) );
            return;
        }
        $entries = scandir( $dir );
        if ( false === $entries ) {
            return;
        }
        foreach ( $entries as $entry ) {
            if ( '.' === $entry || '..' === $entry ) {
                continue;
            }
            $path = $dir . $entry;
            if ( is_link( $path ) ) {
                wp_delete_file( $path );
            } elseif ( is_dir( $path ) ) {
                $this->remove_dir( trailingslashit( $path ) );
            } else {
                wp_delete_file( $path );
            }
        }
        @rmdir( untrailingslashit( $dir ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort removal of the now-empty sandbox temp directory.
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
