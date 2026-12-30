jQuery(document).ready(function($) {
    const importForm = $('#eim-import-form');
    const startButton = $('#eim-start-button');
    const stopButton = $('#eim-stop-button');
    const progressBar = $('#eimp-progress-bar');
    const progressContainer = $('#eimp-progress-container');
    const logContainer = $('#eimp-log');
    const fileInput = $('#eim_csv');
    const dropZone = $('#eim-drop-zone');
    const dropContentDefault = $('#eim-drop-content-default');
    const dropContentSuccess = $('#eim-drop-content-success');
    const fileNameDisplay = $('#eim-file-name-display');
    const removeFileBtn = $('#eim-remove-file');
    const downloadLogBtn = $('#eim-download-log');
    const previewPanel = $('#eim-preview-panel');
    const previewContent = $('#eim-preview-content');
    const mappingPanel = $('#eim-mapping-panel');
    const mappingFields = $('#eim-mapping-fields');
    const mappingStatus = $('#eim-mapping-status');
    const applyMappingButton = $('#eim-apply-mapping');
    const cancelMappingButton = $('#eim-cancel-mapping');
    const changeMappingButton = $('#eim-change-mapping');
    $(document).on('eim:importFinished', function(event, result) {
        const card = $('.eim-cross-card');
        const summary = result && result.summary || {};
        const show = result && result.outcome === 'completed' &&
            (Number(summary.imported_new || 0) + Number(summary.updated_actual || 0) > 0);
        card.prop('hidden', !show).css('display', show ? 'flex' : 'none');
    });
    const resultSummaryContainer = $('#eim-import-result-summary');

    const ajaxUrl = (window.eim_ajax && eim_ajax.ajax_url) ? eim_ajax.ajax_url : (typeof ajaxurl !== 'undefined' ? ajaxurl : '');
    const nonce = (window.eim_ajax && eim_ajax.nonce) ? eim_ajax.nonce : '';
    const i18n = (window.eim_ajax && eim_ajax.i18n) ? eim_ajax.i18n : {};
    const fallbackI18n = (window.eim_ajax && eim_ajax.fallback_i18n) ? eim_ajax.fallback_i18n : {};
    const config = (window.eim_ajax && eim_ajax.config) ? eim_ajax.config : {};
    const reviewPopup = (window.eim_ajax && eim_ajax.reviewPopup) ? eim_ajax.reviewPopup : {};

    let totalRows = 0;
    let currentRow = 0;
    let currentFile = '';
    let isImportStopped = false;
    let isValidating = false;
    let autoStartAfterValidation = false;
    let batchRetryCount = 0;
    let lockRetryCount = 0;
    let runtimeBatchSize = 0;
    let importSummary = createEmptySummary();
    let importOutcome = null;
    let batchUnconfirmed = false;
    let progressPollTimer = null;
    let progressPollInFlight = false;
    let progressCursor = 0;
    let displayedResultKeys = {};
    let activeImportOptions = null;
    let currentMappingPreview = null;
    let mappingRequired = false;

    const maxBatchRetries = 5;
    const maxLockRetries = 12;
    const liveRowsPerRequest = 50;

    function t(key) {
        if (i18n && Object.prototype.hasOwnProperty.call(i18n, key) && String(i18n[key] || '') !== '') {
            return String(i18n[key]);
        }

        if (fallbackI18n && Object.prototype.hasOwnProperty.call(fallbackI18n, key)) {
            return String(fallbackI18n[key] || '');
        }

        return '';
    }

    function createEmptySummary() {
        return {
            processed: 0,
            imported: 0,
            imported_new: 0,
            updated: 0,
            updated_actual: 0,
            would_update: 0,
            skipped: 0,
            errors: 0
        };
    }

    function markReviewPopupDismissed(reason) {
        if (!ajaxUrl || !reviewPopup.dismissNonce) {
            return null;
        }

        return $.post(ajaxUrl, {
            action: reviewPopup.dismissAction || 'eim_dismiss_review_popup',
            nonce: reviewPopup.dismissNonce,
            reason: reason || 'dismissed'
        });
    }

    function initReviewPopup() {
        const popup = $('#eim-review-popup');

        if (!popup.length) {
            return;
        }

        function hidePopup() {
            popup.addClass('is-hidden');

            setTimeout(function() {
                popup.remove();
            }, 180);
        }

        markReviewPopupDismissed('shown');

        popup.find('.eim-review-popup-link').on('click', function() {
            markReviewPopupDismissed('review_clicked');
            hidePopup();
        });

        popup.find('.eim-review-popup-close').on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();

            markReviewPopupDismissed('closed');
            hidePopup();
        });

        $(document).on('eim:importStart', function() {
            popup.addClass('is-hidden-during-import');
        });
    }


    function getSelectedBatchSize() {
        const selected = parseInt($('#batch_size').val(), 10) || parseInt(config.default_batch || 25, 10) || 25;
        return getSafeBatchSize(selected);
    }

    function getSafeBatchSize(requestedBatchSize) {
        const requested = Math.max(1, parseInt(requestedBatchSize, 10) || 25);
        const conversionFormat = $('#eim_pro_convert_images_format').length ? String($('#eim_pro_convert_images_format').val() || 'keep') : 'keep';
        const duplicateStrategy = $('#eim_duplicate_strategy').length ? String($('#eim_duplicate_strategy').val() || 'skip') : 'skip';
        const isLocalImport = $('#eim_local_import').is(':checked');
        const skipThumbnails = $('#eim_skip_thumbnails').is(':checked');
        let safeLimit = 50;

        if (conversionFormat === 'avif') {
            safeLimit = 1;
        } else if (conversionFormat === 'webp') {
            safeLimit = 5;
        } else if (duplicateStrategy === 'replace_file') {
            safeLimit = 10;
        } else if (duplicateStrategy !== 'skip') {
            safeLimit = 15;
        }

        return Math.min(requested, safeLimit);
    }

    function getRuntimeBatchSize() {
        const selectedBatchSize = Math.min(getSelectedBatchSize(), liveRowsPerRequest);

        if (!runtimeBatchSize || runtimeBatchSize > selectedBatchSize) {
            runtimeBatchSize = selectedBatchSize;
        }

        return Math.max(1, runtimeBatchSize);
    }

    function reduceRuntimeBatchSize() {
        const currentBatchSize = getRuntimeBatchSize();
        let nextBatchSize = currentBatchSize;

        if (currentBatchSize > 25) {
            nextBatchSize = 25;
        } else if (currentBatchSize > 15) {
            nextBatchSize = 15;
        } else if (currentBatchSize > 10) {
            nextBatchSize = 10;
        } else if (currentBatchSize > 5) {
            nextBatchSize = 5;
        } else if (currentBatchSize > 2) {
            nextBatchSize = 2;
        } else if (currentBatchSize > 1) {
            nextBatchSize = 1;
        }

        if (nextBatchSize < currentBatchSize) {
            runtimeBatchSize = nextBatchSize;
        }
    }

    function isBusyLockResponse(xhr) {
        // HTTP 409 is emitted by the importer only when another request still
        // owns the temporary-file lock. Do not inspect the translated error
        // message here: doing so makes lock detection language-dependent and
        // can incorrectly reduce a user-selected batch size (for example,
        // 50 -> 25 -> 15 on a Spanish installation).
        return !!(xhr && parseInt(xhr.status, 10) === 409);
    }

    function getRetryDelay(xhr) {
        if (isBusyLockResponse(xhr)) {
            return 10000;
        }

        if (xhr && parseInt(xhr.status, 10) >= 500) {
            return 15000;
        }

        return 8000;
    }

    function setFileSelectedUI(filename) {
        dropContentDefault.hide();
        dropContentSuccess.css('display', 'flex').show();
        fileNameDisplay.text(filename);
        dropZone.addClass('is-selected');
    }

    function clearColumnMapping() {
        currentMappingPreview = null;
        mappingRequired = false;
        mappingFields.empty();
        mappingStatus.text('');
        mappingPanel.prop('hidden', true);
        changeMappingButton.prop('hidden', true);
        cancelMappingButton.prop('hidden', false);
        applyMappingButton.prop('disabled', false);
    }

    function renderColumnMapping(preview, required) {
        currentMappingPreview = preview || null;
        mappingRequired = !!required;
        mappingFields.empty();
        mappingStatus.text('');

        const headers = Array.isArray(preview && preview.raw_headers) ? preview.raw_headers : [];
        const fields = Array.isArray(preview && preview.mapping_fields) ? preview.mapping_fields : [];
        const recognized = (preview && preview.header_map) || {};

        headers.forEach(function(header, index) {
            const line = $('<div>').addClass('eim-mapping-row');
            const label = $('<label>').addClass('eim-mapping-source')
                .attr('for', `eim-map-${index}`)
                .text(String(header || '(empty)'));
            const select = $('<select>').attr('id', `eim-map-${index}`)
                .addClass('eim-mapping-select').data('column-index', index);
            select.append($('<option>').val('').text(t('mapping_ignore') || 'Do not import'));
            fields.forEach(function(field) {
                select.append($('<option>').val(field.key).text(field.label));
            });
            Object.keys(recognized).forEach(function(key) {
                if (parseInt(recognized[key], 10) === index) {
                    select.val(key);
                }
            });
            line.append(label, select);
            mappingFields.append(line);
        });

        if (mappingRequired) {
            mappingPanel.prop('hidden', false);
            changeMappingButton.prop('hidden', true);
            cancelMappingButton.prop('hidden', true);
            mappingStatus.text(t('mapping_required'));
            startButton.prop('disabled', true);
        } else {
            mappingPanel.prop('hidden', true);
            changeMappingButton.prop('hidden', false);
            cancelMappingButton.prop('hidden', false);
        }
    }

    function collectedColumnMapping() {
        const mapping = {};
        let duplicate = false;
        mappingFields.find('select').each(function() {
            const field = String($(this).val() || '');
            if (!field) {
                return;
            }
            if (Object.prototype.hasOwnProperty.call(mapping, field)) {
                duplicate = true;
                return;
            }
            mapping[field] = String($(this).data('column-index'));
        });
        if (duplicate) {
            mappingStatus.text(t('mapping_duplicate_field'));
            return null;
        }
        if (!Object.prototype.hasOwnProperty.call(mapping, 'url') &&
            !Object.prototype.hasOwnProperty.call(mapping, 'rel_path')) {
            mappingStatus.text(t('mapping_select_source'));
            return null;
        }
        return mapping;
    }

    changeMappingButton.on('click', function() {
        if (!currentFile || isValidating || stopButton.is(':visible')) {
            return;
        }
        preflightGeneration++;
        $('#eim-preflight-summary').empty();
        mappingPanel.prop('hidden', false);
        changeMappingButton.prop('hidden', true);
        startButton.prop('disabled', true);
    });

    cancelMappingButton.on('click', function() {
        if (mappingRequired || isValidating) {
            return;
        }
        mappingPanel.prop('hidden', true);
        changeMappingButton.prop('hidden', false);
        renderColumnMapping(currentMappingPreview, false);
        startButton.prop('disabled', !currentFile || totalRows <= 0);
        requestPreflight();
    });

    applyMappingButton.on('click', function() {
        if (!currentFile || isValidating || stopButton.is(':visible')) {
            return;
        }
        const mapping = collectedColumnMapping();
        if (!mapping) {
            return;
        }
        isValidating = true;
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', true);
        mappingStatus.text(t('mapping_saving'));
        applyMappingButton.prop('disabled', true);
        startButton.prop('disabled', true);
        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'eim_apply_column_mapping',
                nonce: nonce,
                file: currentFile,
                mapping: mapping
            }
        }).done(function(response) {
            if (!(response && response.success && response.data)) {
                mappingStatus.text(extractAjaxError(response, t('validation_failed')));
                return;
            }
            totalRows = parseInt(response.data.total_rows, 10) || 0;
            renderPreview(response.data.preview || null);
            renderColumnMapping(response.data.preview || {}, false);
            mappingRequired = false;
            startButton.prop('disabled', totalRows <= 0);
            if (totalRows > 0) { requestPreflight(); }
            logMessage(t('mapping_saved'), 'INFO');
            $(document).trigger('eim:validationSuccess', [{
                file: currentFile,
                totalRows: totalRows,
                preview: response.data.preview || null
            }]);
        }).fail(function(xhr, status, error) {
            mappingStatus.text(extractAjaxError(xhr || null, error || status || t('server_error')));
        }).always(function() {
            isValidating = false;
            $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
            applyMappingButton.prop('disabled', false);
        });
    });

    function resetPreviewUI() {
        preflightGeneration++;
        clearColumnMapping();
        previewContent.empty();
        previewPanel.hide();
    }

    function resetImportSummaryUI() {
        importSummary = createEmptySummary();
        importOutcome = null;
        resultSummaryContainer.hide().empty();
    }

    function stopProgressPolling() {
        if (progressPollTimer) {
            clearInterval(progressPollTimer);
            progressPollTimer = null;
        }
    }

    function resetProgressTracking() {
        stopProgressPolling();
        progressPollInFlight = false;
        progressCursor = 0;
        displayedResultKeys = {};
    }

    function resetFileUI() {
        fileInput.val('');
        dropContentSuccess.hide();
        dropContentDefault.show();
        dropZone.removeClass('dragover is-selected');

        currentFile = '';
        totalRows = 0;
        currentRow = 0;
        batchRetryCount = 0;
        isImportStopped = false;
        isValidating = false;
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
        autoStartAfterValidation = false;
        activeImportOptions = null;

        resetProgressTracking();
        startButton.prop('disabled', true).show();
        stopButton.hide().prop('disabled', false);
        logContainer.empty();
        progressContainer.hide();
        downloadLogBtn.hide();
        updateProgress(0);
        resetPreviewUI();
        resetImportSummaryUI();

        return false;
    }

    function setProgressState(state) {
        progressBar.removeClass('is-info is-running is-error is-finished');
        progressContainer.find('.eim-warning-message').prop('hidden', state !== 'running');

        if (state) {
            progressBar.addClass(`is-${state}`);
        }
    }

    function showProgressUI() {
        if (progressContainer.length) {
            progressContainer.show();
        }
    }

    function updateProgress(percent) {
        const safePercent = Math.min(100, Math.max(0, percent));
        progressBar
            .css('width', safePercent + '%')
            .text(Math.round(safePercent) + '%')
            .attr('aria-valuenow', String(Math.round(safePercent)));
    }

    function getStatusLabel(status) {
        switch (String(status || '').toUpperCase()) {
            case 'SKIPPED':
                return t('log_status_skipped');
            case 'IMPORTED':
                return t('log_status_imported');
            case 'UPDATED':
                return t('log_status_updated');
            case 'ERROR':
                return t('log_status_error');
            case 'WARN':
                return t('log_status_warning');
            case 'FIN':
            case 'FINISHED':
                return t('log_status_finished');
            case 'INFO':
            default:
                return t('log_status_info');
        }
    }

    function logMessage(message, status, details = '') {
        if (!logContainer.length) {
            return;
        }

        let statusClass = 'eim-log-status';
        switch (status) {
            case 'SKIPPED':
                statusClass += ' eim-log-status-skipped';
                break;
            case 'IMPORTED':
            case 'UPDATED':
                statusClass += ' eim-log-status-imported';
                break;
            case 'ERROR':
                statusClass += ' eim-log-status-error';
                break;
            case 'INFO':
                statusClass += ' eim-log-status-info';
                break;
            case 'WARN':
                statusClass += ' eim-log-status-warn';
                break;
            case 'FIN':
            case 'FINISHED':
                statusClass += ' eim-log-status-finished';
                break;
        }

        const row = $('<div>');
        const labelText = getStatusLabel(status) || String(status || '');
        const label = $('<strong>').addClass(statusClass).text(`${labelText}:`);

        row.append(label);
        row.append(document.createTextNode(` ${String(message || '')}`));

        if (details) {
            const detail = $('<small>').append($('<i>').text(`(${String(details)})`));
            row.append(document.createTextNode(' '));
            row.append(detail);
        }

        logContainer.append(row);
        logContainer.scrollTop(logContainer[0].scrollHeight);
    }

    function getResultKey(result) {
        if (!result || typeof result !== 'object') {
            return '';
        }

        const rowNumber = parseInt(result.row_number || 0, 10);
        if (rowNumber > 0) {
            return `row:${rowNumber}`;
        }

        return [
            String(result.status || ''),
            String(result.file || ''),
            String(result.message || '')
        ].join('|');
    }

    function logResultOnce(result) {
        if (!result || result.status === 'FINISHED') {
            return false;
        }

        const key = getResultKey(result);
        if (key && displayedResultKeys[key]) {
            return false;
        }

        if (key) {
            displayedResultKeys[key] = true;
        }

        const reason = String((result.context && result.context.reason) || '');
        const isUpdate = result.status === 'IMPORTED' &&
            ['updated_metadata_only', 'updated_selected_fields_only', 'replaced_existing_file'].indexOf(reason) !== -1;

        logMessage(result.file || '', isUpdate ? 'UPDATED' : (result.status || 'INFO'), result.message || '');
        return true;
    }

    function pollImportProgress() {
        if (!currentFile || isImportStopped || progressPollInFlight) {
            return;
        }

        progressPollInFlight = true;

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: {
                action: 'eim_get_import_progress',
                nonce: nonce,
                file: currentFile,
                after: progressCursor
            },
            dataType: 'json'
        })
            .done(function(response) {
                if (!(response && response.success && response.data)) {
                    return;
                }

                const entries = Array.isArray(response.data.entries) ? response.data.entries : [];
                entries.forEach(function(entry) {
                    const cursor = parseInt(entry.cursor || 0, 10) || 0;
                    const result = entry.result || {};
                    progressCursor = Math.max(progressCursor, cursor);

                    if (result && result.status !== 'FINISHED') {
                        logResultOnce(result);

                        const rowNumber = parseInt(result.row_number || cursor || 0, 10) || 0;
                        if (rowNumber > 0) {
                            updateProgress((rowNumber / Math.max(totalRows, 1)) * 100);
                        }
                    }
                });

                progressCursor = Math.max(
                    progressCursor,
                    parseInt(response.data.latest_cursor || 0, 10) || 0
                );
            })
            .always(function() {
                progressPollInFlight = false;
            });
    }

    function startProgressPolling() {
        if (!currentFile) {
            return;
        }

        stopProgressPolling();
        pollImportProgress();
        progressPollTimer = setInterval(pollImportProgress, 650);
    }

    function extractAjaxError(response, fallback = '') {
        if (response && response.data) {
            if (response.data.message) {
                return String(response.data.message);
            }

            if (response.data.results && response.data.results.length && response.data.results[0].message) {
                return String(response.data.results[0].message);
            }
        }

        if (response && response.responseJSON) {
            return extractAjaxError(response.responseJSON, fallback);
        }

        if (response && response.responseText) {
            const responseText = String(response.responseText).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
            if (responseText) {
                return responseText.slice(0, 220);
            }
        }

        if (response && response.status) {
            const statusText = response.statusText ? ` ${response.statusText}` : '';
            return `HTTP ${response.status}${statusText}`;
        }

        return fallback || t('server_error');
    }
    function getModeLabel(mode) {
        switch (String(mode || '')) {
            case 'remote':
                return t('preview_mode_remote');
            case 'local':
                return t('preview_mode_local');
            case 'mixed':
                return t('preview_mode_mixed');
            default:
                return t('preview_mode_unknown');
        }
    }

    function createPreviewStat(label, value) {
        const stat = $('<div>').addClass('eim-preview-stat');
        stat.append($('<span>').addClass('eim-preview-stat-label').text(label));
        stat.append($('<strong>').addClass('eim-preview-stat-value').text(String(value)));
        return stat;
    }

    function createSummaryChip(label, value, modifier) {
        const chip = $('<div>').addClass(`eim-summary-chip eim-summary-chip-${modifier}`);
        chip.append($('<span>').addClass('eim-summary-chip-label').text(label));
        chip.append($('<strong>').addClass('eim-summary-chip-value').text(String(value)));
        return chip;
    }

    function renderImportSummary() {
        if (!resultSummaryContainer.length || (importSummary.processed <= 0 && !importOutcome)) {
            resultSummaryContainer.hide().empty();
            return;
        }

        const wrapper = $('<div>').addClass('eim-import-summary');
        wrapper.append($('<h4>').text(t('summary_title')));

        if (importOutcome) {
            wrapper.append($('<p>').addClass('eim-summary-outcome').text(getOutcomeMessage(importOutcome)));
        }

        const chips = $('<div>').addClass('eim-summary-chips');
        chips.append(createSummaryChip(t('summary_processed'), importSummary.processed, 'processed'));
        chips.append(createSummaryChip(t('summary_imported'), importSummary.imported_new, 'imported'));
        chips.append(createSummaryChip(t('summary_updated'), getDisplayedUpdates(importSummary), 'updated'));
        chips.append(createSummaryChip(t('summary_skipped'), importSummary.skipped, 'skipped'));
        chips.append(createSummaryChip(t('summary_errors'), importSummary.errors, 'errors'));

        wrapper.append(chips);

        const skippedCount = parseInt(importSummary.skipped || 0, 10) || 0;
        const skippedProUrl = String(config.pro_url_skipped_results || '');

        if (skippedCount > 0 && skippedProUrl) {
            const upgrade = $('<div>').addClass('eim-summary-upgrade');
            const upgradeCopy = $('<div>').addClass('eim-summary-upgrade-copy');
            const upgradeTitle = skippedCount === 1
                ? t('skipped_upgrade_single')
                : t('skipped_upgrade_plural').replace('%d', String(skippedCount));

            upgradeCopy.append($('<strong>').text(upgradeTitle));
            upgradeCopy.append($('<span>').text(t('skipped_upgrade_description')));

            const upgradeLink = $('<a>')
                .attr({
                    href: skippedProUrl,
                    target: '_blank',
                    rel: 'noopener noreferrer'
                })
                .addClass('button button-primary')
                .text(t('skipped_upgrade_cta'));

            upgrade.append(upgradeCopy, upgradeLink);
            wrapper.append(upgrade);
        }

        resultSummaryContainer.empty().append(wrapper).show();
    }

    // The pre-import check is read-only and limited to the first 100 CSV rows.
    // Each request is tied to a file/mode generation to discard stale responses.
    let preflightGeneration = 0;

    function renderPreflight(data) {
        const target = $('#eim-preflight-summary');
        if (!target.length || !data || !data.summary) {
            return;
        }
        target.empty();
        const summary = data.summary;
        const grid = $('<div>').addClass('eim-preview-grid');
        grid.append(createPreviewStat(t('preflight_count'), summary.checked || 0));
        grid.append(createPreviewStat(t('preflight_duplicates'), summary.possible_duplicates || 0));
        grid.append(createPreviewStat(t('preflight_attention'), summary.attention || 0));
        grid.append(createPreviewStat(t('preflight_ready'), summary.potentially_ready || 0));
        target.append(grid);
        if (data.sample_limited) {
            target.append($('<p>').addClass('eim-preflight-note').text(
                t('preflight_limit').replace('%1$s', String(summary.checked || 0)).replace('%2$s', String(data.total_rows || 0))
            ));
        }
        target.append($('<p>').addClass('eim-preflight-note').text(t('preflight_note')));
        if (Array.isArray(data.details) && data.details.length) {
            const list = $('<ul>').addClass('eim-preview-warning-list eim-preflight-details');
            data.details.forEach(function(item) {
                const prefix = t('preflight_row').replace('%s', String(item.row || ''));
                list.append($('<li>').text(prefix + ': ' + String(item.reason || '')));
            });
            target.append(list);
        }
    }

    function requestPreflight() {
        const generation = ++preflightGeneration;
        const file = currentFile;
        const localImport = $('#eim_local_import').is(':checked');
        const target = $('#eim-preflight-summary');
        if (!target.length || !file || mappingRequired || !mappingPanel.prop('hidden') || stopButton.is(':visible')) {
            target.empty();
            return;
        }
        target.empty().append($('<p>').addClass('eim-preflight-note').text(t('preflight_loading')));
        $.ajax({
            url: ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {action: 'eim_preview_diagnostics', nonce: nonce, file: file, local_import: localImport ? 1 : 0}
        }).done(function(response) {
            if (generation !== preflightGeneration || file !== currentFile ||
                localImport !== $('#eim_local_import').is(':checked')) {
                return;
            }
            if (response && response.success && response.data) {
                renderPreflight(response.data);
            } else {
                target.empty().append($('<p>').addClass('eim-preflight-note').text(t('preflight_failed')));
            }
        }).fail(function() {
            if (generation === preflightGeneration && file === currentFile) {
                target.empty().append($('<p>').addClass('eim-preflight-note').text(t('preflight_failed')));
            }
        });
    }

    function renderPreview(preview) {
        previewContent.empty();

        if (!preview || typeof preview !== 'object') {
            previewContent.append(
                $('<p>').addClass('eim-preview-empty').text(t('preview_not_available'))
            );
            previewPanel.show();
            return;
        }

        if (preview.mapping_required) {
            previewContent.append(
                $('<p>').addClass('eim-preview-warning-box').text(t('mapping_required'))
            );
            previewPanel.show();
            return;
        }

        const summary = preview.summary || {};
        const summaryGrid = $('<div>').addClass('eim-preview-grid');
        summaryGrid.append(createPreviewStat(t('preview_total_rows'), summary.total_rows || totalRows || 0));
        summaryGrid.append(createPreviewStat(t('preview_header_count'), preview.header_count || 0));
        summaryGrid.append(createPreviewStat(t('preview_delimiter'), preview.delimiter_label || preview.delimiter || ','));
        summaryGrid.append(createPreviewStat(t('preview_rows_with_url'), summary.rows_with_url || 0));
        summaryGrid.append(createPreviewStat(t('preview_rows_with_relative'), summary.rows_with_relative_path || 0));
        summaryGrid.append(createPreviewStat(t('preview_rows_with_both'), summary.rows_with_both || 0));
        summaryGrid.append(createPreviewStat(t('preview_rows_missing_source'), summary.rows_missing_source || 0));
        summaryGrid.append(createPreviewStat(t('preview_recommended_mode'), getModeLabel(summary.recommended_mode)));
        previewContent.append(summaryGrid);
        const preflightSection = $('<section>').addClass('eim-preview-section eim-preflight-section');
        preflightSection.append($('<h4>').text(t('preflight_title')));
        preflightSection.append($('<div>').attr('id', 'eim-preflight-summary'));
        previewContent.append(preflightSection);

        if (preview.recognized_columns && preview.recognized_columns.length) {
            const recognized = $('<div>').addClass('eim-preview-section');
            recognized.append($('<h4>').text(t('preview_recognized_columns')));

            const badges = $('<div>').addClass('eim-preview-badges');
            preview.recognized_columns.forEach(function(label) {
                badges.append($('<span>').addClass('eim-preview-badge').text(String(label)));
            });
            recognized.append(badges);
            previewContent.append(recognized);
        }

        if (preview.warnings && preview.warnings.length) {
            const warnings = $('<div>').addClass('eim-preview-section eim-preview-warning-box');
            warnings.append($('<h4>').text(t('preview_warnings')));

            const list = $('<ul>').addClass('eim-preview-warning-list');
            preview.warnings.forEach(function(warning) {
                list.append($('<li>').text(String(warning)));
            });
            warnings.append(list);
            previewContent.append(warnings);
        }

        if (preview.sample_rows && preview.sample_rows.length) {
            const sample = $('<div>').addClass('eim-preview-section');
            sample.append($('<h4>').text(t('preview_sample_rows')));

            const table = $('<table>').addClass('widefat striped eim-preview-table');
            const thead = $('<thead>');
            const headRow = $('<tr>');
            headRow.append($('<th>').text(t('preview_column_row')));
            headRow.append($('<th>').text(t('preview_column_source')));
            headRow.append($('<th>').text(t('preview_column_relative')));
            headRow.append($('<th>').text(t('preview_column_title')));
            headRow.append($('<th>').text(t('preview_column_alt')));
            const showDestination = !!(preview.header_map && Object.prototype.hasOwnProperty.call(preview.header_map, 'destination_url'));
            if (showDestination) { headRow.append($('<th>').text(t('preview_column_destination') || 'Destination URL')); }
            thead.append(headRow);
            table.append(thead);

            const tbody = $('<tbody>');
            preview.sample_rows.forEach(function(row) {
                const bodyRow = $('<tr>');
                bodyRow.append($('<td>').text(String(row.row_number || '')));
                bodyRow.append($('<td>').text(String(row.source || t('preview_empty_value'))));
                bodyRow.append($('<td>').text(String(row.relative_path || t('preview_empty_value'))));
                bodyRow.append($('<td>').text(String(row.title || t('preview_empty_value'))));
                bodyRow.append($('<td>').text(String(row.alt || t('preview_empty_value'))));
                if (showDestination) { bodyRow.append($('<td>').text(String(row.destination_url || t('preview_empty_value')))); }
                tbody.append(bodyRow);
            });
            table.append(tbody);
            sample.append(table);
            previewContent.append(sample);
        }

        previewPanel.show();
    }

    // A dry run writes nothing, so it must not report attachments as updated.
    function getDisplayedUpdates(summary) {
        if (activeImportOptions && activeImportOptions.dry_run) {
            return 0;
        }

        return parseInt(summary.updated_actual || 0, 10) || 0;
    }

    function getOutcomeMessage(outcome) {
        return t(`outcome_${outcome.state}`).replace('%d', String(outcome.pendingRows));
    }

    function formatSummaryLine(summary) {
        const parts = [
            `${t('summary_processed')}: ${summary.processed || 0}`,
            `${t('summary_imported')}: ${summary.imported_new || 0}`,
            `${t('summary_updated')}: ${getDisplayedUpdates(summary)}`,
            `${t('summary_skipped')}: ${summary.skipped || 0}`,
            `${t('summary_errors')}: ${summary.errors || 0}`
        ];

        return parts.join(' | ');
    }

    function mergeSummary(target, source) {
        target.processed += parseInt(source.processed || 0, 10);
        target.imported += parseInt(source.imported || 0, 10);
        target.imported_new += parseInt(source.imported_new || 0, 10);
        target.updated += parseInt(source.updated || 0, 10);
        target.updated_actual += parseInt(source.updated_actual || 0, 10);
        target.would_update += parseInt(source.would_update || 0, 10);
        target.skipped += parseInt(source.skipped || 0, 10);
        target.errors += parseInt(source.errors || 0, 10);
        return target;
    }

    function resetStateOnError() {
        isValidating = false;
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
        autoStartAfterValidation = false;
        currentFile = '';
        batchRetryCount = 0;
        startButton.prop('disabled', true);
        resetPreviewUI();
    }

    function describeValidationFailure(xhr, status) {
        const payload = xhr && xhr.responseJSON;
        const data = payload && payload.data;
        if (data && typeof data.message === 'string' && data.message.trim()) {
            return data.message;
        }
        const code = Number(xhr && xhr.status) || 0;
        if (status === 'timeout') { return t('validation_timeout'); }
        if (!code) { return t('validation_connection'); }
        const prefix = `HTTP ${code}: `;
        if (code === 401 || code === 403) { return prefix + t('validation_access'); }
        if (code === 413) { return prefix + t('validation_upload_limit'); }
        if (code === 429) { return prefix + t('validation_rate_limit'); }
        if (code >= 500) { return prefix + t('validation_server_failure'); }
        if (status === 'parsererror') { return prefix + t('validation_bad_response'); }
        return prefix + t('validation_rejected');
    }

    function validateCsvFile() {
        if (isValidating || !fileInput[0].files.length) {
            return;
        }

        isValidating = true;
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', true);
        autoStartAfterValidation = !!autoStartAfterValidation;
        currentFile = '';
        totalRows = 0;
        showProgressUI();
        resetImportSummaryUI();
        resetPreviewUI();
        logContainer.empty();
        downloadLogBtn.hide();
        updateProgress(0);
        setProgressState('info');
        startButton.prop('disabled', true);
        logMessage(t('validating'), 'INFO');

        const formData = new FormData(importForm[0]);
        formData.append('action', 'eim_validate_csv');
        formData.append('nonce', nonce);

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json'
        })
            .done(function(response) {
                if (!(response && response.success && response.data)) {
                    logMessage(
                        t('validation_failed'),
                        'ERROR',
                        extractAjaxError(response, t('invalid_response'))
                    );
                    resetStateOnError();
                    return;
                }

                totalRows = parseInt(response.data.total_rows, 10) || 0;
                currentFile = response.data.file || '';

                if (totalRows <= 0) {
                    renderPreview(response.data.preview || null);
                    logMessage(t('empty_csv'), 'WARN');
                    setProgressState('info');
                    currentFile = '';
                    isValidating = false;
                    $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
                    autoStartAfterValidation = false;
                    startButton.prop('disabled', true);

                    $(document).trigger('eim:validationEmpty', [{
                        preview: response.data.preview || null
                    }]);
                    return;
                }

                if (!currentFile) {
                    logMessage(
                        t('validation_failed'),
                        'ERROR',
                        t('invalid_response')
                    );
                    resetStateOnError();
                    return;
                }

                renderPreview(response.data.preview || null);
                renderColumnMapping(response.data.preview || {}, !!(response.data.preview && response.data.preview.mapping_required));
                if (!mappingRequired) { requestPreflight(); }
                logMessage(
                    t('validation_success'),
                    'INFO',
                    `${t('file_ready')} ${totalRows}`
                );

                if (!mappingRequired) {
                    $(document).trigger('eim:validationSuccess', [{
                        file: currentFile,
                        totalRows: totalRows,
                        preview: response.data.preview || null
                    }]);
                } else {
                    $(document).trigger('eim:mappingRequired', [{ file: currentFile }]);
                }

                isValidating = false;
                $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
                startButton.prop('disabled', mappingRequired);

                if (autoStartAfterValidation && !mappingRequired) {
                    autoStartAfterValidation = false;
                    startBatchProcess();
                }
            })
            .fail(function(xhr, status) {
                const detail = describeValidationFailure(xhr, status);
                logMessage(t('validation_failed'), 'ERROR', detail);
                $(document).trigger('eim:validationFailed', [{ error: detail }]);
                resetStateOnError();
            });
    }

    function captureImportOptions() {
        return {
            local_import: $('#eim_local_import').is(':checked'),
            skip_thumbnails: $('#eim_skip_thumbnails').is(':checked'),
            honor_relative_path: $('#eim_honor_relative_path').is(':checked'),
            allow_svg_imports: $('#eim_allow_svg_imports').is(':checked'),
            dry_run: $('#eim_dry_run').is(':checked'),
            duplicate_strategy: $('#eim_duplicate_strategy').length ? $('#eim_duplicate_strategy').val() : 'skip',
            match_strategy: $('#eim_match_strategy').length ? $('#eim_match_strategy').val() : 'auto',
            selected_update_fields: $('input[name="selected_update_fields[]"]:checked').map(function() {
                return String($(this).val() || '');
            }).get(),
            pro_history_id: $('#eim_pro_history_id').length ? $('#eim_pro_history_id').val() : 0,
            pro_job_id: $('#eim_pro_job_id').length ? $('#eim_pro_job_id').val() : 0,
            convert_images_format: $('#eim_pro_convert_images_format').length ? $('#eim_pro_convert_images_format').val() : 'keep',
            conversion_quality: $('#eim_pro_conversion_quality').length ? $('#eim_pro_conversion_quality').val() : 82,
            conversion_failure_behavior: $('#eim_pro_conversion_failure_behavior').length ? $('#eim_pro_conversion_failure_behavior').val() : 'keep_original'
        };
    }

    function startBatchProcess() {
        if (mappingRequired || mappingPanel.prop('hidden') === false) {
            return;
        }
        preflightGeneration++;
        activeImportOptions = null;
        isImportStopped = false;
        currentRow = 0;
        batchRetryCount = 0;
        lockRetryCount = 0;
        runtimeBatchSize = getSelectedBatchSize();
        importSummary = createEmptySummary();
        importOutcome = null;
        batchUnconfirmed = false;
        resetProgressTracking();

        showProgressUI();
        updateProgress(0);
        setProgressState('running');
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', true);
        if (progressContainer[0] && typeof progressContainer[0].scrollIntoView === 'function') {
            const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            progressContainer[0].scrollIntoView({behavior: reduceMotion ? 'auto' : 'smooth', block: 'start'});
        }
        resultSummaryContainer.hide().empty();
        startButton.hide().prop('disabled', false);
        stopButton.show().prop('disabled', false);
        downloadLogBtn.hide();

        const selectedUpdateFields = $('input[name="selected_update_fields[]"]:checked').map(function() {
            return String($(this).val() || '');
        }).get();

        const startPayload = {
            file: currentFile,
            totalRows: totalRows,
            batchSize: getRuntimeBatchSize(),
            dryRun: $('#eim_dry_run').is(':checked'),
            duplicateStrategy: $('#eim_duplicate_strategy').length ? $('#eim_duplicate_strategy').val() : 'skip',
            matchStrategy: $('#eim_match_strategy').length ? $('#eim_match_strategy').val() : 'auto',
            allowSvgImports: $('#eim_allow_svg_imports').is(':checked'),
            selectedUpdateFields: selectedUpdateFields,
            deferreds: []
        };

        $(document).trigger('eim:importStart', [startPayload]);

        if (startPayload.deferreds && startPayload.deferreds.length) {
            $.when.apply($, startPayload.deferreds).always(processBatch);
            return;
        }

        processBatch();
    }

    function processBatch() {
        if (isImportStopped || currentRow >= totalRows) {
            finishImport(batchUnconfirmed);
            return;
        }

        const batchSize = getRuntimeBatchSize();
        const startLabel = currentRow + 1;
        const rowPosition = totalRows
            ? (t('processing_position') || '#%1$s of %2$s')
                .replace('%1$s', String(startLabel))
                .replace('%2$s', String(totalRows))
            : `#${startLabel}`;

        logMessage(
            t('processing_image') || 'Processing media file',
            'INFO',
            rowPosition
        );

        // Capture just before the first batch, after any Pro deferred setup has completed.
        // Subsequent batches and retries must use the same options even if the form changes.
        if (!activeImportOptions) {
            activeImportOptions = captureImportOptions();
        }

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: $.extend({}, activeImportOptions, {
                action: 'eim_process_batch',
                nonce: nonce,
                file: currentFile,
                start_row: currentRow,
                batch_size: batchSize
            }),
            dataType: 'json'
        })
            .done(function(response) {
                if (!(response && response.success && response.data)) {
                    batchUnconfirmed = true;
                    logMessage(
                        t('batch_failed'),
                        'ERROR',
                        extractAjaxError(response, t('invalid_response'))
                    );
                    finishImport(true);
                    return;
                }

                batchRetryCount = 0;
                lockRetryCount = 0;
                batchUnconfirmed = false;
                processResultsSequentially(
                    response.data.results || [],
                    response.data.summary || createEmptySummary(),
                    response.data.meta || {}
                );
            })
            .fail(function(xhr, status, error) {
                batchUnconfirmed = true;
                if (isImportStopped) {
                    finishImport(true);
                    return;
                }
                const fallback = error || status || t('server_error');
                const ajaxError = extractAjaxError(xhr || null, fallback);

                if (isBusyLockResponse(xhr)) {
                    lockRetryCount++;

                    if (lockRetryCount <= maxLockRetries) {
                        logMessage(
                            t('network_retrying'),
                            'WARN',
                            `${ajaxError} (${lockRetryCount}/${maxLockRetries})`
                        );
                        setTimeout(processBatch, getRetryDelay(xhr));
                        return;
                    }
                } else {
                    lockRetryCount = 0;
                    reduceRuntimeBatchSize();
                }

                if (batchRetryCount < maxBatchRetries) {
                    batchRetryCount++;
                    logMessage(
                        t('network_retrying'),
                        'WARN',
                        `${ajaxError} (${batchRetryCount}/${maxBatchRetries})`
                    );
                    setTimeout(processBatch, getRetryDelay(xhr));
                    return;
                }

                logMessage(
                    t('network_stopped'),
                    'ERROR',
                    ajaxError
                );
                finishImport(true);
            });
    }

    function processResultsSequentially(results, batchSummary, meta) {
        const items = Array.isArray(results) ? results : [];
        const batchMeta = meta || {};
        const safeBatchSummary = batchSummary || createEmptySummary();
        const rowBase = currentRow;
        let index = 0;
        let displayedRows = 0;

        function next() {
            if (index >= items.length) {
                const nextRow = parseInt(batchMeta.next_row || (rowBase + safeBatchSummary.processed), 10) || rowBase;
                currentRow = Math.max(currentRow, nextRow);
                mergeSummary(importSummary, safeBatchSummary);
                renderImportSummary();

                $(document).trigger('eim:batchProcessed', [{
                    results: items,
                    summary: safeBatchSummary,
                    meta: batchMeta,
                    aggregateSummary: $.extend({}, importSummary)
                }]);

                if (safeBatchSummary.processed > 1) {
                    logMessage(t('batch_summary'), 'INFO', formatSummaryLine(safeBatchSummary));
                }

                if (batchMeta.time_limited) {
                    const processedRows = parseInt(batchMeta.processed_rows || safeBatchSummary.processed || 0, 10) || 0;
                    const requestedRows = parseInt(batchMeta.batch_size || getRuntimeBatchSize(), 10) || getRuntimeBatchSize();

                    logMessage(
                        t('batch_time_limited'),
                        'WARN',
                        `${processedRows}/${requestedRows}`
                    );
                }

                if (batchMeta.is_finished || currentRow >= totalRows) {
                    // The server has no more rows, even if Stop was pressed during this batch.
                    currentRow = totalRows;
                    const completionHasErrors = parseInt(importSummary.errors || 0, 10) > 0;
                    const completionMessage = completionHasErrors
                        ? `${String(t('process_complete') || '').replace(/\.$/, '')} — ${t('summary_errors')}: ${importSummary.errors}`
                        : t('process_complete');
                    logMessage(completionMessage, completionHasErrors ? 'WARN' : 'FIN');
                    finishImport(false);
                } else if (isImportStopped) {
                    finishImport(false);
                } else {
                    const conversionFormat = String(batchMeta.convert_images_format || $('#eim_pro_convert_images_format').val() || 'keep');
                    const nextBatchDelay = conversionFormat !== 'keep' ? 50 : 20;
                    setTimeout(processBatch, nextBatchDelay);
                }
                return;
            }

            const result = items[index];
            index++;

            if (result && result.status === 'FINISHED') {
                currentRow = totalRows;
                updateProgress(100);
                setTimeout(next, 25);
                return;
            }

            displayedRows++;
            if (result) {
                logResultOnce(result);
            }

            const rowNumber = parseInt((result && result.row_number) || 0, 10) || 0;
            const progressRows = rowNumber > 0 ? rowNumber : (rowBase + displayedRows);
            updateProgress((progressRows / Math.max(totalRows, 1)) * 100);

            const rowLogDelay = parseInt(batchMeta.batch_size || 0, 10) >= 100 ? 0 : 5;
            setTimeout(next, rowLogDelay);
        }

        next();
    }

    function finishImport(isError) {
        stopProgressPolling();
        progressContainer.find('.eim-warning-message').prop('hidden', true);
        startButton.show().prop('disabled', false);
        stopButton.hide().prop('disabled', false);
        downloadLogBtn.show();

        const pendingRows = Math.max(0, totalRows - currentRow);
        const isCancelled = !isError && isImportStopped && pendingRows > 0;
        importOutcome = {
            state: isError ? 'interrupted' : (isCancelled ? 'cancelled' : 'completed'),
            pendingRows: pendingRows
        };

        if (isError) {
            setProgressState('error');
        } else if (isCancelled) {
            setProgressState('info');
            logMessage(getOutcomeMessage(importOutcome), 'WARN');
        } else if (totalRows > 0) {
            setProgressState('finished');
            updateProgress(100);
        }

        if (importSummary.processed > 0) {
            logMessage(t('summary_title'), 'FIN', formatSummaryLine(importSummary));
        }
        renderImportSummary();

        $(document).trigger(isError ? 'eim:importFailed' : 'eim:importFinished', [{
            file: currentFile,
            totalRows: totalRows,
            summary: $.extend({}, importSummary),
            stopped: isCancelled,
            outcome: importOutcome.state,
            pendingRows: isError ? 0 : pendingRows,
            unconfirmedRows: isError ? pendingRows : 0
        }]);

        currentFile = '';
        isValidating = false;
        $('#eim-direct-url-list, #eim-prepare-urls').prop('disabled', false);
        autoStartAfterValidation = false;
        activeImportOptions = null;
        batchRetryCount = 0;
    }

    removeFileBtn.on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (isValidating || stopButton.is(':visible')) {
            return;
        }

        resetFileUI();
    });

    dropZone.on('click', function() {
        if (isValidating || stopButton.is(':visible')) {
            return;
        }

        fileInput.trigger('click');
    });

    fileInput.on('click', function(e) {
        e.stopPropagation();
    });

    $(document).on('dragover dragenter', function(e) {
        e.preventDefault();
        e.stopPropagation();
    });

    dropZone.on('dragover dragenter', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (!currentFile && !fileInput.val()) {
            $(this).addClass('dragover');
        }
    });

    dropZone.on('dragleave dragend drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $(this).removeClass('dragover');
    });

    dropZone.on('drop', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (isValidating || stopButton.is(':visible')) {
            return;
        }

        const files = e.originalEvent.dataTransfer.files;
        if (files.length > 0) {
            fileInput[0].files = files;
            setFileSelectedUI(files[0].name);
            autoStartAfterValidation = false;
            validateCsvFile();
        }
    });

    $('#eim-prepare-urls').on('click', function() {
        if (isValidating || stopButton.is(':visible')) { return; }
        const button = $(this);
        const feedback = $('#eim-url-feedback');
        const urls = String($('#eim-direct-url-list').val() || '').split(/\r?\n/).map(v => v.trim()).filter(Boolean);
        const valid = urls.length > 0 && urls.length <= 500 && urls.every(v => {
            try {
                const parsed = new URL(v);
                return /^https?:\/\//i.test(v) && !/\s/.test(v) && !parsed.username && !parsed.password;
            } catch (e) { return false; }
        });
        resetFileUI();
        if (!valid) { feedback.text(button.data('invalid')); return; }
        try {
            const csv = 'Absolute URL\r\n' + Array.from(new Set(urls)).map(v => '"' + v.replace(/"/g, '""') + '"').join('\r\n') + '\r\n';
            const transfer = new DataTransfer();
            transfer.items.add(new File([csv], 'media-urls.csv', {type: 'text/csv'}));
            fileInput[0].files = transfer.files;
            if (!fileInput[0].files.length) { throw new Error('File assignment failed'); }
        } catch (e) { feedback.text(button.data('unsupported')); return; }
        feedback.empty();
        fileInput.trigger('change');
    });
    $('#eim-direct-url-list').on('input', function() {
        if (!isValidating && !stopButton.is(':visible')) { resetFileUI(); }
        $('#eim-url-feedback').empty();
    });

    fileInput.on('change', function() {
        if (isValidating || stopButton.is(':visible')) {
            return;
        }

        if (this.files.length > 0) {
            setFileSelectedUI(this.files[0].name);
            autoStartAfterValidation = false;
            validateCsvFile();
            return;
        }

        resetFileUI();
    });

    $('#eim_local_import').on('change', function() {
        if (!isValidating && currentFile && !mappingRequired) { requestPreflight(); }
    });

    downloadLogBtn.on('click', function(e) {
        e.preventDefault();
        let logContent = '';

        $('#eimp-log div').each(function() {
            logContent += $(this).text().trim() + '\r\n';
        });

        if (!logContent) {
            alert(t('log_empty'));
            return;
        }

        const blob = new Blob([logContent], { type: 'text/plain' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');

        a.href = url;
        a.download = 'import-log-' + new Date().toISOString().slice(0, 10) + '.txt';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);

        setTimeout(function() {
            URL.revokeObjectURL(url);
        }, 0);
    });

    startButton.on('click', function(e) {
        e.preventDefault();

        if ($(this).prop('disabled')) {
            return;
        }

        if (!fileInput[0].files.length) {
            startButton.prop('disabled', true);
            alert(t('select_csv'));
            return;
        }

        if (!currentFile || totalRows <= 0) {
            autoStartAfterValidation = true;
            validateCsvFile();
            return;
        }

        startBatchProcess();
    });

    stopButton.on('click', function() {
        isImportStopped = true;
        $(this).prop('disabled', true);
        logMessage(t('stopping_process'), 'INFO');
    });

    initReviewPopup();
});
