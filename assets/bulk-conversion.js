(function () {
            const t = message => wp.i18n.__(message, 'wiwercy-web-image-converter');
            const ajaxUrl = window.wwicAdminConfig.ajaxUrl;
            const nonce = window.wwicAdminConfig.nonce;
            const scanButton = document.getElementById('wwic-scan');
            const testButton = document.getElementById('wwic-test-one');
            const startButton = document.getElementById('wwic-start');
            const stopButton = document.getElementById('wwic-stop');
            const skipButton = document.getElementById('wwic-skip');
            const statusEl = document.getElementById('wwic-status');
            const progressEl = document.getElementById('wwic-progress');
            const countsEl = document.getElementById('wwic-counts');
            const logEl = document.getElementById('wwic-bulk-log');
            const inputLabel = window.wwicAdminConfig.inputLabel;

            let running = false;
            let stopRequested = false;
            let total = 0;
            let done = 0;
            let afterId = 0;
            let converted = 0;
            let skipped = 0;
            let failed = 0;
            let failedAttachmentId = 0;
            let runLimit = 0;

            function updateCounts() {
                countsEl.textContent = wp.i18n.sprintf(t('Converted: %1$d · Skipped: %2$d · Failed: %3$d'), converted, skipped, failed);
                const pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;
                progressEl.value = pct;
            }

            function appendLog(lines) {
                if (!Array.isArray(lines) || !lines.length) return;
                if (logEl.textContent === t('No bulk operation started.')) logEl.textContent = '';
                logEl.textContent += (logEl.textContent ? '\n' : '') + lines.join('\n');
                logEl.scrollTop = logEl.scrollHeight;
            }

            function readableServerBody(raw) {
                if (!raw) return t('Empty response from WordPress.');
                // Server error bodies are untrusted text; never create DOM nodes from them.
                const text = String(raw).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                return text.length > 500 ? text.slice(0, 500) + '…' : text;
            }

            async function post(action, extra = {}) {
                const body = new URLSearchParams({ action, nonce, ...extra });
                const response = await fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: body.toString()
                });
                const raw = await response.text();
                let json;
                try {
                    json = JSON.parse(raw);
                } catch (parseError) {
                    const attachmentId = Number(response.headers.get('X-WWIC-Attachment-ID') || 0);
                    const prefix = attachmentId > 0 ? wp.i18n.sprintf(t('Attachment #%d:'), attachmentId) + ' ' : '';
                    const error = new Error(prefix + wp.i18n.sprintf(t('The server returned HTTP %d with HTML or non-JSON output.'), response.status) + ' ' + readableServerBody(raw));
                    error.attachmentId = attachmentId;
                    error.httpStatus = response.status;
                    throw error;
                }
                if (!response.ok || !json.success) {
                    const error = new Error(json?.data?.message || wp.i18n.sprintf(t('The WordPress AJAX request failed (HTTP %d).'), response.status));
                    error.attachmentId = Number(json?.data?.attachment_id || response.headers.get('X-WWIC-Attachment-ID') || 0);
                    throw error;
                }
                return json.data;
            }

            function resetFailedControl() {
                failedAttachmentId = 0;
                skipButton.disabled = true;
                skipButton.style.display = 'none';
                skipButton.textContent = t('Skip failed image and continue');
            }

            async function scan() {
                statusEl.textContent = t('Scanning…');
                const data = await post('wwic_bulk_scan');
                if (Array.isArray(data.repair_messages) && data.repair_messages.length) {
                    appendLog(data.repair_messages);
                }
                total = Number(data.total || 0);
                const repaired = Number(data.repaired || 0);
                statusEl.textContent = total > 0
                    ? `${total} ${inputLabel} attachment(s) ready for this run.${repaired > 0 ? ` Repaired ${repaired} interrupted 0.2.0 item(s).` : ''}`
                    : `No enabled ${inputLabel} attachments found.${repaired > 0 ? ` Repaired ${repaired} interrupted 0.2.0 item(s).` : ''}`;
                return total;
            }

            async function processNextBatch() {
                if (!running) return;
                if (stopRequested) {
                    running = false;
                    startButton.disabled = false;
                    testButton.disabled = false;
                    scanButton.disabled = false;
                    stopButton.disabled = true;
                    statusEl.textContent = t('Stopped by administrator. You can start again; already converted attachments will no longer match the enabled source formats.');
                    return;
                }

                try {
                    const data = await post('wwic_bulk_process', { after_id: String(afterId), batch_size: '1' });
                    resetFailedControl();
                    afterId = Number(data.last_id || afterId);
                    done += Number(data.attempted || 0);
                    converted += Number(data.converted || 0);
                    skipped += Number(data.skipped || 0);
                    failed += Number(data.failed || 0);
                    appendLog(data.messages || []);
                    updateCounts();

                    if (runLimit > 0 && done >= runLimit) {
                        running = false;
                        startButton.disabled = false;
                        testButton.disabled = false;
                        scanButton.disabled = false;
                        stopButton.disabled = true;
                        statusEl.textContent = t('Test conversion complete. Review the result, Conversions history and disk usage before starting the full library.');
                        return;
                    }

                    if (data.has_more) {
                        statusEl.textContent = wp.i18n.sprintf(t('Processing… %1$d of about %2$d'), done, total);
                        window.setTimeout(processNextBatch, 120);
                    } else {
                        running = false;
                        startButton.disabled = false;
                        testButton.disabled = false;
                        scanButton.disabled = false;
                        stopButton.disabled = true;
                        progressEl.value = 100;
                        statusEl.textContent = wp.i18n.sprintf(t('Finished. Processed %1$d %2$s attachment(s).'), done, inputLabel);
                    }
                } catch (error) {
                    running = false;
                    startButton.disabled = false;
                    testButton.disabled = false;
                    scanButton.disabled = false;
                    stopButton.disabled = true;
                    failedAttachmentId = Number(error.attachmentId || 0);
                    if (failedAttachmentId > 0) {
                        skipButton.disabled = false;
                        skipButton.style.display = '';
                        skipButton.textContent = wp.i18n.sprintf(t('Skip #%d and continue'), failedAttachmentId);
                    }
                    statusEl.textContent = t('Stopped because of a server error: ')  + error.message;
                    appendLog([t('ERROR: ')  + error.message]);
                }
            }

            scanButton.addEventListener('click', async () => {
                scanButton.disabled = true;
                try { await scan(); }
                catch (error) { statusEl.textContent = t('Scan failed: ')  + error.message; }
                scanButton.disabled = false;
            });

            startButton.addEventListener('click', async () => {
                if (running) return;
                if (!window.confirm(wp.i18n.sprintf(t('Start bulk conversion of existing %s Media Library files? A current backup is recommended.'), inputLabel))) return;

                runLimit = 0;
                startButton.disabled = true;
                scanButton.disabled = true;
                stopButton.disabled = false;
                resetFailedControl();
                stopRequested = false;
                running = true;
                done = 0;
                afterId = 0;
                converted = 0;
                skipped = 0;
                failed = 0;
                progressEl.value = 0;
                logEl.textContent = '';
                updateCounts();

                try {
                    await scan();
                    if (total < 1) {
                        running = false;
                        startButton.disabled = false;
                        testButton.disabled = false;
                        scanButton.disabled = false;
                        stopButton.disabled = true;
                        return;
                    }
                    statusEl.textContent = wp.i18n.sprintf(t('Processing… 0 of about %d'), total);
                    processNextBatch();
                } catch (error) {
                    running = false;
                    startButton.disabled = false;
                    testButton.disabled = false;
                    scanButton.disabled = false;
                    stopButton.disabled = true;
                    statusEl.textContent = t('Could not start: ')  + error.message;
                }
            });

            testButton.addEventListener('click', async () => {
                if (running) return;
                if (!window.confirm(wp.i18n.sprintf(t('Convert exactly one %s attachment as a safety test? Review the result before running the full library.'), inputLabel))) return;

                runLimit = 1;
                startButton.disabled = true;
                testButton.disabled = true;
                scanButton.disabled = true;
                stopButton.disabled = false;
                resetFailedControl();
                stopRequested = false;
                running = true;
                done = 0;
                afterId = 0;
                converted = 0;
                skipped = 0;
                failed = 0;
                progressEl.value = 0;
                logEl.textContent = '';
                updateCounts();

                try {
                    await scan();
                    if (total < 1) {
                        running = false;
                        startButton.disabled = false;
                        testButton.disabled = false;
                        scanButton.disabled = false;
                        stopButton.disabled = true;
                        return;
                    }
                    statusEl.textContent = t('Converting one test attachment…');
                    processNextBatch();
                } catch (error) {
                    running = false;
                    startButton.disabled = false;
                    testButton.disabled = false;
                    scanButton.disabled = false;
                    stopButton.disabled = true;
                    statusEl.textContent = t('Could not start test: ')  + error.message;
                }
            });

            stopButton.addEventListener('click', () => {
                stopRequested = true;
                stopButton.disabled = true;
                statusEl.textContent = t('Stop requested; finishing the current image…');
            });

            skipButton.addEventListener('click', () => {
                if (failedAttachmentId < 1 || running) return;
                const skippedId = failedAttachmentId;
                afterId = Math.max(afterId, skippedId);
                done += 1;
                failed += 1;
                appendLog([wp.i18n.sprintf(t('#%d — Skipped for this run after a fatal or non-JSON server response. If failure happened during pre-generation, the original attachment should remain unchanged.'), skippedId)]);
                updateCounts();
                resetFailedControl();
                running = true;
                startButton.disabled = true;
                scanButton.disabled = true;
                stopButton.disabled = false;
                statusEl.textContent = wp.i18n.sprintf(t('Continuing after #%d…'), skippedId);
                window.setTimeout(processNextBatch, 120);
            });
        }());
