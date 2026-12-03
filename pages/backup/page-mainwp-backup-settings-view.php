<?php
/**
 * MainWP Backup Settings View.
 *
 * Renders the global backup settings section on the Settings page and
 * the per-site backup settings accordion on the site edit page.
 *
 * @package MainWP/Dashboard
 */

namespace MainWP\Dashboard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class MainWP_Backup_Settings_View
 *
 * @package MainWP\Dashboard
 */
class MainWP_Backup_Settings_View { // phpcs:ignore Generic.Classes.OpeningBraceSameLine.ContentAfterBrace -- NOSONAR.

    /**
     * Method get_class_name()
     *
     * Get Class Name.
     *
     * @return string __CLASS__
     */
    public static function get_class_name(): string {
        return __CLASS__;
    }

    /**
     * Return the reason a recovery passphrase was rejected.
     *
     * @param string $flag Rejection flag from the save redirect.
     * @return string Rejection message; callers escape it on output.
     */
    private static function get_recovery_passphrase_rejection_message( string $flag ): string {
        if ( 'mismatch' === $flag ) {
            return __( 'The backup encryption key file is missing and the passphrase does not match the stored recovery key. To restore the key, enter the original recovery passphrase.', 'mainwp' );
        } elseif ( 'current' === $flag ) {
            return __( 'Enter the current recovery passphrase to change it. The passphrase was not changed.', 'mainwp' );
        } elseif ( 'current_mismatch' === $flag ) {
            return __( 'The current recovery passphrase is not correct. The passphrase was not changed.', 'mainwp' );
        } elseif ( 'key_mismatch' === $flag ) {
            return __( 'The stored recovery key does not match the backup encryption key file. The passphrase was not changed.', 'mainwp' );
        } elseif ( 'account_password' === $flag ) {
            return __( 'Your WordPress password is not correct. The recovery passphrase was not set.', 'mainwp' );
        }
        return __( 'The recovery passphrase must be at least 12 characters.', 'mainwp' );
    }

