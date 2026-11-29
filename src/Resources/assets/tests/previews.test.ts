import { afterEach, describe, expect, it, vi } from 'vitest';
import { isLocalUrl, openLightbox, PreviewBatcher, renderPreview } from '../src/previews';
import type { AttachmentPreview, AttachmentStub } from '../src/types';

const i18n: Record<string, string> = { 'attachment.preview_of': 'Preview of %name%', 'attachment.enlarge': 'Enlarge %name%', close: 'Close' };
const file: AttachmentStub = { uuid: 'f1', name: '<b>report</b>.pdf', extension: 'pdf', mediaType: 'application/pdf', kind: 'pdf', size: 9, state: 'clean' };
const preview = (over: Partial<AttachmentPreview> = {}): AttachmentPreview => ({ mode: 'frame', url: '/chat/files/f1/preview?e=1&s=x', width: 320, height: 240, expiresAt: '2026-01-01T00:00:00+00:00', ...over });

describe('attachment previews (2.12)', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  it('accepts root-relative URLs only', () => {
    expect(isLocalUrl('/chat/files/x')).toBe(true);
    expect(isLocalUrl('//evil.example/x')).toBe(false);
    expect(isLocalUrl('https://evil.example/x')).toBe(false);
    expect(isLocalUrl('/\\evil')).toBe(false);
  });

  it('batches the files of one task into one call and drops foreign URLs', async () => {
    const api = { attachmentPreviews: vi.fn().mockResolvedValue({ f1: preview(), f2: preview({ url: 'https://evil.example/x' }) }) };
    const flushes: (() => void)[] = [];
    const batcher = new PreviewBatcher(api, (flush) => flushes.push(flush));
    const first = batcher.preview('f1');
    const again = batcher.preview('f1');
    const foreign = batcher.preview('f2');
    const missing = batcher.preview('f3');
    expect(flushes).toHaveLength(1);
    flushes[0]?.();
    expect(await first).toEqual(preview());
    expect(await again).toEqual(preview());
    expect(await foreign).toBeNull();
    expect(await missing).toBeNull();
    expect(api.attachmentPreviews).toHaveBeenCalledTimes(1);
    expect(api.attachmentPreviews).toHaveBeenCalledWith(['f1', 'f2', 'f3']);
  });

  it('asks 50 files per call, and a failed call means no preview', async () => {
    const api = { attachmentPreviews: vi.fn().mockRejectedValueOnce(new Error('down')).mockResolvedValue({}) };
    const flushes: (() => void)[] = [];
    const batcher = new PreviewBatcher(api, (flush) => flushes.push(flush));
    const answers = Array.from({ length: 51 }, (_, index) => batcher.preview(`u${index}`));
    flushes[0]?.();
    expect(await Promise.all(answers)).toEqual(Array(51).fill(null));
    expect(api.attachmentPreviews).toHaveBeenCalledTimes(2);
    // The default scheduler is a microtask.
    const later = new PreviewBatcher({ attachmentPreviews: vi.fn().mockResolvedValue({ x: preview() }) });
    expect(await later.preview('x')).toEqual(preview());
  });

  it('frames a page in an empty sandbox without a referrer', () => {
    const element = renderPreview(file, preview(), i18n);
    const frame = element.querySelector('iframe');
    expect(frame?.getAttribute('sandbox')).toBe('');
    expect(frame?.getAttribute('referrerpolicy')).toBe('no-referrer');
    expect(frame?.getAttribute('loading')).toBe('lazy');
    expect(frame?.getAttribute('title')).toBe('Preview of <b>report</b>.pdf');
    expect(frame?.getAttribute('width')).toBe('320');
    expect(element.innerHTML).not.toContain('<b>');
  });

  it('shows an image lazily and opens it in a lightbox', () => {
    const open = vi.fn();
    const element = renderPreview(file, preview({ mode: 'image', width: null, height: null }), i18n, open);
    const image = element.querySelector('img');
    expect(image?.getAttribute('alt')).toBe('<b>report</b>.pdf');
    expect(image?.getAttribute('loading')).toBe('lazy');
    expect(image?.hasAttribute('width')).toBe(false);
    element.querySelector('button')?.click();
    expect(open).toHaveBeenCalledWith('/chat/files/f1/preview?e=1&s=x', '<b>report</b>.pdf');
    // The default opener.
    expect(renderPreview(file, preview({ mode: 'image' }), i18n).querySelector('button')).not.toBeNull();
  });

  it('the lightbox is a modal dialog closed by its button, the backdrop or Escape', () => {
    const showModal = vi.fn(function (this: HTMLDialogElement) {
      this.setAttribute('open', '');
    });
    const close = vi.fn(function (this: HTMLDialogElement) {
      this.removeAttribute('open');
      this.dispatchEvent(new Event('close'));
    });
    Object.assign(HTMLDialogElement.prototype, { showModal, close });
    const open = openLightbox(i18n);
    open('https://evil.example/x', 'x');
    expect(document.querySelector('dialog')).toBeNull();
    open('/img/a.png', 'a.png');
    const dialog = document.querySelector('dialog');
    expect(dialog?.getAttribute('closedby')).toBe('any');
    expect(dialog?.getAttribute('aria-label')).toBe('a.png');
    expect(showModal).toHaveBeenCalled();
    // A click inside the image does not close it; a click on the backdrop (the dialog itself, outside its box) does.
    dialog?.querySelector('img')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    expect(document.querySelector('dialog')).not.toBeNull();
    vi.spyOn(dialog as HTMLDialogElement, 'getBoundingClientRect').mockReturnValue({ top: 10, left: 10, width: 100, height: 100, right: 110, bottom: 110, x: 10, y: 10, toJSON: () => ({}) });
    dialog?.dispatchEvent(new MouseEvent('click', { clientX: 50, clientY: 50 }));
    expect(document.querySelector('dialog')).not.toBeNull();
    dialog?.dispatchEvent(new MouseEvent('click', { clientX: 500, clientY: 500 }));
    expect(document.querySelector('dialog')).toBeNull();
    open('/img/b.png', 'b.png');
    (document.querySelector('.nowo-chat-lightbox__close') as HTMLButtonElement).click();
    expect(document.querySelector('dialog')).toBeNull();
  });

  it('without showModal the dialog is opened as an attribute', () => {
    Object.assign(HTMLDialogElement.prototype, { showModal: undefined });
    openLightbox(i18n)('/img/c.png', 'c.png');
    expect(document.querySelector('dialog')?.hasAttribute('open')).toBe(true);
  });
});
