/**
 * 2.20 (CK-MCP-ORIGIN, Beacon D-20261214-08): the "via agent" badge of a message written (or last edited) through an
 * agent. The message JSON carries `origin` (a slug such as `mcp`) and `editedOrigin`; the label comes from the dock
 * config (`originLabels`, the host's map, in the reader's locale) or `chat.origin.agent`. Rendered with textContent
 * only, with screen-reader text, so every reader — the author included — knows a person did not type it.
 */
import { h } from './dom';
import { t } from './format';

/** The slug rule of the server (ChatMessageOrigin::PATTERN). */
const ORIGIN = /^[a-z][a-z0-9_-]{0,31}$/;

/**
 * The origin to show for a message: its own, else the one of its latest edit; null when a person wrote it (or the
 * value is not a slug, e.g. an older server).
 *
 * @param message The message payload (`origin`, `editedOrigin`).
 * @returns The origin slug, or null.
 */
export function messageOrigin(message: { origin?: unknown; editedOrigin?: unknown }): string | null {
  for (const value of [message.origin, message.editedOrigin]) {
    if (typeof value === 'string' && ORIGIN.test(value)) {
      return value;
    }
  }
  return null;
}

/**
 * The badge element: the visible label (hidden from screen readers) and a full sentence for them.
 *
 * @param origin The origin slug (messageOrigin()).
 * @param i18n The dock strings (`origin.agent`, `origin.sr`).
 * @param labels The host's labels by origin (`originLabels`).
 * @returns The badge.
 */
export function originBadge(origin: string, i18n: Record<string, string>, labels: Record<string, string> | undefined): HTMLElement {
  const mapped = labels !== undefined && Object.prototype.hasOwnProperty.call(labels, origin) ? labels[origin] : undefined;
  const label = typeof mapped === 'string' && mapped.trim() !== '' ? mapped : t(i18n, 'origin.agent');
  return h(
    'span',
    { class: 'nowo-chat-origin-badge', 'data-origin': origin, 'data-part': 'origin' },
    h('span', { 'aria-hidden': 'true', text: label }),
    h('span', { class: 'nowo-chat-sr-only', text: t(i18n, 'origin.sr', { label }) }),
  );
}