    /**
     * Render a warning when a settings save could not apply encryption changes.
     *
     * @return bool Whether a warning was rendered instead of the success notice.
     */
    public static function render_save_notice(): bool {
        $encryptionForcedOff = isset( $_GET['backup_encryption_forced_off'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['backup_encryption_forced_off'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $passphraseRejected  = isset( $_GET['backup_recovery_passphrase_rejected'] ) ? sanitize_key( wp_unslash( $_GET['backup_recovery_passphrase_rejected'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! $encryptionForcedOff && '' === $passphraseRejected ) {
            return false;
        }

        if ( $encryptionForcedOff ) {
            $message = __( 'Settings saved, but backup encryption is still off.', 'mainwp' );
            $reason  = '' !== $passphraseRejected ? self::get_recovery_passphrase_rejection_message( $passphraseRejected ) : __( 'No recovery passphrase is set.', 'mainwp' );
            $next    = __( 'Fix this under Backup Settings below, then save again.', 'mainwp' );
        } else {
            $message = __( 'Settings saved, but the backup recovery passphrase was rejected.', 'mainwp' );
            $reason  = self::get_recovery_passphrase_rejection_message( $passphraseRejected );
            $next    = __( 'Check it under Backup Settings below.', 'mainwp' );
        }
        echo '<div class="ui yellow message">' . esc_html( $message . ' ' . $reason . ' ' . $next ) . '<i class="close icon"></i></div>';
        return true;
    }

    /**
     * Show the storage confirmation form only for an inconclusive check.
     */
    public static function render_private_storage_settings(): void {
        if ( ! MainWP_Backup_Settings::is_native_backups_enabled() || ! MainWP_System_Utility::is_admin()
            || MainWP_System_Utility::is_team_control_staff() || ! current_user_can( 'manage_options' )
            || ! \mainwp_current_user_can( 'dashboard', 'manage_dashboard_settings' ) ) {
            return;
        }
        if ( isset( $_GET['backup_storage_confirmation_failed'] ) && '1' === $_GET['backup_storage_confirmation_failed'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only feedback from the save redirect.
            echo '<div class="ui red message" role="alert">' . esc_html__( 'The backup directory could not be confirmed. Review its current status below.', 'mainwp' ) . '</div>';
        }
        $storage = MainWP_Backup_Private_Root::storage_status();
        if ( null === $storage || ! in_array( $storage['status'], array( 'confirmation_required', 'public' ), true ) ) {
            return;
        }
        ?>
        <div id="mainwp-private-backup-storage" class="ui <?php echo 'public' === $storage['status'] ? 'red' : 'yellow'; ?> message">
            <div class="header">
                <?php
                if ( 'public' === $storage['status'] ) {
                    esc_html_e( 'Backup directory is publicly accessible', 'mainwp' );
                } else {
                    esc_html_e( 'Confirm your private backup directory', 'mainwp' );
                }
                ?>
            </div>
            <p><code><?php echo esc_html( $storage['path'] ); ?></code></p>
            <?php if ( 'public' === $storage['status'] ) : ?>
                <p><?php esc_html_e( 'Backup writes are blocked. Ask your host to block web access to this directory or move your backups to a private directory.', 'mainwp' ); ?></p>
            <?php else : ?>
                <p><?php esc_html_e( 'MainWP could not verify that this directory is private. Confirm it only after your host verifies that no domain or web-server alias serves it.', 'mainwp' ); ?></p>
                <form method="post" action="">
                    <input type="hidden" name="wp_nonce" value="<?php echo esc_attr( wp_create_nonce( 'BackupSettings' ) ); ?>" />
                    <input type="hidden" name="mainwp_backup_storage_key" value="<?php echo esc_attr( $storage['key'] ); ?>" />
                    <button type="submit" name="submit" value="confirm_backup_storage" class="ui button"><?php esc_html_e( 'Confirm private directory', 'mainwp' ); ?></button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Method render_settings()
     *
     * Render backup settings.
     */
    public static function render_settings(): void {  //phpcs:ignore -- NOSONAR - complex.

        $backupsOnServer            = get_option( 'mainwp_backupsOnServer' );
        $onDemandRetentionCount     = MainWP_Backup_Settings::get_on_demand_retention_count();
        $startOffsetMinutes         = MainWP_Backup_Settings::get_backup_start_offset_minutes();
        $archiveFormat              = get_option( 'mainwp_archiveFormat' );
        $maximumFileDescriptors     = get_option( 'mainwp_maximumFileDescriptors' );
        $maximumFileDescriptorsAuto = get_option( 'mainwp_maximumFileDescriptorsAuto' );
        $maximumFileDescriptorsAuto = ( 1 === $maximumFileDescriptorsAuto || false === $maximumFileDescriptorsAuto );

        $notificationOnBackupFail  = get_option( 'mainwp_notificationOnBackupFail' );
        $notificationOnBackupStart = get_option( 'mainwp_notificationOnBackupStart' );
        $chunkedBackupTasks        = get_option( 'mainwp_chunkedBackupTasks' );
        $enableNativeBackups       = MainWP_Backup_Settings::is_native_backups_enabled();

        $loadFilesBeforeZip = get_option( 'mainwp_options_loadFilesBeforeZip' );
        $loadFilesBeforeZip = ( 1 === $loadFilesBeforeZip || false === $loadFilesBeforeZip );

        $primaryBackup          = get_option( 'mainwp_primaryBackup' );
        $countErrors            = MainWP_Backup_Settings::get_count_errors();
        $submitted              = array();
        $backupsOnServer        = false === $backupsOnServer ? 1 : intval( $backupsOnServer );
        $maximumFileDescriptors = false === $maximumFileDescriptors ? 150 : intval( $maximumFileDescriptors );
        if ( ! empty( $countErrors ) ) {
            // Errors exist only after the authorized, nonce-checked POST was refused.
            $submitted                  = array_filter( wp_unslash( $_POST ), 'is_scalar' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Re-render scalar form values; each output is escaped.
            $backupsOnServer            = $submitted['mainwp_options_backupOnServer'] ?? $backupsOnServer;
            $onDemandRetentionCount     = $submitted['mainwp_options_onDemandRetentionCount'] ?? $onDemandRetentionCount;
            $startOffsetMinutes         = $submitted['mainwp_options_backupStartOffset'] ?? $startOffsetMinutes;
            $archiveFormat              = $submitted['mainwp_archiveFormat'] ?? $archiveFormat;
            $maximumFileDescriptors     = $submitted['mainwp_options_maximumFileDescriptors'] ?? $maximumFileDescriptors;
            $primaryBackup              = $submitted['mainwp_primaryBackup'] ?? $primaryBackup;
            $enableNativeBackups        = ! empty( $submitted['mainwp_options_enableNativeBackups'] );
            $maximumFileDescriptorsAuto = ! empty( $submitted['mainwp_maximumFileDescriptorsAuto'] );
            $loadFilesBeforeZip         = ! empty( $submitted['mainwp_options_loadFilesBeforeZip'] );
            $notificationOnBackupFail   = ! empty( $submitted['mainwp_options_notificationOnBackupFail'] );
            $notificationOnBackupStart  = ! empty( $submitted['mainwp_options_notificationOnBackupStart'] );
            $chunkedBackupTasks         = ! empty( $submitted['mainwp_options_chunkedBackupTasks'] );
        }
        $primary_methods      = array();
        $primary_methods      = apply_filters_deprecated( 'mainwp-getprimarybackup-methods', array( $primary_methods ), '4.0.7.2', 'mainwp_getprimarybackup_methods' );  // @deprecated Use 'mainwp_getprimarybackup_methods' instead. NOSONAR - not IP.
        $primaryBackupMethods = apply_filters( 'mainwp_getprimarybackup_methods', $primary_methods );

        if ( ! is_array( $primaryBackupMethods ) ) {
            $primaryBackupMethods = array();
        }

        /**
         * MainWP use external primary backup method.
         *
         * @global string
         */
        global $mainwpUseExternalPrimaryBackupsMethod;

        $hidden_elems = false;
        if ( ! $enableNativeBackups || ( ! empty( $primaryBackup ) && $primaryBackup === $mainwpUseExternalPrimaryBackupsMethod ) ) {
            $hidden_elems = true;
        }
        ?>
        <h3 class="ui dividing header">
            <?php MainWP_Settings_Indicator::render_indicator( 'header', 'settings-field-indicator-backups' ); ?>
            <?php esc_html_e( 'Backup Settings', 'mainwp' ); ?>
            <div class="sub header"><?php /* translators: 1: opening anchor tag, 2: closing anchor tag */ printf( esc_html__( 'Built-In Backups back up your Child Sites directly from this dashboard. %1$sBackup Extensions%2$s for third-party plugins are also available.', 'mainwp' ), '<a href="https://mainwp.com/extensions/extension-category/backups/" target="_blank">', '</a>' ); // NOSONAR - noopener - open safe. ?></div>
        </h3>
        <?php
        if ( MainWP_System_Utility::is_team_control_staff() ) {
            ?>
            <div class="ui blue message"><?php esc_html_e( 'Only WordPress administrators can change backup settings.', 'mainwp' ); ?></div>
            <?php
            return;
        }
        ?>
        <?php if ( ! empty( $primaryBackupMethods ) ) : ?>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups">
            <label class="six wide column middle aligned"><?php esc_html_e( 'Select primary backup system', 'mainwp' ); ?></label>
            <div class="ten wide column">
                <select class="ui dropdown" name="mainwp_primaryBackup" id="mainwp_primaryBackup">
                    <option value=""><?php esc_html_e( 'Built-In Backups', 'mainwp' ); ?></option>
                    <?php
                    foreach ( $primaryBackupMethods as $method ) {
                        echo '<option value="' . esc_attr( $method['value'] ) . '" ' . ( ( $primaryBackup === $method['value'] ) ? 'selected' : '' ) . '>' . esc_html( $method['title'] ) . '</option>';
                    }
                    ?>

                </select>
            </div>
        </div>
        <?php endif; ?>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_enableNativeBackups', (int) $enableNativeBackups );
            esc_html_e( 'Enable Built-In Backups', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" name="mainwp_options_enableNativeBackups" id="mainwp_options_enableNativeBackups" <?php echo 0 === (int) $enableNativeBackups ? '' : 'checked="true"'; ?>/>
            </div>
        </div>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field <?php echo isset( $countErrors['mainwp_options_backupOnServer'] ) ? 'error' : ''; ?>" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="1">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_backupsOnServer', (int) $backupsOnServer );
            esc_html_e( 'Leftover backup files to keep', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <span data-tooltip="<?php esc_attr_e( 'How many older downloaded backup files to keep in each site\'s backup folder on this dashboard when they are not part of a completed snapshot. 0 keeps them all.', 'mainwp' ); ?>" data-inverted=""><input type="text" class="settings-field-value-change-handler" name="mainwp_options_backupOnServer" value="<?php echo esc_attr( $backupsOnServer ); ?>" <?php echo isset( $countErrors['mainwp_options_backupOnServer'] ) ? 'aria-invalid="true" aria-describedby="mainwp-backup-server-count-error"' : ''; ?>/></span>
                <?php if ( isset( $countErrors['mainwp_options_backupOnServer'] ) ) : ?>
                    <div class="ui pointing red basic label" id="mainwp-backup-server-count-error" role="alert"><?php echo esc_html( $countErrors['mainwp_options_backupOnServer'] ); ?></div>
                <?php endif; ?>
                <span class="ui small text"><?php esc_html_e( 'This only cleans up leftover files. It does not limit how many Built-In Backups are kept: scheduled backups follow the retention set on each backup task, and Back Up Now follows the setting below.', 'mainwp' ); ?></span>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="5">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_on_demand_retention_count', (int) $onDemandRetentionCount );
            esc_html_e( 'On-demand backups to keep', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <span data-tooltip="<?php esc_attr_e( 'How many on-demand (Back up now) snapshots to keep per site before the oldest are pruned. Minimum 1.', 'mainwp' ); ?>" data-inverted=""><input type="text" class="settings-field-value-change-handler" name="mainwp_options_onDemandRetentionCount" value="<?php echo esc_attr( $onDemandRetentionCount ); ?>"/></span>
                <span class="ui small text"><?php esc_html_e( 'Counts the backups made with Back Up Now on the Snapshots & Restore page, per site.', 'mainwp' ); ?></span>
            </div>
        </div>

        <?php $startOffsetError = isset( $countErrors['mainwp_options_backupStartOffset'] ); ?>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field <?php echo $startOffsetError ? 'error' : ''; ?>" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="0">
            <label class="six wide column middle aligned" for="mainwp-backup-start-offset">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_backup_start_offset_minutes', (int) $startOffsetMinutes, true, 0 );
            esc_html_e( 'Spread scheduled backup starts', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <span data-tooltip="<?php /* translators: %d: maximum number of minutes. */ echo esc_attr( sprintf( __( 'Maximum delay in minutes, from 0 to %d.', 'mainwp' ), MainWP_Backup_Settings::MAX_START_OFFSET_MINUTES ) ); ?>" data-inverted=""><input type="text" inputmode="numeric" class="settings-field-value-change-handler" name="mainwp_options_backupStartOffset" id="mainwp-backup-start-offset" value="<?php echo esc_attr( $startOffsetMinutes ); ?>" <?php echo $startOffsetError ? 'aria-invalid="true" aria-describedby="mainwp-backup-start-offset-error"' : ''; ?>/></span>
                <?php if ( $startOffsetError ) : ?>
                    <div class="ui pointing red basic label" id="mainwp-backup-start-offset-error" role="alert"><?php echo esc_html( $countErrors['mainwp_options_backupStartOffset'] ); ?></div>
                <?php endif; ?>
                <span class="ui small text"><?php esc_html_e( "Starts each daily, weekly or monthly backup task up to this many minutes after its scheduled time, so tasks set for the same time don't all start at once. Each task keeps the same delay every run. 0 turns this off. Interval tasks are not affected.", 'mainwp' ); ?></span>
            </div>
        </div>

        <?php $diagnosticsEnabled = ! empty( $countErrors ) ? ! empty( $submitted['mainwp_options_backupDiagnosticsEnabled'] ) : MainWP_Backup_Diagnostics::is_enabled(); ?>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="0">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_backup_diagnostics_enabled', (int) $diagnosticsEnabled );
            esc_html_e( 'Backup run diagnostics', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <div class="ui toggle checkbox">
                    <input type="checkbox" class="settings-field-value-change-handler" name="mainwp_options_backupDiagnosticsEnabled" id="mainwp_options_backupDiagnosticsEnabled" <?php echo $diagnosticsEnabled ? 'checked="true"' : ''; ?>/>
                </div>
                <div style="margin-top: .5em;"><span class="ui small text">
                    <?php esc_html_e( 'Records detailed timing and progress data for every backup and restore run, which helps pinpoint slowdowns and failures. The data stays on this dashboard until you export it and is trimmed automatically after two weeks.', 'mainwp' ); ?>
                </span></div>
                <?php if ( $diagnosticsEnabled ) : ?>
                    <button type="button" class="ui basic button" id="mainwp-backup-diagnostics-export"><?php esc_html_e( 'Export diagnostics data', 'mainwp' ); ?></button>
                    <span id="mainwp-backup-diagnostics-export-status"></span>
                    <script type="text/javascript">
                    jQuery( document ).on( 'click', '#mainwp-backup-diagnostics-export', function () {
                        var btn = jQuery( this ), status = jQuery( '#mainwp-backup-diagnostics-export-status' );
                        btn.addClass( 'loading disabled' );
                        status.text( '' );
                        jQuery.post( ajaxurl, {
                            action: 'mainwp_backup_diagnostics_export',
                            security: '<?php echo esc_js( wp_create_nonce( 'mainwp_backup_diagnostics_export' ) ); ?>'
                        }, function ( response ) {
                            btn.removeClass( 'loading disabled' );
                            if ( response && response.url ) {
                                window.location.href = response.url;
                            } else {
                                status.text( response && response.error ? response.error : '<?php echo esc_js( __( 'The export could not be built.', 'mainwp' ) ); ?>' );
                            }
                        }, 'json' ).fail( function () {
                            btn.removeClass( 'loading disabled' );
                            status.text( '<?php echo esc_js( __( 'The export could not be built.', 'mainwp' ) ); ?>' );
                        } );
                    } );
                    </script>
                <?php endif; ?>
            </div>
        </div>

        <?php
        $testRestoreDatabase      = ! empty( $countErrors ) ? (string) ( $submitted['mainwp_options_testRestoreDatabase'] ?? '' ) : MainWP_Backup_Settings::get_test_restore_database();
        $testRestoreDatabaseError = isset( $countErrors['mainwp_options_testRestoreDatabase'] );
        ?>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field <?php echo $testRestoreDatabaseError ? 'error' : ''; ?>" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="">
            <label class="six wide column middle aligned" for="mainwp-backup-test-restore-database">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_testrestore_database', $testRestoreDatabase, true, '' );
            esc_html_e( 'Test Restore database', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <input type="text" class="settings-field-value-change-handler" name="mainwp_options_testRestoreDatabase" id="mainwp-backup-test-restore-database" value="<?php echo esc_attr( $testRestoreDatabase ); ?>" maxlength="64" autocomplete="off" spellcheck="false" aria-describedby="mainwp-backup-test-restore-database-help<?php echo $testRestoreDatabaseError ? ' mainwp-backup-test-restore-database-error' : ''; ?>" <?php echo $testRestoreDatabaseError ? 'aria-invalid="true"' : ''; ?>/>
                <?php if ( $testRestoreDatabaseError ) : ?>
                    <div class="ui pointing red basic label" id="mainwp-backup-test-restore-database-error" role="alert"><?php echo esc_html( $countErrors['mainwp_options_testRestoreDatabase'] ); ?></div>
                <?php endif; ?>
                <div style="margin-top: .5em;"><span class="ui small text" id="mainwp-backup-test-restore-database-help"><?php esc_html_e( 'Leave this empty unless your host only allows database names that start with your account prefix, as cPanel does. In that case, create an empty database in cPanel, add your Dashboard database user (DB_USER in wp-config.php) to it with All Privileges, and enter the full database name here, such as account_testrestore. Keep that database for Test Restore only: each run loads a backup into it and deletes those tables afterwards.', 'mainwp' ); ?></span></div>
            </div>
        </div>

        <?php
        $encryptionEnabled = MainWP_Backup_Encryption::instance()->is_enabled_setting();
        if ( ! empty( $countErrors ) ) {
            $encryptionEnabled = ! empty( $submitted['mainwp_options_enableBackupEncryption'] );
        }
        $recoveryBlob = MainWP_Backup_Encryption::instance()->get_recovery_blob();
        // Same test as the save handler, so the form asks for the proof the save will check.
        $hasRecoveryPassphrase = ! empty( $recoveryBlob['wrapped_kek'] );
        // Read-only render flag carried through the settings-save redirect, same mechanism as the
        // existing message=saved flag: it never gates anything, it only decides whether a warning shows.
        $encryptionForcedOff = isset( $_GET['backup_encryption_forced_off'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['backup_encryption_forced_off'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $passphraseRejected  = isset( $_GET['backup_recovery_passphrase_rejected'] ) ? sanitize_key( wp_unslash( $_GET['backup_recovery_passphrase_rejected'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        ?>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="0">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_backup_encryption_enabled', (int) $encryptionEnabled );
            esc_html_e( 'Encrypt backup archives', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <div class="ui toggle checkbox">
                    <input type="checkbox" class="settings-field-value-change-handler" name="mainwp_options_enableBackupEncryption" id="mainwp_options_enableBackupEncryption" <?php echo $encryptionEnabled ? 'checked="true"' : ''; ?>/>
                </div>
                <div style="margin-top: .5em;"><span class="ui small text">
                    <?php esc_html_e( 'Encrypts each backup archive on the dashboard before it is uploaded to remote storage, so the provider only ever holds ciphertext. Applies to new backups; existing snapshots are unchanged. Set a recovery passphrase below before turning this on.', 'mainwp' ); ?>
                </span></div>
                <?php if ( $encryptionForcedOff ) : ?>
                <div class="ui small red message" style="margin-top: 1em;">
                    <?php esc_html_e( 'Encryption could not be enabled because no recovery passphrase is set. Set a recovery passphrase below, then save again.', 'mainwp' ); ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?>>
            <label class="six wide column middle aligned"><?php esc_html_e( 'Backup recovery passphrase', 'mainwp' ); ?></label>
            <div class="ten wide column">
                <?php if ( in_array( $passphraseRejected, array( 'short', 'mismatch', 'current', 'current_mismatch', 'key_mismatch', 'account_password' ), true ) ) : ?>
                <div class="ui small red message" style="margin-top: 1em;">
                    <?php echo esc_html( self::get_recovery_passphrase_rejection_message( $passphraseRejected ) ); ?>
                </div>
                <?php endif; ?>
                <?php if ( $hasRecoveryPassphrase ) : ?>
                <input type="password" autocomplete="current-password" name="mainwp_options_backupEncryptionCurrentPassphrase" id="mainwp_options_backupEncryptionCurrentPassphrase" value="" placeholder="<?php esc_attr_e( 'Current recovery passphrase', 'mainwp' ); ?>"/>
                <?php else : ?>
                <input type="password" autocomplete="current-password" name="mainwp_options_backupEncryptionAccountPassword" id="mainwp_options_backupEncryptionAccountPassword" value="" placeholder="<?php esc_attr_e( 'Your WordPress password', 'mainwp' ); ?>"/>
                <?php endif; ?>
                <input type="password" autocomplete="new-password" name="mainwp_options_backupEncryptionPassphrase" id="mainwp_options_backupEncryptionPassphrase" value="" placeholder="<?php echo $hasRecoveryPassphrase ? esc_attr__( 'New recovery passphrase', 'mainwp' ) : esc_attr__( 'Set a recovery passphrase', 'mainwp' ); ?>"/>
                <div style="margin-top: .5em;"><span class="ui small text">
                    <?php esc_html_e( 'This passphrase recovers your encrypted backups if the dashboard and its key file are lost. Store it somewhere safe and separate from the dashboard. A long, unique passphrase (20 characters or more) is strongly recommended. To change it, enter the current passphrase and a new one. Leave both blank to keep the current one. Setting the first passphrase asks for your WordPress password.', 'mainwp' ); ?>
                </span></div>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="tar.gz">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_archiveFormat', $archiveFormat );
            esc_html_e( 'Archive format', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <select class="ui dropdown settings-field-value-change-handler" name="mainwp_archiveFormat" id="mainwp_archiveFormat">
                    <option value="zip"
                    <?php
                    if ( 'zip' === $archiveFormat ) :
                        ?>
                        selected<?php endif; ?>><?php esc_html_e( 'Zip', 'mainwp' ); ?></option>
                    <option value="tar"
                    <?php
                    if ( 'tar' === $archiveFormat ) :
                        ?>
                        selected<?php endif; ?>><?php esc_html_e( 'Tar', 'mainwp' ); ?></option>
                    <option value="tar.gz"
                    <?php
                    if ( ( false === $archiveFormat ) || ( 'tar.gz' === $archiveFormat ) ) :
                        ?>
                        selected<?php endif; ?>><?php esc_html_e( 'Tar GZip', 'mainwp' ); ?></option>
                    <option value="tar.bz2"
                    <?php
                    if ( 'tar.bz2' === $archiveFormat ) :
                        ?>
                        selected<?php endif; ?>><?php esc_html_e( 'Tar BZip2', 'mainwp' ); ?></option>
                </select>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?>
        <?php
        if ( empty( $hidden_elems ) && 'zip' !== $archiveFormat ) {
            echo 'style="display: none;"';
        }
        ?>
        default-indi-value="1"
        >
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_maximumFileDescriptorsAuto', (int) $maximumFileDescriptorsAuto );
            esc_html_e( 'Auto detect maximum file descriptors on child sites', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" name="mainwp_maximumFileDescriptorsAuto" id="mainwp_maximumFileDescriptorsAuto" value="1" <?php echo $maximumFileDescriptorsAuto ? 'checked="checked"' : ''; ?>/>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?>
        <?php
        if ( empty( $hidden_elems ) && 'zip' !== $archiveFormat ) {
            echo 'style="display: none;"';
        }
        ?>
        default-indi-value="155" >
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_maximumFileDescriptors', (int) $maximumFileDescriptors );
            esc_html_e( 'Maximum file descriptors fallback value', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column">
                <input type="text" class="settings-field-value-change-handler" name="mainwp_options_maximumFileDescriptors" id="mainwp_options_maximumFileDescriptors" value="<?php echo esc_attr( $maximumFileDescriptors ); ?>"/>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" default-indi-value="1" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?>
        <?php
        if ( empty( $hidden_elems ) && 'zip' !== $archiveFormat ) {
            echo 'style="display: none;"';
        }
        ?>
        >
            <label class="six wide column middle aligned">
                <?php
                MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_options_loadFilesBeforeZip', (int) $loadFilesBeforeZip );
                esc_html_e( 'Load files in memory before zipping', 'mainwp' );
                ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" inverted-value="1" name="mainwp_options_loadFilesBeforeZip" id="mainwp_options_loadFilesBeforeZip" value="1" <?php echo $loadFilesBeforeZip ? 'checked="checked"' : ''; ?>/>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="1">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_notificationOnBackupFail', (int) $notificationOnBackupFail );
            esc_html_e( 'Send email when backup fails', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" inverted-value="1" name="mainwp_options_notificationOnBackupFail" id="mainwp_options_notificationOnBackupFail" value="1" <?php echo $notificationOnBackupFail ? 'checked="checked"' : ''; ?>/>
            </div>
        </div>
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="1">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_notificationOnBackupStart', (int) $notificationOnBackupStart );
            esc_html_e( 'Send email when backup starts', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" inverted-value="1" name="mainwp_options_notificationOnBackupStart"  id="mainwp_options_notificationOnBackupStart" value="1" <?php echo $notificationOnBackupStart ? 'checked="checked"' : ''; ?>/>
            </div>
        </div>

        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups mainwp-native-backup-field" <?php echo $hidden_elems ? 'style="display:none"' : ''; ?> default-indi-value="1">
            <label class="six wide column middle aligned">
            <?php
            MainWP_Settings_Indicator::render_not_default_indicator( 'mainwp_chunkedBackupTasks', (int) $chunkedBackupTasks );
            esc_html_e( 'Execute backup tasks in chunks', 'mainwp' );
            ?>
            </label>
            <div class="ten wide column ui toggle checkbox">
                <input type="checkbox" class="settings-field-value-change-handler" inverted-value="1" name="mainwp_options_chunkedBackupTasks"  id="mainwp_options_chunkedBackupTasks" value="1" <?php echo $chunkedBackupTasks ? 'checked="checked"' : ''; ?>/>
            </div>
        </div>
        <script type="text/javascript">
            jQuery( function ( $ ) {
                function syncBackupSettingsVisibility() {
                    var nativeEnabled = $( '#mainwp_options_enableNativeBackups' ).is( ':checked' );
                    var primary = $( '#mainwp_primaryBackup' ).val() || '';
                    var showNative = nativeEnabled && primary === '';
                    $( '.mainwp-native-backup-field' ).toggle( showNative );
                    var zip = showNative && $( '#mainwp_archiveFormat' ).val() === 'zip';
                    $( '#mainwp_maximumFileDescriptorsAuto, #mainwp_options_maximumFileDescriptors, #mainwp_options_loadFilesBeforeZip' ).closest( '.ui.grid.field' ).toggle( zip );
                    var encryption = $( '#mainwp_options_enableBackupEncryption' ).is( ':checked' );
                    var recoveryNotice = <?php echo $encryptionForcedOff || '' !== $passphraseRejected ? 'true' : 'false'; ?>;
                    $( '#mainwp_options_backupEncryptionPassphrase' ).closest( '.ui.grid.field' ).toggle( showNative && ( encryption || recoveryNotice ) );
                    $( '#mainwp-backup-diagnostics-export, #mainwp-backup-diagnostics-export-status' ).toggle( showNative && $( '#mainwp_options_backupDiagnosticsEnabled' ).is( ':checked' ) );
                }
                $( '#mainwp_options_enableNativeBackups, #mainwp_primaryBackup, #mainwp_archiveFormat, #mainwp_options_enableBackupEncryption, #mainwp_options_backupDiagnosticsEnabled' ).on( 'change', syncBackupSettingsVisibility );
                syncBackupSettingsVisibility();
            } );
        </script>
        <?php
    }

    /**
     * Method render_individual_settings()
     *
     * Render per-site backup settings.
     *
     * @param mixed $website Website data.
     */
    public static function render_individual_settings( $website ): void {  //phpcs:ignore -- NOSONAR - complex.

        $primaryBackup        = $website && ! empty( $website->primary_backup_method ) ? $website->primary_backup_method : 'global';
        $primary_methods      = array();
        $primary_methods      = apply_filters_deprecated( 'mainwp-getprimarybackup-methods', array( $primary_methods ), '4.0.7.2', 'mainwp_getprimarybackup_methods' );  // @deprecated Use 'mainwp_getprimarybackup_methods' instead. NOSONAR - not IP.
        $primaryBackupMethods = apply_filters( 'mainwp_getprimarybackup_methods', $primary_methods );

        if ( ! is_array( $primaryBackupMethods ) ) {
            $primaryBackupMethods = array();
        }

        ?>
        <div class="ui basic accordion mainwp-blank-accordion mainwp-sidebar-accordion" id="mainwp-edit-site-backup-settings-accordion">
            <h2 class="ui dividing header title">
                <i class="right dropdown icon"></i>
                <?php MainWP_Settings_Indicator::render_indicator( 'header', 'settings-field-indicator-backups' ); ?>
                <?php esc_html_e( 'Backup Settings', 'mainwp' ); ?>
                <div class="sub header"><?php /* translators: 1: opening anchor tag, 2: closing anchor tag */ printf( esc_html__( 'Built-In Backups back up your Child Sites directly from this dashboard. %1$sBackup Extensions%2$s for third-party plugins are also available.', 'mainwp' ), '<a href="https://mainwp.com/extensions/extension-category/backups/" target="_blank">', '</a>' ); // NOSONAR - noopener - open safe. ?></div>
            </h2>
            <div class="content">
        <div class="ui grid field settings-field-indicator-wrapper settings-field-indicator-backups">
            <label class="six wide column middle aligned"><?php esc_html_e( 'Select primary backup system', 'mainwp' ); ?></label>
            <div class="ten wide column">
                <select class="ui dropdown" name="mainwp_primaryBackup" id="mainwp_primaryBackup">
                    <?php
                    echo '<option value="global" ' . ( 'global' === $primaryBackup ? 'selected' : '' ) . '>' . esc_html__( 'Use global setting', 'mainwp' ) . '</option>';
                    foreach ( $primaryBackupMethods as $method ) {
                        echo '<option value="' . esc_attr( $method['value'] ) . '" ' . ( ( $primaryBackup === $method['value'] ) ? 'selected' : '' ) . '>' . esc_html( $method['title'] ) . '</option>';
                    }
                    ?>

                </select>
            </div>
        </div>
            </div>
        </div>
        <?php
    }
}
