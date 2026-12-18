/**
 * Darkaa QR Tickets Check-In - Admin Scripts
 * Interactivity, live caption preview, diagnostics copy, and scoped Bugsink capture.
 */

document.addEventListener('DOMContentLoaded', function() {
	// Password visibility toggle
	var passwordToggles = document.querySelectorAll('.wpqrt-password-toggle');
	passwordToggles.forEach(function(btn) {
		btn.addEventListener('click', function(e) {
			e.preventDefault();
			var targetId = btn.getAttribute('data-toggle');
			if (!targetId) {
				return;
			}

			var input = document.getElementById(targetId);
			if (input) {
				if (input.type === 'password') {
					input.type = 'text';
					// Eye Slash Icon
					btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 0 0 1.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0 1 12 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 0 1-4.293 5.774M6.228 6.228 3 3m3.228 3.228 3.65 3.65m7.815 7.815 3.158 3.158m-3.158-3.158-3.075-3.075m0 0a3 3 0 1 1-4.243-4.243M9 10.5a3 3 0 0 0 3 3" /></svg>';
				} else {
					input.type = 'password';
					// Eye Icon
					btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>';
				}
			}
		});
	});

	// Dim form settings cards gently when ticketing is turned off (inputs remain submittable).
	var enabledToggle = document.getElementById('wpqrt-enabled-toggle');
	var dimTargets = document.querySelectorAll('.wpqrt-dim-when-disabled');
	function refreshEnabledState() {
		if (!enabledToggle) {
			return;
		}
		var isOff = !enabledToggle.checked;
		dimTargets.forEach(function(el) {
			el.classList.toggle('wpqrt-settings-dimmed', isOff);
		});
	}
	if (enabledToggle) {
		enabledToggle.addEventListener('change', refreshEnabledState);
		refreshEnabledState();
	}

	// Title format tag picker & live ticket caption preview
	var titleFormatInput = document.getElementById('wpqrt-title-format');
	var titlePreview = document.getElementById('wpqrt-title-preview-text');

	function sampleValueForField(fieldName) {
		var values = (window.wpqrtFormFields && window.wpqrtFormFields.values) || {};
		if (Object.prototype.hasOwnProperty.call(values, fieldName) && Array.isArray(values[fieldName]) && values[fieldName].length > 0) {
			return values[fieldName][0];
		}
		var lower = fieldName.toLowerCase();
		if (lower.indexOf('email') !== -1 || lower.indexOf('mail') !== -1 || lower.indexOf('correo') !== -1) {
			return 'alex@example.com';
		}
		if (lower.indexOf('first') !== -1 || lower.indexOf('prénom') !== -1 || lower.indexOf('prenom') !== -1) {
			return 'Alex';
		}
		if (lower.indexOf('last') !== -1 || lower.indexOf('nom') !== -1) {
			return 'Martin';
		}
		if (lower.indexOf('name') !== -1) {
			return 'Alex Martin';
		}
		if (lower.indexOf('phone') !== -1 || lower.indexOf('tel') !== -1) {
			return '+1 555-0100';
		}
		return 'Sample ' + fieldName;
	}

	function refreshTitlePreview() {
		if (!titleFormatInput || !titlePreview) {
			return;
		}
		var raw = titleFormatInput.value || '';
		var knownNames = (window.wpqrtFormFields && window.wpqrtFormFields.names) || [];
		var rendered = raw.replace(/\{([^}]+)\}/g, function(match, name) {
			if (knownNames.indexOf(name) !== -1) {
				return sampleValueForField(name);
			}
			return match;
		});
		titlePreview.textContent = rendered.trim() || '-';
	}

	if (titleFormatInput) {
		titleFormatInput.addEventListener('input', refreshTitlePreview);
		refreshTitlePreview();
	}

	document.querySelectorAll('.wpqrt-insert-tag').forEach(function(btn) {
		btn.addEventListener('click', function(e) {
			e.preventDefault();
			if (!titleFormatInput) {
				return;
			}
			var tag = btn.getAttribute('data-tag') || '';
			var start = titleFormatInput.selectionStart || 0;
			var end = titleFormatInput.selectionEnd || 0;
			var before = titleFormatInput.value.substring(0, start);
			var after = titleFormatInput.value.substring(end);
			titleFormatInput.value = before + tag + after;
			var cursor = start + tag.length;
			titleFormatInput.setSelectionRange(cursor, cursor);
			titleFormatInput.focus();
			refreshTitlePreview();
		});
	});

	// Ticket condition: suggest the known values of the chosen field and keep
	// the value input disabled until a field is chosen.
	var conditionField = document.getElementById('wpqrt-create-when-field');
	var conditionValue = document.getElementById('wpqrt-create-when-value');
	var conditionList = document.getElementById('wpqrt-create-when-values');
	function refreshConditionValues() {
		if (!conditionField || !conditionValue || !conditionList) {
			return;
		}
		var values = (window.wpqrtFormFields && window.wpqrtFormFields.values) || {};
		var selected = Object.prototype.hasOwnProperty.call(values, conditionField.value) ? values[conditionField.value] : [];
		conditionValue.disabled = conditionField.value === '';
		conditionList.innerHTML = '';
		selected.forEach(function(value) {
			var option = document.createElement('option');
			option.value = value;
			conditionList.appendChild(option);
		});
	}
	if (conditionField) {
		conditionField.addEventListener('change', refreshConditionValues);
		refreshConditionValues();
	}

	// Copy support diagnostics button (safe against rapid double-clicks)
	document.querySelectorAll('.wpqrt-copy-diagnostics').forEach(function(btn) {
		var resetTimer = null;
		btn.addEventListener('click', function(e) {
			e.preventDefault();
			var targetId = btn.getAttribute('data-target');
			var textarea = targetId ? document.getElementById(targetId) : null;
			if (!textarea) {
				return;
			}
			if (!btn.getAttribute('data-original-label')) {
				btn.setAttribute('data-original-label', btn.textContent);
			}
			var originalLabel = btn.getAttribute('data-original-label');
			var copiedLabel = btn.getAttribute('data-copied-label') || 'Copied!';
			function showCopied() {
				btn.textContent = copiedLabel;
				if (resetTimer) {
					clearTimeout(resetTimer);
				}
				resetTimer = setTimeout(function() {
					btn.textContent = originalLabel;
					resetTimer = null;
				}, 2000);
			}
			function fallbackCopy() {
				textarea.select();
				try {
					if (document.execCommand('copy')) {
						showCopied();
					}
				} catch (err) { /* ignore */ }
			}
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(textarea.value).then(showCopied).catch(fallbackCopy);
			} else {
				fallbackCopy();
			}
		});
	});

	// Confirm destructive/reset actions
	document.querySelectorAll('[data-wpqrt-confirm]').forEach(function(el) {
		el.addEventListener('click', function(e) {
			var promptText = el.getAttribute('data-wpqrt-confirm');
			if (promptText && !window.confirm(promptText)) {
				e.preventDefault();
			}
		});
	});
});

