
// Shared single-site and scheduled-task progress list. The wire phase stays
// separate from the translated label; a percentage describes this phase only.
globalThis.mainwpBackupProgressSteps = function (list, phase, percent, status, backupType) {
    const phases = [
        ['queued', MainWP.I18n.t('Initiate Backup'), MainWP.I18n.t('Initiating Backup'), MainWP.I18n.t('Backup Initiated')],
        ['dumping_db', MainWP.I18n.t('Export Database'), MainWP.I18n.t('Exporting Database'), MainWP.I18n.t('Database Exported')],
        ['archiving_files', MainWP.I18n.t('Archive Files'), MainWP.I18n.t('Archiving Files'), MainWP.I18n.t('Files Archived')],
        ['uploading', MainWP.I18n.t('Transfer Backup'), MainWP.I18n.t('Transferring Backup'), MainWP.I18n.t('Backup Transferred')],
        ['submitting', MainWP.I18n.t('Finalize Backup'), MainWP.I18n.t('Finalizing Backup'), MainWP.I18n.t('Backup Finalized')]
    ].filter(function (step) {
        return !(backupType === 'files' && step[0] === 'dumping_db') && !(backupType === 'db' && step[0] === 'archiving_files');
    });
    const completed = status === 'completed' || phase === 'completed';
    const failed = status === 'failed' || phase === 'failed';
    const cancelled = status === 'cancelled';
    const knownIndex = phases.findIndex(step => step[0] === phase);
    if (knownIndex >= 0) list.data('backup-phase', phase);
    const index = knownIndex >= 0 ? knownIndex : phases.findIndex(step => step[0] === list.data('backup-phase'));
    let rows = list.data('backup-steps');
    if (!rows || list.data('backup-type') !== backupType) {
        list.empty();
        rows = [];
        list.data('backup-steps', rows).data('backup-type', backupType);
    }
    phases.forEach(function (step, position) {
        const done = completed || (index >= 0 && position < index);
        const current = !completed && position === index;
        if (!rows[position]) {
            const row = jQuery('<div class="item"></div>').appendTo(list);
            const icon = jQuery('<i></i>').appendTo(jQuery('<div class="right floated content"></div>').appendTo(row));
            const label = jQuery('<div class="content"></div>').appendTo(row);
            rows[position] = {icon, label};
        }
        const icon = (done ? 'green check' : current ? (failed ? 'red times' : cancelled ? 'yellow stop' : 'green circle notched loading') : 'grey clock outline') + ' icon';
        if (rows[position].icon.attr('class') !== icon) rows[position].icon.attr('class', icon);
        rows[position].label.text(done ? step[3] : current ? step[2] : step[1]);
    });
};

let mainwpBackupTaskMonitor = null;
const mainwpBackupTaskMonitors = new Map();

/**
 * Backup
 */
let backupDownloadRunning = false;
let backupError = false;
let backupCompleted = false;
let backupContinueRetries = 0;

jQuery(function () {
    jQuery(document).on('keydown', '#managesite-backup-status-close, #managebackups-task-status-close', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            jQuery(this).trigger('click');
        }
    });
    jQuery('#backup_btnSubmit').on('click', function () {
        backup();
    });
    jQuery('#managesite-backup-status-close').on('click', function () {
        backupDownloadRunning = false;
        mainwpPopup('#managesite-backup-status-box').close(true);
    });
});
let backup = function () {
    backupError = false;
    backupCompleted = false;
    backupContinueRetries = 0;

    jQuery('#backup_loading').show();
    let remote_destinations = jQuery('#backup_location_remote').hasClass('mainwp_action_down') ? jQuery.map(jQuery('#backup_destination_list').find('input[name="remote_destinations[]"]'), function (el) {
        return { id: jQuery(el).val(), title: jQuery(el).attr('title'), type: jQuery(el).attr('destination_type') };
    }) : [];

    let type = jQuery('#mainwp-backup-type').val();
    let sizeKey = (type == 'files') ? 'full' : type; // A files archive sizes like a full one.
    let size = jQuery('#backup_site_' + sizeKey + '_size').val();
    if (type == 'full' || type == 'files') {
        size = size * 1024 * 1024 / 2.4; //Guessing how large the zip will be
    }
    let fileName = jQuery('#backup_filename').val();
    let fileNameUID = mainwp_uid();
    let loadFilesBeforeZip = jQuery('[name="mainwp_options_loadFilesBeforeZip"]:checked').val();

    let backupPid = Math.round(new Date().getTime() / 1000);
    let data = mainwp_secure_data({
        action: 'mainwp_backup',
        site_id: jQuery('#backup_site_id').val(),
        pid: backupPid,
        type: type,
        exclude: jQuery('#excluded_folders_list').val(),
        excludebackup: (jQuery('#mainwp-known-backup-locations').is(':checked') ? 1 : 0),
        excludecache: (jQuery('#mainwp-known-cache-locations').is(':checked') ? 1 : 0),
        excludenonwp: (jQuery('#mainwp-non-wordpress-folders').is(':checked') ? 1 : 0),
        excludezip: (jQuery('#mainwp-zip-archives').is(':checked') ? 1 : 0),
        filename: fileName,
        fileNameUID: fileNameUID,
        archiveFormat: jQuery('#mainwp_archiveFormat').val(),
        maximumFileDescriptorsOverride: jQuery('#mainwp_options_maximumFileDescriptorsOverride_override').is(':checked') ? 1 : 0,
        maximumFileDescriptorsAuto: (jQuery('#mainwp_maximumFileDescriptorsAuto').is(':checked') ? 1 : 0),
        maximumFileDescriptors: jQuery('#mainwp_options_maximumFileDescriptors').val(),
        loadFilesBeforeZip: loadFilesBeforeZip,
        subfolder: jQuery('#backup_subfolder').val()
    }, true);

    mainwpPopup('#managesite-backup-status-box').getContentEl().html(dateToHMS(new Date()) + ' ' + MainWP.I18n.t('Creating the backup file on the child site, this might take a while depending on the size. Please be patient.') + ' <div id="managesite-createbackup-status-progress" class="ui green progress"><div class="bar"><div class="progress"></div></div></div>');
    jQuery('#managesite-createbackup-status-progress').progress({ value: 0, total: size });

    mainwpPopup('#managesite-backup-status-box').init({
        callback: function () {
            // Refresh the downloadable-archives list in place instead of
            // reloading the whole page, and only after a clean completion.
            if (backupCompleted && !backupError) {
                let refreshData = mainwp_secure_data({
                    action: 'mainwp_backup_refresh_archives',
                    site_id: jQuery('#backup_site_id').val()
                });
                jQuery.post(ajaxurl, refreshData, function (response) {
                    if (response && response.result) {
                        jQuery('#mainwp-downloadable-archives-list').html(response.result);
                    }
                }, 'json');
            }
        }
    });
    let backsprocessContentEl = mainwpPopup('#managesite-backup-status-box').getContentEl();

    let fnc = function (pSiteId, pType, pFileName, pFileNameUID) {
        return function (pFunction) {
            let data2 = mainwp_secure_data({
                action: 'mainwp_createbackup_getfilesize',
                siteId: pSiteId,
                type: pType,
                fileName: pFileName,
                fileNameUID: pFileNameUID
            }, false);

            jQuery.ajax({
                url: ajaxurl,
                data: data2,
                method: 'POST',
                success: function (pFunc) {
                    return function (response) {
                        if (backupCreateRunning && response.error) {
                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 1000);
                            return;
                        }

                        if (backupCreateRunning) {
                            let progressBar = jQuery('#managesite-createbackup-status-progress');
                            if (progressBar.progress('get value') < progressBar.progress('get total')) {
                                progressBar.progress('set progress', response.size);
                            }

                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 1000);
                        }
                    }
                }(pFunction),
                error: function (pFunc) {
                    return function () {
                        if (backupCreateRunning) {
                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 10000);
                        }
                    }
                }(pFunction),
                dataType: 'json'
            });
        }
    }(jQuery('#backup_site_id').val(), type, fileName, fileNameUID);

    setTimeout(function () {
        fnc(fnc);
    }, 1000);

    backupCreateRunning = true;
    jQuery.ajax({
        url: ajaxurl,
        data: data,
        method: 'POST',
        success: function (pSiteId, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, pData) {
            return function (response) {
                if (response.error || !response.result) {
                    backup_retry_fail(pSiteId, pData, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, response.error ? response.error : '');
                } else {
                    backupCreateRunning = false;

                    let progressBar = jQuery('#managesite-createbackup-status-progress');
                    progressBar.progress('set progress', parseFloat(progressBar.progress('get total')));

                    appendToDiv(backsprocessContentEl, MainWP.I18n.t('Backup file on child site created successfully!'));

                    backup_download_file(pSiteId, pType, response.result.url, response.result.local, response.result.regexfile, response.result.size, response.result.subfolder, pRemoteDestinations);
                }
            }
        }(jQuery('#backup_site_id').val(), remote_destinations, backupPid, type, jQuery('#backup_subfolder').val(), fileName, data),
        error: function (pSiteId, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, pData) {
            return function () {
                backup_retry_fail(pSiteId, pData, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename);
            }
        }(jQuery('#backup_site_id').val(), remote_destinations, backupPid, type, jQuery('#backup_subfolder').val(), fileName, data),
        dataType: 'json'
    });
};

