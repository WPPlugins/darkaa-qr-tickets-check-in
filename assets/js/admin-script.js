/**
 * Trak Event Tickets for CF7 - Admin Scripts
 * Interactivity and enhanced UX for administrative screens.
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

	// Title format tag picker: insert tags at cursor position
	var titleFormatInput = document.getElementById('wpqrt-title-format');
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
		});
	});
});
