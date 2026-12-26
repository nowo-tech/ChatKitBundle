/**
 * 2.19 (spec 010): ChatKit-owned channels in the dock — the *Create channel* dialog (name, description, public or
 * private, first members), and the *Channel settings* dialog of a channel window (rename, describe, visibility,
 * archive for everyone, leave, members: add people and groups, promote, demote, remove). Members are picked in two
 * levels (amendment B): people from the host's picker, and groups one level at a time (a project, then its roles),
 * never a flat list. Native modal <dialog>s with the standard anatomy; text only (`textContent`), no inline style
 * (CSP). Every refusal shows the server's code as a translated sentence (`channel_error_<code>`, else a generic one).
 * 2.39 (spec 024): a refusal of the settings form shows on its field (name, description, visibility) or above the save
 * button, never only at the bottom of the dialog; confirmations are the house modal ({@link confirmDialog}).
 * 2.46: the host's links of the settings (`links`), plain links with the dock's icon ({@link renderHostLinks}).
 */
import { ChatApiError, type ChatApi } from './api';
import { confirmDialog } from './confirm-dialog';
import { h } from './dom';
import { t } from './format';
import { newIdempotencyKey } from './forward-dialog';
import { closeDialog, presentDialog } from './message-info';
import type { ChannelEndpoints, ChannelGroup, ChannelPerson, ChannelRule, ChannelView, ExploreChannel, HostLink, TrashedChannel } from './types';

/** What the dialogs need from the dock. */
export interface ChannelsHost {
  api: Pick<ChatApi, 'channelRead' | 'channelWrite'>;
  endpoints: ChannelEndpoints;
  i18n: Record<string, string>;
  /** 2.26: the dock's icons (the filter bar's icon-only buttons); absent: a text glyph. */
  icon?: (name: string, size?: number) => Element;
  /** 2.40: days a deleted channel can be restored (`channels.trashDays`). */
  trashDays?: number;
  /** 2.40: the dock's locale (dates of *Deleted channels*). */
  locale?: string;
}

/** 2.26 (`web_ui.explore.filter_bar`): options of Explore channels. */
export interface ExploreOptions {
  /** The filter bar: Account select, Include archived, icon-only filter / clear, pages of 25, a wide dialog. */
  filterBar?: boolean;
  filterIcon?: string;
  clearIcon?: string;
}

/** 2.26: rows per Explore page with the filter bar. */
export const EXPLORE_PAGE = 25;

/** A member picked in a dialog (a person or a group). */
interface Picked {
  key: string;
  label: string;
  person?: string;
  group?: { type: string; id: string };
}

/** Milliseconds the pickers wait for the typing to pause. */
const SEARCH_DELAY = 250;

/** 2.46: most host links shown in *Channel settings* (the server caps them too). */
export const MAX_HOST_LINKS = 10;

/** 2.46: a same-origin path (one leading `/`, printable ASCII, no `//`, backslash, space or control character). */
const HOST_LINK_URL = /^\/(?![/\\])[\x21-\x5B\x5D-\x7E]*$/;

/** 2.46: an icon key. */
const HOST_LINK_ICON = /^[a-z0-9-]{1,64}$/;

/**
 * 2.46: the host links of *Channel settings* as list items: each a plain `<a href>` (the label through `textContent`,
 * the icon from the dock's icon helper, hidden from assistive technology). The server validated them already; a link
 * whose URL, icon or label does not pass the same rules here is skipped anyway, and at most MAX_HOST_LINKS are drawn.
 *
 * @param links The `links` of the settings answer (anything: checked here).
 * @param icon The dock's icons; absent: links without an icon.
 * @returns The `<li>` elements.
 */
export function renderHostLinks(links: unknown, icon?: (name: string, size?: number) => Element): HTMLLIElement[] {
  if (!Array.isArray(links)) {
    return [];
  }
  const items: HTMLLIElement[] = [];
  for (const candidate of links as unknown[]) {
    if (items.length >= MAX_HOST_LINKS) {
      break;
    }
    const link = candidate as Partial<HostLink> | null;
    if (link === null || typeof link !== 'object' || typeof link.label !== 'string' || link.label.trim() === '' || typeof link.url !== 'string' || !HOST_LINK_URL.test(link.url) || typeof link.icon !== 'string' || !HOST_LINK_ICON.test(link.icon)) {
      continue;
    }
    const glyph = icon === undefined ? null : h('span', { class: 'nowo-chat-channel__link-icon', 'aria-hidden': 'true' }, icon(link.icon, 16));
    const anchor = h('a', { class: 'nowo-chat-channel__link', href: link.url, 'data-part': 'channel-link' }, glyph, h('span', { class: 'nowo-chat-channel__link-label', text: link.label }));
    items.push(h('li', { class: 'nowo-chat-channel__link-item' }, anchor));
  }
  return items;
}

/**
 * The URL of a channel route with its placeholders filled.
 *
 * @param pattern The route (`__uuid__`, `__rule__`).
 * @param uuid The channel uuid.
 * @param rule The rule id.
 * @returns The URL.
 */
export function channelUrl(pattern: string, uuid: string, rule = ''): string {
  return pattern.replace('__uuid__', encodeURIComponent(uuid)).replace('__rule__', encodeURIComponent(rule));
}

/**
 * The sentence of a refusal.
 *
 * @param i18n Translated strings.
 * @param error What the request threw.
 * @returns The text to show.
 */
