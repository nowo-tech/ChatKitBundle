/**
 * 2.12 (spec 008): link cards (Open Graph) of external links, fetched by the host and cached per message.
 *
 * Everything is text (`textContent`), the link is only followed when it is `http:` / `https:` (new tab,
 * `noopener noreferrer nofollow`), and the image is only shown from a root-relative host URL (its proxy), lazily and
 * without a referrer. The message's author gets *Remove preview*.
 */
import { h } from './dom';
import { t } from './format';
import { isLocalUrl } from './previews';
import type { LinkUnfurl } from './types';

/** The calls the cards need (ChatApi). */
export interface UnfurlApi {
  unfurls(uuid: string, messageUuids: string[]): Promise<Record<string, LinkUnfurl[]>>;
  removeUnfurls(uuid: string, messageUuid: string): Promise<void>;
}

/**
 * Whether a card's link may be followed.
 *
 * @param url The card's URL.
 * @returns True for http(s).
 */
export function isWebUrl(url: string): boolean {
  try {
    const parsed = new URL(url);
    return parsed.protocol === 'https:' || parsed.protocol === 'http:';
  } catch {
    return false;
  }
}

/** Collects the messages drawn in one task and asks for their cards in one call per conversation. */
export class UnfurlBatcher {
  private pending = new Map<string, Map<string, ((cards: LinkUnfurl[]) => void)[]>>();
  private scheduled = false;

  /**
   * @param api The calls.
   * @param schedule Runs the flush later (tests pass a synchronous one).
   */
  constructor(
    private readonly api: UnfurlApi,
    private readonly schedule: (flush: () => void) => void = (flush) => queueMicrotask(flush),
  ) {}

  /**
   * The cards of one message ([] for none).
   *
   * @param conversationUuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The cards.
   */
  cards(conversationUuid: string, messageUuid: string): Promise<LinkUnfurl[]> {
    return new Promise((resolve) => {
      const messages = this.pending.get(conversationUuid) ?? new Map<string, ((cards: LinkUnfurl[]) => void)[]>();
      messages.set(messageUuid, [...(messages.get(messageUuid) ?? []), resolve]);
      this.pending.set(conversationUuid, messages);
      if (!this.scheduled) {
        this.scheduled = true;
        this.schedule(() => void this.flush());
      }
    });
  }

  /** Asks for every pending message (50 per call). */
  async flush(): Promise<void> {
    this.scheduled = false;
    const batch = this.pending;
    this.pending = new Map();
    for (const [conversationUuid, messages] of batch) {
      const uuids = [...messages.keys()];
      for (let start = 0; start < uuids.length; start += 50) {
        const chunk = uuids.slice(start, start + 50);
        const cards: Record<string, LinkUnfurl[]> = await this.api.unfurls(conversationUuid, chunk).catch(() => ({}));
        for (const uuid of chunk) {
          for (const resolve of messages.get(uuid) ?? []) {
            resolve(cards[uuid] ?? []);
          }
        }
      }
    }
  }
}

/**
 * The cards of one message.
 *
 * @param cards The cards.
 * @param i18n Strings.
 * @param remove Removes the message's cards (the author only; null for other readers).
 * @returns The holder, or null when no card can be shown.
 */
export function renderUnfurls(cards: LinkUnfurl[], i18n: Record<string, string>, remove: (() => Promise<void>) | null): HTMLElement | null {
  const shown = cards.filter((card) => card.title !== '' && isWebUrl(card.url));
  if (shown.length === 0) {
    return null;
  }
  const holder = h('div', { class: 'nowo-chat-unfurls', 'data-part': 'unfurls', 'data-testid': 'nowo-chat-unfurls' });
  for (const card of shown) {
    const image = card.image !== null && isLocalUrl(card.image.url) ? h('img', { class: 'nowo-chat-unfurl__image', src: card.image.url, alt: '', loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer', width: card.image.width, height: card.image.height }) : null;
    holder.append(
      h(
        'a',
        { class: 'nowo-chat-unfurl', href: card.url, target: '_blank', rel: 'noopener noreferrer nofollow', referrerpolicy: 'no-referrer' },
        image,
        h(
          'span',
          { class: 'nowo-chat-unfurl__text' },
          card.siteName !== null && card.siteName !== '' ? h('span', { class: 'nowo-chat-unfurl__site', text: card.siteName }) : null,
          h('span', { class: 'nowo-chat-unfurl__title', text: card.title }),
          card.description !== null && card.description !== '' ? h('span', { class: 'nowo-chat-unfurl__description', text: card.description }) : null,
        ),
      ),
    );
  }
  if (remove !== null) {
    const button = h('button', { type: 'button', class: 'nowo-chat-unfurls__remove', 'data-part': 'unfurls-remove', text: t(i18n, 'unfurl.remove') });
    button.addEventListener('click', () => {
      button.disabled = true;
      remove().then(
        () => holder.remove(),
        () => {
          button.disabled = false;
        },
      );
    });
    holder.append(button);
  }
  return holder;
}
