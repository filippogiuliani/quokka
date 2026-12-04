// Quokka: one color per mailbox, in the order of Settings → Accounts (the column, the "arrived in" chip of the list):
// told apart by lightness too, not only by hue
import { AccountUserStore } from 'Stores/User/Account';

export const BOX_COLORS = ['#1d4ed8', '#7c3aed', '#0f766e', '#c2410c', '#be185d', '#4d7c0f', '#0369a1', '#a16207', '#6b7280'];

/** {name, color} of one of the person's mailboxes (by address), or null */
export const boxLook = email => {
	const list = AccountUserStore(), i = list.findIndex(a => a.email.toLowerCase() === String(email).toLowerCase());
	return 0 > i ? null : { name: list[i].label() || list[i].email, color: BOX_COLORS[i % BOX_COLORS.length] };
};