export function channelError(i18n: Record<string, string>, error: unknown): string {
  const code = error instanceof ChatApiError ? error.code : 'unknown';
  // 2.39: the channel holding the name is archived (said only when the person can see that channel).
  const key = code === 'name_taken' && error instanceof ChatApiError && error.details.archived === true && i18n.channel_error_name_taken_archived !== undefined
    ? 'channel_error_name_taken_archived'
    : `channel_error_${code}`;
  return i18n[key] ?? t(i18n, 'channel_error_unknown');
}

/**
 * A query string of the defined values.
 *
 * @param values Parameter values (null ones are left out).
 * @returns `?a=b&c=d`, or "" when none.
 */
function query(values: Record<string, string | null>): string {
  const params = new URLSearchParams();
  for (const [name, value] of Object.entries(values)) {
    if (value !== null && value !== '') {
      params.set(name, value);
    }
  }
  const text = params.toString();
  return text === '' ? '' : `?${text}`;
}

/**
 * The member picker: a search for people and the groups, one level at a time, and the chosen chips.
 *
 * @param host The dock.
 * @param where `{scope}` for a new channel, `{channel}` for an existing one.
 * @param id Prefix of the element ids.
 * @returns The picker element and its current selection.
 */
export function memberPicker(host: ChannelsHost, where: { scope?: string; channel?: string }, id: string): { element: HTMLElement; picked: () => Picked[]; clear: () => void } {
  const selected = new Map<string, Picked>();
  const search = h('input', { type: 'search', class: 'nowo-chat-channel__search', id: `${id}-search`, autocomplete: 'off', 'data-part': 'channel-member-search', 'aria-controls': `${id}-results` });
  const label = h('label', { class: 'nowo-chat-channel__label', for: `${id}-search`, text: t(host.i18n, 'channel_add_people') });
  const results = h('ul', { class: 'nowo-chat-channel__results', id: `${id}-results`, role: 'list', 'data-part': 'channel-member-results' });
  const groupsTitle = h('p', { class: 'nowo-chat-channel__label', text: t(host.i18n, 'channel_add_groups') });
  const back = h('button', { type: 'button', class: 'nowo-chat-channel__back', 'data-part': 'channel-group-back', text: t(host.i18n, 'back'), hidden: true });
  const groups = h('ul', { class: 'nowo-chat-channel__groups', role: 'list', 'data-part': 'channel-group-list' });
  const chips = h('ul', { class: 'nowo-chat-channel__chips', role: 'list', 'data-part': 'channel-member-chips', 'aria-label': t(host.i18n, 'channel_selected') });
  const element = h('div', { class: 'nowo-chat-channel__picker', 'data-part': 'channel-picker' }, label, search, results, groupsTitle, back, groups, chips);
  const base = { scope: where.scope ?? null, channel: where.channel ?? null };

  const paintChips = (): void => {
    chips.replaceChildren(
      ...[...selected.values()].map((item) => {
        const remove = h('button', { type: 'button', class: 'nowo-chat-channel__chip-remove', 'aria-label': t(host.i18n, 'channel_unselect', { name: item.label }), text: '×' });
        remove.addEventListener('click', () => {
          selected.delete(item.key);
          paintChips();
        });
        return h('li', { class: 'nowo-chat-channel__chip', 'data-part': 'channel-chip' }, h('span', { text: item.label }), remove);
      }),
    );
  };
  const choose = (item: Picked): void => {
    selected.set(item.key, item);
    paintChips();
  };
  const people = async (text: string): Promise<void> => {
    try {
      const found = await host.api.channelRead<{ people: ChannelPerson[] }>(`${host.endpoints.people}${query({ ...base, q: text })}`);
      results.replaceChildren(
        ...found.people.map((person) => {
          const add = h('button', { type: 'button', class: 'nowo-chat-channel__result', 'data-part': 'channel-person', text: person.name });
          add.addEventListener('click', () => choose({ key: `u:${person.uuid}`, label: person.name, person: person.uuid }));
          return h('li', {}, add);
        }),
      );
    } catch {
      results.replaceChildren();
    }
  };
  const level = async (parent: ChannelGroup | null): Promise<void> => {
    back.hidden = parent === null;
    try {
      const found = await host.api.channelRead<{ groups: ChannelGroup[] }>(
        `${host.endpoints.groups}${query({ ...base, parentType: parent?.type ?? null, parentId: parent?.id ?? null })}`,
      );
      groups.replaceChildren(
        ...found.groups.map((group) => {
          const row = h('li', { class: 'nowo-chat-channel__group', 'data-part': 'channel-group' }, h('span', { text: group.label }));
          if (group.assignable) {
            const add = h('button', { type: 'button', class: 'nowo-chat-channel__group-add', 'data-part': 'channel-group-add', text: t(host.i18n, 'channel_add') });
            add.addEventListener('click', () => choose({ key: `g:${group.type}\n${group.id}`, label: group.label, group: { type: group.type, id: group.id } }));
            row.append(add);
          }
          if (group.hasChildren) {
            const open = h('button', { type: 'button', class: 'nowo-chat-channel__group-open', 'data-part': 'channel-group-open', 'aria-label': t(host.i18n, 'channel_group_roles', { name: group.label }), text: '›' });
            open.addEventListener('click', () => void level(group));
            row.append(open);
          }
          return row;
        }),
      );
    } catch {
      groups.replaceChildren();
    }
  };
  let timer: number | undefined;
  search.addEventListener('input', () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(() => void people(search.value.trim()), SEARCH_DELAY);
  });
  back.addEventListener('click', () => void level(null));
  void people('');
  void level(null);

  return {
    element,
    picked: () => [...selected.values()],
    clear: () => {
      selected.clear();
      paintChips();
    },
  };
}

/**
 * The `members` body of a selection.
 *
 * @param picked The chosen people and groups.
 * @returns `{people, groups}`.
 */