/**
 * Minimal Bugsink error capture (no dependencies).
 *
 * Sends ONLY errors originating from this plugin's own admin scripts to our
 * self-hosted Bugsink using the Sentry envelope protocol. No user data is sent.
 */
(function() {
	var config = window.wpqrtErrorTracking || {};
	if (!config.dsn) {
		return;
	}

	var dsnParts = /^https?:\/\/([^@]+)@([^/]+)\/(\d+)\/?$/.exec(config.dsn);
	if (!dsnParts) {
		return;
	}
	var envelopeUrl =
		'https://' + dsnParts[2] + '/api/' + dsnParts[3] +
		'/envelope/?sentry_key=' + dsnParts[1] + '&sentry_version=7';

	var sent = 0;
	var MAX_EVENTS_PER_PAGE = 5;
	var pluginMarker = config.pluginUrl || 'darkaa-qr-tickets-check-in';
	if (!config.pluginUrl && document.currentScript && document.currentScript.src) {
		var idx = document.currentScript.src.indexOf('/assets/');
		if (idx !== -1) {
			pluginMarker = document.currentScript.src.substring(0, idx + 1);
		}
	}

	function isFromOurPlugin(file, stack) {
		if (file && String(file).indexOf(pluginMarker) !== -1) {
			return true;
		}
		if (stack && String(stack).indexOf(pluginMarker) !== -1) {
			return true;
		}
		return false;
	}

	function shouldIgnore(message, file, stack) {
		message = (message === undefined || message === null) ? '' : String(message);
		if (message === '' || message === 'Script error.') {
			return true;
		}
		if (!isFromOurPlugin(file, stack)) {
			return true;
		}
		if (
			message.indexOf('Load failed') !== -1 ||
			message.indexOf('Failed to fetch') !== -1 ||
			message.indexOf('ResizeObserver') !== -1 ||
			message.indexOf('NetworkError') !== -1
		) {
			return true;
		}
		if (file && (file.indexOf('chrome-extension://') === 0 || file.indexOf('file://') === 0)) {
			return true;
		}
		return false;
	}

	function parseStack(stack) {
		if (!stack) {
			return undefined;
		}
		var frames = [];
		var lines = String(stack).split('\n');
		for (var i = 0; i < lines.length; i++) {
			var match = /at .*\(?((?:https?|blob):[^)\s]+)(?::(\d+))?(?::(\d+))?\)?/.exec(lines[i]);
			if (match) {
				frames.push({
					filename: match[1],
					lineno: match[2] ? parseInt(match[2], 10) : undefined,
					colno: match[3] ? parseInt(match[3], 10) : undefined,
					in_app: match[1].indexOf(pluginMarker) !== -1
				});
			}
		}
		frames.reverse();
		return frames.length ? { frames: frames } : undefined;
	}

	function capture(message, stack, file, kind) {
		if (sent >= MAX_EVENTS_PER_PAGE || shouldIgnore(message, file, stack)) {
			return;
		}
		sent++;

		var eventId = '';
		for (var i = 0; i < 32; i++) {
			eventId += '0123456789abcdef'[Math.floor(Math.random() * 16)];
		}

		var payload = {
			event_id: eventId,
			timestamp: Date.now() / 1000,
			platform: 'javascript',
			environment: config.environment || 'production',
			release: config.release,
			tags: { app: 'ct-wp-event-tickets', kind: kind, wpqrt_origin: 'plugin' },
			request: { url: document.location.href },
			exception: {
				values: [{
					type: 'Error',
					value: String(message).substring(0, 1000),
					stacktrace: parseStack(stack)
				}]
			}
		};

		var envelope =
			JSON.stringify({ event_id: eventId, sent_at: new Date().toISOString() }) + '\n' +
			JSON.stringify({ type: 'event' }) + '\n' +
			JSON.stringify(payload);

		try {
			if (typeof fetch !== 'function') {
				return;
			}
			fetch(envelopeUrl, {
				method: 'POST',
				body: envelope,
				keepalive: true,
				headers: { 'Content-Type': 'application/x-sentry-envelope' }
			}).catch(function() { /* reporting must never feed back into our own handlers */ });
		} catch (e) { /* reporting must never break admin pages */ }
	}

	window.addEventListener('error', function(event) {
		var errorMessage = (event.error && event.error.message) || undefined;
		var stack = event.error && event.error.stack;
		if (shouldIgnore(errorMessage || event.message, event.filename, stack)) {
			return;
		}
		capture(
			errorMessage || event.message,
			stack,
			event.filename,
			'window-error'
		);
	});

	window.addEventListener('unhandledrejection', function(event) {
		var reason = event.reason;
		var message = reason && typeof reason === 'object' ? reason.message : reason;
		var stack = reason && typeof reason === 'object' ? reason.stack : undefined;
		if (!message && reason && typeof reason === 'object' && !Object.keys(reason).length) {
			return;
		}
		capture(message || 'Unhandled promise rejection', stack, undefined, 'unhandled-rejection');
	});
})();