let backup_retry_fail = function (siteId, pData, remoteDestinations, pid, type, subfolder, filename, responseError) {
    let backsprocessContentEl = mainwpPopup('#managesite-backup-status-box').getContentEl();
    //we've got the pid file!!!!
    let data = mainwp_secure_data({
        action: 'mainwp_backup_checkpid',
        site_id: siteId,
        pid: pid,
        type: type,
        subfolder: subfolder,
        filename: filename
    });

    jQuery.ajax({
        url: ajaxurl,
        data: data,
        method: 'POST',
        success: function (response) {
            if (response.status == 'done') {
                backupCreateRunning = false;

                let progressBar = jQuery('#managesite-createbackup-status-progress');
                progressBar.progress('set progress', parseFloat(progressBar.progress('get total')));

                //download!!!
                appendToDiv(backsprocessContentEl, MainWP.I18n.t('Backup file on child site created successfully!'));

                backup_download_file(siteId, type, response.result.file, response.result.local, response.result.regexfile, response.result.size, response.result.subfolder, remoteDestinations);
            } else if (response.status == 'stalled') {
                backupContinueRetries++;

                if (backupContinueRetries > 15) {
                    if (responseError != undefined) {
                        appendToDiv(backsprocessContentEl, ' ' + mainwp_backup_error_html(responseError));
                    } else {
                        appendToDiv(backsprocessContentEl, ' <span class="mainwp-red">' + MainWP.I18n.t('ERROR') + ': ' + MainWP.I18n.t('The backup timed out before the child site finished responding. The site may be overloaded, or the host may be limiting long-running requests.') + ' <a href="https://mainwp.com/help/docs/mainwp-introduction/resolving-system-requirement-issues/">' + MainWP.I18n.t('See this help document for possible fixes.') + '</a> (mainwp_backup_timeout)</span>'); // NOSONAR - noopener - open safe.
                    }
                } else {
                    appendToDiv(backsprocessContentEl, ' ' + MainWP.I18n.t('Backup stalled, trying to resume from last file...'));
                    pData['filename'] = response.result.file;
                    pData['append'] = 1;
                    pData = mainwp_secure_data(pData, true); //Rescure

                    jQuery.ajax({
                        url: ajaxurl,
                        data: pData,
                        method: 'POST',
                        success: function (pSiteId, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, pData) {
                            return function (response) {
                                if (response.error || !response.result) {
                                    backup_retry_fail(pSiteId, pData, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, response.error ? response.error : '');
                                } else {
                                    backupCreateRunning = false;

                                    let progressBar = jQuery('#managesite-createbackup-status-progress');
                                    progressBar.progress('set progress', parseFloat(progressBar.progress('get total')));

                                    appendToDiv(backsprocessContentEl, MainWP.I18n.t('Backupfile on child site created successfully.'));

                                    backup_download_file(pSiteId, pType, response.result.url, response.result.local, response.result.regexfile, response.result.size, response.result.subfolder, pRemoteDestinations);
                                }
                            }
                        }(siteId, remoteDestinations, pid, type, subfolder, filename, pData),
                        error: function (pSiteId, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename, pData) {
                            return function () {
                                backup_retry_fail(pSiteId, pData, pRemoteDestinations, pBackupPid, pType, pSubfolder, pFilename);
                            }
                        }(siteId, remoteDestinations, pid, type, subfolder, filename, pData),
                        dataType: 'json'
                    });
                }
            } else if (response.status == 'invalid') {
                backupCreateRunning = false;

                if (responseError != undefined) {
                    appendToDiv(backsprocessContentEl, ' ' + mainwp_backup_error_html(responseError));
                } else {
                    appendToDiv(backsprocessContentEl, ' <span class="mainwp-red">' + MainWP.I18n.t('ERROR') + ': ' + MainWP.I18n.t('The backup timed out before the child site finished responding. The site may be overloaded, or the host may be limiting long-running requests.') + ' <a href="https://mainwp.com/help/docs/mainwp-introduction/resolving-system-requirement-issues/">' + MainWP.I18n.t('See this help document for possible fixes.') + '</a> (mainwp_backup_timeout)</span>'); // NOSONAR - noopener - open safe.
                }
            } else if (response.error && response.status == undefined) {
                backupCreateRunning = false;

                appendToDiv(backsprocessContentEl, ' ' + mainwp_backup_error_html(response.error));
            } else {
                // busy or other.
                setTimeout(function () {
                    backup_retry_fail(siteId, pData, remoteDestinations, pid, type, subfolder, filename, responseError);
                }, 10000);
            }
        },
        error: function () {
            setTimeout(function () {
                backup_retry_fail(siteId, pData, remoteDestinations, pid, type, subfolder, filename, responseError);
            }, 10000);
        },
        dataType: 'json'
    });
};

backup_download_file = function (pSiteId, type, url, file, regexfile, size, subfolder, remote_destinations) {
    let backsprocessContentEl = mainwpPopup('#managesite-backup-status-box').getContentEl();
    appendToDiv(backsprocessContentEl, MainWP.I18n.t('Downloading the file.') + ' <div id="managesite-backup-status-progress" class="ui green progress"><div class="bar"><div class="progress"></div></div></div>');
    jQuery('#managesite-backup-status-progress').progress({ value: 0, total: size });

    let fnc = function (file) {
        return function (pFunction) {
            let data = mainwp_secure_data({
                action: 'mainwp_backup_getfilesize',
                site_id: pSiteId,
                local: file
            });
            jQuery.ajax({
                url: ajaxurl,
                data: data,
                method: 'POST',
                success: function (pFunc) {
                    return function (response) {
                        if (backupCreateRunning && response.error) {
                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 5000);
                            return;
                        }

                        if (backupDownloadRunning) {
                            let progressBar = jQuery('#managesite-backup-status-progress');
                            if (progressBar.progress('get value') < progressBar.progress('get total')) {
                                progressBar.progress('set progress', response.result);
                            }

                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 1000);
                        }
                    }
                }(pFunction),
                error: function (pFunc) {
                    return function () {
                        if (backupCreateRunning) {
                            setTimeout(function () {
                                pFunc(pFunc);
                            }, 10000);
                        }
                    }
                }(pFunction),
                dataType: 'json'
            });
        }
    }(file);

    setTimeout(function () {
        fnc(fnc);
    }, 1000);

    let data = mainwp_secure_data({
        action: 'mainwp_backup_download_file',
        site_id: pSiteId,
        type: type,
        url: url,
        size: size,
        local: file
    });
    backupDownloadRunning = true;

    jQuery.ajax({
        url: ajaxurl,
        data: data,
        method: 'POST',
        success: function (pSiteId, pFile, pRegexFile, pSubfolder, pRemoteDestinations, pSize, pType, pUrl) {
            return function (response) {
                backupDownloadRunning = false;

                if (response.error) {
                    // The error HTML already states what failed, with severity and
                    // a diagnostic code; no generic "Backup failed" line on top.
                    appendToDiv(backsprocessContentEl, mainwp_backup_error_html(response.error));
                    return;
                }

                jQuery('#managesite-backup-status-progress').progress('set progress', pSize);
                appendToDiv(backsprocessContentEl, MainWP.I18n.t('Download from child site completed.'));

                let newData = mainwp_secure_data({
                    action: 'mainwp_backup_delete_file',
                    site_id: pSiteId,
                    file: pUrl
                });
                jQuery.post(ajaxurl, newData, function () { }, 'json');
                backup_upload_file(pSiteId, pFile, pRegexFile, pSubfolder, pRemoteDestinations, pType, pSize);
            }
        }(pSiteId, file, regexfile, subfolder, remote_destinations, size, type, url),
        error: function () {
            // Clearing the flag also stops the file-size poller above, which
            // reschedules itself for as long as the download is running.
            backupDownloadRunning = false;
            backupError = true;
            appendToDiv(backsprocessContentEl, ' <span class="mainwp-red">' + MainWP.I18n.t('ERROR') + ': ' + MainWP.I18n.t('The download from the child site failed. Check that the site is reachable and try again.') + '</span>');
        },
        dataType: 'json'
    });
};

// The client-driven remote-destination upload flow this function used to
// gate on (action: mainwp_backup_upload_file) has no PHP handler on this
// branch - server-side FTP/Dropbox/S3/GCS upload now happens inside the
// backup executor itself, and no template renders #backup_destination_list,
// so pRemoteDestinations is always empty here in practice. The dead branch
// and its retry-fail sibling (backup_upload_file_retry_fail) are removed;
// this always finishes the same way real backups already do today.
backup_upload_file = function (pSiteId, pFile, pRegexFile, pSubfolder, pRemoteDestinations, pType, pSize) {
    let backsprocessContentEl = mainwpPopup('#managesite-backup-status-box').getContentEl();
    backupCompleted = true;
    appendToDiv(backsprocessContentEl, MainWP.I18n.t('Backup completed!'));
    // The archive list refreshes in place when the user closes the modal
    // (see the init callback), so do not auto-close or reload the page.
};