export function membersBody(picked: Picked[]): { people: { uuid: string }[]; groups: { type: string; id: string }[] } {
  return {
    people: picked.filter((item) => item.person !== undefined).map((item) => ({ uuid: item.person ?? '' })),
    groups: picked.filter((item) => item.group !== undefined).map((item) => item.group ?? { type: '', id: '' }),
  };
}

/**
 * Builds and opens the *Create channel* dialog. Primary action first (UiKit form actions).
 *
 * @param host The dock.
 * @param returnTo Element focused again when the dialog closes.
 * @param done Called with the new channel.
 * @returns The open dialog.
 */
export async function openCreateChannelDialog(host: ChannelsHost, returnTo: HTMLElement | null, done: (channel: ChannelView) => void): Promise<HTMLDialogElement> {
  const id = `nowo-chat-channel-new-${Date.now()}`;
  const key = newIdempotencyKey();
  const scopes = (await host.api.channelRead<{ scopes: { key: string; default: boolean; canCreate: boolean; canCreatePublic?: boolean }[] }>(host.endpoints.scopes)).scopes.filter((scope) => scope.canCreate);
  const chosen = scopes.find((item) => item.default) ?? scopes[0];
  const scope = chosen?.key ?? '';
  // 2.22: the host may allow only private channels in this scope.
  const privateOnly = chosen?.canCreatePublic === false;
  const title = h('h2', { class: 'nowo-chat-channel__title', id: `${id}-title`, text: t(host.i18n, 'channel_create') });
  const name = h('input', { type: 'text', class: 'nowo-chat-channel__name', id: `${id}-name`, required: true, maxlength: 60, autocomplete: 'off', 'data-part': 'channel-name' });
  const description = h('textarea', { class: 'nowo-chat-channel__description', id: `${id}-description`, rows: 2, maxlength: 250, 'data-part': 'channel-description' });
  const isPrivate = h('input', { type: 'checkbox', id: `${id}-private`, 'data-part': 'channel-private' });
  isPrivate.checked = privateOnly;
  isPrivate.disabled = privateOnly;
  const picker = memberPicker(host, { scope }, id);
  const status = h('p', { class: 'nowo-chat-channel__status', role: 'status', 'data-part': 'channel-status' });
  const create = h('button', { type: 'submit', class: 'nowo-chat-channel__submit', 'data-part': 'channel-create', text: t(host.i18n, 'channel_create_submit') });
  const cancel = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'dialog-cancel', text: t(host.i18n, 'cancel') });
  const cross = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-dialog__close', 'data-part': 'channel-close', 'aria-label': t(host.i18n, 'close'), title: t(host.i18n, 'close') }, h('span', { 'aria-hidden': 'true', text: '×' }));
  const form = h(
    'form',
    { class: 'nowo-chat-channel__form', method: 'dialog', novalidate: true },
    h('div', { class: 'nowo-chat-dialog__body' },
      h('label', { class: 'nowo-chat-channel__label', for: name.id, text: t(host.i18n, 'channel_name') }), name,
      h('label', { class: 'nowo-chat-channel__label', for: description.id, text: t(host.i18n, 'channel_description') }), description,
      h('label', { class: 'nowo-chat-channel__toggle', for: isPrivate.id }, isPrivate, h('span', { text: t(host.i18n, 'channel_private') })),
      h('p', { class: 'nowo-chat-channel__hint', 'data-part': 'channel-private-hint', text: t(host.i18n, privateOnly ? 'channel_private_required' : 'channel_private_hint') }),
      picker.element,
      status,
    ),
    // Primary first (UiKit form actions).
    h('footer', { class: 'nowo-chat-dialog__footer nowo-chat-channel__actions' }, create, cancel),
  );
  const dialog = h('dialog', { class: 'nowo-chat-dialog nowo-chat-dialog--md nowo-chat-channel', 'aria-labelledby': title.id, 'data-part': 'channel-create-dialog' }, h('header', { class: 'nowo-chat-dialog__header' }, title, cross), form);
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    if (name.value.trim() === '') {
      status.textContent = t(host.i18n, 'channel_error_invalid_name');
      name.focus();
      return;
    }
    create.disabled = true;
    status.textContent = '';
    void host.api
      .channelWrite<{ channel: ChannelView }>('POST', host.endpoints.create, {
        name: name.value,
        description: description.value.trim() === '' ? null : description.value,
        visibility: isPrivate.checked ? 'private' : 'public',
        scope: scope === '' ? null : scope,
        members: membersBody(picker.picked()),
      }, key)
      .then((answer) => {
        closeDialog(dialog);
        done(answer.channel);
      })
      .catch((error: unknown) => {
        status.textContent = channelError(host.i18n, error);
        create.disabled = false;
      });
  });
  presentDialog(dialog, name, returnTo);
  return dialog;
}

/**
 * Builds and opens the *Channel settings* dialog of a channel.
 *
 * @param host The dock.
 * @param uuid The channel uuid (`channel.uuid`).
 * @param returnTo Element focused again when the dialog closes.
 * @param changed Called after every change (the window refreshes its header).
 * @param focusMembers True to start in *Add members*.
 * @param deleted 2.40: called after the channel was deleted (the window closes).
 * @returns The open dialog.
 */
