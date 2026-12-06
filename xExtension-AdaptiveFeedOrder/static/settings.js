'use strict';

if (location.hash === '#adaptive-keywords') {
	const rules = document.getElementById('adaptive-keywords');
	if (rules?.dataset.ruleLine) {
		const lines = rules.value.split('\n');
		const selected = Number(rules.dataset.ruleLine);
		const start = lines.slice(0, selected).reduce((offset, line) => offset + line.length + 1, 0);
		if (lines[selected] !== undefined) {
			rules.focus();
			rules.setSelectionRange(start, start + lines[selected].length);
		}
	}
}
