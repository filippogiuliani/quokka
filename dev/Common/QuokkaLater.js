/** Quokka: a short line at the bottom for a few seconds (no popup to close) */
export const notice = text => {
	const el = document.createElement('div');
	el.className = 'quokka-notice';
	el.setAttribute('role', 'status');
	el.textContent = text;
	document.body.append(el);
	setTimeout(() => el.classList.add('out'), 3500);
	setTimeout(() => el.remove(), 4200);
};