export async function openChannelSettings(host: ChannelsHost, uuid: string, returnTo: HTMLElement | null, changed: () => void, focusMembers = false, deleted?: () => void): Promise<HTMLDialogElement> {
  const id = `nowo-chat-channel-${Date.now()}`;
  let channel = (await host.api.channelRead<{ channel: ChannelView }>(channelUrl(host.endpoints.channel, uuid))).channel;
  const title = h('h2', { class: 'nowo-chat-channel__title', id: `${id}-title`, text: t(host.i18n, 'channel_settings') });
  const status = h('p', { class: 'nowo-chat-channel__status', role: 'status', 'data-part': 'channel-status' });
  const banner = h('p', { class: 'nowo-chat-channel__archived', 'data-part': 'channel-archived', hidden: true });
  const name = h('input', { type: 'text', class: 'nowo-chat-channel__name', id: `${id}-name`, maxlength: 60, autocomplete: 'off', 'data-part': 'channel-name' });
  const description = h('textarea', { class: 'nowo-chat-channel__description', id: `${id}-description`, rows: 2, maxlength: 250, 'data-part': 'channel-description' });
  const isPrivate = h('input', { type: 'checkbox', id: `${id}-private`, 'data-part': 'channel-private' });
  const save = h('button', { type: 'submit', class: 'nowo-chat-channel__submit', 'data-part': 'channel-save', text: t(host.i18n, 'channel_save') });
  // 2.39 (spec 024): the error of each field, next to it (named by `aria-describedby` while the field is invalid).
  const nameError = h('p', { class: 'nowo-chat-channel__field-error', id: `${id}-name-error`, 'data-part': 'channel-name-error', hidden: true });
  const descriptionError = h('p', { class: 'nowo-chat-channel__field-error', id: `${id}-description-error`, 'data-part': 'channel-description-error', hidden: true });
  const privateError = h('p', { class: 'nowo-chat-channel__field-error', id: `${id}-private-error`, 'data-part': 'channel-private-error', hidden: true });
  const detailsError = h('p', { class: 'nowo-chat-channel__field-error', role: 'alert', 'data-part': 'channel-details-error', hidden: true });
  const details = h(
    'form',
    { class: 'nowo-chat-channel__form', method: 'dialog', novalidate: true, 'data-part': 'channel-details' },
    h('label', { class: 'nowo-chat-channel__label', for: name.id, text: t(host.i18n, 'channel_name') }), name, nameError,
    h('label', { class: 'nowo-chat-channel__label', for: description.id, text: t(host.i18n, 'channel_description') }), description, descriptionError,
    h('label', { class: 'nowo-chat-channel__toggle', for: isPrivate.id }, isPrivate, h('span', { text: t(host.i18n, 'channel_private') })), privateError,
    detailsError,
    save,
  );
  const fields: Record<'name' | 'description' | 'visibility', [HTMLInputElement | HTMLTextAreaElement, HTMLElement]> = {
    name: [name, nameError],
    description: [description, descriptionError],
    visibility: [isPrivate, privateError],
  };
  /** Clears every field error of the settings form. */
  const clearErrors = (): void => {
    for (const [field, error] of Object.values(fields)) {
      field.setAttribute('aria-invalid', 'false');
      field.removeAttribute('aria-describedby');
      error.hidden = true;
      error.textContent = '';
    }
    detailsError.hidden = true;
    detailsError.textContent = '';
  };
  /**
   * Shows a refusal of the settings form on its field (focused, `aria-invalid`), or above the save button.
   *
   * @param error What the PATCH threw.
   */
  const showDetailsError = (error: unknown): void => {
    const code = error instanceof ChatApiError ? error.code : 'unknown';
    const text = channelError(host.i18n, error);
    const field = code === 'name_taken' || code === 'invalid_name'
      ? fields.name
      : code === 'description_length' ? fields.description : code === 'visibility_forbidden' ? fields.visibility : null;
    if (field === null) {
      detailsError.textContent = text;
      detailsError.hidden = false;
      return;
    }
    const [input, message] = field;
    message.textContent = text;
    message.hidden = false;
    input.setAttribute('aria-invalid', 'true');
    input.setAttribute('aria-describedby', message.id);
    input.focus();
  };
  // 2.46: the host's links (`links`), a named navigation region hidden while there is none.
  const linksTitle = h('h3', { class: 'nowo-chat-channel__subtitle', id: `${id}-links-title`, text: t(host.i18n, 'channel_links') });
  const linksList = h('ul', { class: 'nowo-chat-channel__links', role: 'list', 'data-part': 'channel-links-list' });
  const links = h('nav', { class: 'nowo-chat-channel__links-nav', 'aria-labelledby': linksTitle.id, 'data-part': 'channel-links', hidden: true }, linksTitle, linksList);
  /**
   * Draws the host links of one settings answer.
   *
   * @param answer The `links` of the answer (absent: none).
   */
  const paintLinks = (answer: unknown): void => {
    const items = renderHostLinks(answer, host.icon);
    linksList.replaceChildren(...items);
    links.hidden = items.length === 0;
  };
  const members = h('ul', { class: 'nowo-chat-channel__members', role: 'list', 'data-part': 'channel-members', 'aria-label': t(host.i18n, 'channel_members') });
  const picker = memberPicker(host, { channel: uuid }, id);
  const add = h('button', { type: 'button', class: 'nowo-chat-channel__submit', 'data-part': 'channel-add-members', text: t(host.i18n, 'channel_add_members') });
  const adding = h('section', { class: 'nowo-chat-channel__adding', 'data-part': 'channel-adding' }, h('h3', { class: 'nowo-chat-channel__subtitle', text: t(host.i18n, 'channel_add_members') }), picker.element, add);
  const archive = h('button', { type: 'button', class: 'nowo-chat-channel__archive', 'data-part': 'channel-archive' });
  const leave = h('button', { type: 'button', class: 'nowo-chat-channel__leave', 'data-part': 'channel-leave', text: t(host.i18n, 'channel_leave') });
  // 2.40 (spec 025): into the trash (admins and moderators; never an undeletable channel).
  const remove = h('button', { type: 'button', class: 'nowo-chat-channel__leave nowo-chat-confirm__danger', 'data-part': 'channel-delete', text: t(host.i18n, 'channel_delete'), hidden: true });
  const close = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'dialog-cancel', text: t(host.i18n, 'close') });
  const cross = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-dialog__close', 'data-part': 'channel-close', 'aria-label': t(host.i18n, 'close'), title: t(host.i18n, 'close') }, h('span', { 'aria-hidden': 'true', text: '×' }));
  const dialog = h(
    'dialog',
    { class: 'nowo-chat-dialog nowo-chat-dialog--md nowo-chat-channel', 'aria-labelledby': title.id, 'data-part': 'channel-settings-dialog' },
    h('header', { class: 'nowo-chat-dialog__header' }, title, cross),
    h('div', { class: 'nowo-chat-dialog__body' }, banner, details, links, h('h3', { class: 'nowo-chat-channel__subtitle', text: t(host.i18n, 'channel_members') }), members, adding, status),
    h('footer', { class: 'nowo-chat-dialog__footer nowo-chat-channel__actions' }, archive, leave, remove, close),
  );

  const act = async (work: () => Promise<unknown>): Promise<void> => {
    status.textContent = '';
    try {
      await work();
      changed();
      await refresh();
    } catch (error) {
      status.textContent = channelError(host.i18n, error);
    }
  };
  const paintMembers = async (): Promise<void> => {
    const page = await host.api.channelRead<{ rules: ChannelRule[]; next: string | null }>(channelUrl(host.endpoints.members, uuid));
    members.replaceChildren(
      ...page.rules.map((rule) => {
        const label = rule.user?.name ?? rule.group?.label ?? t(host.i18n, 'channel_group_hidden');
        const row = h('li', { class: 'nowo-chat-channel__member', 'data-part': 'channel-member', 'data-role': rule.role }, h('span', { text: label }));
        if (rule.role === 'admin') {
          row.append(h('span', { class: 'nowo-chat-channel__role', text: t(host.i18n, 'channel_admin') }));
        }
        if (channel.permissions.manage) {
          if (rule.kind === 'user') {
            const role = h('button', { type: 'button', class: 'nowo-chat-channel__role-toggle', 'data-part': 'channel-role', text: t(host.i18n, rule.role === 'admin' ? 'channel_make_member' : 'channel_make_admin') });
            role.addEventListener('click', () => void act(() => host.api.channelWrite('POST', channelUrl(host.endpoints.role, uuid, rule.ruleId), { role: rule.role === 'admin' ? 'member' : 'admin' })));
            row.append(role);
          }
          const remove = h('button', { type: 'button', class: 'nowo-chat-channel__remove', 'data-part': 'channel-remove', 'aria-label': t(host.i18n, 'channel_remove', { name: label }), text: '×' });
          remove.addEventListener('click', () => void act(() => host.api.channelWrite('DELETE', channelUrl(host.endpoints.member, uuid, rule.ruleId), {})));
          row.append(remove);
        }
        return row;
      }),
    );
  };
  const refresh = async (): Promise<void> => {
    // 2.46: every read of the settings also redraws the host links (the host decides per viewer, per read).
    const read = await host.api.channelRead<{ channel: ChannelView; links?: HostLink[] }>(channelUrl(host.endpoints.channel, uuid));
    channel = read.channel;
    paintLinks(read.links);
    name.value = channel.name;
    description.value = channel.description ?? '';
    isPrivate.checked = channel.visibility === 'private';
    for (const field of [name, description, isPrivate, save]) {
      // 2.19.1 (audit ZKF-I4): an archived channel's settings are read only (unarchive first).
      field.disabled = !channel.permissions.manage || channel.archived;
    }
    // 2.22: a private channel stays private where the host allows no public channel.
    isPrivate.disabled = isPrivate.disabled || (channel.visibility === 'private' && channel.permissions.makePublic === false);
    details.hidden = !channel.permissions.manage && channel.description === null;
    adding.hidden = !channel.permissions.addMembers;
    archive.hidden = !channel.permissions.archive;
    archive.textContent = t(host.i18n, channel.archived ? 'channel_unarchive' : 'channel_archive');
    leave.hidden = !channel.permissions.leave;
    remove.hidden = channel.permissions.delete !== true;
    banner.hidden = !channel.archived;
    banner.textContent = channel.archived ? t(host.i18n, 'channel_archived_banner') : '';
    await paintMembers();
  };

  details.addEventListener('submit', (event) => {
    event.preventDefault();
    clearErrors();
    status.textContent = '';
    save.disabled = true;
    // 2.39 (spec 024): a refused save keeps what the person typed and says why on the field (409 / 422).
    host.api
      .channelWrite('PATCH', channelUrl(host.endpoints.channel, uuid), {
        name: name.value,
        description: description.value.trim() === '' ? null : description.value,
        visibility: isPrivate.checked ? 'private' : 'public',
        version: channel.version,
      })
      .then(async () => {
        changed();
        await refresh();
      })
      .catch((error: unknown) => {
        showDetailsError(error);
      })
      .finally(() => {
        save.disabled = !channel.permissions.manage || channel.archived;
      });
  });
  add.addEventListener('click', () => {
    const picked = picker.picked();
    if (picked.length === 0) {
      return;
    }
    void act(async () => {
      await host.api.channelWrite('POST', channelUrl(host.endpoints.members, uuid), { members: membersBody(picked) }, newIdempotencyKey());
      picker.clear();
    });
  });
  archive.addEventListener('click', () => {
    const archived = channel.archived;
    const run = (): void => void act(() => host.api.channelWrite(archived ? 'DELETE' : 'POST', channelUrl(host.endpoints.archive, uuid), {}));
    if (archived) {
      run();
      return;
    }
    // 2.39 (spec 024): the house confirmation modal, never `window.confirm()`.
    void confirmDialog(host.i18n, { title: t(host.i18n, 'channel_archive'), message: t(host.i18n, 'channel_archive_confirm'), confirm: t(host.i18n, 'channel_archive'), danger: true }, archive).then((yes) => {
      if (yes) {
        run();
      }
    });
  });
  const leaveChannel = (): void => {
    status.textContent = '';
    host.api
      .channelWrite('POST', channelUrl(host.endpoints.leave, uuid), {})
      .then(() => {
        closeDialog(dialog);
        changed();
      })
      .catch((error: unknown) => {
        status.textContent = channelError(host.i18n, error);
      });
  };
  leave.addEventListener('click', () => {
    void confirmDialog(host.i18n, { title: t(host.i18n, 'channel_leave'), message: t(host.i18n, 'channel_leave_confirm'), confirm: t(host.i18n, 'channel_leave'), danger: true }, leave).then((yes) => {
      if (yes) {
        leaveChannel();
      }
    });
  });
  remove.addEventListener('click', () => {
    const name = channel.name;
    // 2.40 (spec 025, D2): the house modal; the channel's name typed again enables Delete.
    void confirmDialog(host.i18n, {
      title: t(host.i18n, 'channel_delete_title', { name }),
      message: t(host.i18n, 'channel_delete_confirm', { days: host.trashDays ?? 30 }),
      confirm: t(host.i18n, 'channel_delete_submit'),
      danger: true,
      typeToConfirm: { label: t(host.i18n, 'channel_delete_type'), expected: name },
    }, remove).then((yes) => {
      if (!yes) {
        return;
      }
      status.textContent = '';
      host.api
        .channelWrite('DELETE', channelUrl(host.endpoints.channel, uuid), { name })
        .then(() => {
          closeDialog(dialog);
          changed();
          deleted?.();
        })
        .catch((error: unknown) => {
          status.textContent = channelError(host.i18n, error);
        });
    });
  });

  await refresh();
  presentDialog(dialog, focusMembers && !adding.hidden ? picker.element.querySelector('input') ?? close : name.disabled ? close : name, returnTo);
  return dialog;
}

