/**
 * 2.12 (spec 008): previews of a message's files and the image lightbox.
 *
 * - The previews of every message drawn in one task are asked for in one call (`GET attachments/previews`); the server
 *   answers only for clean files the reader may see, with URLs signed for this reader (short-lived).
 * - `frame`: the host's preview page in an `<iframe sandbox="">` (no script, no same-origin access, no navigation, no
 *   forms) with `referrerpolicy="no-referrer"` and `loading="lazy"`; the server also frames it with a sandbox CSP.
 * - `image`: a lazy `<img>` (its width and height reserve the space) that opens a lightbox: a modal `<dialog>` with
 *   `closedby="any"` (and a click-outside fallback), a visible Close button and the file name as its label.
 * - Only root-relative URLs (`/…`, never `//…`) are used; anything else is ignored. File names are always text.
 */
import { h } from './dom';
import { t } from './format';
import type { AttachmentPreview, AttachmentStub } from './types';

/** The call the batcher needs (ChatApi). */
export interface PreviewApi {
  attachmentPreviews(uuids: string[]): Promise<Record<string, AttachmentPreview>>;
}

/**
 * Whether a URL is a same-origin, root-relative path.
 *
 * @param url Candidate URL.
 * @returns True for `/…` (not `//…`, no backslash).
 */
export function isLocalUrl(url: string): boolean {
  return url.startsWith('/') && !url.startsWith('//') && !url.includes('\\');
}

/** Collects the files of the messages drawn in one task and asks for their previews in one call. */
export class PreviewBatcher {
  private pending = new Map<string, ((preview: AttachmentPreview | null) => void)[]>();
  private scheduled = false;

  /**
   * @param api The call.
   * @param schedule Runs the flush later (tests pass a synchronous one).
   */
  constructor(
    private readonly api: PreviewApi,
    private readonly schedule: (flush: () => void) => void = (flush) => queueMicrotask(flush),
  ) {}

  /**
   * The preview of one file (null for none).
   *
   * @param uuid Attachment uuid.
   * @returns The preview.
   */
  preview(uuid: string): Promise<AttachmentPreview | null> {
    return new Promise((resolve) => {
      this.pending.set(uuid, [...(this.pending.get(uuid) ?? []), resolve]);
      if (!this.scheduled) {
        this.scheduled = true;
        this.schedule(() => void this.flush());
      }
    });
  }

  /** Asks for every pending file (50 per call). */
  async flush(): Promise<void> {
    this.scheduled = false;
    const batch = this.pending;
    this.pending = new Map();
    const uuids = [...batch.keys()];
    for (let start = 0; start < uuids.length; start += 50) {
      const chunk = uuids.slice(start, start + 50);
      const previews: Record<string, AttachmentPreview> = await this.api.attachmentPreviews(chunk).catch(() => ({}));
      for (const uuid of chunk) {
        const preview = previews[uuid] ?? null;
        for (const resolve of batch.get(uuid) ?? []) {
          resolve(preview !== null && isLocalUrl(preview.url) ? preview : null);
        }
      }
    }
  }
}

/**
 * The preview of one file in a message.
 *
 * @param file The file.
 * @param preview Its preview.
 * @param i18n Strings.
 * @param open Opens the lightbox of an image.
 * @returns The preview element.
 */
export function renderPreview(file: AttachmentStub, preview: AttachmentPreview, i18n: Record<string, string>, open: (url: string, name: string) => void = openLightbox(i18n)): HTMLElement {
  const size = { width: preview.width ?? null, height: preview.height ?? null };
  if (preview.mode === 'frame') {
    const frame = h('iframe', { class: 'nowo-chat-preview__frame', src: preview.url, title: t(i18n, 'attachment.preview_of', { name: file.name }), sandbox: true, referrerpolicy: 'no-referrer', loading: 'lazy', ...size });
    return h('figure', { class: 'nowo-chat-preview nowo-chat-preview--frame', 'data-attachment': file.uuid }, frame);
  }
  const image = h('img', { class: 'nowo-chat-preview__image', src: preview.url, alt: file.name, loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer', ...size });
  const button = h('button', { type: 'button', class: 'nowo-chat-preview__open', 'aria-label': t(i18n, 'attachment.enlarge', { name: file.name }) }, image);
  button.addEventListener('click', () => open(preview.url, file.name));
  return h('figure', { class: 'nowo-chat-preview nowo-chat-preview--image', 'data-attachment': file.uuid }, button);
}

/**
 * A lightbox opener: a modal `<dialog>` with the image, removed when it closes.
 *
 * @param i18n Strings.
 * @returns Opens one image.
 */
export function openLightbox(i18n: Record<string, string>): (url: string, name: string) => void {
  return (url: string, name: string): void => {
    if (!isLocalUrl(url)) {
      return;
    }
    const close = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-lightbox__close', 'aria-label': t(i18n, 'close'), title: t(i18n, 'close'), text: '×' });
    const dialog = h('dialog', { class: 'nowo-chat-lightbox', closedby: 'any', 'aria-label': name, 'data-testid': 'nowo-chat-lightbox' }, close, h('img', { class: 'nowo-chat-lightbox__image', src: url, alt: name, referrerpolicy: 'no-referrer' }));
    close.addEventListener('click', () => dialog.close());
    if (!('closedBy' in HTMLDialogElement.prototype)) {
      // Light dismiss where `closedby` is not supported: a click on the backdrop targets the dialog itself.
      dialog.addEventListener('click', (event) => {
        if (event.target !== dialog) {
          return;
        }
        const rect = dialog.getBoundingClientRect();
        const inside = rect.top <= event.clientY && event.clientY <= rect.top + rect.height && rect.left <= event.clientX && event.clientX <= rect.left + rect.width;
        if (!inside) {
          dialog.close();
        }
      });
    }
    dialog.addEventListener('close', () => dialog.remove());
    document.body.append(dialog);
    if (typeof dialog.showModal === 'function') {
      dialog.showModal();
    } else {
      dialog.setAttribute('open', '');
    }
    close.focus();
  };
}
