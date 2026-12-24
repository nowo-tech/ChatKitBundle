import { afterEach, describe, expect, it, vi } from 'vitest';
import { confirmDialog, typedMatches } from '../src/confirm-dialog';

const i18n = { cancel: 'Cancel', close: 'Close' };

const modal = (): HTMLDialogElement => {
  const dialog = document.querySelector<HTMLDialogElement>('[data-part="confirm-dialog"]');
  if (dialog === null) {
    throw new Error('no modal');
  }
  return dialog;
};

describe('confirmation modal (2.39, spec 024)', () => {
  afterEach(() => {
    document.body.replaceChildren();
    vi.restoreAllMocks();
  });

  it('is a named, described modal dialog with the action first and Cancel focused', async () => {
    const opener = document.createElement('button');
    document.body.append(opener);
    const native = vi.spyOn(window, 'confirm');
    const answer = confirmDialog(i18n, { title: 'Archive', message: 'Archive it for everyone?', confirm: 'Archive', danger: true }, opener);
    const dialog = modal();
    const title = dialog.querySelector('h2');
    const question = dialog.querySelector('p');
    expect(dialog.getAttribute('aria-labelledby')).toBe(title?.id);
    expect(dialog.getAttribute('aria-describedby')).toBe(question?.id);
    expect(question?.textContent).toBe('Archive it for everyone?');
    const buttons = [...dialog.querySelectorAll('footer button')].map((button) => button.textContent);
    expect(buttons).toEqual(['Archive', 'Cancel']);
    expect(dialog.querySelector('[data-part="confirm-accept"]')?.classList.contains('nowo-chat-confirm__danger')).toBe(true);
    expect(document.activeElement?.textContent).toBe('Cancel');
    (dialog.querySelector('[data-part="confirm-accept"]') as HTMLButtonElement).click();
    await expect(answer).resolves.toBe(true);
    expect(document.querySelector('[data-part="confirm-dialog"]')).toBeNull();
    expect(document.activeElement).toBe(opener);
    expect(native).not.toHaveBeenCalled();
  });

  it('resolves false on Cancel, the × and a close request', async () => {
    const cancel = confirmDialog(i18n, { title: 'Leave', message: 'Leave?', confirm: 'Leave' }, null);
    expect(modal().querySelector('[data-part="confirm-accept"]')?.classList.contains('nowo-chat-confirm__danger')).toBe(false);
    (modal().querySelector('[data-part="dialog-cancel"]') as HTMLButtonElement).click();
    await expect(cancel).resolves.toBe(false);

    const cross = confirmDialog(i18n, { title: 'Leave', message: 'Leave?', confirm: 'Leave' }, null);
    (modal().querySelector('[data-part="confirm-close"]') as HTMLButtonElement).click();
    await expect(cross).resolves.toBe(false);

    const escape = confirmDialog(i18n, { title: 'Leave', message: 'Leave?', confirm: 'Leave' }, null);
    modal().dispatchEvent(new Event('close'));
    await expect(escape).resolves.toBe(false);
  });

  it('enables the action only once the expected text is typed, with the field focused (2.40, spec 025)', async () => {
    const answer = confirmDialog(i18n, { title: 'Delete #Ops?', message: 'Gone for everyone.', confirm: 'Delete channel', danger: true, typeToConfirm: { label: 'Type the channel name', expected: 'Ops' } }, null);
    const dialog = modal();
    const field = dialog.querySelector<HTMLInputElement>('[data-part="confirm-type"]');
    const accept = dialog.querySelector<HTMLButtonElement>('[data-part="confirm-accept"]');
    if (field === null || accept === null) {
      throw new Error('no field');
    }
    expect(document.activeElement).toBe(field);
    expect(dialog.querySelector(`label[for="${field.id}"]`)?.textContent).toBe('Type the channel name');
    expect(field.getAttribute('aria-describedby')).toBe(dialog.querySelector('p')?.id);
    expect(accept.disabled).toBe(true);
    // A disabled action does nothing, Enter and a synthetic click included.
    accept.click();
    accept.dispatchEvent(new MouseEvent('click'));
    expect(document.querySelector('[data-part="confirm-dialog"]')).not.toBeNull();
    field.value = 'ops';
    field.dispatchEvent(new Event('input'));
    expect(accept.disabled).toBe(true);
    field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    expect(document.querySelector('[data-part="confirm-dialog"]')).not.toBeNull();
    field.value = ' #Ops ';
    field.dispatchEvent(new Event('input'));
    expect(accept.disabled).toBe(false);
    field.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));
    field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    await expect(answer).resolves.toBe(true);
  });

  it('compares the typed text trimmed, without a leading #, and never empty', () => {
    expect(typedMatches('#Ops', 'Ops')).toBe(true);
    expect(typedMatches('# Ops', '#Ops')).toBe(true);
    expect(typedMatches('ops', 'Ops')).toBe(false);
    expect(typedMatches('', '')).toBe(false);
    expect(typedMatches('#', '')).toBe(false);
  });
});