/**
 * 2.21 (spec 010): builds and opens *Explore channels* — a search over the public channels of the person's scopes and
 * their own channels (name and description, look-alike folding on the server), a page at a time (*Show more* follows
 * `nextCursor`), each row with **Join** (public, not a member) or **Open** (a member). Joining opens the channel.
 *
 * @param host The dock.
 * @param returnTo Element focused again when the dialog closes.
 * @param open Called with the conversation uuid of a channel to open (after a join, or *Open*).
 * @returns The open dialog.
 */
export function openExploreChannels(host: ChannelsHost, returnTo: HTMLElement | null, open: (conversationUuid: string) => void, options: ExploreOptions = {}): HTMLDialogElement {
  const id = `nowo-chat-explore-${Date.now()}`;
  const bar = options.filterBar === true;
  const title = h('h2', { class: 'nowo-chat-channel__title', id: `${id}-title`, text: t(host.i18n, 'channel_explore') });
  const search = h('input', { type: 'search', class: 'nowo-chat-channel__search', id: `${id}-search`, autocomplete: 'off', 'data-part': 'channel-explore-search', 'aria-controls': `${id}-list` });
  const label = h('label', { class: 'nowo-chat-channel__label', for: search.id, text: t(host.i18n, 'channel_explore_search') });
  const list = h('ul', { class: 'nowo-chat-channel__explore', id: `${id}-list`, role: 'list', 'data-part': 'channel-explore-list', 'aria-labelledby': title.id });
  const status = h('p', { class: 'nowo-chat-channel__status', role: 'status', 'data-part': 'channel-status' });
  const more = h('button', { type: 'button', class: 'nowo-chat-channel__more', 'data-part': 'channel-explore-more', text: t(host.i18n, 'channel_explore_more'), hidden: true });
  const close = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'dialog-cancel', text: t(host.i18n, 'close') });
  const cross = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-dialog__close', 'data-part': 'channel-close', 'aria-label': t(host.i18n, 'close'), title: t(host.i18n, 'close') }, h('span', { 'aria-hidden': 'true', text: '×' }));
  // 2.40 (spec 025): *Deleted channels*, on top of Explore.
  const trash = h('button', { type: 'button', class: 'nowo-chat-channel__more', 'data-part': 'channel-trash-open', 'aria-haspopup': 'dialog', text: t(host.i18n, 'channel_trash'), hidden: host.endpoints.trash === undefined });
  trash.addEventListener('click', () => void openDeletedChannels(host, trash));
  // 2.26 (`web_ui.explore.filter_bar`): the Account select (more than one explorable scope), Include archived and the
  // icon-only filter / clear buttons; the search keeps its own label.
  const account = h('select', { class: 'nowo-chat-channel__select', id: `${id}-account`, 'data-part': 'channel-explore-account' }, h('option', { value: '', text: t(host.i18n, 'channel_explore_all_accounts') }));
  const accountField = h('div', { class: 'nowo-chat-channel__field', 'data-part': 'channel-explore-account-field', hidden: true }, h('label', { class: 'nowo-chat-channel__label', for: account.id, text: t(host.i18n, 'channel_explore_account') }), account);
  const archived = h('input', { type: 'checkbox', id: `${id}-archived`, 'data-part': 'channel-explore-archived' });
  const glyph = (name: string, fallback: string): Node => (host.icon === undefined ? document.createTextNode(fallback) : host.icon(name, 16));
  const filter = h('button', { type: 'submit', class: 'nowo-chat-icon-btn nowo-chat-channel__filter', 'data-part': 'channel-explore-filter', 'aria-label': t(host.i18n, 'channel_explore_filter'), title: t(host.i18n, 'channel_explore_filter') }, h('span', { 'aria-hidden': 'true' }, glyph(options.filterIcon ?? 'filter', '⏎')));
  const clear = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-channel__clear', 'data-part': 'channel-explore-clear', 'aria-label': t(host.i18n, 'channel_explore_clear'), title: t(host.i18n, 'channel_explore_clear') }, h('span', { 'aria-hidden': 'true' }, glyph(options.clearIcon ?? 'close', '×')));
  const filters = h(
    'form',
    { class: 'nowo-chat-channel__filters', role: 'search', 'data-part': 'channel-explore-filters' },
    h('div', { class: 'nowo-chat-channel__field nowo-chat-channel__field--grow' }, label, search),
    accountField,
    h('label', { class: 'nowo-chat-channel__toggle', for: archived.id }, archived, h('span', { text: t(host.i18n, 'channel_explore_archived') })),
    h('div', { class: 'nowo-chat-channel__filter-actions' }, filter, clear),
  );
  const dialog = h(
    'dialog',
    { class: `nowo-chat-dialog ${bar ? 'nowo-chat-dialog--wide' : 'nowo-chat-dialog--md'} nowo-chat-channel`, 'aria-labelledby': title.id, closedby: 'any', 'data-part': 'channel-explore-dialog' },
    h('header', { class: 'nowo-chat-dialog__header' }, title, cross),
    bar ? h('div', { class: 'nowo-chat-dialog__body' }, filters, list, more, status) : h('div', { class: 'nowo-chat-dialog__body' }, label, search, list, more, status),
    h('footer', { class: 'nowo-chat-dialog__footer nowo-chat-channel__actions' }, trash, close),
  );
  let cursor: string | null = null;
  let generation = 0;
  let facets = bar;

  const go = (conversationUuid: string): void => {
    closeDialog(dialog);
    open(conversationUuid);
  };
  const row = (channel: ExploreChannel): HTMLElement => {
    const name = h('span', { class: 'nowo-chat-channel__explore-name', text: `#${channel.name}` });
    const head = h('p', { class: 'nowo-chat-channel__explore-head' }, name);
    if (channel.visibility === 'private') {
      head.append(h('span', { class: 'nowo-chat-channel__badge', 'data-part': 'channel-badge-private', text: t(host.i18n, 'channel_private_badge') }));
    }
    if (channel.archived) {
      head.append(h('span', { class: 'nowo-chat-channel__badge', 'data-part': 'channel-badge-archived', text: t(host.i18n, 'channel_archived_badge') }));
    }
    const item = h('li', { class: 'nowo-chat-channel__explore-row', 'data-part': 'channel-explore-row', 'data-joined': channel.joined ? 'true' : 'false' }, head);
    if (channel.description !== null && channel.description !== '') {
      item.append(h('p', { class: 'nowo-chat-channel__hint', text: channel.description }));
    }
    item.append(h('p', { class: 'nowo-chat-channel__hint', text: t(host.i18n, 'channel_members_count', { count: channel.membersCountCapped === true ? `${channel.membersCount}+` : channel.membersCount }) }));
    const uuid = channel.uuid;
    const conversation = channel.conversationUuid;
    if (channel.canJoin && uuid !== null) {
      const join = h('button', { type: 'button', class: 'nowo-chat-channel__submit', 'data-part': 'channel-join', 'aria-label': `${t(host.i18n, 'channel_join')} #${channel.name}`, text: t(host.i18n, 'channel_join') });
      join.addEventListener('click', () => {
        join.disabled = true;
        status.textContent = t(host.i18n, 'channel_joining');
        host.api
          .channelWrite<{ channel: ChannelView }>('POST', channelUrl(host.endpoints.join, uuid), {}, newIdempotencyKey())
          .then((answer) => go(answer.channel.conversationUuid))
          .catch((error: unknown) => {
            status.textContent = channelError(host.i18n, error);
            join.disabled = false;
          });
      });
      item.append(join);
    } else if (channel.joined && conversation !== null) {
      const openButton = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'channel-open', 'aria-label': `${t(host.i18n, 'channel_open')} #${channel.name}`, text: t(host.i18n, 'channel_open') });
      openButton.addEventListener('click', () => go(conversation));
      item.append(openButton);
    }
    return item;
  };
  const load = async (reset: boolean): Promise<void> => {
    const mine = reset ? ++generation : generation;
    if (reset) {
      cursor = null;
    }
    more.disabled = true;
    try {
      const values: Record<string, string | null> = { q: search.value.trim(), cursor };
      if (bar) {
        values.scope = account.value;
        values.archived = archived.checked ? '1' : '0';
        values.limit = String(EXPLORE_PAGE);
        values.facets = facets && cursor === null ? '1' : null;
      }
      const page = await host.api.channelRead<{ channels: ExploreChannel[]; nextCursor: string | null; scopes?: { key: string; label: string }[] }>(`${host.endpoints.explore}${query(values)}`);
      if (mine !== generation) {
        return; // A newer search answered first.
      }
      if (page.scopes !== undefined) {
        // The scopes come once (the first page); the select shows only with more than one.
        facets = false;
        account.append(...page.scopes.map((scope) => h('option', { value: scope.key, text: scope.label })));
        accountField.hidden = page.scopes.length < 2;
      }
      const rows = page.channels.map(row);
      if (reset) {
        list.replaceChildren(...rows);
      } else {
        list.append(...rows);
      }
      cursor = page.nextCursor;
      more.hidden = cursor === null;
      status.textContent = list.childElementCount === 0 && cursor === null ? t(host.i18n, 'channel_explore_empty') : '';
    } catch (error) {
      status.textContent = channelError(host.i18n, error);
    } finally {
      more.disabled = false;
    }
  };
  let timer: number | undefined;
  search.addEventListener('input', () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(() => void load(true), SEARCH_DELAY);
  });
  more.addEventListener('click', () => void load(false));
  filters.addEventListener('submit', (event) => {
    event.preventDefault();
    window.clearTimeout(timer);
    void load(true);
  });
  account.addEventListener('change', () => void load(true));
  archived.addEventListener('change', () => void load(true));
  clear.addEventListener('click', () => {
    window.clearTimeout(timer);
    search.value = '';
    account.value = '';
    archived.checked = false;
    search.focus();
    void load(true);
  });

  presentDialog(dialog, search, returnTo);
  void load(true);
  return dialog;
}

