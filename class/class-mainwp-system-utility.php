<?php
/**
 * MainWP System Utility Helper
 *
 * @package MainWP/Dashboard
 */

namespace MainWP\Dashboard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, Generic.Metrics.CyclomaticComplexity -- Using cURL functions.

/**
 * Class MainWP_System_Utility
 *
 * @package MainWP\Dashboard
 */
class MainWP_System_Utility { // phpcs:ignore Generic.Classes.OpeningBraceSameLine.ContentAfterBrace -- NOSONAR.

    /**
     * Private static variable to hold the single instance of the class.
     *
     * @static
     *
     * @var mixed Default null
     */
    private static $instance = null;

    /**
     * Request-local contrast results for tag backgrounds.
     *
     * Keyed by normalized #rrggbb. Invalid colors are not stored.
     *
     * @static
     *
     * @var array
     */
    private static $tag_contrast_cache = array();

    /**
     * Method instance()
     *
     * Create a public static instance.
     *
     * @static
     * @return MainWP_Post_Handler
     */
    public static function instance() {
        if ( null === static::$instance ) {
            static::$instance = new self();
        }
        return static::$instance;
    }

    /**
     * Constructor.
     *
     * Run each time the class is called.
     *
     * @return void
     */
    public function __construct() {
        add_action( 'admin_init', array( &$this, 'admin_init' ) );
    }

    /**
     * Method admin_init().
     *
     * @return void
     */
    public function admin_init() {
        $current_month = gmdate( 'Y-m' );
        if ( get_option( 'mainwp_last_short_term_notice_purge' ) !== $current_month ) { // Run once per month.
            MainWP_Utility::purge_short_term_notices();
            update_option(
                'mainwp_last_short_term_notice_purge',
                $current_month,
                false
            );
        }
    }

    /**
     * Method get_class_name()
     *
     * Get Class Name.
     *
     * @return object
     */
    public static function get_class_name() {
        return __CLASS__;
    }

    /**
     * Method is_admin()
     *
     * Check if current user is an administrator.
     *
     * @return boolean True|False.
     */
    public static function is_admin() {

        /**
         * Current user global.
         *
         * @global string
         */
        global $current_user;
        if ( empty( $current_user->ID ) ) {
            return false;
        }

        if ( ( property_exists( $current_user, 'wp_user_level' ) && 10 === (int) $current_user->wp_user_level ) || ( isset( $current_user->user_level ) && 10 === (int) $current_user->user_level ) || static::current_user_has_role( 'administrator' ) ) {
            return true;
        }

        return false;
    }