/**
 * Manage backups page
 */
jQuery(function () {
    jQuery(document).on('click', '.backup_destination_exclude', function () {
        jQuery(this).parent().parent().animate({ height: 0 }, {
            duration: 'slow', complete: function () {
                jQuery(this).remove();
            }
        });
    });
    jQuery('#mainwp_managebackups_add').on('click', function (event) {
        mainwp_managebackups_add(event);
    });
    jQuery('#mainwp_managebackups_update').on('click', function (event) {
        mainwp_managebackups_update(event);
    });
    jQuery(document).on('click', '.backup_run_now', function () {
        managebackups_run_now(jQuery(this));
        return false;
    });
    jQuery(document).on('click', '#managebackups-task-status-close', function () {
        backupDownloadRunning = false;
        if (mainwpBackupTaskMonitor) {
            mainwpBackupTaskMonitor.close();
        }
        jQuery('#managebackups-task-status-box').modal('hide');
    });
    managebackups_init();

});
managebackups_exclude_folder = function (pElement) {
    let folder = pElement.parent().attr('rel') + "\n";
    if (jQuery('#excluded_folders_list').val().includes(folder))
        return;

    jQuery('#excluded_folders_list').val(jQuery('#excluded_folders_list').val() + folder);
};

// Render the recorded phase and percent in the site's existing progress bar.
let managebackups_render_task_phase = function (siteId, progress) {
    let parts = [progress.label || ''];
    let pct = (progress.percent !== null && progress.percent !== undefined) ? progress.percent : null;
    if (pct !== null) {
        parts.push(pct + '%');
    }
    jQuery('.managebackups-task-status-phase[siteId="' + siteId + '"]').text(parts.join(' '));
    let progressBar = jQuery('.managebackups-task-status-progress[siteId="' + siteId + '"]');
    if (pct !== null) {
        progressBar.progress('set percent', pct);
    }
};
managebackups_run_now = function (el) {
    const clickedTask = jQuery(el).attr('task_id');
    const previous = mainwpBackupTaskMonitor;
    const existing = mainwpBackupTaskMonitors.get(clickedTask);
    if (previous && previous !== existing) {
        previous.pause();
    }
    if (existing && (existing.active || existing.result)) {
        mainwpBackupTaskMonitor = existing;
        existing.resume();
        return;
    }
    let manageBackupsPollTimer = null;
    let manageBackupsPollGeneration = 1;
    let generation = manageBackupsPollGeneration;
    // Whole megabytes would show a small database-only upload as 0 MB.
    const uploadBytes = bytes => {
        const value = Math.max(0, Number(bytes) || 0);
        return value < 1048576 ? Math.round(value / 1024) + ' KB' : Math.round(value / 1048576) + ' MB';
    };
    const POLL_INTERVAL_MS = 3000;
    const QUEUED_NOTICE_MS = 2 * 60 * 1000;
    const QUEUED_LIMIT_MS = 15 * 60 * 1000;
    const UPLOAD_LIMIT_MS = 60 * 60 * 1000;
    el = jQuery(el);
    const originalText = el.text();
    const monitor = {taskId: el.attr('task_id'), active: true, result: false, paused: false};
    mainwpBackupTaskMonitor = monitor;
    mainwpBackupTaskMonitors.set(clickedTask, monitor);
    el.text(MainWP.I18n.t('View Progress'));
    const modal = jQuery('#managebackups-task-status-box');
    const content = jQuery('<div></div>').appendTo(modal.find('.mainwp-modal-content').empty());
    const overall = jQuery('#mainwp-task-backup-progress').removeClass('success error').progress({percent: 0, autoSuccess: false});
    jQuery('#mainwp-task-backup-progress-label').text(MainWP.I18n.t('Starting the backup task...'));
    modal.modal({closable: false}).modal('show');
    let taskId = el.attr('task_id');
    const cancelRun = function () {
        const button = jQuery(this);
        mainwp_confirm(MainWP.I18n.t('Cancel this backup run? Finished sites keep their backups and the schedule does not change.'), function () {
            if (mainwpBackupTaskMonitor !== monitor || monitor.paused) return;
            button.prop('disabled', true);
            jQuery.post(ajaxurl, mainwp_secure_data({action: 'mainwp_native_backup_task_cancel_run', task_id: taskId, run: started}), function (response) {
                const result = managebackups_cancel_run_message(response);
                if (mainwpBackupTaskMonitor === monitor && !monitor.paused) waiting.show().removeClass('green yellow red').addClass(result.color).text(result.text);
            }, 'json').fail(function () {
                if (mainwpBackupTaskMonitor === monitor && !monitor.paused) waiting.show().addClass('red').text(MainWP.I18n.t('Could not cancel the backup. Try again.'));
            }).always(function () { if (mainwpBackupTaskMonitor === monitor && !monitor.paused) button.prop('disabled', false); });
        });
    };
    jQuery('#mainwp-task-backup-cancel').off('click').on('click', cancelRun);
    let admitted = false;
    let started = 0;
    let click = 0;
    let baseline = null;
    let initiationId = '';
    let failures = 0;
    let queuedSince = null;
    let closedSince = null;
    let lastResponse = null;
    let startError = null;
    let serverOffset = 0;
    let display = null;
    let rows = {};
    let waiting = jQuery('<div class="ui message">').text(MainWP.I18n.t('Please wait…')).appendTo(content);
    let siteList = jQuery('<div class="ui middle aligned divided list">').appendTo(content);
    let restoreLink = function () {
        el.removeClass('loading disabled').text(MainWP.I18n.t('View Result'));
        monitor.active = false;
        monitor.paused = false;
        monitor.result = true;
        jQuery('#mainwp-task-backup-cancel').hide();
    };
    let startFailed = function (error) {
        restoreLink();
        overall.removeClass('active').addClass('error');
        jQuery('#mainwp-task-backup-progress-label').text(MainWP.I18n.t('Backup could not be started'));
        appendToDiv(content, mainwp_backup_error_html(error || MainWP.I18n.t('The backup task could not be started. Reload the page and try again.')));
    };
    let statusFailed = function (error) {
        waiting.empty();
        restoreLink();
        overall.removeClass('active');
        jQuery('#mainwp-task-backup-progress-label').text(MainWP.I18n.t('Backup status unavailable'));
        appendToDiv(content, mainwp_backup_error_html(error || MainWP.I18n.t('The backup status could not be read. The backup may still be running. Reload the page to check its status.')));
    };
    let schedulePoll = function (delay = POLL_INTERVAL_MS) {
        if (generation !== manageBackupsPollGeneration) {
            return;
        }
        const remaining = closedSince === null ? delay : Math.max(0, closedSince + UPLOAD_LIMIT_MS - Date.now());
        const scheduledGeneration = generation;
        manageBackupsPollTimer = setTimeout(function () {
            if (scheduledGeneration === manageBackupsPollGeneration) poll();
        }, Math.min(delay, remaining));
    };
    let queuedExpired = function () {
        if (queuedSince === null || Date.now() - queuedSince < QUEUED_LIMIT_MS) {
            return false;
        }
        restoreLink();
        waiting.text(lastResponse && lastResponse.run_open
            ? MainWP.I18n.t('Another run of this task is already in progress. This click did not start a new run. Check the task status later.')
            : MainWP.I18n.t('The backup could not start while another backup was running. The task was not run. Try again later.'));
        return true;
    };
    let render = function (response) {
        if (generation !== manageBackupsPollGeneration) {
            return;
        }
        lastResponse = response;
        let queued = response.status === 'queued' && Number(started) === 0 && click > 0;
        queuedSince = queued ? (queuedSince ?? Date.now()) : null;
        if (queuedExpired()) {
            return;
        }
        waiting.toggle(response.status === 'queued' || !!response.run_open).text(response.status === 'queued' ? MainWP.I18n.t('Queued behind another backup step. This one starts as soon as that step finishes. Keep this tab open until then.') : '');
        if (queued && Date.now() - queuedSince >= QUEUED_NOTICE_MS) {
            waiting.text(MainWP.I18n.t('Still queued while another backup is running. Elapsed wait: %d minutes. Keep this tab open until this backup starts.').replace('%d', Math.floor((Date.now() - queuedSince) / 60000)));
        } else if (response.status !== 'queued' && response.run_open && response.lane === 'busy') {
            waiting.text(MainWP.I18n.t('Backups are running in the background; this page refreshes as they finish.'));
        }
        let closed = response.status === 'completed' || response.status === 'completed_with_errors';
        const sites = response.sites || [];
        const finished = sites.filter(site => site.status === 'completed' || site.status === 'failed').length;
        const uploadProgress = sites.flatMap(site => site.upload_progress || []);
        const uploadTotal = uploadProgress.reduce((total, job) => total + job.bytes_total, 0);
        const uploadDone = uploadProgress.reduce((total, job) => total + job.bytes_done, 0);
        const pendingUploads = uploadProgress.filter(job => !['done', 'failed'].includes(job.state));
        const serverNow = Date.now() / 1000 + serverOffset;
        const retryWait = closed && pendingUploads.length > 0 && pendingUploads.every(job => job.state === 'retrying' && job.next_retry_at > 0)
            ? Math.min(300000, Math.max(POLL_INTERVAL_MS, (Math.min(...pendingUploads.map(job => job.next_retry_at)) - serverNow) * 1000))
            : POLL_INTERVAL_MS;
        const uploading = closed && uploadProgress.some(job => !['done', 'failed'].includes(job.state));
        const percent = uploading ? (uploadTotal ? Math.min(100, Math.floor(uploadDone * 100 / uploadTotal)) : 0) : (sites.length ? Math.round(finished * 100 / sites.length) : 0);
        overall.progress({percent: percent, autoSuccess: false});
        jQuery('#mainwp-task-backup-progress-label').text(uploading ? MainWP.I18n.t('Uploading backups to storage: %d%').replace('%d', percent) : closed ? MainWP.I18n.t('Backup task finished; checking storage uploads') : MainWP.I18n.t('%1$d of %2$d sites finished').replace('%1$d', finished).replace('%2$d', sites.length));
        jQuery('#mainwp-task-backup-cancel').toggle(!!response.run_open && Number(started) > 0).attr('task_id', taskId).attr('run', started);
        if (closed && closedSince === null) {
            closedSince = Date.now();
        }
        let uploadsPending = closed && (response.sites || []).some(function (site) {
            return site.uploads && site.uploads.pending > 0;
        });
        (response.sites || []).forEach(function (site) {
            if (!rows[site.id]) {
                let row = jQuery('<div class="item"></div>').appendTo(siteList);
                let right = jQuery('<div class="right floated content"></div>').appendTo(row);
                let icon = jQuery('<i class="grey clock outline icon"></i>').appendTo(right);
                let body = jQuery('<div class="content"></div>').appendTo(row);
                jQuery('<div class="header"></div>').text(site.name).appendTo(body);
                let bar = jQuery('<div class="ui green progress managebackups-task-status-progress"><div class="bar"><div class="progress"></div></div><div class="label managebackups-task-status-phase"></div></div>').attr('siteId', site.id).appendTo(body);
                let label = bar.find('.label').attr('siteId', site.id);
                let error = jQuery('<div class="mainwp-red mainwp-backup-error-text"></div>').attr('aria-live', 'polite').appendTo(body);
                let steps = jQuery('<div class="ui middle aligned divided list"></div>').appendTo(body);
                bar.progress({value: 0, total: 100, autoSuccess: false});
                rows[site.id] = {label: label, bar: bar, error: error, steps: steps, icon: icon};
            }
            let row = rows[site.id];
            row.label.removeClass('mainwp-red');
            row.bar.show();
            // Rewriting the live region would announce an unchanged error on every poll.
            const errorText = site.status === 'failed' ? (site.error || MainWP.I18n.t('Backup task failed.')) : '';
            if (row.error.text() !== errorText) {
                row.error.text(errorText);
            }
            managebackups_render_task_phase(site.id, site);
            mainwpBackupProgressSteps(row.steps, site.phase || (site.status === 'queued' ? 'queued' : ''), site.percent, site.status, site.snapshot ? site.snapshot.type : el.attr('task_type'));
            row.icon.attr('class', (site.status === 'completed' ? 'green check' : site.status === 'failed' ? 'red times' : 'green circle notched loading') + ' icon');
            if (site.status === 'completed') {
                let label = MainWP.I18n.t('Snapshot recorded') + ' (' + (site.snapshot ? site.snapshot.type : el.attr('task_type')) + ')';
                if (site.uploads && site.uploads.total > 0) {
                    label += '. ' + MainWP.I18n.t('%1$d of %2$d uploaded').replace('%1$d', site.uploads.complete).replace('%2$d', site.uploads.total);
                    if (site.uploads.failed > 0) {
                        label += '. ' + MainWP.I18n.t('%d upload(s) failed.').replace('%d', site.uploads.failed);
                        row.label.addClass('mainwp-red');
                    }
                }
                row.label.text(label);
                row.bar.progress('set percent', 100);
                if (site.uploads && site.uploads.pending > 0) {
                    let pendingLabel = MainWP.I18n.t('Backup done, uploading to storage');
                    if (site.uploads.failed > 0) {
                        pendingLabel += '. ' + MainWP.I18n.t('%d upload(s) failed.').replace('%d', site.uploads.failed);
                    }
                    row.label.text(pendingLabel);
                }
                (site.upload_progress || []).forEach(function (job, index) {
                    row.uploads = row.uploads || [];
                    if (!row.uploads[index]) {
                        const item = jQuery('<div class="item"></div>').appendTo(row.steps);
                        const icon = jQuery('<i></i>').appendTo(jQuery('<div class="right floated content"></div>').appendTo(item));
                        const body = jQuery('<div class="content"></div>').appendTo(item);
                        const label = jQuery('<div></div>').appendTo(body);
                        const bar = jQuery('<div class="ui small blue progress"><div class="bar"></div></div>').appendTo(body);
                        const activity = jQuery('<small></small>').appendTo(body);
                        row.uploads[index] = {icon, label, bar, activity};
                    }
                    const upload = row.uploads[index];
                    const icon = (job.state === 'failed' ? 'red times' : job.state === 'done' ? 'green check' : 'green circle notched loading') + ' icon';
                    if (upload.icon.attr('class') !== icon) upload.icon.attr('class', icon);
                    let label = MainWP.I18n.t('Uploading to %1$s: %2$s of %3$s').replace('%1$s', () => job.destination).replace('%2$s', uploadBytes(job.bytes_done)).replace('%3$s', uploadBytes(job.bytes_total));
                    if (job.state === 'waiting') label = MainWP.I18n.t('Waiting for the upload to start');
                    if (job.state === 'verifying') label = MainWP.I18n.t('Verifying the upload');
                    if (job.state === 'retrying') label = MainWP.I18n.t('Upload interrupted, retrying at %s').replace('%s', new Date(job.next_retry_at * 1000).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'}));
                    if (job.state === 'failed') label = MainWP.I18n.t('Upload failed');
                    if (job.state === 'done') label = MainWP.I18n.t('Uploaded to %s').replace('%s', () => job.destination);
                    upload.label.text(label);
                    upload.bar.progress({percent: job.bytes_total ? Math.min(100, Math.floor(job.bytes_done * 100 / job.bytes_total)) : 0, autoSuccess: false});
                    const age = Math.max(0, Math.floor(Date.now() / 1000 + serverOffset) - job.updated);
                    upload.activity.text(age > 60 && !['done', 'failed'].includes(job.state) ? MainWP.I18n.t('Last activity %d seconds ago').replace('%d', age) : '');
                });
            } else if (site.status === 'failed') {
                row.bar.hide();
            }
        });
        const uploadsExpired = uploadsPending && Date.now() - closedSince >= UPLOAD_LIMIT_MS;
        if (uploadsExpired) {
            waiting.show().text(MainWP.I18n.t('Remaining uploads continue in the background. Check the Snapshots page for their state.'));
        }
        if (response.status === 'running' || response.status === 'queued' || (uploadsPending && !uploadsExpired)) {
            schedulePoll(retryWait);
            return;
        }
        restoreLink();
        let message;
        if (response.status === 'completed') {
            message = MainWP.I18n.t('Backup task completed.');
        } else if (response.status === 'completed_with_errors') {
            message = MainWP.I18n.t('Backup task completed with errors.');
        } else {
            message = MainWP.I18n.t('Backup task failed.');
        }
        jQuery('#mainwp-task-backup-progress-label').text(message);
        jQuery('<div class="ui message"></div>').addClass(response.status === 'completed' ? 'green' : 'yellow').text(message).prependTo(content);
        if (response.errors) {
            jQuery('<div class="mainwp-red mainwp-backup-error-text">').text(response.errors).appendTo(content);
        }
        if (response.notices) {
            jQuery('<div>').text(response.notices).appendTo(content);
        }
    };
    let poll = function () {
        // Resuming after a close starts a new generation; a reply sent before
        // the close must not count as the resumed chain's.
        const pollGeneration = generation;
        if (pollGeneration !== manageBackupsPollGeneration) {
            return;
        }
        // A status request can claim a slot, so enforce the wait limit before posting.
        if (queuedExpired()) {
            return;
        }
        if (closedSince !== null && Date.now() - closedSince >= UPLOAD_LIMIT_MS) {
            render(lastResponse);
            return;
        }
        jQuery.post(ajaxurl, mainwp_secure_data({action: 'mainwp_backuptask_run_status', task_id: taskId, started: started, click: click, baseline: baseline, initiation_id: initiationId}), function (response) {
            if (pollGeneration !== manageBackupsPollGeneration) {
                return;
            }
            failures = 0;
            if (!response || response.error || !response.status) {
                statusFailed(response && response.error);
                return;
            }
            if (Number(response.server_time) > 0) serverOffset = Number(response.server_time) - Date.now() / 1000;
            started = response.started;
            click = response.click;
            baseline = response.baseline ?? baseline;
            render(response);
        }, 'json').fail(function () {
            if (pollGeneration !== manageBackupsPollGeneration) {
                return;
            }
            if (++failures >= 3) {
                statusFailed();
            } else {
                schedulePoll();
            }
        });
    };
    monitor.pause = function () {
        if (monitor.paused) return;
        ++manageBackupsPollGeneration;
        clearTimeout(manageBackupsPollTimer);
        manageBackupsPollTimer = null;
        monitor.paused = true;
        display = {
            percent: overall.progress('get percent'),
            classes: overall.attr('class'),
            label: jQuery('#mainwp-task-backup-progress-label').text(),
            cancel: jQuery('#mainwp-task-backup-cancel').is(':visible')
        };
        // Detached rows retain their progress widgets when another task owns the modal.
        content.detach();
    };
    monitor.close = function () {
        monitor.pause();
        if (monitor.result) {
            mainwpBackupTaskMonitors.delete(taskId);
            el.removeClass('loading disabled').text(originalText);
        }
        if (mainwpBackupTaskMonitor === monitor) mainwpBackupTaskMonitor = null;
    };
    monitor.resume = function () {
        if (!monitor.paused) {
            modal.modal('show');
            return;
        }
        monitor.paused = false;
        generation = ++manageBackupsPollGeneration;
        modal.find('.mainwp-modal-content').empty().append(content);
        overall.attr('class', display.classes).progress({percent: display.percent, autoSuccess: false});
        jQuery('#mainwp-task-backup-progress-label').text(display.label);
        jQuery('#mainwp-task-backup-cancel').toggle(display.cancel).prop('disabled', false).attr('task_id', taskId).attr('run', started).off('click').on('click', cancelRun);
        modal.modal('show');
        if (startError !== null && !monitor.result) {
            startFailed(startError);
        } else if (admitted && monitor.active) {
            poll();
        }
    };
    // A dialog closed before run_now answers still keeps the run's identity,
    // so View Progress can follow the run this click started.
    jQuery.post(ajaxurl, mainwp_secure_data({action: 'mainwp_backuptask_run_now', task_id: taskId}), function (response) {
        if (!response || response.error || !response.job_id) {
            startError = response && response.error || MainWP.I18n.t('The backup task could not be started. Reload the page and try again.');
            if (mainwpBackupTaskMonitor === monitor && !monitor.paused) startFailed(startError);
            return;
        }
        admitted = true;
        started = response.started;
        click = response.click;
        baseline = response.baseline ?? null;
        initiationId = response.initiation_id ?? '';
        if (Number(response.server_time) > 0) serverOffset = Number(response.server_time) - Date.now() / 1000;
        if (mainwpBackupTaskMonitor === monitor && !monitor.paused) {
            render(response);
        }
    }, 'json').fail(function () {
        startError = MainWP.I18n.t('The backup task could not be started. Reload the page and try again.');
        if (mainwpBackupTaskMonitor === monitor && !monitor.paused) startFailed(startError);
    });
};

managebackups_init = function () {
    setVisible('#mainwp_managebackups_add_errors', false);

    jQuery('#mainwp_managebackups_add_errors').html();
    jQuery('#mainwp_managebackups_add_message').html();
};

mainwp_managebackups_update = function () {
    managebackups_init();

    let errors = [];
    if (jQuery('#mainwp_managebackups_add_name').val() == '') {
        errors.push(MainWP.I18n.t('Please enter a valid name for your backup task'));
    }
    let selected_groups = [];
    let selected_sites = [];
    if (jQuery('input[name="select_by"]').val() == 'site') {
        jQuery("input[name='selected_sites[]']:checked").each(function () {
            selected_sites.push(jQuery(this).val());
        });
        if (selected_sites.length == 0) {
            errors.push(MainWP.I18n.t('Please select websites or groups to add a backup task.'));
        }
    } else {
        jQuery("input[name='selected_groups[]']:checked").each(function () {
            selected_groups.push(jQuery(this).val());
        });
        if (selected_groups.length == 0) {
            errors.push(MainWP.I18n.t('Please select websites or groups to add a backup task.'));
        }
    }

    if (errors.length > 0) {
        feedback('mainwp-message-zone', errors, 'red');
    } else {
        feedback('mainwp-message-zone', MainWP.I18n.t('Adding the task...'), 'green');

        jQuery('#mainwp_managebackups_update').attr('disabled', 'true');

        //let loadFilesBeforeZip = jQuery( '[name="mainwp_options_loadFilesBeforeZip"]:checked' ).val();
        let name = jQuery('#mainwp_managebackups_add_name').val();
        name = name.replace(/"/g, '&quot;');
        let data = mainwp_secure_data({
            action: 'mainwp_updatebackup',
            id: jQuery('#mainwp_managebackups_edit_id').val(),
            name: name,
            schedule: jQuery('#mainwp-backup-task-schedule').val(),
            type: jQuery('#mainwp-backup-type').val(),
            exclude: (jQuery('#mainwp-backup-type').val() != 'db' ? jQuery('#excluded_folders_list').val() : ''),
            excludebackup: (jQuery('#mainwp-known-backup-locations').is(':checked') ? 1 : 0),
            excludecache: (jQuery('#mainwp-known-cache-locations').is(':checked') ? 1 : 0),
            excludenonwp: (jQuery('#mainwp-non-wordpress-folders').is(':checked') ? 1 : 0),
            excludezip: (jQuery('#mainwp-zip-archives').is(':checked') ? 1 : 0),
            'groups[]': selected_groups,
            'sites[]': selected_sites,
            subfolder: jQuery('#mainwp_managebackups_add_subfolder').val(),
            filename: jQuery('#backup_filename').val(),
            archiveFormat: jQuery('#mainwp_archiveFormat').val(),
            zipForceOverride: (jQuery('#mainwp-backup-zip-force-override').is(':checked') ? 1 : 0),
            maximumFileDescriptorsOverride: jQuery('#mainwp_options_maximumFileDescriptorsOverride_override').is(':checked') ? 1 : 0,
            maximumFileDescriptorsAuto: (jQuery('#mainwp_maximumFileDescriptorsAuto').is(':checked') ? 1 : 0),
            maximumFileDescriptors: jQuery('#mainwp_options_maximumFileDescriptors').val(),
            'destinations[]': (jQuery('#mainwp-backup-task-destinations').length ? (jQuery('#mainwp-backup-task-destinations').val() || []) : []),
            schedule_interval_hours: jQuery('#mainwp-schedule-interval-hours').val(),
            schedule_time_of_day: jQuery('#mainwp-schedule-time-of-day').val(),
            schedule_day_of_week: jQuery('#mainwp-schedule-day-of-week').val(),
            schedule_day_of_month: jQuery('#mainwp-schedule-day-of-month').val(),
            retention_count: jQuery('#mainwp-backup-retention-count').val(),
            retention_days: jQuery('#mainwp-backup-retention-days').val(),
            retention_storage_mb: jQuery('#mainwp-backup-retention-storage-mb').val(),
            max_chain_length: jQuery('#mainwp-backup-max-chain-length').val(),
            remove_local_after_upload: (jQuery('#mainwp-backup-remove-local-after-upload').is(':checked') ? 1 : 0),
            delete_cloud_copies: (jQuery('#mainwp-backup-delete-cloud-copies').is(':checked') ? 1 : 0),
            //loadFilesBeforeZip: loadFilesBeforeZip
        });
        jQuery.post(ajaxurl, data, function (response) {
            managebackups_init();
            if (response.error != undefined) {
                feedback('mainwp-message-zone', response.error, 'red');
            } else {
                feedback('mainwp-message-zone', response.result, 'green');
            }

            jQuery('#mainwp_managebackups_update').prop("disabled", false);
        }, 'json').fail(function () {
            managebackups_init();
            feedback('mainwp-message-zone', MainWP.I18n.t('The backup task could not be saved. Reload the page and try again.'), 'red');
            jQuery('#mainwp_managebackups_update').prop("disabled", false);
        });
    }
};
mainwp_managebackups_add = function () {
    managebackups_init();

    let errors = [];
    if (jQuery('#mainwp_managebackups_add_name').val() == '') {
        errors.push(MainWP.I18n.t('Please enter a valid name for your backup task'));
    }
    let selected_sites = [];
    let selected_groups = [];
    if (jQuery('input[name="select_by"]').val() == 'site') {
        jQuery("input[name='selected_sites[]']:checked").each(function () {
            selected_sites.push(jQuery(this).val());
        });
        if (selected_sites.length == 0) {
            errors.push(MainWP.I18n.t('Please select websites or groups.'));
        }
    } else {
        jQuery("input[name='selected_groups[]']:checked").each(function () {
            selected_groups.push(jQuery(this).val());
        });
        if (selected_groups.length == 0) {
            errors.push(MainWP.I18n.t('Please select websites or groups.'));
        }
    }


    if (errors.length > 0) {
        feedback('mainwp-message-zone', errors, 'red');
    } else {
        feedback('mainwp-message-zone', MainWP.I18n.t('Adding the task...'), 'green');

        jQuery('#mainwp_managebackups_add').attr('disabled', 'true');

        let loadFilesBeforeZip = jQuery('[name="mainwp_options_loadFilesBeforeZip"]:checked').val();
        let name = jQuery('#mainwp_managebackups_add_name').val();
        name = name.replace(/"/g, '&quot;');
        let data = mainwp_secure_data({
            action: 'mainwp_addbackup',
            name: name,
            schedule: jQuery('#mainwp-backup-task-schedule').val(),
            type: jQuery('#mainwp-backup-type').val(),
            exclude: (jQuery('#mainwp-backup-type').val() != 'db' ? jQuery('#excluded_folders_list').val() : ''),
            excludebackup: (jQuery('#mainwp-known-backup-locations').is(':checked') ? 1 : 0),
            excludecache: (jQuery('#mainwp-known-cache-locations').is(':checked') ? 1 : 0),
            excludenonwp: (jQuery('#mainwp-non-wordpress-folders').is(':checked') ? 1 : 0),
            excludezip: (jQuery('#mainwp-zip-archives').is(':checked') ? 1 : 0),
            'groups[]': selected_groups,
            'sites[]': selected_sites,
            subfolder: jQuery('#mainwp_managebackups_add_subfolder').val(),
            filename: jQuery('#backup_filename').val(),
            archiveFormat: jQuery('#mainwp_archiveFormat').val(),
            zipForceOverride: (jQuery('#mainwp-backup-zip-force-override').is(':checked') ? 1 : 0),
            maximumFileDescriptorsOverride: jQuery('#mainwp_options_maximumFileDescriptorsOverride_override').is(':checked') ? 1 : 0,
            maximumFileDescriptorsAuto: (jQuery('#mainwp_maximumFileDescriptorsAuto').is(':checked') ? 1 : 0),
            maximumFileDescriptors: jQuery('#mainwp_options_maximumFileDescriptors').val(),
            'destinations[]': (jQuery('#mainwp-backup-task-destinations').length ? (jQuery('#mainwp-backup-task-destinations').val() || []) : []),
            schedule_interval_hours: jQuery('#mainwp-schedule-interval-hours').val(),
            schedule_time_of_day: jQuery('#mainwp-schedule-time-of-day').val(),
            schedule_day_of_week: jQuery('#mainwp-schedule-day-of-week').val(),
            schedule_day_of_month: jQuery('#mainwp-schedule-day-of-month').val(),
            retention_count: jQuery('#mainwp-backup-retention-count').val(),
            retention_days: jQuery('#mainwp-backup-retention-days').val(),
            retention_storage_mb: jQuery('#mainwp-backup-retention-storage-mb').val(),
            max_chain_length: jQuery('#mainwp-backup-max-chain-length').val(),
            remove_local_after_upload: (jQuery('#mainwp-backup-remove-local-after-upload').is(':checked') ? 1 : 0),
            delete_cloud_copies: (jQuery('#mainwp-backup-delete-cloud-copies').is(':checked') ? 1 : 0),
            loadFilesBeforeZip: loadFilesBeforeZip
        });
        jQuery.post(ajaxurl, data, function (response) {
            managebackups_init();
            if (response.error != undefined) {
                feedback('mainwp-message-zone', response.error, 'red');
            } else {
                location.href = 'admin.php?page=ManageBackups&a=1';
                feedback('mainwp-message-zone', response.result, 'green');
            }
            jQuery('#mainwp_managebackups_add').prop("disabled", false);
        }, 'json').fail(function () {
            managebackups_init();
            feedback('mainwp-message-zone', MainWP.I18n.t('The backup task could not be saved. Reload the page and try again.'), 'red');
            jQuery('#mainwp_managebackups_add').prop("disabled", false);
        });
    }
};
managebackups_remove = function (element) {
    let id = jQuery(element).attr('task_id');
    managebackups_init();
    jQuery('#task-status-' + id).html(MainWP.I18n.t('Loading deletion preview...'));
    let previewError = MainWP.I18n.t('The deletion preview could not be loaded. Reload the page and try again.');
    let isPreview = function (response) {
        let strings = function (list) {
            return Array.isArray(list) && list.every(item => typeof item === 'string');
        };
        return response && response.error == undefined && !response.notask && strings(response.warnings) && strings(response.summary) && Array.isArray(response.snapshots);
    };
    // Every value comes from task, site and destination names, so it is set as text.
    let renderScope = function (target, response) {
        target.empty();
        response.summary.forEach(function (line) {
            target.append(jQuery('<p>').text(line));
        });
        if (!response.snapshots.length) {
            return;
        }
        let table = jQuery('<table class="ui very compact small table"><thead><tr></tr></thead><tbody></tbody></table>');
        [MainWP.I18n.t('Site'), MainWP.I18n.t('Type'), MainWP.I18n.t('Created'), MainWP.I18n.t('Cloud copies')].forEach(function (heading) {
            table.find('thead tr').append(jQuery('<th>').text(heading));
        });
        response.snapshots.forEach(function (snapshot) {
            let row = jQuery('<tr>');
            ['site', 'type', 'created', 'cloud'].forEach(function (key) {
                row.append(jQuery('<td>').text(snapshot && snapshot[key] != undefined ? String(snapshot[key]) : ''));
            });
            table.find('tbody').append(row);
        });
        target.append(jQuery('<div style="max-height: 240px; overflow-y: auto;">').append(table));
    };
    let data = mainwp_secure_data({
        action: 'mainwp_removebackup',
        id: id,
        dry_run: 1,
        delete_snapshots: 1
    });
    jQuery.post(ajaxurl, data, function (response) {
        jQuery('#task-status-' + id).html('');
        if (!isPreview(response)) {
            let error = response && typeof response.error === 'string' && response.error ? response.error : previewError;
            managebackups_show_message(jQuery('<div>').text(error).html(), 'red');
            return;
        }
        let msg = MainWP.I18n.t('Are you sure you want to delete this backup task?') +
            '<div class="ui form" style="margin-top: 1em;"><div class="field">' +
            '<div class="ui checkbox"><input type="checkbox" id="mainwp-backup-task-delete-snapshots" checked="checked">' +
            '<label for="mainwp-backup-task-delete-snapshots">' + MainWP.I18n.t("Also delete this task's snapshots") + '</label></div>' +
            '<div><em>' + MainWP.I18n.t('Leave this unticked to keep the snapshots. They stay in Snapshots & Restore until you delete them with Clean Up.') + '</em></div>' +
            '</div></div>';
        let retentionWarning = response.warnings.join(' ');
        let previewRequest = 0;
        let previewReady = true;
        let currentPreviewError = previewError;
        msg += '<div id="mainwp-backup-task-delete-scope"></div>';
        msg += '<div id="mainwp-backup-task-delete-warnings" class="ui yellow message"' + (retentionWarning ? '' : ' style="display:none"') + '>' + jQuery('<div>').text(retentionWarning).html() + '</div>';
        let confirmRemoval = function () {
            if (!previewReady) {
                managebackups_show_message(jQuery('<div>').text(currentPreviewError).html(), 'red');
                return false;
            }
            // Read before the modal is reused: the checkbox lives in its content.
            let deleteSnapshots = jQuery('#mainwp-backup-task-delete-snapshots').is(':checked') ? 1 : 0;
            jQuery('#task-status-' + id).html(MainWP.I18n.t('Removing the task. A task with many snapshots can take several minutes.'));
            let data = mainwp_secure_data({
                action: 'mainwp_removebackup',
                id: id,
                delete_snapshots: deleteSnapshots
            });
            jQuery.post(ajaxurl, data, function (pElement) {
                return function (response) {
                    managebackups_init();
                    let result = '';
                    let error = '';
                    if (response.error != undefined) {
                        error = response.error;
                    } else if (response.result == 'SUCCESS') {
                        result = MainWP.I18n.t('The task has been removed.');
                    } else {
                        error = MainWP.I18n.t('An undefined error occurred.');
                    }

                    if (error != '') {
                        managebackups_show_message(error, 'red');
                    }
                    if (result != '') {
                        setHtml('#mainwp_managebackups_add_message', result);
                    }
                    jQuery('#task-status-' + id).html('');
                    if (error == '') {
                        jQuery(pElement).closest('tr').remove();
                    }
                }
            }(element), 'json').fail(function () {
                jQuery('#task-status-' + id).html('');
                managebackups_show_message(
                    MainWP.I18n.t('The deletion result could not be confirmed. Reload the page before trying again.'),
                    'red'
                );
            });
        };
        mainwp_confirm(msg, confirmRemoval);
        jQuery('#mainwp-modal-confirm').modal('setting', 'onApprove', function () {
            if (!previewReady) {
                return false;
            }
            confirmRemoval();
        });
        let previewCheckbox = jQuery('#mainwp-backup-task-delete-snapshots');
        let previewWarnings = jQuery('#mainwp-backup-task-delete-warnings');
        let previewScope = jQuery('#mainwp-backup-task-delete-scope');
        renderScope(previewScope, response);
        previewCheckbox.on('change', function () {
            let request = ++previewRequest;
            previewReady = false;
            currentPreviewError = previewError;
            previewScope.empty();
            previewWarnings.text(MainWP.I18n.t('Loading deletion preview...')).toggle(true);
            let data = mainwp_secure_data({
                action: 'mainwp_removebackup',
                id: id,
                dry_run: 1,
                delete_snapshots: previewCheckbox.is(':checked') ? 1 : 0
            });
            jQuery.post(ajaxurl, data, function (response) {
                if (request !== previewRequest) {
                    return;
                }
                if (!isPreview(response)) {
                    currentPreviewError = response && typeof response.error === 'string' && response.error ? response.error : previewError;
                    previewWarnings.text(currentPreviewError).toggle(true);
                    return;
                }
                previewReady = true;
                renderScope(previewScope, response);
                let warning = response.warnings.join(' ');
                previewWarnings.text(warning).toggle(!!warning);
            }, 'json').fail(function () {
                if (request === previewRequest) {
                    previewWarnings.text(previewError).toggle(true);
                }
            });
        });
    }, 'json').fail(function () {
        jQuery('#task-status-' + id).html('');
        managebackups_show_message(previewError, 'red');
    });
    return false;
};
managebackups_resume = function (element) {
    let id = jQuery(element).attr('task_id');
    managebackups_init();

    jQuery('#task-status-' + id).html(MainWP.I18n.t('Resuming the task...'));
    let data = mainwp_secure_data({
        action: 'mainwp_resumebackup',
        id: id
    });
    jQuery.post(ajaxurl, data, function (pElement, pId) {
        return function (response) {
            managebackups_init();
            let result = '';
            let error = '';
            if (response.error != undefined) {
                error = response.error;
            } else if (response.result == 'SUCCESS') {
                result = MainWP.I18n.t('The task has been resumed.');
            } else {
                error = MainWP.I18n.t('An undefined error occurred.');
            }

            if (error != '') {
                managebackups_show_message(error, 'red');
            }
            if (result != '') {
                setHtml('#mainwp_managebackups_add_message', result);
            }
            jQuery('#task-status-' + id).html('');

            if (error == '') {
                // The row's Paused label, next run and visible action all
                // change, so redraw the list rather than patch one link.
                location.reload();
            }
        }
    }(element, id), 'json');

    return false;
};
managebackups_pause = function (element) {
    let id = jQuery(element).attr('task_id');
    managebackups_init();

    jQuery('#task-status-' + id).html(MainWP.I18n.t('Pausing the task...'));
    let data = mainwp_secure_data({
        action: 'mainwp_pausebackup',
        id: id
    });
    jQuery.post(ajaxurl, data, function (pElement, pId) {
        return function (response) {
            managebackups_init();
            let result = '';
            let error = '';
            if (response.error != undefined) {
                error = response.error;
            } else if (response.result == 'SUCCESS') {
                result = MainWP.I18n.t('The task has been paused.');
            } else {
                error = MainWP.I18n.t('An undefined error occurred.');
            }

            if (error != '') {
                managebackups_show_message(error, 'red');
            }
            if (result != '') {
                setHtml('#mainwp_managebackups_add_message', result);
            }
            jQuery('#task-status-' + id).html('');
            if (error == '') {
                // The row's Paused label, next run and visible action all
                // change, so redraw the list rather than patch one link.
                location.reload();
            }
        }
    }(element, id), 'json');

    return false;
};
managebackups_show_message = function (text, color) {
    jQuery('#mainwp_managebackups_add_message').removeClass('green yellow red').addClass(color);
    setHtml('#mainwp_managebackups_add_message', text);
};
// Reset a scheduled task's stuck "currently running" state once the list
// view has flagged it stale (elapsed past the executor's stall threshold).
// The handler also cancels the run child-side on every site in the task;
// a site whose cancel does not land falls back to the dashboard-only
// bookkeeping close.
managebackups_reset_stale = function (element) {
    let id = jQuery(element).attr('task_id');

    mainwp_confirm(MainWP.I18n.t('Reset this task\'s stuck run? Only do this if you are sure the scheduled backup crashed.'), function () {
        let data = mainwp_secure_data({
            action: 'mainwp_native_backup_task_reset',
            task_id: id
        });
        jQuery.post(ajaxurl, data, function (response) {
            if (response.error != undefined) {
                managebackups_show_message(response.error, 'red');
                return;
            }
            let cancelled = response.cancelled != undefined ? response.cancelled : 0;
            let uncancelled = response.uncancelled != undefined ? response.uncancelled : 0;
            if (uncancelled > 0) {
                managebackups_show_message(MainWP.I18n.t('Task reset. Cancelled %1 child backup run(s); %2 site(s) could not be stopped. See the task\'s Last run notes.', cancelled, uncancelled), 'yellow');
                setTimeout(function () {
                    location.reload();
                }, 5000);
            } else {
                managebackups_show_message(MainWP.I18n.t('Task reset. Cancelled %1 child backup run(s).', cancelled), 'green');
                setTimeout(function () {
                    location.reload();
                }, 1500);
            }
        }, 'json');
    });

    return false;
};

// The handler records the cancel and runs one pass at once, so a run with no
// site in flight is already closed in the answer; otherwise the sites still
// have to confirm on a later pass and the row shows the pending state.
managebackups_cancel_run_message = function (response) {
    if (response.error != undefined) {
        return { text: response.error, color: 'red' };
    }
    if ('cancelled' === response.result) {
        return { text: MainWP.I18n.t('Run cancelled.'), color: 'green' };
    }
    if ('not_confirmed' === response.result) {
        return { text: MainWP.I18n.t('Run cancelled. Some sites did not confirm they stopped. See the task\'s Last run notes.'), color: 'yellow' };
    }
    let waiting = response.waiting != undefined ? response.waiting : 0;
    if (waiting < 1) {
        return { text: MainWP.I18n.t('Cancel requested. Waiting for the run to close.'), color: 'yellow' };
    }
    return { text: MainWP.I18n.t('Cancel requested. Waiting for %1 site(s) to confirm they stopped.', waiting), color: 'yellow' };
};
managebackups_cancel_run = function (element) {
    let id = jQuery(element).attr('task_id');
    let run = jQuery(element).attr('run');

    mainwp_confirm(MainWP.I18n.t('Cancel this backup run? No new sites will start, sites backing up now are asked to stop, and finished sites keep their backups. The schedule does not change.'), function () {
        let data = mainwp_secure_data({
            action: 'mainwp_native_backup_task_cancel_run',
            task_id: id,
            run: run
        });
        jQuery.post(ajaxurl, data, function (response) {
            let message = managebackups_cancel_run_message(response);
            managebackups_show_message(message.text, message.color);
            if ('red' === message.color) {
                return;
            }
            setTimeout(function () {
                location.reload();
            }, 'green' === message.color ? 1500 : 5000);
        }, 'json');
    });

    return false;
};


jQuery(document).on('click', '#updatesoverview-backup-ignore', function () {
    if (updatesoverviewContinueAfterBackup != undefined) {
        mainwpVars.ignoreBackupGate = true;
        mainwpPopup('#updatesoverview-backup-box').close();
        updatesoverviewContinueAfterBackup();
        updatesoverviewContinueAfterBackup = undefined;
    }
});

let updatesoverviewShowBusyFunction;
let updatesoverviewShowBusyTimeout;
mainwp_updatesoverview_checkBackups = function (sitesToUpdate, siteNames) {
    // The pending check owns the shared override flag and backup box until it settles, so a second start is dropped.
    if (mainwpVars.backupCheckPending) {
        return false;
    }
    mainwpVars.ignoreBackupGate = false;
    // Another update can replace the shared global while this check is in flight, so keep the one it was started for.
    const continueAfterBackup = updatesoverviewContinueAfterBackup;
    if (mainwpParams['disable_checkBackupBeforeUpgrade']) {
        if (continueAfterBackup != undefined) {
            continueAfterBackup();
        }
        return false;
    }

    updatesoverviewShowBusyFunction = function () {

        let output = MainWP.I18n.t('Checking if a backup is required for the selected updates...');
        mainwpPopup('#updatesoverview-backup-box').getContentEl().html(output);
        jQuery('#updatesoverview-backup-all').hide();
        jQuery('#updatesoverview-backup-ignore').hide();

        mainwpPopup('#updatesoverview-backup-box').init({
            title: MainWP.I18n.t("Checking backup settings..."), callback: function () {
                window.location.href = location.href
            }
        });
    };

    updatesoverviewShowBusyTimeout = setTimeout(updatesoverviewShowBusyFunction, 300);

    // A suspended site is skipped later in the upgrade loop, so it must never
    // enter the native-backup preflight: the executor rejects it
    // (ERR_SUSPENDED_SITE) and the user hits a needless "backup required"/error
    // detour before the loop skips the site anyway. The updates-overview page
    // carries an is-suspended flag on a hidden element per pending site; drop
    // those from the set the check runs over. The caller keeps its full list
    // for its own progress and suspended-status display.
    let sitesToCheck = [];
    for (let id of sitesToUpdate) {
        if (jQuery('[site_id="' + id + '"][is-suspended="1"]').length > 0)
            continue;
        sitesToCheck.push(id);
    }

    let data = mainwp_secure_data({
        action: 'mainwp_checkbackups',
        sites: sitesToCheck
    });

    mainwpVars.backupCheckPending = true;
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: data,
        success: function (pSiteNames) {
            return function (response) {
                mainwpVars.backupCheckPending = false;
                clearTimeout(updatesoverviewShowBusyTimeout);

                mainwpPopup('#updatesoverview-backup-box').close();

                let siteFeedback = undefined;

                if (response['result'] && response['result']['sites'] != undefined) {
                    siteFeedback = [];
                    for (let currSiteId in response['result']['sites']) {
                        if (!response['result']['sites'][currSiteId]) {
                            siteFeedback.push(currSiteId);
                        }
                    }
                    if (siteFeedback.length == 0)
                        siteFeedback = undefined;
                }

                if (siteFeedback != undefined) {
                    // The box buttons resume through the shared global.
                    updatesoverviewContinueAfterBackup = continueAfterBackup;
                    let title = mainwp_managesites_prepare_backup_popup(response, pSiteNames, siteFeedback, 'updatesoverview');
                    mainwpPopup('#updatesoverview-backup-box').init({
                        title: title, callback: function () {
                            if (updatesoverviewContinueAfterBackup != undefined) {
                                updatesoverviewContinueAfterBackup = undefined;
                            }
                            window.location.href = location.href
                        }
                    });
                    return false;
                }

                if (continueAfterBackup != undefined) {
                    continueAfterBackup();
                }
            }
        }(siteNames),
        error: function () {
            mainwpVars.backupCheckPending = false;
            mainwpPopup('#updatesoverview-backup-box').close(true);
        },
        dataType: 'json'
    });

    return false;
};


jQuery(document).on('click', '#updatesoverview-backupnow-close', function () {
    if (jQuery(this).prop('cancel') == '1') {
        updatesoverviewBackupSites = [];
        updatesoverviewBackupError = false;
        updatesoverviewBackupDownloadRunning = false;
        mainwpPopup('#updatesoverview-backup-box').close(true);
    } else {
        mainwpPopup('#updatesoverview-backup-box').close();
        // "Continue update anyway" after a failed backup is an explicit override; the server gate refuses without it.
        if (updatesoverviewBackupError)
            mainwpVars.ignoreBackupGate = true;
        updatesoverviewBackupError = false;
        if (updatesoverviewContinueAfterBackup != undefined)
            updatesoverviewContinueAfterBackup();
    }
});
jQuery(document).on('click', '#updatesoverview-backup-all', function () {

    // change action buttons
    mainwpPopup('#updatesoverview-backup-box').setActionButtons('<input id="updatesoverview-backupnow-close" type="button" name="Ignore" value="' + MainWP.I18n.t('Cancel') + '" class="button"/>');
    mainwpPopup('#updatesoverview-backup-box').init({
        title: MainWP.I18n.t("Full backup"), callback: function () {
            updatesoverviewContinueAfterBackup = undefined;
            window.location.href = location.href
        }
    });

    let sitesToBackup = jQuery('.updatesoverview-backup-site');
    updatesoverviewBackupSites = [];
    for (let id of sitesToBackup) {
        let currentSite = [];
        currentSite['id'] = jQuery(id).attr('siteid');
        currentSite['name'] = jQuery(id).text();
        updatesoverviewBackupSites.push(currentSite);
    }
    updatesoverview_backup_run();
});

let updatesoverviewBackupSites;
let updatesoverviewBackupError;
let updatesoverviewBackupDownloadRunning;

updatesoverview_backup_run = function () {
    mainwpPopup('#updatesoverview-backup-box').getContentEl().html(dateToHMS(new Date()) + ' ' + MainWP.I18n.t('Starting required backup(s)...'));
    jQuery('#updatesoverview-backupnow-close').prop('value', MainWP.I18n.t('Cancel'));
    jQuery('#updatesoverview-backupnow-close').prop('cancel', '1');
    updatesoverview_backup_run_next();
};

updatesoverview_backup_run_next = function () {
    let backupContentEl = mainwpPopup('#updatesoverview-backup-box').getContentEl();
    if (updatesoverviewBackupSites.length == 0) {
        appendToDiv(backupContentEl, MainWP.I18n.t('Required backup(s) completed') + (updatesoverviewBackupError ? ' <span class="mainwp-red">' + MainWP.I18n.t('with errors') + '</span>' : '') + '.');

        jQuery('#updatesoverview-backupnow-close').prop('cancel', '0');
        if (updatesoverviewBackupError) {
            jQuery('#updatesoverview-backupnow-close').prop('value', MainWP.I18n.t('Continue update anyway'));
        } else {
            jQuery('#updatesoverview-backupnow-close').prop('value', MainWP.I18n.t('Continue update'));
        }
        return;
    }

    let siteName = updatesoverviewBackupSites[0]['name'];
    appendToDiv(backupContentEl, '[' + jQuery('<span>').text(siteName).html() + '] ' + MainWP.I18n.t('Creating backup file...'));

    let siteId = updatesoverviewBackupSites[0]['id'];
    updatesoverviewBackupSites.shift();
    let data = mainwp_secure_data({
        action: 'mainwp_backup_run_site',
        site_id: siteId
    });

    jQuery.post(ajaxurl, data, function (pSiteId, pSiteName) {
        return function (response) {
            if (response.error) {
                appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] ' + mainwp_backup_error_html(response.error));
                updatesoverviewBackupError = true;
                updatesoverview_backup_run_next();
            } else {
                appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] ' + MainWP.I18n.t('Backup file created successfully!'));

                updatesoverview_backupnow_download_file(pSiteId, pSiteName, response.result.type, response.result.url, response.result.local, response.result.regexfile, response.result.size, response.result.subfolder);
            }

        }
    }(siteId, siteName), 'json');
};
updatesoverview_backupnow_download_file = function (pSiteId, pSiteName, type, url, file, regexfile, size, subfolder) {
    let backupContentEl = mainwpPopup('#updatesoverview-backup-box').getContentEl();
    appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] Downloading the file... <div id="updatesoverview-backupnow-status-progress" siteId="' + pSiteId + '" class="ui green progress"><div class="bar"><div class="progress"></div></div>');
    jQuery('#updatesoverview-backupnow-status-progress[siteId="' + pSiteId + '"]').progress({ value: 0, total: size });
    let interVal = setInterval(function () {
        let data = mainwp_secure_data({
            action: 'mainwp_backup_getfilesize',
            site_id: pSiteId,
            local: file
        });
        jQuery.post(ajaxurl, data, function (pSiteId) {
            return function (response) {
                if (response.error)
                    return;

                if (updatesoverviewBackupDownloadRunning) {
                    let progressBar = jQuery('#updatesoverview-backupnow-status-progress[siteId="' + pSiteId + '"]');
                    if (progressBar.progress('get value') < progressBar.progress('get total')) {
                        progressBar.progress('set progress', response.result);
                    }
                }
            }
        }(pSiteId), 'json');
    }, 500);

    let data = mainwp_secure_data({
        action: 'mainwp_backup_download_file',
        site_id: pSiteId,
        type: type,
        url: url,
        size: size,
        local: file
    });
    updatesoverviewBackupDownloadRunning = true;
    jQuery.post(ajaxurl, data, function (pFile, pRegexFile, pSubfolder, pSize, pType, pInterVal, pSiteName, pSiteId, pUrl) {
        return function (response) {
            updatesoverviewBackupDownloadRunning = false;
            clearInterval(pInterVal);

            if (response.error) {
                appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] ' + mainwp_backup_error_html(response.error));
                appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] <span class="mainwp-red">' + MainWP.I18n.t('Backup failed!') + '</span>');

                updatesoverviewBackupError = true;
                updatesoverview_backup_run_next();
                return;
            }

            jQuery('#updatesoverview-backupnow-status-progress[siteId="' + pSiteId + '"]').progress('set progress', pSize);
            appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] ' + MainWP.I18n.t('Download from the child site completed.'));
            appendToDiv(backupContentEl, '[' + jQuery('<span>').text(pSiteName).html() + '] ' + MainWP.I18n.t('Backup completed.'));

            let newData = mainwp_secure_data({
                action: 'mainwp_backup_delete_file',
                site_id: pSiteId,
                file: pUrl
            });
            jQuery.post(ajaxurl, newData, function () { }, 'json');

            updatesoverview_backup_run_next();
        }
    }(file, regexfile, subfolder, size, type, interVal, pSiteName, pSiteId, url), 'json');
};
