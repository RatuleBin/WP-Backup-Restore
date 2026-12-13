/**
 * WP Backup & Restore — Admin Client Controller
 *
 * Handles tab switching, export presets, chunked export polling, adaptive chunked file uploads
 * with automatic exponential retry, preflight restore confirmation modal, chunked site restore,
 * and dynamic Backups Manager table updates.
 */
(function () {
	'use strict';

	if (typeof wpbrData === 'undefined') {
		return;
	}

	const state = {
		busy: false,
		cancelled: false,
		exportJobId: null,
		uploadId: null,
		importJobId: null,
		selectedFile: null,
		pendingPreflight: null
	};

	const qs = (sel, ctx = document) => ctx.querySelector(sel);
	const qsa = (sel, ctx = document) => Array.from(ctx.querySelectorAll(sel));

	/**
	 * Format bytes into human-readable string.
	 */
	function formatBytes(bytes) {
		const n = Math.max(0, Number(bytes) || 0);
		if (n === 0) return '0 B';
		const units = ['B', 'KB', 'MB', 'GB', 'TB'];
		const idx = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
		const val = n / Math.pow(1024, idx);
		return (idx === 0 ? Math.round(val) : val.toFixed(2)) + ' ' + units[idx];
	}

	/**
	 * Escape HTML entities for safe DOM rendering.
	 */
	function escHtml(str) {
		const div = document.createElement('div');
		div.textContent = str == null ? '' : String(str);
		return div.innerHTML;
	}

	/**
	 * Simple printf-style %s / %1$s / %d formatter.
	 */
	function sprintf(template, ...args) {
		let idx = 0;
		return String(template).replace(/%(?:(\d+)\$)?([sd])/g, (_, pos) => {
			const val = pos ? args[Number(pos) - 1] : args[idx++];
			return val !== undefined ? val : '';
		});
	}

	/**
	 * Show global inline notification banner.
	 */
	function showToast(message, type = 'info', allowForceUnlock = false) {
		const el = qs('#wpbr-toast');
		if (!el) return;
		el.className = 'wpbr-toast' + (type === 'error' ? ' is-error' : type === 'success' ? ' is-success' : '');
		let html = '<span>' + escHtml(message) + '</span>';
		if (allowForceUnlock) {
			html += ' <button type="button" class="button button-small" id="wpbr-force-unlock-btn">Force Unlock</button>';
		}
		el.innerHTML = html;
		el.hidden = false;

		const unlockBtn = qs('#wpbr-force-unlock-btn', el);
		if (unlockBtn) {
			unlockBtn.addEventListener('click', async () => {
				unlockBtn.disabled = true;
				try {
					await ajaxPost('wpbr_force_unlock', {});
					showToast('Stale lock cleared. You can start your backup or restore now.', 'success');
				} catch (err) {
					showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
				}
			});
		}
	}

	function hideToast() {
		const el = qs('#wpbr-toast');
		if (el) el.hidden = true;
	}

	/**
	 * POST helper against admin-ajax.php with retry support for transient network / 502 / 504 errors.
	 */
	async function ajaxPost(action, fields = {}, retries = 2, onRetry = null) {
		let attempt = 0;
		while (true) {
			try {
				const formData = new FormData();
				formData.append('action', action);
				formData.append('nonce', wpbrData.nonce);

				Object.keys(fields).forEach((key) => {
					const val = fields[key];
					if (val !== undefined && val !== null) {
						formData.append(key, val);
					}
				});

				const response = await fetch(wpbrData.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: formData
				});

				const text = await response.text();
				let json = null;
				try {
					json = JSON.parse(text);
				} catch (_) {
					// Handle cases where PHP notices were printed before wp_send_json_*
					const startIdx = text.indexOf('{"success":');
					if (startIdx !== -1) {
						try {
							json = JSON.parse(text.slice(startIdx));
						} catch (__) {
							json = null;
						}
					}
				}

				if (!json || typeof json.success !== 'boolean') {
					throw new Error(wpbrData.i18n.unexpectedError + (response.status ? ' (HTTP ' + response.status + ')' : ''));
				}

				if (!json.success) {
					const err = new Error((json.data && json.data.message) ? json.data.message : wpbrData.i18n.unexpectedError);
					err.code = (json.data && json.data.code) ? json.data.code : 'wpbr_error';
					err.noRetry = true;
					throw err;
				}

				return json.data;
			} catch (err) {
				if (err.noRetry || state.cancelled || attempt >= retries) {
					throw err;
				}
				attempt += 1;
				if (typeof onRetry === 'function') {
					onRetry(attempt, retries);
				}
				await new Promise((r) => setTimeout(r, 1200 * attempt));
			}
		}
	}

	/**
	 * Switch active tab smoothly without full page reload (also updates WP sidebar highlight + URL).
	 */
	function switchTab(targetTab, pushUrl = true) {
		if (!['export', 'import', 'backups'].includes(targetTab)) return;

		const wrap = qs('.wpbr-wrap');
		if (wrap) wrap.dataset.activeTab = targetTab;

		qsa('.wpbr-tab').forEach((tabLink) => {
			const active = tabLink.dataset.tabTarget === targetTab;
			tabLink.classList.toggle('is-active', active);
			tabLink.setAttribute('aria-selected', active ? 'true' : 'false');
		});

		qsa('.wpbr-panel').forEach((panel) => {
			const active = panel.id === 'wpbr-panel-' + targetTab;
			panel.classList.toggle('is-active', active);
			panel.hidden = !active;
		});

		// Sync WordPress left admin submenu current highlight.
		const pageSlug = targetTab === 'export' ? 'wpbr' : 'wpbr-' + targetTab;
		qsa('#toplevel_page_wpbr .wp-submenu li').forEach((li) => {
			const a = qs('a', li);
			if (!a) return;
			const href = a.getAttribute('href') || '';
			const match = href.endsWith('page=' + pageSlug);
			li.classList.toggle('current', match);
			a.classList.toggle('current', match);
		});

		if (pushUrl && window.history && window.history.replaceState) {
			const urlMap = {
				export: wpbrData.adminUrl,
				import: wpbrData.importPageUrl,
				backups: wpbrData.backupsPageUrl
			};
			if (urlMap[targetTab]) {
				window.history.replaceState({}, '', urlMap[targetTab]);
			}
		}

		if (targetTab === 'backups' && !state.busy) {
			refreshBackupsList();
		}
	}

	/**
	 * Warn before closing browser tab if an export/upload/restore is actively running.
	 */
	window.addEventListener('beforeunload', (e) => {
		if (state.busy) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	/* ======================================================================
	 * TAB NAVIGATION & PRESETS
	 * ====================================================================== */
	function initNavigation() {
		qsa('.wpbr-tab').forEach((tabLink) => {
			tabLink.addEventListener('click', (e) => {
				if (e.metaKey || e.ctrlKey || e.shiftKey) return;
				e.preventDefault();
				switchTab(tabLink.dataset.tabTarget);
			});
		});

		document.addEventListener('click', (e) => {
			const trigger = e.target.closest('[data-switch-tab]');
			if (trigger) {
				e.preventDefault();
				switchTab(trigger.dataset.switchTab);
			}
		});

		const copyBtn = qs('#wpbr-copy-path');
		if (copyBtn) {
			copyBtn.addEventListener('click', async () => {
				const pathEl = qs('#wpbr-backups-path');
				if (!pathEl) return;
				try {
					await navigator.clipboard.writeText(pathEl.textContent.trim());
					const orig = copyBtn.textContent;
					copyBtn.textContent = wpbrData.i18n.copied;
					setTimeout(() => {
						copyBtn.textContent = orig;
					}, 1600);
				} catch (_) {
					// Fallback selection
				}
			});
		}
	}

	/* ======================================================================
	 * EXPORT WORKFLOW
	 * ====================================================================== */
	function initExport() {
		const form = qs('#wpbr-export-form');
		if (!form) return;

		const checkboxes = qsa('input[type="checkbox"]', form);
		const counterEl = qs('#wpbr-exclusion-counter');
		const presets = qsa('.wpbr-preset');

		function updateExclusionBadge() {
			const checkedCount = checkboxes.filter((cb) => cb.checked).length;
			if (counterEl) {
				counterEl.textContent = checkedCount + ' active';
			}
		}

		// Prevent simultaneously excluding BOTH database AND files.
		const dbCb = qs('input[name="exclude_database"]', form);
		const filesCb = qs('input[name="exclude_files"]', form);
		if (dbCb && filesCb) {
			dbCb.addEventListener('change', () => {
				if (dbCb.checked && filesCb.checked) filesCb.checked = false;
				updateExclusionBadge();
			});
			filesCb.addEventListener('change', () => {
				if (filesCb.checked && dbCb.checked) dbCb.checked = false;
				updateExclusionBadge();
			});
		}

		checkboxes.forEach((cb) => {
			cb.addEventListener('change', () => {
				presets.forEach((p) => p.classList.remove('is-selected'));
				updateExclusionBadge();
			});
		});

		// Preset buttons
		presets.forEach((btn) => {
			btn.addEventListener('click', () => {
				presets.forEach((p) => p.classList.remove('is-selected'));
				btn.classList.add('is-selected');

				checkboxes.forEach((cb) => {
					cb.checked = false;
				});

				const mode = btn.dataset.preset;
				if (mode === 'db_only' && filesCb) {
					filesCb.checked = true;
				} else if (mode === 'files_only' && dbCb) {
					dbCb.checked = true;
				} else if (mode === 'lean') {
					['exclude_spam_comments', 'exclude_revisions', 'exclude_transients', 'exclude_cache', 'exclude_inactive_themes', 'exclude_inactive_plugins'].forEach((name) => {
						const el = qs('input[name="' + name + '"]', form);
						if (el) el.checked = true;
					});
				}
				updateExclusionBadge();
			});
		});

		// Dynamic Find & Replace rows
		const replaceContainer = qs('#wpbr-replace-rows');
		const addReplaceBtn = qs('#wpbr-add-replace');
		if (addReplaceBtn && replaceContainer) {
			addReplaceBtn.addEventListener('click', () => {
				const row = document.createElement('div');
				row.className = 'wpbr-replace-row';
				row.innerHTML =
					'<input type="text" name="find[]" class="wpbr-input" placeholder="Find text">' +
					'<span class="wpbr-arrow" aria-hidden="true">→</span>' +
					'<input type="text" name="replace[]" class="wpbr-input" placeholder="Replace with">' +
					'<button type="button" class="wpbr-icon-btn wpbr-remove-replace" aria-label="Remove row">&times;</button>';
				replaceContainer.appendChild(row);
			});

			replaceContainer.addEventListener('click', (e) => {
				const rm = e.target.closest('.wpbr-remove-replace');
				if (!rm) return;
				const rows = qsa('.wpbr-replace-row', replaceContainer);
				if (rows.length > 1) {
					rm.closest('.wpbr-replace-row').remove();
				} else {
					qsa('input', rows[0]).forEach((inp) => {
						inp.value = '';
					});
				}
			});
		}

		// Cancel export button
		const cancelBtn = qs('#wpbr-export-cancel');
		if (cancelBtn) {
			cancelBtn.addEventListener('click', async () => {
				if (!state.exportJobId) return;
				state.cancelled = true;
				qs('#wpbr-export-phase').textContent = wpbrData.i18n.cancelling;
				try {
					await ajaxPost('wpbr_export_cancel', { job_id: state.exportJobId }, 0);
				} catch (_) {
					// Ignore cancel error
				}
				state.busy = false;
				state.exportJobId = null;
				qs('#wpbr-export-progress-wrap').hidden = true;
				qs('#wpbr-export-btn').disabled = false;
				showToast(wpbrData.i18n.cancelled);
			});
		}

		// Start Export Submit
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			if (state.busy) return;

			hideToast();
			state.busy = true;
			state.cancelled = false;

			const exportBtn = qs('#wpbr-export-btn');
			const progressWrap = qs('#wpbr-export-progress-wrap');
			const doneWrap = qs('#wpbr-export-done-wrap');
			const phaseEl = qs('#wpbr-export-phase');
			const pctEl = qs('#wpbr-export-pct');
			const barEl = qs('#wpbr-export-bar');
			const barWrapEl = qs('#wpbr-export-bar-wrap');
			const detailEl = qs('#wpbr-export-detail');

			exportBtn.disabled = true;
			doneWrap.hidden = true;
			progressWrap.hidden = false;

			const setExportProgress = (pct, msg, detail = '') => {
				const clamped = Math.min(100, Math.max(0, Math.round(pct)));
				phaseEl.textContent = msg;
				pctEl.textContent = clamped + '%';
				barEl.style.width = clamped + '%';
				barWrapEl.setAttribute('aria-valuenow', String(clamped));
				detailEl.textContent = detail;
			};

			setExportProgress(2, wpbrData.i18n.startingExport);

			// Gather options payload
			const options = {};
			checkboxes.forEach((cb) => {
				options[cb.name] = cb.checked;
			});

			const pathsField = qs('#wpbr-exclude-paths', form);
			if (pathsField && pathsField.value.trim() !== '') {
				options.exclude_paths = pathsField.value;
			}

			const pairs = [];
			qsa('.wpbr-replace-row', form).forEach((row) => {
				const inputs = qsa('input', row);
				if (inputs.length >= 2 && inputs[0].value !== '') {
					pairs.push({ find: inputs[0].value, replace: inputs[1].value });
				}
			});
			options.find_replace = pairs;

			try {
				let res = await ajaxPost('wpbr_export_start', { options: JSON.stringify(options) });
				state.exportJobId = res.job_id;
				setExportProgress(res.progress, res.message);

				while (!res.done && !state.cancelled) {
					res = await ajaxPost(
						'wpbr_export_step',
						{ job_id: state.exportJobId },
						3,
						(attempt, max) => {
							detailEl.textContent = sprintf(wpbrData.i18n.networkRetry, attempt, max);
						}
					);
					const sub = res.files_total > 0
						? res.tables_total + ' tables · ' + res.files_total.toLocaleString() + ' files'
						: '';
					setExportProgress(res.progress, res.message, sub);
				}

				if (!state.cancelled && res.done) {
					progressWrap.hidden = true;
					doneWrap.hidden = false;
					qs('#wpbr-export-done-meta').textContent =
						res.filename + ' (' + res.size_formatted + ') — saved to Backups and ready to download.';
					const dl = qs('#wpbr-export-download-link');
					dl.href = res.download_url;
					qs('#wpbr-export-download-label').textContent = 'Download ' + res.filename + ' (' + res.size_formatted + ')';
					refreshBackupsList();
				}
			} catch (err) {
				progressWrap.hidden = true;
				showToast(err.message || wpbrData.i18n.unexpectedError, 'error', err.code === 'wpbr_job_locked');
			} finally {
				state.busy = false;
				state.exportJobId = null;
				exportBtn.disabled = false;
			}
		});
	}

	/* ======================================================================
	 * CHUNKED UPLOAD HELPER (Used by both Import Tab & Backups Tab)
	 * ====================================================================== */
	async function uploadBackupInChunks(file, storeOnly, onProgress) {
		const lower = file.name.toLowerCase();
		if (!lower.endsWith('.zip') && !lower.endsWith('.wpress')) {
			throw new Error(wpbrData.i18n.invalidFileType);
		}

		const init = await ajaxPost('wpbr_upload_init', {
			filename: file.name,
			total_size: file.size,
			store_only: storeOnly ? '1' : ''
		});

		state.uploadId = init.upload_id;
		let chunkSize = Math.max(64 * 1024, Number(init.chunk_size) || wpbrData.chunkSize || (2 * 1024 * 1024));
		let offset = 0;
		let lastResult = null;

		while (offset < file.size || file.size === 0) {
			if (state.cancelled) {
				await ajaxPost('wpbr_upload_cancel', { upload_id: state.uploadId }, 0).catch(() => {});
				state.uploadId = null;
				return null;
			}

			const end = Math.min(offset + chunkSize, file.size);
			const blob = file.slice(offset, end);

			try {
				lastResult = await ajaxPost(
					'wpbr_upload_chunk',
					{
						upload_id: state.uploadId,
						offset: String(offset),
						chunk: new File([blob], 'chunk.bin', { type: 'application/octet-stream' })
					},
					3
				);
			} catch (err) {
				// Adaptive fallback: if proxy/WAF rejected chunk size, halve chunkSize down to 512 KB and retry!
				if (chunkSize > 512 * 1024 && !state.cancelled && err.code !== 'wpbr_invalid_extension') {
					chunkSize = Math.max(512 * 1024, Math.floor(chunkSize / 2));
					continue;
				}
				await ajaxPost('wpbr_upload_cancel', { upload_id: state.uploadId }, 0).catch(() => {});
				state.uploadId = null;
				throw err;
			}

			offset = end;
			const pct = file.size > 0 ? Math.min(100, Math.round((offset / file.size) * 100)) : 100;
			if (typeof onProgress === 'function') {
				onProgress(pct, offset, file.size);
			}

			if (file.size === 0) break;
		}

		state.uploadId = null;
		return lastResult;
	}

	/* ======================================================================
	 * IMPORT & RESTORE WORKFLOW
	 * ====================================================================== */
	function initImport() {
		const dropzone = qs('#wpbr-dropzone');
		const fileInput = qs('#wpbr-import-file');
		const selectedPill = qs('#wpbr-selected-file');
		const selectedName = qs('#wpbr-selected-name');
		const clearFileBtn = qs('#wpbr-clear-file');
		const uploadBtn = qs('#wpbr-upload-import-btn');
		const serverPathInput = qs('#wpbr-server-path');
		const serverImportBtn = qs('#wpbr-server-import-btn');
		const cancelImportBtn = qs('#wpbr-import-cancel');

		if (!dropzone || !fileInput) return;

		const autoRestoreCb = qs('#wpbr-auto-restore-cb');
		const uploadLabel = qs('#wpbr-upload-import-label');

		if (autoRestoreCb && uploadLabel) {
			autoRestoreCb.addEventListener('change', () => {
				uploadLabel.textContent = autoRestoreCb.checked ? 'Upload & Restore Backup' : 'Upload & Inspect Backup';
			});
		}

		async function startUploadAndImport() {
			if (!state.selectedFile || state.busy) return;

			hideToast();
			state.busy = true;
			state.cancelled = false;
			uploadBtn.disabled = true;
			qs('#wpbr-import-done-wrap').hidden = true;

			const progressWrap = qs('#wpbr-import-progress-wrap');
			progressWrap.hidden = false;
			updateImportProgressUI('upload', 1, sprintf(wpbrData.i18n.uploadingChunk, '0 B', formatBytes(state.selectedFile.size), 0));

			let autoTriggerPreflight = null;

			try {
				const res = await uploadBackupInChunks(state.selectedFile, false, (pct, sent, total) => {
					const msg = pct >= 100
						? wpbrData.i18n.verifyingArchive
						: sprintf(wpbrData.i18n.uploadingChunk, formatBytes(sent), formatBytes(total), pct);
					updateImportProgressUI('upload', pct, msg);
				});

				if (res && res.preflight) {
					refreshBackupsList();
					if (autoRestoreCb && autoRestoreCb.checked && !res.preflight.encrypted) {
						autoTriggerPreflight = res.preflight;
					} else {
						progressWrap.hidden = true;
						openPreflightModal(res.preflight);
					}
				} else {
					progressWrap.hidden = true;
				}
			} catch (err) {
				progressWrap.hidden = true;
				showToast(err.message || wpbrData.i18n.unexpectedError, 'error', err.code === 'wpbr_job_locked');
			} finally {
				state.busy = false;
				uploadBtn.disabled = !state.selectedFile;
			}

			if (autoTriggerPreflight) {
				await runConfirmedRestore(autoTriggerPreflight);
			}
		}

		function setSelectedFile(file, autoStart = false) {
			if (!file) {
				state.selectedFile = null;
				fileInput.value = '';
				selectedPill.hidden = true;
				uploadBtn.disabled = true;
				return;
			}

			const lower = file.name.toLowerCase();
			if (!lower.endsWith('.zip') && !lower.endsWith('.wpress')) {
				showToast(wpbrData.i18n.invalidFileType, 'error');
				return;
			}

			hideToast();
			state.selectedFile = file;
			selectedName.textContent = file.name + ' (' + formatBytes(file.size) + ')';
			selectedPill.hidden = false;
			uploadBtn.disabled = false;

			// Automatically start upload & restore immediately on file selection/drop when auto-restore is checked!
			if (autoStart && autoRestoreCb && autoRestoreCb.checked && !state.busy) {
				startUploadAndImport();
			}
		}

		dropzone.addEventListener('click', (e) => {
			if (e.target.closest('#wpbr-clear-file')) return;
			if (!state.busy) fileInput.click();
		});

		dropzone.addEventListener('keydown', (e) => {
			if ((e.key === 'Enter' || e.key === ' ') && !state.busy) {
				e.preventDefault();
				fileInput.click();
			}
		});

		fileInput.addEventListener('change', () => {
			if (fileInput.files && fileInput.files[0]) {
				setSelectedFile(fileInput.files[0], true);
			}
		});

		clearFileBtn.addEventListener('click', (e) => {
			e.stopPropagation();
			setSelectedFile(null, false);
		});

		['dragenter', 'dragover'].forEach((evt) => {
			dropzone.addEventListener(evt, (e) => {
				e.preventDefault();
				e.stopPropagation();
				if (!state.busy) dropzone.classList.add('is-dragover');
			});
		});

		['dragleave', 'drop'].forEach((evt) => {
			dropzone.addEventListener(evt, (e) => {
				e.preventDefault();
				e.stopPropagation();
				dropzone.classList.remove('is-dragover');
			});
		});

		dropzone.addEventListener('drop', (e) => {
			if (state.busy) return;
			const files = e.dataTransfer && e.dataTransfer.files;
			if (files && files[0]) {
				setSelectedFile(files[0], true);
			}
		});

		// Browser chunked upload button
		uploadBtn.addEventListener('click', startUploadAndImport);

		// Server path inspect -> preflight modal
		if (serverImportBtn && serverPathInput) {
			serverImportBtn.addEventListener('click', async () => {
				const rawPath = serverPathInput.value.trim();
				if (!rawPath) {
					showToast(wpbrData.i18n.emptyServerPath, 'error');
					return;
				}
				if (state.busy) return;

				hideToast();
				state.busy = true;
				serverImportBtn.disabled = true;

				try {
					const res = await ajaxPost('wpbr_import_prepare_server', { server_path: rawPath });
					if (res && res.preflight) {
						openPreflightModal(res.preflight);
					}
				} catch (err) {
					showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
				} finally {
					state.busy = false;
					serverImportBtn.disabled = false;
				}
			});
		}

		// Google Drive public share link -> server-side download and preflight
		const driveImportBtn = qs('#wpbr-google-drive-import-btn');
		const driveUrlInput = qs('#wpbr-google-drive-url');
		if (driveImportBtn && driveUrlInput) {
			driveImportBtn.addEventListener('click', async () => {
				const driveUrl = driveUrlInput.value.trim();
				if (!driveUrl) {
					showToast('Paste a Google Drive share link first.', 'error');
					return;
				}
				if (state.busy) return;
				hideToast();
				state.busy = true;
				driveImportBtn.disabled = true;
				driveImportBtn.textContent = 'Downloading from Google Drive...';
				try {
					const res = await ajaxPost('wpbr_import_prepare_google_drive', { drive_url: driveUrl });
					if (res && res.preflight) openPreflightModal(res.preflight);
				} catch (err) {
					showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
				} finally {
					state.busy = false;
					driveImportBtn.disabled = false;
					driveImportBtn.textContent = 'Download & Inspect';
				}
			});
		}

		// Cancel active upload or restore
		if (cancelImportBtn) {
			cancelImportBtn.addEventListener('click', async () => {
				state.cancelled = true;
				qs('#wpbr-import-phase').textContent = wpbrData.i18n.cancelling;
				if (state.importJobId) {
					await ajaxPost('wpbr_import_cancel', { job_id: state.importJobId }, 0).catch(() => {});
					state.importJobId = null;
				}
				state.busy = false;
				qs('#wpbr-import-progress-wrap').hidden = true;
				showToast(wpbrData.i18n.cancelled);
			});
		}
	}

	/**
	 * Update visual stepper & progress bar on the Import screen.
	 */
	function updateImportProgressUI(stepKey, pct, message, detail = '') {
		const clamped = Math.min(100, Math.max(0, Math.round(pct)));
		qs('#wpbr-import-phase').textContent = message;
		qs('#wpbr-import-pct').textContent = clamped + '%';
		qs('#wpbr-import-bar').style.width = clamped + '%';
		qs('#wpbr-import-bar-wrap').setAttribute('aria-valuenow', String(clamped));
		qs('#wpbr-import-detail').textContent = detail;

		const order = ['upload', 'files', 'db', 'finalize'];
		const currIdx = order.indexOf(stepKey);
		qsa('#wpbr-import-stepper .wpbr-step-chip').forEach((chip) => {
			const idx = order.indexOf(chip.dataset.step);
			chip.classList.toggle('is-done', idx < currIdx);
			chip.classList.toggle('is-active', idx === currIdx);
		});
	}

	/**
	 * Map server import phase to UI stepper stage.
	 */
	function mapPhaseToStep(phase) {
		if (phase === 'extract_sql' || phase === 'extract_files') return 'files';
		if (phase === 'import_db' || phase === 'search_replace') return 'db';
		return 'finalize';
	}

	/**
	 * Open Preflight Restore Confirmation Modal.
	 */
	function openPreflightModal(preflight) {
		state.pendingPreflight = preflight;
		const modal = qs('#wpbr-preflight-modal');
		if (!modal) return;

		qs('#wpbr-pf-filename').textContent = preflight.filename;
		qs('#wpbr-pf-size').textContent =
			'.' + preflight.format + ' — ' + preflight.archive_size_human +
			(preflight.uncompressed_human ? ' (' + preflight.uncompressed_human + ' unpacked)' : '');
		qs('#wpbr-pf-source').textContent = preflight.source_url;
		qs('#wpbr-pf-dest').textContent = preflight.destination_url;
		qs('#wpbr-pf-contents').textContent =
			(preflight.has_database ? 'Database + ' : 'Files only: ') +
			Number(preflight.files_count || 0).toLocaleString() + ' files';
		qs('#wpbr-pf-env').textContent = 'WP ' + preflight.wp_version + ' / PHP ' + preflight.php_version;
		qs('#wpbr-multisite-warn').hidden = !preflight.multisite_warning;

		const pwdWrap = qs('#wpbr-password-wrap');
		const pwdInput = qs('#wpbr-archive-password');
		if (pwdWrap && pwdInput) {
			pwdInput.value = '';
			pwdWrap.hidden = !preflight.encrypted;
		}

		modal.hidden = false;
		if (preflight.encrypted && pwdInput) {
			pwdInput.focus();
		} else {
			qs('#wpbr-modal-confirm').focus();
		}
	}

	function closePreflightModal(cancelServerJob = true) {
		const modal = qs('#wpbr-preflight-modal');
		if (modal) modal.hidden = true;

		if (cancelServerJob && state.pendingPreflight && state.pendingPreflight.job_id) {
			ajaxPost('wpbr_import_cancel', { job_id: state.pendingPreflight.job_id }, 0).catch(() => {});
		}
		state.pendingPreflight = null;
	}

	/**
	 * Execute confirmed restore job in chunked AJAX steps.
	 */
	async function runConfirmedRestore(preflight) {
		switchTab('import');
		hideToast();

		state.busy = true;
		state.cancelled = false;
		state.importJobId = preflight.job_id;

		const progressWrap = qs('#wpbr-import-progress-wrap');
		const doneWrap = qs('#wpbr-import-done-wrap');
		doneWrap.hidden = true;
		progressWrap.hidden = false;

		const keepAdminCb = qs('#wpbr-keep-admin-cb');
		const keepAdmin = keepAdminCb ? (keepAdminCb.checked ? '1' : '0') : '1';
		const archivePassword = preflight.archivePassword || '';
		let firstStep = true;

		updateImportProgressUI('files', 4, wpbrData.i18n.startingRestore);

		try {
			let res = { done: false };
			while (!res.done && !state.cancelled) {
				const stepPayload = { job_id: state.importJobId };
				if (firstStep) {
					stepPayload.keep_admin_user = keepAdmin;
					if (archivePassword !== '') {
						stepPayload.archive_password = archivePassword;
					}
					firstStep = false;
				}

				res = await ajaxPost(
					'wpbr_import_step',
					stepPayload,
					3,
					(attempt, max) => {
						qs('#wpbr-import-detail').textContent = sprintf(wpbrData.i18n.networkRetry, attempt, max);
					}
				);

				updateImportProgressUI(mapPhaseToStep(res.phase), res.progress, res.message);
			}

			if (!state.cancelled && res.done) {
				if (res.new_nonce) {
					wpbrData.nonce = res.new_nonce;
				}
				progressWrap.hidden = true;
				doneWrap.hidden = false;
				qs('#wpbr-import-done-meta').textContent = res.message;
				if (res.home_url) qs('#wpbr-visit-site-btn').href = res.home_url;
				if (res.permalinks_url) qs('#wpbr-permalinks-btn').href = res.permalinks_url;
			}
		} catch (err) {
			progressWrap.hidden = true;
			showToast(err.message || wpbrData.i18n.unexpectedError, 'error', err.code === 'wpbr_job_locked');
		} finally {
			state.busy = false;
			state.importJobId = null;
		}
	}

	function initModal() {
		const modal = qs('#wpbr-preflight-modal');
		if (!modal) return;

		qs('#wpbr-modal-close').addEventListener('click', () => closePreflightModal(true));
		qs('#wpbr-modal-cancel').addEventListener('click', () => closePreflightModal(true));

		modal.addEventListener('click', (e) => {
			if (e.target === modal) closePreflightModal(true);
		});

		document.addEventListener('keydown', (e) => {
			if (e.key === 'Escape' && !modal.hidden) {
				closePreflightModal(true);
			}
		});

		qs('#wpbr-modal-confirm').addEventListener('click', () => {
			const pf = state.pendingPreflight;
			if (!pf) return;
			if (pf.encrypted) {
				const pwdInput = qs('#wpbr-archive-password');
				const pwdVal = pwdInput ? pwdInput.value : '';
				if (!pwdVal) {
					showToast('Please enter the .wpress backup password to continue.', 'error');
					if (pwdInput) pwdInput.focus();
					return;
				}
				pf.archivePassword = pwdVal;
			}
			closePreflightModal(false);
			runConfirmedRestore(pf);
		});
	}

	/* ======================================================================
	 * BACKUPS MANAGER TAB
	 * ====================================================================== */
	async function refreshBackupsList() {
		try {
			const data = await ajaxPost('wpbr_backups_list', {}, 1);
			renderBackupsTable(data.backups || [], data.summary || null);
		} catch (_) {
			// Ignore silent background refresh errors
		}
	}

	function renderBackupsTable(backups, summary) {
		if (summary) {
			const statCount = qs('#wpbr-stat-count');
			const tabCount = qs('#wpbr-tab-count');
			const statSize = qs('#wpbr-stat-size');
			const statFree = qs('#wpbr-stat-free');

			if (statCount) statCount.textContent = Number(summary.count || 0).toLocaleString();
			if (tabCount) tabCount.textContent = Number(summary.count || 0).toLocaleString();
			if (statSize) statSize.textContent = summary.total_formatted + ' total on server';
			if (statFree && summary.free_formatted) statFree.textContent = summary.free_formatted;
		}

		const table = qs('#wpbr-backups-table');
		const tbody = qs('#wpbr-backups-tbody');
		const empty = qs('#wpbr-backups-empty');
		if (!table || !tbody || !empty) return;

		if (!backups.length) {
			tbody.innerHTML = '';
			table.hidden = true;
			empty.hidden = false;
			return;
		}

		empty.hidden = true;
		table.hidden = false;

		tbody.innerHTML = backups
			.map((b) => {
				const tagClass = b.format === 'WPRESS' ? 'wpbr-format-tag wpbr-tag-purple' : 'wpbr-format-tag';
				return (
					'<tr data-filename="' + escHtml(b.filename.toLowerCase()) + '">' +
					'<td class="wpbr-cell-name"><strong>' + escHtml(b.filename) + '</strong></td>' +
					'<td><span class="' + tagClass + '">.' + escHtml(b.format) + '</span></td>' +
					'<td><span>' + escHtml(b.date_formatted) + '</span><small class="wpbr-block-muted">' + escHtml(b.age_human) + '</small></td>' +
					'<td><strong>' + escHtml(b.size_formatted) + '</strong></td>' +
					'<td class="wpbr-col-actions"><div class="wpbr-row-actions">' +
					'<a href="' + escHtml(b.download_url) + '" class="button button-small">Download</a>' +
					'<button type="button" class="button button-small button-primary wpbr-restore-row-btn" data-filename="' + escHtml(b.filename) + '">Restore</button>' +
					'<button type="button" class="button button-small wpbr-btn-danger-outline wpbr-delete-row-btn" data-filename="' + escHtml(b.filename) + '">Delete</button>' +
					'</div></td></tr>'
				);
			})
			.join('');

		applyBackupSearchFilter();
	}

	function applyBackupSearchFilter() {
		const searchInput = qs('#wpbr-backup-search');
		const tbody = qs('#wpbr-backups-tbody');
		if (!searchInput || !tbody) return;
		const term = searchInput.value.trim().toLowerCase();
		qsa('tr', tbody).forEach((tr) => {
			const name = tr.dataset.filename || '';
			tr.hidden = term !== '' && !name.includes(term);
		});
	}

	function initBackupsManager() {
		const tbody = qs('#wpbr-backups-tbody');
		const searchInput = qs('#wpbr-backup-search');
		const uploadBtn = qs('#wpbr-backups-upload-btn');
		const uploadInput = qs('#wpbr-backups-upload-input');
		const uploadBox = qs('#wpbr-backups-upload-progress');

		if (searchInput) {
			searchInput.addEventListener('input', applyBackupSearchFilter);
		}

		// Row Restore & Delete actions
		if (tbody) {
			tbody.addEventListener('click', async (e) => {
				const restoreBtn = e.target.closest('.wpbr-restore-row-btn');
				if (restoreBtn) {
					if (state.busy) return;
					const filename = restoreBtn.dataset.filename;
					restoreBtn.disabled = true;
					hideToast();
					try {
						const res = await ajaxPost('wpbr_import_prepare_backup', { filename });
						if (res && res.preflight) {
							openPreflightModal(res.preflight);
						}
					} catch (err) {
						showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
					} finally {
						restoreBtn.disabled = false;
					}
					return;
				}

				const deleteBtn = e.target.closest('.wpbr-delete-row-btn');
				if (deleteBtn) {
					if (state.busy) return;
					const filename = deleteBtn.dataset.filename;
					if (!window.confirm(sprintf(wpbrData.i18n.confirmDelete, filename))) {
						return;
					}
					deleteBtn.disabled = true;
					try {
						const res = await ajaxPost('wpbr_backups_delete', { filename });
						renderBackupsTable(res.backups || [], res.summary || null);
					} catch (err) {
						deleteBtn.disabled = false;
						showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
					}
				}
			});
		}

		// Chunked Upload directly to Backups tab
		const uploadDoneBanner = qs('#wpbr-backups-upload-done');
		const uploadDoneText = qs('#wpbr-backups-upload-done-text');
		const restoreUploadedBtn = qs('#wpbr-backups-restore-uploaded-btn');

		if (restoreUploadedBtn) {
			restoreUploadedBtn.addEventListener('click', async () => {
				const filename = restoreUploadedBtn.dataset.filename;
				if (!filename || state.busy) return;
				restoreUploadedBtn.disabled = true;
				hideToast();
				try {
					const res = await ajaxPost('wpbr_import_prepare_backup', { filename });
					if (uploadDoneBanner) uploadDoneBanner.hidden = true;
					if (res && res.preflight) {
						openPreflightModal(res.preflight);
					}
				} catch (err) {
					showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
				} finally {
					restoreUploadedBtn.disabled = false;
				}
			});
		}

		if (uploadBtn && uploadInput && uploadBox) {
			uploadBtn.addEventListener('click', () => {
				if (!state.busy) uploadInput.click();
			});

			uploadInput.addEventListener('change', async () => {
				const file = uploadInput.files && uploadInput.files[0];
				uploadInput.value = '';
				if (!file || state.busy) return;

				hideToast();
				if (uploadDoneBanner) uploadDoneBanner.hidden = true;
				state.busy = true;
				state.cancelled = false;
				uploadBtn.disabled = true;
				uploadBox.hidden = false;

				const labelEl = qs('#wpbr-backups-upload-label');
				const pctEl = qs('#wpbr-backups-upload-pct');
				const barEl = qs('#wpbr-backups-upload-bar');

				try {
					const upRes = await uploadBackupInChunks(file, true, (pct, sent, total) => {
						labelEl.textContent = sprintf(wpbrData.i18n.uploadingChunk, formatBytes(sent), formatBytes(total), pct);
						pctEl.textContent = pct + '%';
						barEl.style.width = pct + '%';
					});
					uploadBox.hidden = true;
					await refreshBackupsList();
					const savedFilename = (upRes && upRes.backup && upRes.backup.filename) ? upRes.backup.filename : file.name;
					if (uploadDoneBanner && uploadDoneText && restoreUploadedBtn) {
						uploadDoneText.textContent = wpbrData.i18n.uploadComplete + ' (' + savedFilename + ')';
						restoreUploadedBtn.dataset.filename = savedFilename;
						uploadDoneBanner.hidden = false;
					} else {
						showToast(wpbrData.i18n.uploadComplete + ' (' + savedFilename + ')', 'success');
					}
				} catch (err) {
					uploadBox.hidden = true;
					showToast(err.message || wpbrData.i18n.unexpectedError, 'error');
				} finally {
					state.busy = false;
					uploadBtn.disabled = false;
				}
			});
		}
	}

	/* ======================================================================
	 * BOOTSTRAP
	 * ====================================================================== */
	document.addEventListener('DOMContentLoaded', () => {
		initNavigation();
		initExport();
		initImport();
		initModal();
		initBackupsManager();
	});
})();