/**
 * 2.40 (spec 025): builds and opens *Deleted channels* — the channels in the trash the person may restore (their admins
 * and the scope's moderators), newest deletion first, each with the date it can be restored until and **Restore**. A
 * restored channel leaves the list; its new name is said when the old one was taken meanwhile.
 *
 * @param host The dock.
 * @param returnTo Element focused again when the dialog closes.
 * @param restored Called after a restore (the dock refreshes its list).
 * @returns The open dialog.
 */
export async function openDeletedChannels(host: ChannelsHost, returnTo: HTMLElement | null, restored: () => void = () => undefined): Promise<HTMLDialogElement> {
  const id = `nowo-chat-trash-${Date.now()}`;
  const title = h('h2', { class: 'nowo-chat-channel__title', id: `${id}-title`, text: t(host.i18n, 'channel_trash') });
  const list = h('ul', { class: 'nowo-chat-channel__explore', role: 'list', 'data-part': 'channel-trash-list', 'aria-labelledby': title.id });
  const status = h('p', { class: 'nowo-chat-channel__status', role: 'status', 'data-part': 'channel-status' });
  const close = h('button', { type: 'button', class: 'nowo-chat-channel__cancel', 'data-part': 'dialog-cancel', text: t(host.i18n, 'close') });
  const cross = h('button', { type: 'button', class: 'nowo-chat-icon-btn nowo-chat-dialog__close', 'data-part': 'channel-close', 'aria-label': t(host.i18n, 'close'), title: t(host.i18n, 'close') }, h('span', { 'aria-hidden': 'true', text: '×' }));
  const dialog = h(
    'dialog',
    { class: 'nowo-chat-dialog nowo-chat-dialog--md nowo-chat-channel', 'aria-labelledby': title.id, closedby: 'any', 'data-part': 'channel-trash-dialog' },
    h('header', { class: 'nowo-chat-dialog__header' }, title, cross),
    h('div', { class: 'nowo-chat-dialog__body' }, list, status),
    h('footer', { class: 'nowo-chat-dialog__footer nowo-chat-channel__actions' }, close),
  );
  const empty = (): void => {
    if (list.childElementCount === 0) {
      list.replaceChildren(h('li', { class: 'nowo-chat-channel__hint', 'data-part': 'channel-trash-empty', text: t(host.i18n, 'channel_trash_empty') }));
    }
  };
  const row = (channel: TrashedChannel): HTMLElement => {
    const until = new Date(channel.purgeAt).toLocaleDateString(host.locale, { dateStyle: 'medium' });
    const head = h('p', { class: 'nowo-chat-channel__explore-head' }, h('span', { class: 'nowo-chat-channel__explore-name', text: `#${channel.name}` }));
    if (channel.visibility === 'private') {
      head.append(h('span', { class: 'nowo-chat-channel__badge', 'data-part': 'channel-badge-private', text: t(host.i18n, 'channel_private_badge') }));
    }
    const restore = h('button', { type: 'button', class: 'nowo-chat-channel__submit', 'data-part': 'channel-restore', 'aria-label': t(host.i18n, 'channel_restore_label', { name: channel.name }), text: t(host.i18n, 'channel_restore') });
    const item = h('li', { class: 'nowo-chat-channel__explore-row', 'data-part': 'channel-trash-row' }, head, h('p', { class: 'nowo-chat-channel__hint', text: t(host.i18n, 'channel_trash_until', { date: until }) }), restore);
    restore.addEventListener('click', () => {
      const url = host.endpoints.restore;
      if (url === undefined) {
        return;
      }
      restore.disabled = true;
      status.textContent = '';
      host.api
        .channelWrite<{ channel: ChannelView; renamed: boolean }>('POST', channelUrl(url, channel.uuid), {})
        .then((answer) => {
          item.remove();
          status.textContent = t(host.i18n, answer.renamed ? 'channel_restored_renamed' : 'channel_restored', { name: answer.channel.name });
          empty();
          close.focus();
          restored();
        })
        .catch((error: unknown) => {
          status.textContent = channelError(host.i18n, error);
          restore.disabled = false;
        });
    });
    return item;
  };
  presentDialog(dialog, close, returnTo);
  try {
    const page = await host.api.channelRead<{ channels: TrashedChannel[] }>(host.endpoints.trash ?? '');
    list.replaceChildren(...page.channels.map(row));
    empty();
  } catch (error) {
    status.textContent = channelError(host.i18n, error);
  }
  return dialog;
}