    /**
     * Identify Team Control staff while preserving WordPress administrator access.
     *
     * @return bool
     */
    public static function is_team_control_staff(): bool {
        $user = wp_get_current_user();
        // Roles avoid the bridge's injected manage_options and legacy admin caps; Team Control exempts administrators.
        if ( empty( $user->ID ) || static::current_user_has_role( 'administrator', $user ) ) {
            return false;
        }
        foreach ( $user->roles as $role ) {
            if ( 0 === strpos( $role, 'mainwp_' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Method current_user_has_role()
     *
     * Check if the user has role.
     *
     * @param array|string $roles role or array of roles to check.
     * @param object|null  $user user check.
     *
     * @return bool true|false If the user is administrator (Level 10), return true, if not, return false.
     */
    public static function current_user_has_role( $roles, $user = null ) {

        if ( null === $user ) {
            $user = wp_get_current_user();
        }

        if ( empty( $user ) || empty( $user->ID ) ) {
            return false;
        }

        if ( is_string( $roles ) ) {
            $allowed_roles = array( $roles );
        } elseif ( is_array( $roles ) ) {
            $allowed_roles = $roles;
        } else {
            return false;
        }

        if ( array_intersect( $allowed_roles, $user->roles ) ) {
            return true;
        }

        return false;
    }

    /**
     * Method get_primary_backup()
     *
     * Get the external primary backup method, or false when native
     * backups are enabled.
     *
     * @return mixed False|string Primary backup method.
     */
    public static function get_primary_backup() {
        $enable_native_backups = MainWP_Backup_Settings::is_native_backups_enabled();
        $global_method         = false;
        if ( ! $enable_native_backups ) {
            $global_method = get_option( 'mainwp_primaryBackup', false );
        }
        return $global_method;
    }

    /**
     * Method get_notification_email()
     *
     * Check if user wants to recieve MainWP Notification Emails.
     *
     * @return mixed null|User Email Address.
     *
     * @uses \MainWP\Dashboard\MainWP_DB_Common::get_user_extension()
     */
    public static function get_notification_email() {
        return get_option( 'admin_email' );
    }

    /**
     * Method get_base_dir()
     *
     * Get the base upload directory.
     *
     * @return string basedir/
     */
    public static function get_base_dir() {
        $upload_dir = wp_upload_dir();

        return $upload_dir['basedir'] . DIRECTORY_SEPARATOR;
    }

    /**
     * Method get_icons_dir()
     *
     * Get MainWP icons directory,
     * if it doesn't exist create it.
     *
     * @return array $dir, $url
     */
    public static function get_icons_dir() {
        static::get_wp_file_system();

        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;

        $dirs = static::get_mainwp_dir();
        $dir  = $dirs[0] . 'icons' . DIRECTORY_SEPARATOR;
        $url  = $dirs[1] . 'icons/';
        if ( ! $wp_filesystem->exists( $dir ) ) {
            $wp_filesystem->mkdir( $dir, 0755 ); // MWP-1558: tightened from 0777 to WP convention; public-asset dir, blocks cross-tenant manipulation on shared hosting.
        }
        if ( ! $wp_filesystem->exists( $dir . 'index.php' ) ) {
            $wp_filesystem->touch( $dir . 'index.php' );
        }
        return array( $dir, $url );
    }

    /**
     * Method touch().
     *
     * If the file does not exist, it will be created.
     *
     * @param string $filename File name.
     */
    public static function touch( $filename ) {
        $hasWPFileSystem = static::get_wp_file_system();
        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;
        if ( $hasWPFileSystem && ! empty( $wp_filesystem ) ) {
            if ( ! $wp_filesystem->exists( $filename ) ) {
                $wp_filesystem->touch( $filename );
            }
        } elseif ( ! file_exists( $filename ) ) { //phpcs:ignore -- ok.
            touch( $filename ); //phpcs:ignore -- ok.
        }
    }

    /**
     * Method is_writable().
     *
     * @param string $file The file.
     */
    public static function is_writable( $file ) {
        $hasWPFileSystem = static::get_wp_file_system();
        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;

        $is_writable = true;
        if ( $hasWPFileSystem && ! empty( $wp_filesystem ) ) {
            if ( ! $wp_filesystem->is_writable( $file ) ) {
                $is_writable = false;
            }
        } elseif ( ! is_writable( $file ) ) { //phpcs:ignore -- ok.
            $is_writable = false;
        }
        return $is_writable;
    }

    /**
     * Method get_mainwp_dir()
     *
     * Get the MainWP directory,
     * if it doesn't exist create it.
     *
     * @param string|null $subdir mainwp sub diectories.
     * @param bool        $direct_access Return true if Direct access file system. Default: false.
     * @param array|null  $upload_dir Explicit uploads root for paths already stored in checkpoints.
     *
     * @return array $dir, $url
     */
    public static function get_mainwp_dir( $subdir = null, $direct_access = false, $upload_dir = null ) {
        static::get_wp_file_system();

        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;

        /**
         * Allow filtering the upload directory array used by MainWP.
         *
         * @since 5.4.1.
         *
         * @param array  $upload_dir Array of upload directory info (from wp_upload_dir()).
         * @param string $subdir      Optional. Sub Directory requested.
         * @param bool $direct_access Optional. Direct access.
         */
        $upload_dir = null === $upload_dir ? apply_filters( 'mainwp_get_wp_upload_dir', wp_upload_dir(), $subdir, $direct_access ) : $upload_dir;

        $dir = $upload_dir['basedir'] . DIRECTORY_SEPARATOR . 'mainwp' . DIRECTORY_SEPARATOR;
        $url = $upload_dir['baseurl'] . '/mainwp/';
        if ( ! $wp_filesystem->exists( $dir ) ) {
            $wp_filesystem->mkdir( $dir, 0755 ); // MWP-1558: tightened from 0777 to WP convention; closes cross-tenant pk/ substitution attack on shared hosting.
        }
        if ( ! $wp_filesystem->exists( $dir . 'index.php' ) ) {
            $wp_filesystem->touch( $dir . 'index.php' );
        }

        if ( ! empty( $subdir ) && ! stristr( $subdir, '..' ) ) {
            $newdir = $dir . $subdir . DIRECTORY_SEPARATOR;
            $url    = $url . $subdir . '/';

            if ( ! $wp_filesystem->exists( $newdir ) ) {
                // MWP-1558: 0750 for private (htaccess-protected) subdirs, 0755 for public-asset subdirs (icons, client-images, etc.).
                $wp_filesystem->mkdir( $newdir, $direct_access ? 0755 : 0750 );
            }

            if ( ! $wp_filesystem->exists( trailingslashit( $newdir ) . 'index.php' ) ) {
                $wp_filesystem->touch( trailingslashit( $newdir ) . 'index.php' );
            }
            if ( $direct_access ) {
                if ( $wp_filesystem->exists( trailingslashit( $newdir ) . '.htaccess' ) ) {
                    $wp_filesystem->delete( trailingslashit( $newdir ) . '.htaccess' );
                }
            } elseif ( ! $wp_filesystem->exists( trailingslashit( $newdir ) . '.htaccess' ) ) {
                    $wp_filesystem->put_contents( trailingslashit( $newdir ) . '.htaccess', 'deny from all' );
            }
            return array( $newdir, $url );
        }

        return array( $dir, $url );
    }

    /**
     * Method get_mainwp_sub_dir()
     *
     * Get the MainWP directory,
     * if it doesn't exist create it.
     *
     * @param string|null $subdir mainwp sub diectories.
     * @param bool        $direct_access Return true if Direct access file system. Default: false.
     *
     * @return string $dir mainwp sub-directory.
     */
    public static function get_mainwp_sub_dir( $subdir = null, $direct_access = false ) {
        $dirs = static::get_mainwp_dir( $subdir, $direct_access );
        return $dirs[0];
    }

    /**
     * Method get_download_dir()
     *
     * @param mixed $what What url.
     * @param mixed $filename File Name.
     *
     * @return string Download URL.
     */
    public static function get_download_url( $what, $filename ) {
        $specificDir = static::get_mainwp_specific_dir( $what );
        $mwpDir      = static::get_mainwp_dir();
        $mwpDir      = $mwpDir[0];
        $fullFile    = $specificDir . $filename;
        $query       = '?sig=' . static::get_download_sig( $fullFile ) . '&mwpdl=' . rawurlencode( str_replace( $mwpDir, '', $fullFile ) );

        /**
         * Filters the signed URL that child sites use to download a file from the Dashboard.
         *
         * The Dashboard serves the file on `init` (see MainWP_System::parse_init()), so the
         * signed query works on any front-end URL as well, e.g. home_url( '/' . $query ).
         * Useful when /wp-admin/ sits behind an access layer that child sites cannot pass,
         * such as an identity-aware proxy or an IP allowlist.
         *
         * @since 6.4.1
         *
         * @param string $url      Download URL. Default admin_url( $query ).
         * @param string $query    Signed query string, starting with '?sig='.
         * @param string $what     Download type, e.g. 'bulk'.
         * @param string $filename File name.
         */
        return apply_filters( 'mainwp_download_url', admin_url( $query ), $query, $what, $filename );
    }


    /**
     * Method get_download_sig()
     *
     * @param string     $fullFile File Name.
     * @param array|null $lock     Archive size and mtime at link issuance.
     *
     * @return string Sig Download URL.
     */
    public static function get_download_sig( $fullFile, ?array $lock = null ) {
        static::get_download_sig_upgrade_timestamp();
        $identity = static::get_download_file_identity( $fullFile );
        if ( false === $identity ) {
            return '';
        }

        $secret = static::get_or_create_filename_secret();
        if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/', $secret ) ) {
            return '';
        }

        $value = array(
            'version' => null === $lock ? 1 : 2,
            'root'    => $identity['root'],
            'path'    => $identity['path'],
            // A multi-GB archive on a slow connection can outlast 3 hours. Locked links also need a logged-in session with
            // site rights on every request; unlocked links work as bearer URLs, so they keep the short lifetime.
            'expires' => time() + ( null === $lock ? 3 * HOUR_IN_SECONDS : DAY_IN_SECONDS ),
        );
        if ( null !== $lock ) {
            $value['size']  = $lock['size'];
            $value['mtime'] = $lock['mtime'];
        }
        $value['mac'] = static::download_signature_mac( $value, $secret );

        return rawurlencode( wp_json_encode( $value ) );
    }


    /**
     * Method valid_download_sig()
     *
     * @param string $file File Name.
     * @param string $sig download.
     *
     * @return bool true|false.
     */
    public static function valid_download_sig( $file, $sig ) {
        $upgrade_timestamp = static::get_download_sig_upgrade_timestamp();
        if ( ! is_string( $sig ) || '' === $sig ) {
            return false;
        }

        $value    = json_decode( rawurldecode( $sig ), true );
        $identity = static::get_download_file_identity( $file );
        if ( ! is_array( $value ) || false === $identity ) {
            return false;
        }

        if ( array_key_exists( 'version', $value ) ) {
            if ( ! in_array( $value['version'], array( 1, 2 ), true ) || ! isset( $value['root'], $value['path'], $value['expires'], $value['mac'] ) ||
                ! is_string( $value['root'] ) || ! is_string( $value['path'] ) || ! is_int( $value['expires'] ) ||
                ! is_string( $value['mac'] ) || ! preg_match( '/^[a-f0-9]{64}$/', $value['mac'] ) ||
                $value['expires'] <= time() || $identity['root'] !== $value['root'] || $identity['path'] !== $value['path'] ) {
                return false;
            }
            if ( 2 === $value['version'] && ( ! is_int( $value['size'] ?? null ) || ! is_int( $value['mtime'] ?? null ) ) ) {
                return false;
            }

            $secret = static::get_or_create_filename_secret();
            if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/', $secret ) ) {
                return false;
            }
            return hash_equals( static::download_signature_mac( $value, $secret ), $value['mac'] );
        }

        // Legacy links retain their transient expiry, but cannot outlive the upgrade drain.
        if ( $upgrade_timestamp + 3 * HOUR_IN_SECONDS <= time() ||
            ! isset( $value['sig'], $value['key_value'], $value['hash_key'] ) ||
            ! is_string( $value['sig'] ) || ! is_string( $value['key_value'] ) || ! is_string( $value['hash_key'] ) ||
            '' === $value['key_value'] || '' === $value['hash_key'] || md5( filesize( $file ) ) !== $value['sig'] ) {
            return false;
        }

        $secure_key = get_site_transient( 'mainwp_fdl_' . wp_hash( $value['key_value'] ) );
        return is_string( $secure_key ) && '' !== $secure_key && hash_equals( $secure_key, $value['hash_key'] );
    }

    /**
     * Preserve the original signed fields and order for links already issued.
     *
     * @param array  $value  Signature fields.
     * @param string $secret Filename secret.
     * @return string Calculated MAC.
     */
    private static function download_signature_mac( array $value, string $secret ): string {
        $fields = array( $value['version'], $value['root'], $value['path'], $value['expires'] );
        if ( 2 === $value['version'] ) {
            $fields[] = $value['size'];
            $fields[] = $value['mtime'];
        }
        return hash_hmac( 'sha256', wp_json_encode( $fields ), $secret );
    }

    /**
     * Start the upgrade drain once, on the first signature issue or validation.
     *
     * @return int Upgrade timestamp.
     */
    private static function get_download_sig_upgrade_timestamp() {
        add_option( 'mainwp_download_sig_upgrade_timestamp', time(), '', false );
        return (int) get_option( 'mainwp_download_sig_upgrade_timestamp' );
    }

    /**
     * Bind MainWP files to their resolved relative path, and custom files to an absolute path.
     *
     * @param string $file File path.
     * @return array|false Root and path, or false for an unresolved file.
     */
    private static function get_download_file_identity( $file ) {
        if ( ! is_string( $file ) || '' === $file || false !== strpos( $file, "\0" ) || ! is_file( $file ) ) {
            return false;
        }

        // Backslash is a filename character on POSIX.
        $normalize_separators = '\\' === DIRECTORY_SEPARATOR;

        $file = $normalize_separators ? wp_normalize_path( $file ) : $file;
        $dirs = static::get_mainwp_dir();
        $root = trailingslashit( $normalize_separators ? wp_normalize_path( $dirs[0] ) : $dirs[0] );
        if ( 0 === strpos( $file, $root ) ) {
            return array(
                'root' => 'mainwp',
                'path' => substr( $file, strlen( $root ) ),
            );
        }

        $absolute = realpath( $file );
        if ( false === $absolute ) {
            return false;
        }
        return array(
            'root' => 'absolute',
            'path' => $normalize_separators ? wp_normalize_path( $absolute ) : $absolute,
        );
    }

    /**
     * Method get_mainwp_specific_dir()
     *
     * Get MainWP Specific directory,
     * if it doesn't exist create it.
     *
     * Update .htaccess.
     *
     * @param null $dir Current MainWP directory.
     *
     * @return string $newdir
     */
    public static function get_mainwp_specific_dir( $dir = null ) { // phpcs:ignore -- NOSONAR - complex.
        // Pinned to the userid-0 root. Every existing install's private
        // files (encryption keys under pk/, backup staging) live there
        // because single-user mode was the only shipped mode; keying this
        // off is_single_user() would let arming multi-user mode (the
        // mainwp_is_single_user filter) silently reparent key storage to
        // a per-user path and orphan the existing files.
        $userid = 0;

        $hasWPFileSystem = static::get_wp_file_system();

        global $wp_filesystem;

        $dirs = static::get_mainwp_dir();

        $userdir = $dirs[0] . $userid;
        $newdir  = $userdir;

        if ( '/' === $dir || null === $dir ) {
            $newdir .= DIRECTORY_SEPARATOR;
        } else {
            $newdir .= DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR;
        }

        if ( $hasWPFileSystem && ! empty( $wp_filesystem ) ) {

            // need to check user dir first.
            if ( ! $wp_filesystem->is_dir( $userdir ) ) {
                $wp_filesystem->mkdir( $userdir, 0750 ); // MWP-1558: tightened from 0777; per-user backup root.
            }

            if ( ! $wp_filesystem->is_dir( $newdir ) ) {
                $wp_filesystem->mkdir( $newdir, 0750 ); // MWP-1558: tightened from 0777; per-user backup subdir.
            }

            if ( ! empty( $dirs[0] ) . $userid && ! $wp_filesystem->exists( trailingslashit( $dirs[0] . $userid ) . '.htaccess' ) ) {
                $file_htaccess = trailingslashit( $dirs[0] . $userid ) . '.htaccess';
                $wp_filesystem->put_contents( $file_htaccess, 'deny from all' );
            }
        } else {

            // need to check user dir first.
            if ( ! file_exists( $userdir ) ) {
                mkdir( $userdir, 0750, true ); // MWP-1558: tightened from 0777. NOSONAR - @newdir is valid.
            }

            if ( ! file_exists( $newdir ) ) {
                mkdir( $newdir, 0750, true ); // MWP-1558: tightened from 0777. NOSONAR - @newdir is valid.
            }

            if ( ! empty( $dirs[0] ) . $userid && ! file_exists( trailingslashit( $dirs[0] . $userid ) . '.htaccess' ) ) {
                $file = fopen( trailingslashit( $dirs[0] . $userid ) . '.htaccess', 'w+' );
                fwrite( $file, 'deny from all' );
                fclose( $file );
            }
        }

        return $newdir;
    }

    /**
     * Method get_mainwp_specific_url()
     *
     * Get MainWP specific URL.
     *
     * @param mixed $dir MainWP Directory.
     *
     * @return string MainWP URL.
     */
    public static function get_mainwp_specific_url( $dir ) {
        // Pinned to the userid-0 root for the same reason as
        // get_mainwp_specific_dir(): the private-files location must not
        // move when multi-user mode is armed.
        $userid = 0;
        $dirs   = static::get_mainwp_dir();

        return $dirs[1] . $userid . '/' . $dir . '/';
    }

    /**
     * Method get_or_create_filename_secret()
     *
     * Return a stable per-install secret used to derive opaque private filenames
     * for sensitive files under wp-content/uploads/mainwp/. Generated once per
     * install and persisted as a plain wp_option (autoload off).
     *
     * Storage rationale: the secret is stored as a plain wp_option rather than
     * via MainWP_Keys_Manager::update_key_value(). The Keys_Manager would store
     * the key file inside the very pk/ directory whose filenames this secret
     * protects, defeating the purpose. The plaintext-in-DB trade-off is
     * acceptable because the threat model targets external URL guessing only;
     * a database read primitive that retrieves this secret would also retrieve
     * the encrypted privkey ciphertext it would be used to locate.
     *
     * @return string 64-character hex secret (256 bits of entropy).
     */
    public static function get_or_create_filename_secret() {
        // Use site-option storage so the secret is network-wide on multisite (consistent across blogs)
        // and falls through to get_option() on single-site. Matches MainWP_Install's pattern for network state.
        $secret = get_site_option( 'mainwp_private_filename_secret' );
        if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/', $secret ) ) {
            $candidate = bin2hex( random_bytes( 32 ) );
            // add_site_option is atomic at the DB layer: only one concurrent writer wins.
            // Losing requests re-read so all callers see the same secret. Prevents a race where
            // two concurrent first-upgrade requests would both generate (and write) different
            // secrets, breaking subsequent filename derivations done by the losing request.
            if ( add_site_option( 'mainwp_private_filename_secret', $candidate ) ) {
                $secret = $candidate;
            } else {
                $secret = get_site_option( 'mainwp_private_filename_secret' );
            }
        }
        return $secret;
    }

    /**
     * Method get_private_filename()
     *
     * Compute the opaque filename for a private file under a wp-content/uploads/mainwp/
     * subdirectory. Replaces predictable patterns like 'mainwp_priv_encrypt_keys_<site_id>'
     * with HMAC-SHA256 derivations that are not externally enumerable.
     *
     * Filenames are deterministic per install: the same (subdir, key, purpose)
     * always yields the same output. Different subdir or purpose values produce
     * independent filename spaces with no cross-collision.
     *
     * @param string $subdir  Subdirectory under mainwp/ (e.g., 'pk', 'cookies').
     * @param string $key     Internal identifier (e.g., site_id, cookie salt).
     * @param string $purpose Domain separator to prevent cross-subdir filename collisions.
     *
     * @return string 64-character hex filename.
     */
    public static function get_private_filename( $subdir, $key, $purpose ) {
        $secret = static::get_or_create_filename_secret();
        return hash_hmac( 'sha256', $subdir . ':' . $purpose . ':' . $key, $secret );
    }

    /**
     * Method get_mainwp_dir_allow_access()
     *
     * Get MainWP specific sub folder allow access.
     *
     * @param mixed $sub_dir MainWP Sub Directory.
     */
    public static function get_mainwp_dir_allow_access( $sub_dir ) {
        $dirs = static::get_mainwp_dir( $sub_dir, false );
        if ( $dirs ) {
            static::get_wp_file_system();
            global $wp_filesystem;
            if ( $wp_filesystem ) {
                // to fix issue of do not allow access.
                $newdir  = $dirs[0];
                $content = "Order allow,deny\r\nAllow from all";
                // check if the htaccess is deny access all.
                if ( $wp_filesystem->exists( trailingslashit( $newdir ) . '.htaccess' ) ) {
                    if ( $wp_filesystem->size( trailingslashit( $newdir ) . '.htaccess' ) < 25 ) { // 25 bytes: deny from all.
                        // update the htaccess file to allow direct access.
                        $wp_filesystem->put_contents( trailingslashit( $newdir ) . '.htaccess', $content );
                    }
                } else {
                    // update the htaccess file to allow direct access.
                    $wp_filesystem->put_contents( trailingslashit( $newdir ) . '.htaccess', $content );
                }
            }
        }
        return $dirs;
    }


    /**
     * Method get_wp_file_system()
     *
     * Get WP file system & define Global Variable FS_METHOD.
     *
     * @return boolean $init True.
     */
    public static function get_wp_file_system() {

        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;

        if ( empty( $wp_filesystem ) ) {
            ob_start();
            if ( file_exists( ABSPATH . '/wp-admin/includes/screen.php' ) ) {
                include_once ABSPATH . '/wp-admin/includes/screen.php'; // NOSONAR - WP compatible.
            }
            if ( file_exists( ABSPATH . '/wp-admin/includes/template.php' ) ) {
                include_once ABSPATH . '/wp-admin/includes/template.php'; // NOSONAR - WP compatible.
            }
            include_once ABSPATH . 'wp-admin/includes/file.php'; // NOSONAR - WP compatible.

            if ( ! function_exists( 'wp_create_nonce' ) ) {
                include_once ABSPATH . WPINC . '/pluggable.php'; // NOSONAR - WP compatible.
            }

            $creds = request_filesystem_credentials( 'test' );
            ob_end_clean();
            if ( empty( $creds ) ) {

                /**
                 * Define WordPress File system.
                 *
                 * @const ( bool ) Default: true
                 * @source https://code-reference.mainwp.com/classes/MainWP.Dashboard.MainWP_System_Utility.html
                 */
                define( 'FS_METHOD', 'direct' );
            }
            $init = \WP_Filesystem( $creds );
        } else {
            $init = true;
        }

        return $init;
    }

    /**
     * Method can_edit_website()
     *
     * Check if current user can edit Child Site.
     *
     * @param mixed $website Child Site.
     *
     * @return mixed true|false|userid
     *
     * @uses \MainWP\Dashboard\MainWP_System::is_single_user()
     */
    public static function can_edit_website( &$website ) {
        if ( empty( $website ) ) {
            return false;
        }

        if ( MainWP_System::instance()->is_single_user() ) {
            return true;
        }

        /**
         * Current user global.
         *
         * @global string
         */
        global $current_user;

        // Cron and REST run with no current user; ID 0 must never match a userid-0 row.
        $current_id = (int) $current_user->ID;

        return $current_id > 0 && (int) $website->userid === $current_id;
    }

    /**
     * Gets site tags
     *
     * @param array $item Array containing child site data.
     * @param bool  $client_tag It is client tags or not.
     *
     * @return mixed Single Row Classes Item.
     */
    public static function get_site_tags( $item, $client_tag = false ) { // phpcs:ignore -- NOSONAR - complex.

        if ( ! is_array( $item ) || ! isset( $item['wpgroups'] ) ) {
            return '';
        }

        $href = 'admin.php?page=managesites&g=';
        if ( $client_tag ) {
            $href = 'admin.php?page=ManageClients&tags=';
        }

        $tags_labels = '';

        if ( isset( $item['wpgroups'] ) && ! empty( $item['wpgroups'] ) ) {
            $tags = self::get_tag_chips(
                $item['wpgroups'],
                isset( $item['wpgroupids'] ) ? $item['wpgroupids'] : '',
                isset( $item['wpgroups_colors'] ) ? $item['wpgroups_colors'] : null,
                $client_tag
            );

            foreach ( $tags as $tag ) {
                $tags_labels .= self::get_site_tag_label( trim( $tag['name'] ), $tag['id'], $href, $tag['color'] );
            }
        }
        return $tags_labels;
    }

    /**
     * Gets site tags
     *
     * @param array $item Array containing child site data.
     *
     * @return mixed Single Row Classes Item.
     */
    public static function get_site_tags_belong( $item ) { // phpcs:ignore -- NOSONAR - complex.

        if ( ! is_array( $item ) || ! isset( $item['wpgroups_belong'] ) ) {
            return static::get_site_tags( $item );
        }

        $href = 'admin.php?page=managesites&g=';

        $tags_labels = '';

        if ( isset( $item['wpgroups_belong'] ) && ! empty( $item['wpgroups_belong'] ) ) {
            $tags = self::get_tag_chips(
                $item['wpgroups_belong'],
                isset( $item['wpgroupids_belong'] ) ? $item['wpgroupids_belong'] : '',
                isset( $item['wpgroupcolors_belong'] ) ? $item['wpgroupcolors_belong'] : null
            );

            foreach ( $tags as $tag ) {
                $tags_labels .= self::get_site_tag_label( trim( $tag['name'] ), $tag['id'], $href, $tag['color'] );
            }
        }
        return $tags_labels;
    }

    /**
     * Method get_tag_contrast_color()
     *
     * Pick white or black text for a tag background.
     * White is returned when its contrast is at least 4.5:1.
     *
     * @param string $background Stored tag color.
     *
     * @return string #ffffff, #000000, or an empty string when the color is unusable.
     */
    public static function get_tag_contrast_color( $background ) {
        $normalized = self::normalize_tag_color( $background );
        if ( '' === $normalized ) {
            return '';
        }

        if ( isset( self::$tag_contrast_cache[ $normalized ] ) ) {
            return self::$tag_contrast_cache[ $normalized ];
        }

        $white_contrast = 1.05 / ( self::tag_relative_luminance( $normalized ) + 0.05 );
        if ( $white_contrast >= 4.5 ) {
            $foreground = '#ffffff';
        } else {
            $foreground = '#000000';
        }

        self::$tag_contrast_cache[ $normalized ] = $foreground;
        return $foreground;
    }

    /**
     * Method normalize_tag_color()
     *
     * Reduce a stored tag color to lowercase #rrggbb.
     *
     * @param string $background Stored tag color.
     *
     * @return string Normalized color, or an empty string when it is not 3 or 6 digit hex.
     */
    private static function normalize_tag_color( $background ) {
        if ( ! is_string( $background ) ) {
            return '';
        }

        $background = trim( $background );
        if ( ! preg_match( '/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/', $background ) ) {
            return '';
        }

        $background = strtolower( $background );
        if ( 4 === strlen( $background ) ) {
            $background = '#' . $background[1] . $background[1] . $background[2] . $background[2] . $background[3] . $background[3];
        }

        return $background;
    }

    /**
     * Method tag_relative_luminance()
     *
     * WCAG relative luminance for a normalized #rrggbb color.
     *
     * @param string $hex Normalized background.
     *
     * @return float Luminance between 0 and 1.
     */
    private static function tag_relative_luminance( $hex ) {
        $red   = self::tag_channel_linear( hexdec( substr( $hex, 1, 2 ) ) / 255 );
        $green = self::tag_channel_linear( hexdec( substr( $hex, 3, 2 ) ) / 255 );
        $blue  = self::tag_channel_linear( hexdec( substr( $hex, 5, 2 ) ) / 255 );

        return ( 0.2126 * $red ) + ( 0.7152 * $green ) + ( 0.0722 * $blue );
    }

    /**
     * Method tag_channel_linear()
     *
     * Convert an sRGB channel to linear light.
     *
     * @param float $channel Channel from 0 to 1.
     *
     * @return float Linear channel.
     */
    private static function tag_channel_linear( $channel ) {
        if ( $channel <= 0.04045 ) {
            return $channel / 12.92;
        }

        return pow( ( $channel + 0.055 ) / 1.055, 2.4 );
    }

    /**
     * Method get_site_tag_label()
     *
     * Build one tag chip for the linked and plain renderers.
     *
     * @param string $tag        Tag name.
     * @param string $tag_id     Tag id. An empty id renders a plain chip.
     * @param string $href       Link prefix.
     * @param string $background Stored background color.
     *
     * @return string Chip HTML.
     */
    private static function get_site_tag_label( $tag, $tag_id, $href, $background ) {
        $foreground = static::get_tag_contrast_color( $background );
        $tag_style  = '';

        if ( '' !== $foreground ) {
            $normalized = self::normalize_tag_color( $background );
            $tag_style  = 'style="background-color:' . esc_attr( $normalized ) . ';color:' . esc_attr( $foreground ) . '"';
        }

        if ( ! empty( $tag_id ) ) {
            $tag_a_style = 'style="opacity:1;"';
            if ( '' !== $foreground ) {
                $tag_a_style = 'style="color:' . esc_attr( $foreground ) . '!important;opacity:1;"';
            }

            return '<span ' . $tag_style . ' tag_id="' . esc_attr( $tag_id ) . '" class="ui tag mini label"><a ' . $tag_a_style . ' href="' . esc_url( $href . $tag_id ) . '">' . esc_html( $tag ) . '</a></span>';
        }

        return '<span ' . $tag_style . ' class="ui tag mini label">' . esc_html( $tag ) . '</span>';
    }

    /**
     * Filter client tags
     *
     * @param array $item Array containing tags.
     *
     * @return mixed Single Row Classes Item.
     */
    public static function client_tags_filter( $item ) {
        $tags = self::get_tag_chips(
            $item['wpgroups'],
            isset( $item['wpgroupids'] ) ? $item['wpgroupids'] : '',
            isset( $item['wpgroups_colors'] ) ? $item['wpgroups_colors'] : null,
            true
        );

        $return = array();

        $return['wpgroups']   = array_column( $tags, 'name' );
        $return['wpgroupids'] = array_column( $tags, 'id' );
        return $return;
    }

    /**
     * Method get_tag_chips()
     *
     * Pair each tag in a row with its own ID and color.
     *
     * Rows carry tag names, IDs and colors as comma-joined lists. Pairing them by
     * position goes wrong when a name contains a comma, when two tags share a name,
     * when a query drops repeated names or colors with DISTINCT, or when the lists
     * are sorted differently, as in client rows. Only a site row with a single tag
     * keeps positional pairing. Other rows resolve their tag IDs, which never contain
     * a comma, with one query per row. A tag deleted since the row was read gets no
     * chip. If none of the IDs has a stored tag, the row falls back to positional
     * pairing.
     *
     * @param string      $names  Comma-joined tag names.
     * @param string      $ids    Comma-joined tag IDs.
     * @param string|null $colors Comma-joined tag colors, or null when the row has none.
     * @param bool        $unique Merge repeated tags, for client rows that list a tag once per site.
     *
     * @return array List of tags, each with name, id and color.
     */
    private static function get_tag_chips( $names, $ids, $colors, $unique = false ) {
        $names  = explode( ',', (string) $names );
        $ids    = explode( ',', (string) $ids );
        $colors = null === $colors ? array() : explode( ',', (string) $colors );

        $tag_ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        $lined_up = ! $unique && 1 === count( $ids ) && 1 === count( $names ) && 1 === count( $colors );

        $rows = array();
        if ( ! $lined_up && ! empty( $tag_ids ) ) {
            $rows = MainWP_DB_Common::instance()->get_tags( array( 'include' => $tag_ids ) );
        }

        if ( is_array( $rows ) && ! empty( $rows ) ) {
            $tags = array();
            foreach ( $rows as $row ) {
                $tags[] = array(
                    'name'  => (string) $row->name,
                    'id'    => (string) $row->id,
                    'color' => (string) $row->color,
                );
            }
            return $tags;
        }

        if ( $unique ) {
            $names = array_values( array_unique( $names ) );
            $ids   = array_values( array_unique( $ids ) );
        }

        $tags = array();
        foreach ( $names as $idx => $name ) {
            // to improved db query.
            if ( isset( $colors[ $idx ] ) ) {
                $tagc = $colors[ $idx ];
            } else {
                $tagx = MainWP_DB_Common::instance()->get_group_by_name( trim( $name ) );
                $tagc = is_object( $tagx ) && '' !== $tagx->color ? $tagx->color : '';
            }

            $tags[] = array(
                'name'  => $name,
                'id'    => isset( $ids[ $idx ] ) && ! empty( $ids[ $idx ] ) ? $ids[ $idx ] : '',
                'color' => $tagc,
            );
        }
        return $tags;
    }

    /**
     * Method is_suspended_site()
     *
     * Check if enable site.
     *
     * @param mixed $website The website.
     */
    public static function is_suspended_site( $website = false ) {
        if ( empty( $website ) ) {
            return true; // empty so return as suspended.
        }
        if ( is_array( $website ) ) {
            return '1' === $website['suspended'];
        } elseif ( is_object( $website ) ) {
            if ( ! property_exists( $website, 'suspended' ) && property_exists( $website, 'id' ) ) {
                $website = MainWP_DB::instance()->get_website_by_id( $website->id );
            }
            if ( property_exists( $website, 'suspended' ) ) {
                return '1' === $website->suspended;
            }
        } elseif ( is_numeric( $website ) ) {
            $siteId  = $website;
            $website = MainWP_DB::instance()->get_website_by_id( $siteId );
            if ( $website ) {
                return static::is_suspended_site( $website );
            }
        }
        return false;
    }

    /**
     * Method get_current_wpid()
     *
     * Get current Child Site ID.
     *
     * @return string $current_user->current_site_id Current Child Site ID.
     */
    public static function get_current_wpid() {

        /**
         * Current user global.
         *
         * @global string
         */
        global $current_user;

        return $current_user->current_site_id;
    }

    /**
     * Method set_current_wpid()
     *
     * Set the current Child Site ID.
     *
     * @param mixed $wpid Child Site ID.
     */
    public static function set_current_wpid( $wpid ) {

        /**
         * Current user global.
         *
         * @global string
         */
        global $current_user;

        $current_user->current_site_id = $wpid;
    }

    /**
     * Method get_page_id()
     *
     * Get current Page ID.
     *
     * @param null $screen Current Screen ID.
     *
     * @return string $page Current page ID.
     */
    public static function get_page_id( $screen = null ) {

        if ( empty( $screen ) ) {
            $screen = get_current_screen();
        } elseif ( is_string( $screen ) ) {
            $screen = convert_to_screen( $screen );
        }

        if ( ! isset( $screen->id ) ) {
            return '';
        }

        return $screen->id;
    }

    /**
     * Check register error
     *
     * @param string $error Error message.
     *
     * @return string
     */
    public static function check_register_error( $error ) {
        if ( is_string( $error ) ) {
            $error_langs = array(
                'This site already contains a link. Please deactivate and reactivate the',
                'Diese Website enthält bereits diesen Link',
                'Este sitio ya contiene un enlace. Por favor, desactive y vuelva a activar el',
                'Ce site contient déjà un lien. Veuillez désactiver et réactiver l’extension',
                'Este site já contém um link. Desative e reative o plug-in',
            );
            foreach ( $error_langs as $err ) {
                if ( false !== stripos( $error, $err ) ) {
                    return esc_html__( 'The child site already contains connection data. To proceed, you need to clear the connection data on the child site. Navigate to WP Admin > Settings > MainWP Child > MainWP Child Settings, and click the Clear Connection Data button. After clearing the data, try reconnecting the site.', 'mainwp' );
                }
            }
        }
        return $error;
    }

    /**
     * Method get_child_response()
     *
     * Get response from Child Site.
     *
     * @param mixed $data Data to process.
     *
     * @return json $data|true.
     */
    public static function get_child_response( $data ) { // phpcs:ignore -- NOSONAR - complex.
            $resp = json_decode( $data, true );

        if ( is_array( $resp ) ) {
            if ( isset( $resp['error'] ) ) {
                $resp['error'] = MainWP_Utility::esc_content( $resp['error'] );
                $resp['error'] = static::check_register_error( $resp['error'] );
            }

            if ( isset( $resp['message'] ) && is_string( $resp['message'] ) ) {
                $resp['message'] = MainWP_Utility::esc_content( $resp['message'] );
            }

            if ( isset( $resp['error_message'] ) ) {
                $resp['error_message'] = MainWP_Utility::esc_content( $resp['error_message'] );
            }

            if ( isset( $resp['notices'] ) ) {
                if ( is_string( $resp['notices'] ) ) {
                    $resp['notices'] = MainWP_Utility::esc_content( $resp['notices'] );
                } elseif ( is_array( $resp['notices'] ) ) {
                    $notices = array();
                    foreach ( $resp['notices'] as $noti ) {
                        if ( ! empty( $noti ) && is_string( $noti ) ) {
                            $notices[] = MainWP_Utility::esc_content( $noti );
                        }
                    }
                    if ( ! empty( $notices ) ) {
                        $resp['notices'] = implode( ' || ', $notices );
                    }
                }
            }
        }

        return $resp;
    }

    /**
     * Method maybe_unserialyze()
     *
     * Check if $data is serialized,
     * if it isn't then base64_decode it.
     *
     * @param mixed $data Data to check.
     *
     * @return mixed $data.
     */
    public static function maybe_unserialyze( $data ) {
        if ( empty( $data ) || is_array( $data ) ) {
            return $data;
        }
        if ( ! is_serialized( $data ) ) {
            $data = base64_decode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- legacy base64 storage of selections.
        }
        if ( ! is_serialized( $data ) ) {
            return $data;
        }
        // Callers read site and group selections, which a Child can supply when a post is imported for editing; an object here would run its class code.
        // nosemgrep: AIK_unserialize-use -- allowed_classes false: objects come back incomplete and no class code runs.
        return @unserialize( trim( $data ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- matches maybe_unserialize(), which also silences malformed input.
    }

    /**
     * Method get_openssl_conf()
     *
     * Get dashboard openssl configuration.
     */
    public static function get_openssl_conf() {

        if ( defined( 'MAINWP_CRYPT_RSA_OPENSSL_CONFIG' ) ) {
            return MAINWP_CRYPT_RSA_OPENSSL_CONFIG;
        }
        $lib_loc = get_option( 'mainwp_opensslLibLocation' );
        return ! empty( $lib_loc ) ? $lib_loc : '';
    }

    /**
     * Get tokens of site.
     *
     * @param object $site The website.
     * @param bool   $monitor Get tokens for monitor.
     * @param mixed  $website_status Object containing the child site status.
     *
     * @return array Array of tokens.
     *
     * @uses \MainWP\Dashboard\MainWP_DB::get_website_option()
     */
    public static function get_tokens_site_values( $site, $monitor = false, $website_status = false) { //phpcs:ignore -- NOSONAR -complex.

        $tokens_values = array(
            '[site.name]' => $site->name,
            '[site.url]'  => $site->url,
        );

        $site_info = MainWP_DB::instance()->get_website_option( $site, 'site_info' );
        $site_info = ! empty( $site_info ) ? json_decode( $site_info, true ) : array();

        if ( is_array( $site_info ) ) {
            $map_site_tokens = array(
                'client.site.version' => 'wpversion',   // Displays the WP version of the child site.
                'client.site.theme'   => 'themeactivated', // Displays the currently active theme for the child site.
                'client.site.php'     => 'phpversion', // Displays the PHP version of the child site.
                'client.site.mysql'   => 'mysql_version', // Displays the MySQL version of the child site.
            );
            foreach ( $map_site_tokens as $tok => $val ) {
                $tokens_values[ '[' . $tok . ']' ] = ( is_array( $site_info ) && isset( $site_info[ $val ] ) ) ? $site_info[ $val ] : '';
            }
        }

        if ( $monitor ) {
            if ( is_object( $website_status ) && property_exists( $website_status, 'status' ) ) {
                $status = $website_status->status ? 'UP' : 'DOWN';
            } else {
                $active_monitor  = 0;
                $primary_monitor = MainWP_DB_Uptime_Monitoring::instance()->get_monitor_by( $site->id, 'issub', 0 );
                if ( $primary_monitor ) {
                    $global_settings = MainWP_Uptime_Monitoring_Handle::get_global_monitoring_settings();
                    $active_monitor  = MainWP_Uptime_Monitoring_Connect::get_apply_setting( 'active', (int) $primary_monitor->active, $global_settings, -1, 60 );
                }
                if ( $active_monitor ) {
                    $status = 'PENDING';
                    $last   = MainWP_DB_Uptime_Monitoring::instance()->get_last_site_heartbeat( $site->id, false );
                    if ( $last ) {
                        $status = $last && $last->status ? 'UP' : 'DOWN';
                    }
                } else {
                    $status = 'DISABLED';
                }
            }

            $tokens_values['[uptime.status]'] = $status;
        }
        $tokens_values = self::localize_uptime_status_token( $tokens_values );
        return $tokens_values;
    }

    /**
     * Localize the uptime status token value.
     *
     * Converts the `[uptime.status]` token value to its localized
     * display label while leaving other token values unchanged.
     *
     * @param array $tokens_values Token values to process.
     *
     * @return array The token values with the uptime status localized.
     */
    private static function localize_uptime_status_token( $tokens_values ) {
        if ( is_array( $tokens_values ) && isset( $tokens_values['[uptime.status]'] ) ) {
            switch ( $tokens_values['[uptime.status]'] ) {
                case 'UP':
                    $tokens_values['[uptime.status]'] = _x( 'UP', 'Uptime monitoring status', 'mainwp' );
                    break;

                case 'DOWN':
                    $tokens_values['[uptime.status]'] = _x( 'DOWN', 'Uptime monitoring status', 'mainwp' );
                    break;

                case 'PENDING':
                    $tokens_values['[uptime.status]'] = _x( 'PENDING', 'Uptime monitoring status', 'mainwp' );
                    break;

                case 'DISABLED':
                    $tokens_values['[uptime.status]'] = _x( 'DISABLED', 'Uptime monitoring status', 'mainwp' );
                    break;

                default:
                    // No change.
                    break;
            }
        }

        return $tokens_values;
    }


    /**
     *
     * Replace site tokens.
     *
     * @param string $str String data.
     * @param array  $replace_tokens array of tokens.
     *
     * @return string content with replaced tokens.
     */
    public static function replace_tokens_values( $str, $replace_tokens ) {
        $tokens = array_keys( $replace_tokens );
        $values = array_values( $replace_tokens );
        return str_replace( $tokens, $values, $str );
    }

    /**
     *
     * Set timeout limit.
     *
     * @param int $timeout timeout value.
     */
    public static function set_time_limit( $timeout = 0 ) {
        if ( false === strpos( ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
            set_time_limit( $timeout );
        }
    }

    /**
     *
     * Method get_plugin_theme_info().
     *
     * Get WordPress plugin/theme info.
     *
     * @param string $what 'plugin' or 'theme'.
     * @param array  $params Plugin/Theme info params.
     */
    public static function get_plugin_theme_info( $what, $params = array() ) {

        if ( 'plugin' === $what ) {
            include_once ABSPATH . '/wp-admin/includes/plugin-install.php'; // NOSONAR - WP compatible.
            return plugins_api(
                'plugin_information',
                $params
            );
        } elseif ( 'theme' === $what ) {
            include_once ABSPATH . '/wp-admin/includes/theme-install.php'; // NOSONAR - WP compatible.
            return themes_api(
                'theme_information',
                $params
            );

        }

        return false;
    }

    /**
     * Method save_cached_icons().
     *
     * Save cached icons
     *
     * @param string $icon The icon.
     * @param string $slug slug.
     * @param string $type Type: plugin|theme.
     */
    public static function save_cached_icons( $icon, $slug, $type ) {
        $file_extension = strtolower( pathinfo( $icon, PATHINFO_EXTENSION ) );

        $file_exts = apply_filters(
            'mainwp_save_cached_icons_file_ext',
            array(
                'jpeg',
                'jpg',
                'gif',
                'ico',
                'png',
            )
        );

        if ( ! in_array( $file_extension, $file_exts ) ) {
            $icon = '';
        }
        static::update_cached_icons( $icon, $slug, $type, false, true );
    }

    /**
     * Method update_cached_icons().
     *
     * Update cached icons
     *
     * @param string $icon The icon.
     * @param string $slug slug.
     * @param string $type Type: plugin|theme.
     * @param bool   $custom_icon Custom icon or not. Default: false.
     * @param bool   $noexp No expire icon - that for sync icon.
     */
    public static function update_cached_icons( $icon, $slug, $type, $custom_icon = false, $noexp = false ) {

        if ( 'plugin' === $type ) {
            $option_name = 'plugins_icons';
        } elseif ( 'theme' === $type ) {
            $option_name = 'themes_icons';
        } else {
            return false;
        }

        $cached_icons = MainWP_DB::instance()->get_general_option( $option_name, 'array' );

        $icon = apply_filters( 'mainwp_update_cached_icons', $icon, $slug, $type );

        if ( isset( $cached_icons[ $slug ] ) ) {
            $value = $cached_icons[ $slug ];
        } else {
            $value = array(
                'lasttime_cached' => time(),
                'path_custom'     => '',
                'path'            => '',
            );
        }

        $value['lasttime_cached'] = time();

        if ( $custom_icon ) {

            if ( isset( $value['path_custom'] ) && isset( $value['path'] ) && $value['path_custom'] === $icon && '' === $value['path'] ) {
                return true; // no change.
            }

            $value['path_custom'] = $icon;
            $value['path']        = '';
        } else {

            if ( isset( $value['path_custom'] ) && isset( $value['path'] ) && $value['path'] === $icon && '' === $value['path_custom'] ) {
                return true; // no change.
            }

            $value['path']        = $icon;
            $value['path_custom'] = '';
        }

        if ( $noexp ) {
            $value['noexpire'] = 1;
        } elseif ( isset( $value['noexpire'] ) ) {
            unset( $value['noexpire'] );
        }

        // update cache.
        $cached_icons[ $slug ] = $value;

        /**
         * Filter cached icons before saving.
         *
         * @since 5.4.0.18
         */
        $cached_icons = apply_filters( 'mainwp_before_save_cached_icons', $cached_icons, $icon, $slug, $type, $custom_icon, $noexp );

        MainWP_DB::instance()->update_general_option( $option_name, $cached_icons, 'array' );
        return true;
    }

    /**
     * Private function Fetch a plugin|theme icon via API from WordPress.org
     *
     * @param string $slug Plugin|Theme slug.
     * @param string $type Plugin|Theme.
     */
    private static function fetch_wp_org_icons( $slug, $type ) { // phpcs:ignore -- NOSONAR - complex.
        if ( 'plugin' === $type ) {
            $fields = array(
                'tags'          => false,
                'icons'         => true,
                'sections'      => false,
                'description'   => false,
                'tested'        => false,
                'requires'      => false,
                'rating'        => false,
                'downloaded'    => false,
                'downloadlink'  => false,
                'last_updated'  => false,
                'homepage'      => false,
                'compatibility' => false,
                'ratings'       => false,
                'added'         => false,
                'donate_link'   => false,
            );
        } elseif ( 'theme' === $type ) {
            $fields = array(
                'screenshots'      => true,
                'screenshot_count' => 5,
                'sections'         => false,
                'rating'           => false,
                'downloaded'       => false,
                'download_link'    => false,
                'last_updated'     => false,
                'tags'             => false,
                'template'         => false,
                'parent'           => false,
                'screenshot_url'   => false,
                'homepage'         => false,
            );

        } else {
            return false;
        }

        $icon = '';
        if ( 'theme' === $type ) {
            // with $fields empty to get screenshot_url of theme.
            $info = static::get_plugin_theme_info(
                $type,
                array(
                    'slug'    => $slug,
                    'timeout' => 60,
                )
            );
            if ( is_object( $info ) && ! empty( $info->screenshot_url ) ) {
                $icon = $info->screenshot_url;
            }
        }

        // if get screenshot_url of theme success.
        if ( ! empty( $icon ) ) {
            $option_name = 'themes_icons';
        } else {
            $info        = static::get_plugin_theme_info(
                $type,
                array(
                    'slug'    => $slug,
                    'fields'  => $fields,
                    'timeout' => 60,
                )
            );
            $option_name = 'plugins_icons';
            $icon        = '';
            if ( 'plugin' === $type ) {
                if ( is_object( $info ) && property_exists( $info, 'icons' ) && isset( $info->icons['1x'] ) ) {
                    $icon = $info->icons['1x'];
                }
            } else {
                if ( is_object( $info ) && property_exists( $info, 'screenshots' ) && isset( $info->screenshots[0] ) ) {
                    $icon = $info->screenshots[0];
                }
                $option_name = 'themes_icons';
            }
        }

        $fetched_icon = '';
        if ( '' !== $icon ) {
            $fetched_icon = rawurlencode( $icon );
        }

        $cached_icons = MainWP_DB::instance()->get_general_option( $option_name, 'array' );

        if ( isset( $cached_icons[ $slug ] ) && '' === $fetched_icon && ! empty( $cached_icons[ $slug ]['path'] ) ) {
            // if fetch icon empty then used caching icon.
            $fetched_icon = $cached_icons[ $slug ]['path'];
            $icon         = rawurldecode( $fetched_icon );
        }

        static::update_cached_icons( $fetched_icon, $slug, $type );

        if ( '' !== $icon ) {
            return $icon;
        }
        return false;
    }

    /**
     * Method handle_get_icon()
     *
     * @param string $slug Plugin slug.
     * @param string $type Type: theme|plugin.
     */
    public static function handle_get_icon( $slug, $type ) {
        if ( empty( $slug ) ) {
            return false;
        }
        if ( 'plugin' === $type || 'theme' === $type ) {
            return static::fetch_wp_org_icons( $slug, $type );
        }
        return '';
    }


    /**
     * Gets a plugin icon via API from WordPress.org
     *
     * @param string $slug Plugin slug.
     * @param bool   $forced_get Forced get icon, default: false.
     */
    public static function get_plugin_icon( $slug, $forced_get = false ) { // phpcs:ignore -- NOSONAR - complex.

        $icon = apply_filters( 'mainwp_get_plugin_theme_icon', '', $slug, 'plugin' );

        if ( ! empty( $icon ) ) {
            return $icon;
        }

        $forced_get = apply_filters( 'mainwp_forced_get_plugin_theme_icon', $forced_get, $slug, 'plugin' );

        if ( $forced_get ) {
            $fet_icon = static::fetch_wp_org_icons( $slug, 'plugin' );
            if ( false !== $fet_icon ) {
                $scr = MainWP_Utility::remove_http_prefix( $fet_icon );
                return '<img style="display:inline-block" class="ui mini circular image" updated-icon="true" src="' . esc_attr( $scr ) . '" />';
            }
            return $icon;
        }

        // checks expired.
        $cached_icons = MainWP_DB::instance()->get_general_option( 'plugins_icons', 'array' );

        if ( ! empty( $cached_icons ) ) {
            $lasttime_clear_cached = MainWP_DB::instance()->get_general_option( 'lasttime_clear_cached_plugins_icon' );
            if ( time() > ( intval( $lasttime_clear_cached ) + MONTH_IN_SECONDS ) ) {
                $updated    = false;
                $new_cached = array();
                foreach ( $cached_icons as $sl => $val ) {
                    if ( empty( $val['noexpire'] ) && empty( $val['path_custom'] ) && time() < ( intval( $val['lasttime_cached'] ) + 12 * MONTH_IN_SECONDS ) ) {
                        $new_cached[ $sl ] = $val; // unset.
                        $updated           = true;
                    }
                }
                if ( $updated ) {
                    MainWP_DB::instance()->update_general_option( 'plugins_icons', $new_cached, 'array' );
                }
                MainWP_DB::instance()->update_general_option( 'lasttime_clear_cached_plugins_icon', time() );
            }
        }

        return static::get_plugin_theme_icon( $slug, 'plugin' );
    }

    /**
     * Gets a theme icon via API from WordPress.org
     *
     * @param string $slug Theme slug.
     * @param bool   $forced_get Forced get icon, default: false.
     */
    public static function get_theme_icon( $slug, $forced_get = false ) { // phpcs:ignore -- NOSONAR - complex.

        $icon = apply_filters( 'mainwp_get_plugin_theme_icon', '', $slug, 'theme' );

        if ( ! empty( $icon ) ) {
            return $icon;
        }

        $forced_get = apply_filters( 'mainwp_forced_get_plugin_theme_icon', $forced_get, $slug, 'theme' );

        if ( $forced_get ) {
            $fet_icon = static::fetch_wp_org_icons( $slug, 'theme' );
            if ( false !== $fet_icon ) {
                $scr  = MainWP_Utility::remove_http_prefix( $fet_icon );
                $icon = '<img style="display:inline-block" class="ui mini circular image" updated-icon="true" src="' . esc_attr( $scr ) . '" />';
            }
            return $icon;
        }

        // checks expired.
        $cached_icons = MainWP_DB::instance()->get_general_option( 'themes_icons', 'array' );

        if ( ! empty( $cached_icons ) ) {
            $lasttime_clear_cached = MainWP_DB::instance()->get_general_option( 'lasttime_clear_cached_themes_icon' );
            if ( time() > ( intval( $lasttime_clear_cached ) + MONTH_IN_SECONDS ) ) {
                $updated    = false;
                $new_cached = array();
                foreach ( $cached_icons as $sl => $val ) {
                    if ( empty( $val['path_custom'] ) && time() < ( intval( $val['lasttime_cached'] ) + 12 * MONTH_IN_SECONDS ) ) {
                        $new_cached[ $sl ] = $val;
                        $updated           = true;
                    }
                }
                if ( $updated ) {
                    MainWP_DB::instance()->update_general_option( 'themes_icons', $new_cached, 'array' );
                }
                MainWP_DB::instance()->update_general_option( 'lasttime_clear_cached_themes_icon', time() );
            }
        }

        return static::get_plugin_theme_icon( $slug, 'theme' );
    }


    /**
     * Gets a plugin|theme icon to output.
     *
     * @param string $slug Plugin|Theme slug.
     * @param string $type Type icon, plugin|theme.
     */
    private static function get_plugin_theme_icon( $slug, $type ) { // phpcs:ignore -- NOSONAR -Current complexity is the only way to achieve desired results, pull request solutions appreciated.

        $icon_placeholder_cls = '';

        if ( 'plugin' === $type ) {
            $option_name          = 'plugins_icons';
            $icon_placeholder_cls = 'plug circular inverted';
        } elseif ( 'theme' === $type ) {
            $option_name          = 'themes_icons';
            $icon_placeholder_cls = 'tint circular inverted';
        } else {
            return '<i style="font-size: 17px"   class="plug circular inverted icon" not-cached-path="true"></i>';
        }

        $cached_icons = MainWP_DB::instance()->get_general_option( $option_name, 'array' );

        if ( ! is_array( $cached_icons ) ) {
            $cached_icons = array();
        }

        $cached_days = apply_filters( 'mainwp_plugin_theme_icon_cache_days', 15, $slug, $type ); // default 15 days.

        $attr_slug      = ' icon-type="' . esc_attr( $type ) . '" item-slug="' . esc_attr( $slug ) . '" ';
        $cls_expired    = ' cached-icon-expired ';
        $cls_uploadable = ' cached-icon-customable ';

        if ( empty( $slug ) ) {
            $cls_uploadable = '';
        }

        $icon = '';

        if ( isset( $cached_icons[ $slug ] ) ) {
            $scr            = '';
            $is_custom_icon = false;
            if ( ! empty( $cached_icons[ $slug ]['path_custom'] ) ) {
                if ( 'plugin' === $type ) {
                    $dirs = static::get_mainwp_dir( 'plugin-icons', true );
                } elseif ( 'theme' === $type ) {
                    $dirs = static::get_mainwp_dir( 'theme-icons', true );
                }
                $scr            = $dirs[1] . rawurldecode( $cached_icons[ $slug ]['path_custom'] );
                $is_custom_icon = true; // custom icons will not expired.
            } elseif ( ! empty( $cached_icons[ $slug ]['path'] ) ) {
                $scr = rawurldecode( $cached_icons[ $slug ]['path'] );
                $scr = MainWP_Utility::remove_http_prefix( $scr );
            }

            $set_cached_expired = apply_filters( 'mainwp_cache_icon_expired', false, $slug, 'theme' );
            $set_expired        = false;

            if ( $set_cached_expired && time() > ( intval( $cached_icons[ $slug ]['lasttime_cached'] ) + 15 * MINUTE_IN_SECONDS ) ) {
                $set_expired = true;
            }

            $forced_exprided = 1700238511;
            $lasttime_cached = isset( $cached_icons[ $slug ]['lasttime_cached'] ) ? intval( $cached_icons[ $slug ]['lasttime_cached'] ) : 0;

            if ( time() > ( $lasttime_cached + $cached_days * DAY_IN_SECONDS ) || $lasttime_cached < $forced_exprided ) { // expired.
                if ( ! empty( $scr ) ) {
                    $icon = '<img style="display:inline-block" class="ui mini circular image ' . ( $is_custom_icon ? $cls_uploadable : $cls_expired ) . '" ' . $attr_slug . 'src="' . esc_attr( $scr ) . '" alt="Icon"/>'; // to update expired icon.
                } else {
                    $icon = '<i style="font-size: 17px" class="' . esc_attr( $icon_placeholder_cls ) . ' icon ' . $cls_expired . $cls_uploadable . '" ' . $attr_slug . '></i>'; // to update expired icon.
                }
            } elseif ( ! empty( $scr ) ) {
                $use_cls_expired = $set_expired ? $cls_expired : '';
                $icon            = '<img style="display:inline-block" class="ui mini circular image ' . ( $is_custom_icon ? $cls_uploadable : $use_cls_expired ) . '" ' . $attr_slug . ' cached-path-icon="true" src="' . esc_attr( $scr ) . '" alt="Icon"/>';
            } else {
                $icon = '<i style="font-size: 17px" class="' . esc_attr( $icon_placeholder_cls ) . ' icon ' . ( $set_expired ? $cls_expired : '' ) . $cls_uploadable . '" ' . $attr_slug . ' cached-path-icon="true"></i>';
            }
        } elseif ( empty( $icon ) ) {
            $icon = '<i style="font-size: 17px" class="' . esc_attr( $icon_placeholder_cls ) . ' icon ' . $cls_expired . $cls_uploadable . '" ' . $attr_slug . ' not-cached-path="true"></i>'; // not upload when not existed in the cached.
        }
        return $icon;
    }


    /**
     * Method handle_upload_image().
     *
     * Handle upload icons.
     *
     * @param string $sub_folder The sub folder.
     * @param mixed  $file_uploader The file uploader.
     * @param mixed  $file_index The index of file uploader.
     * @param bool   $file_subindex Is file with sub index.
     * @param int    $max_width max image width.
     * @param int    $max_height max image height.
     */
    public static function handle_upload_image( $sub_folder, $file_uploader, $file_index = 0, $file_subindex = false, $max_width = 300, $max_height = 300 ) { // phpcs:ignore -- NOSONAR - complex function. Current complexity is the only way to achieve desired results, pull request solutions appreciated.

        $dirs     = static::get_mainwp_dir( $sub_folder, true );
        $base_dir = $dirs[0];
        $base_url = $dirs[1];

        /**
         * WordPress files system object.
         *
         * @global object
         */
        global $wp_filesystem;

        $output   = array();
        $filename = '';
        $filepath = '';

        $file_types = array(
            'image/jpeg',
            'image/jpg',
            'image/gif',
            'image/x-icon',
            'image/png',
        );

        $file_exts = array(
            'jpeg',
            'jpg',
            'gif',
            'ico',
            'png',
        );

        $upload_ok = ( false === $file_subindex ) ? ( UPLOAD_ERR_OK === $file_uploader['error'][ $file_index ] ) : ( UPLOAD_ERR_OK === $file_uploader['error'][ $file_index ][ $file_subindex ] );

        if ( $upload_ok ) {
            $tmp_file = ( false === $file_subindex ) ? ( $file_uploader['tmp_name'][ $file_index ] ) : ( $file_uploader['tmp_name'][ $file_index ][ $file_subindex ] );

            if ( is_uploaded_file( $tmp_file ) ) {
                if ( false === $file_subindex ) {
                    $file_size = $file_uploader['size'][ $file_index ];
                    $file_type = $file_uploader['type'][ $file_index ];
                    $file_name = $file_uploader['name'][ $file_index ];
                } else {
                    $file_size = $file_uploader['size'][ $file_index ][ $file_subindex ];
                    $file_type = $file_uploader['type'][ $file_index ][ $file_subindex ];
                    $file_name = $file_uploader['name'][ $file_index ][ $file_subindex ];
                }

                $file_extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );

                if ( $file_size > 500 * 1025 ) {
                    $output['error'][] = 3;
                } elseif ( ! in_array( $file_type, $file_types ) ) {
                    $output['error'][] = 4;
                } elseif ( ! in_array( $file_extension, $file_exts ) ) {
                    $output['error'][] = 5;
                } else {

                    $dest_file = $base_dir . '/' . $file_name;
                    $dest_file = dirname( $dest_file ) . '/' . wp_unique_filename( dirname( $dest_file ), basename( $dest_file ) );

                    $copied = false;

                    if ( ! empty( $wp_filesystem ) ) {
                        $tmp_contents = $wp_filesystem->get_contents( $tmp_file );
                        if ( false !== $tmp_contents ) {
                            $copied = $wp_filesystem->put_contents( $dest_file, $tmp_contents );
                        }
                    }

                    if ( ! $copied ) {
                        $tmp_contents = file_get_contents( $tmp_file );
                        if ( false !== $tmp_contents ) {
                            $copied = false !== file_put_contents( $dest_file, $tmp_contents );
                        }
                    }

                    if ( $copied ) {
                        if ( file_exists( $dest_file ) ) {
                            list( $width, $height ) = getimagesize( $dest_file );
                        }

                        $resize = false;
                        if ( $width > $max_width ) {
                            $dst_width = $max_width;
                            if ( $height > $max_height ) {
                                $dst_height = $max_height;
                            } else {
                                $dst_height = $height;
                            }
                            $resize = true;
                        } elseif ( $height > $max_height ) {
                            $dst_width  = $width;
                            $dst_height = $max_height;
                            $resize     = true;
                        }

                        if ( $resize ) {
                            $src          = $dest_file;
                            $cropped_file = wp_crop_image( $src, 0, 0, $width, $height, $dst_width, $dst_height, false );
                            if ( ! $cropped_file || is_wp_error( $cropped_file ) ) {
                                $output['error'][] = 9;
                            } else {
                                wp_delete_file( $dest_file );
                                $filename = basename( $cropped_file );
                                $filepath = $cropped_file;
                            }
                        } else {
                            $filename = basename( $dest_file );
                            $filepath = $dest_file;
                        }
                    } else {
                        $output['error'][] = 6;
                    }
                }
            }
        }
        $output['fileurl']  = ! empty( $filename ) ? $base_url . '/' . $filename : '';
        $output['filepath'] = ! empty( $filepath ) ? $filepath : '';
        $output['filename'] = ! empty( $filename ) ? $filename : '';

        return $output;
    }

    /**
     * Method disabled_wpcore_update_by().
     *
     * Get disabled wpcore update by.
     *
     * @param string $website The website.
     */
    public static function disabled_wpcore_update_by( $website ) {
        $by = static::get_disabled_wpcore_update_host( $website );
        if ( 'flywheel' === $by ) {
            return esc_html__( 'FlyWheel disables WP core updates. For more information contact FlyWheel support.', 'mainwp' );
        } elseif ( 'pressable' === $by ) {
            return esc_html__( 'Pressable disables WP core updates. For more information contact Pressable support.', 'mainwp' );
        }
        return '';
    }


    /**
     * Method get_disabled_wpcore_update_host().
     *
     * Get wpcore update disabled for the websites on FlyWheel host or Pressable host.
     *
     * @param mixed $website data.
     */
    public static function get_disabled_wpcore_update_host( $website ) {
        if ( empty( $website ) ) {
            return '';
        }
        $wphost = MainWP_DB::instance()->get_website_option( $website, 'wphost' );
        if ( ! empty( $wphost ) && ( 'flywheel' !== $wphost && 'pressable' !== $wphost ) ) {
            $wphost = '';
        }
        return empty( $wphost ) ? '' : $wphost;
    }


    /**
     * Method get_connect_sign_algorithm().
     *
     * Get supported sign algorithms.
     *
     * @param mixed $website The Website object.
     *
     * @return mixed $alg Algorithm connect.
     */
    public static function get_connect_sign_algorithm( $website ) { // phpcs:ignore -- NOSONAR - complex.
        $alg = is_object( $website ) && property_exists( $website, 'signature_algo' ) && ! empty( $website->signature_algo ) ? $website->signature_algo : false;

        // to fix.
        if ( is_numeric( $alg ) ) {
            $alg = intval( $alg );
        }

        $default_alg = false;
        if ( defined( 'OPENSSL_ALGO_SHA256' ) ) {
            $default_alg = OPENSSL_ALGO_SHA256;
        }

        if ( ! empty( $alg ) && 9999 === $alg ) {
            $alg = get_option( 'mainwp_connect_signature_algo', $default_alg );
            // to fix.
            if ( is_numeric( $alg ) ) {
                $alg = intval( $alg );
            }
        }

        if ( empty( $alg ) ) {
            $site_info = MainWP_DB::instance()->get_website_option( $website, 'site_info' );
            $site_info = ! empty( $site_info ) ? json_decode( $site_info, true ) : array();
            if ( is_array( $site_info ) && ! empty( $site_info['child_version'] ) && version_compare( $site_info['child_version'], '4.5', '>=' ) ) {
                $alg = $default_alg;
            }
        }

        if ( ! static::is_valid_supported_sign_alg( $alg ) ) {
            $alg = false;
        }

        $alg = apply_filters( 'mainwp_connect_sign_algo', $alg, $website );

        return $alg;
    }

    /**
     * Method is_valid_supported_sign_alg()
     *
     * Check if is supported sign algorithms.
     *
     * @param int $alg The Sign Algo value.
     */
    public static function is_valid_supported_sign_alg( $alg ) {
        $valid = false;
        if ( ( defined( 'OPENSSL_ALGO_SHA1' ) && OPENSSL_ALGO_SHA1 === $alg ) || ( defined( 'OPENSSL_ALGO_SHA224' ) && OPENSSL_ALGO_SHA224 === $alg ) || ( defined( 'OPENSSL_ALGO_SHA256' ) && OPENSSL_ALGO_SHA256 === $alg ) || ( defined( 'OPENSSL_ALGO_SHA384' ) && OPENSSL_ALGO_SHA384 === $alg ) || ( defined( 'OPENSSL_ALGO_SHA512' ) && OPENSSL_ALGO_SHA512 === $alg ) ) {
            $valid = true;
        }
        return $valid;
    }

    /**
     * Method get_signature_alg()
     *
     * Get custom signature algorithms.
     */
    public static function get_open_ssl_sign_algos() {
        $values = array();

        if ( defined( 'OPENSSL_ALGO_SHA1' ) ) {
            $values[ OPENSSL_ALGO_SHA1 ] = 'OPENSSL_ALGO_SHA1';
        }
        if ( defined( 'OPENSSL_ALGO_SHA224' ) ) {
            $values[ OPENSSL_ALGO_SHA224 ] = 'OPENSSL_ALGO_SHA224';
        }

        if ( defined( 'OPENSSL_ALGO_SHA256' ) ) {
            $values[ OPENSSL_ALGO_SHA256 ] = 'OPENSSL_ALGO_SHA256 ' . esc_html__( '(Default)', 'mainwp' );
        }

        if ( defined( 'OPENSSL_ALGO_SHA384' ) ) {
            $values[ OPENSSL_ALGO_SHA384 ] = 'OPENSSL_ALGO_SHA384';
        }

        if ( defined( 'OPENSSL_ALGO_SHA512' ) ) {
            $values[ OPENSSL_ALGO_SHA512 ] = 'OPENSSL_ALGO_SHA512';
        }

        return $values;
    }

    /**
     * Method get_default_map_site_fields()
     *
     * Get default map site fields.
     */
    public static function get_default_map_site_fields() {
        return array(
            'id',
            'url',
            'name',
            'adminname',
            'privkey',
            'http_user',
            'http_pass',
            'ssl_version',
            'sync_errors',
            'signature_algo',
            'verify_method',
            'suspended',
        );
    }

    /**
     * Method get_select_staging_view_sites()
     *
     * Get staging options sites view for current users.
     *
     * @return string Site views.
     */
    public static function get_select_staging_view_sites() {

        $view = get_user_option( 'mainwp_staging_options_updates_view' );

        if ( empty( $view ) ) {
            $view = 'livesites';
        }

        return apply_filters( 'mainwp_staging_current_user_sites_view', $view );
    }

    /**
     * Method get_custom_nonce().
     *
     * @param  string $type Type.
     * @param  string $slug Slug to create nonce.
     * @return string
     */
    public static function get_custom_nonce( $type, $slug ) {
        global $current_user;
        if ( empty( $current_user ) || empty( $current_user->ID ) ) {
            return '';
        }
        return wp_create_nonce( $type . '-' . $current_user->ID . '-' . $slug );
    }

    /**
     * Method is_valid_custom_nonce().
     *
     * @param  string $type Type.
     * @param  string $slug Slug to create nonce.
     * @param  string $nonce Nonce value.
     * @return string
     */
    public static function is_valid_custom_nonce( $type, $slug, $nonce ) {
        global $current_user;
        if ( empty( $current_user ) || empty( $current_user->ID ) ) {
            return false;
        }
        return wp_verify_nonce( $nonce, $type . '-' . $current_user->ID . '-' . $slug );
    }


    /**
     * Method get_http_version_const_str().
     *
     * @param  int $http_ver_int Version value.
     *
     * @return string Version const string.
     */
    public static function get_http_version_const_str( $http_ver_int ) {
        $const_names = array(
            'CURL_HTTP_VERSION_1_0',
            'CURL_HTTP_VERSION_1_1',
            'CURL_HTTP_VERSION_2',
            'CURL_HTTP_VERSION_2TLS',
            'CURL_HTTP_VERSION_2_0',
            'CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE',
            'CURL_HTTP_VERSION_3',
            'CURL_HTTP_VERSION_3ONLY',
            'CURL_HTTP_VERSION_NONE',
        );
        foreach ( $const_names as $const ) {
            if ( defined( $const ) && constant( $const ) === $http_ver_int ) {
                    return $const;
            }
        }
        return $http_ver_int;
    }


    /**
     * Method test_self_connect()
     *
     * Server self-connect test.
     *
     * @param string $url Dashboard self-connect URL.
     *
     * @return array|WP_Error
     */
    public static function test_self_connect( $url ) {

        $secret    = static::get_self_connect_secret();
        $timestamp = time();

        if ( empty( $secret ) ) {
            return new \WP_Error(
                'mainwp_self_connect_secret',
                __( 'Unable to generate self-connect secret.', 'mainwp' )
            );
        }

        $message = 'mainwp_self_connect|' . $timestamp;

        $signature = hash_hmac(
            'sha256',
            $message,
            $secret
        );

        /**
         * Filter: https_local_ssl_verify
         *
         * Filters whether the server-self check shoul verify SSL Cert.
         *
         * @since Unknown
         */
        $args = array(
            'blocking'  => true,
            'sslverify' => apply_filters( 'https_local_ssl_verify', true ),
            'timeout'   => 15,
            'headers'   => array(
                'X-MainWP-Self-Connect-Timestamp' => (string) $timestamp,
                'X-MainWP-Self-Connect-Signature' => $signature,
            ),
            'body'      => array(
                'action'     => 'mainwp_self_connect',
                'mainwp_run' => 'self_connect',
            ),
        );
        return wp_remote_post( $url, $args );
    }


    /**
     * Method handle_self_connect()
     *
     * Server self-connect response.
     *
     * @return void
     */
    public function handle_self_connect() {

        if ( ! $this->verify_self_connect_request() ) {
            status_header( 403 );
            exit;
        }

        status_header( 200 );
        header( 'Content-Type: text/plain; charset=utf-8' );

        echo 'MainWP Self Connect OK';
        exit;
    }


    /**
     * Method verify_self_connect_request()
     *
     * Server self-connect test.
     *
     * @return bool
     */
    private function verify_self_connect_request() {

        $signature = isset( $_SERVER['HTTP_X_MAINWP_SELF_CONNECT_SIGNATURE'] )
        ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_MAINWP_SELF_CONNECT_SIGNATURE'] ) )
        : '';

        $timestamp = isset( $_SERVER['HTTP_X_MAINWP_SELF_CONNECT_TIMESTAMP'] )
        ? (int) $_SERVER['HTTP_X_MAINWP_SELF_CONNECT_TIMESTAMP']
        : 0;

        if ( 64 !== strlen( $signature ) || empty( $timestamp ) ) {
            return false;
        }

        // Prevent replay attacks.
        if ( abs( time() - $timestamp ) > 300 ) {
            return false;
        }

        $secret = static::get_self_connect_secret();

        if ( empty( $secret ) ) {
            return false;
        }

        $message = 'mainwp_self_connect|' . $timestamp;

        $expected = hash_hmac(
            'sha256',
            $message,
            $secret
        );

        return hash_equals( $expected, $signature );
    }


    /**
     * Method get_self_connect_secret()
     *
     * @return string Self connect secret.
     */
    public static function get_self_connect_secret() {

        $option_name = 'mainwp_self_connect_secret';
        $secret      = get_option( $option_name, '' );

        if ( ! is_string( $secret ) || 64 !== strlen( $secret ) ) {
            try {
                $secret = bin2hex( random_bytes( 32 ) );
            } catch ( \Exception $e ) {
                return '';
            }

            update_option( $option_name, $secret, false );
        }

        return $secret;
    }
}
