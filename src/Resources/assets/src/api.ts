/** Chat JSON API client. Every call stays on the page (fetch) — nothing navigates or reloads. */
import { clearChatStorage } from './state';
import type { AttachmentPreview, AttachmentStub, CardActionOption, CardActionTarget, LinkUnfurl, SharedFilesPage, AutoReply, ChatConfig, ChatMessage, ChatPrefs, ChatStatus, Contact, ConversationList, ConversationSlots, ConversationSummary, ForwardTarget, LinkPreview, LinksPage, Member, MessageInfo, MessageRevision, OwnStatus, PeerStatus, PinnedLink, PinnedLinksState, QuickReply, Reactions, Reader, Reference, ReferenceType, SidebarSection, SidebarState, SupportContext, SupportStatus, SupportTicket, ThreadPage, ThreadReplyExtra, ThreadSummary } from './types';

/** Error of a chat API call that answered with a non-2xx status (the HTTP status and the JSON `error` code). */
export class ChatApiError extends Error {
  readonly status: number;
  readonly code: string;
  /** Text for the person from the JSON body (`message`), when the server gave one; printed as text, never as HTML. */
  readonly reason: string;
  /** 1.26.1: seconds from the `Retry-After` header (a 429), or null without a usable one. */
  readonly retryAfter: number | null;
  /** 1.36: index of the refused target of a forward (`forward_forbidden`), or null. */
  readonly target: number | null;
  /** 2.39: the other fields of the error body (`similarTo`, `archived` of a `name_taken` …). */
  readonly details: Record<string, unknown>;

  /**
   * Creates the error; its message is the error code.
   *
   * @param status HTTP status of the response (401, 403, 422, 429…).
   * @param code Machine-readable error code from the JSON body (`error`), or "error" when it has none.
   * @param reason Text for the person from the JSON body (`message`).
   * @param retryAfter Seconds from the `Retry-After` header, or null.
   * @param target 1.36: index of the refused target of a forward, or null.
   * @param details 2.39: the other fields of the error body.
   */
  constructor(status: number, code: string, reason = '', retryAfter: number | null = null, target: number | null = null, details: Record<string, unknown> = {}) {
    super(code);
    this.details = details;
    this.status = status;
    this.code = code;
    this.reason = reason;
    this.retryAfter = retryAfter;
    this.target = target;
  }
}

/**
 * What to tell the person when the host refused to open a channel (1.21, ChatChannelOpeningEvent).
 *
 * @param error What the API call threw.
 * @returns The host's reason; null for any other error, or a refusal without a reason.
 */
export function channelDeniedReason(error: unknown): string | null {
  return error instanceof ChatApiError && error.code === 'channel_denied' && error.reason !== '' ? error.reason : null;
}

/**
 * Whether an API call failed because the server refused the page's CSRF token.
 *
 * @param error What the call threw.
 * @returns True for a 403 `invalid_csrf`.
 */
function isCsrfRefusal(error: unknown): boolean {
  return error instanceof ChatApiError && error.status === 403 && error.code === 'invalid_csrf';
}

/** What the client tells the dock that owns it (since 1.22.1). */
export interface ChatApiHooks {
  /**
   * The server refused the page's CSRF token (403 `invalid_csrf`) and no fresh token could be had (1.26: the session's
   * current token is fetched once first; see ChatApi), so no later write can succeed. Called once.
   */
  onCsrfRejected?: () => void;
}

/** Thin client of the bundle JSON endpoints: same-origin credentials, CSRF header on writes, typed answers. */
export class ChatApi {
  private readonly config: ChatConfig;
  private readonly hooks: ChatApiHooks;
  /** Since 1.22.1: the token was refused for good; later writes fail at once instead of sending a request bound to fail. */
  private csrfRejected = false;
  /** 1.26: the token refresh in flight, shared by every write the server refused meanwhile. */
  private refreshing: Promise<boolean> | null = null;

  /**
   * Creates the client for one dock configuration.
   *
   * @param config Dock configuration (endpoint URLs and the CSRF token).
   * @param hooks What to tell the dock (a refused CSRF token).
   */
  constructor(config: ChatConfig, hooks: ChatApiHooks = {}) {
    this.config = config;
    this.hooks = hooks;
  }

  /**
   * The caller's conversation list and the total unread count.
   *
   * @returns The conversation summaries and the unread total.
   */
  async conversations(archived = false): Promise<ConversationList> {
    return this.get(archived ? `${this.config.endpoints.conversations}?archived=1` : this.config.endpoints.conversations);
  }

  /**
   * 1.25: the host sections of the sidebar (`GET sidebar.endpoint`).
   *
   * @returns The sections, ordered by position (none without an endpoint).
   */
  async sidebar(): Promise<SidebarSection[]> {
    return (await this.sidebarAnswer()).sections;
  }

  /**
   * 2.26: the whole sidebar answer — the sections and, with `state_storage: person`, the person's stored state.
   *
   * @returns The sections (none without an endpoint) and the state when the server sent one.
   */
  async sidebarAnswer(): Promise<{ sections: SidebarSection[]; state?: SidebarState }> {
    const endpoint = this.config.sidebar?.endpoint ?? null;
    if (endpoint === null) {
      return { sections: [] };
    }
    return this.get<{ sections: SidebarSection[]; state?: SidebarState }>(endpoint);
  }

  /**
   * 2.26 (`state_storage: person`): stores the folds sent (merged over the stored ones) and the Recent / Unread choice.
   *
   * @param changed The keys that changed, and the mode when it changed.
   * @returns The stored state.
   */
  async saveSidebarState(changed: Partial<SidebarState>): Promise<SidebarState> {
    const endpoint = this.config.sidebar?.stateEndpoint;
    if (endpoint === undefined) {
      throw new ChatApiError(404, 'not_found');
    }
    return (await this.request<{ state: SidebarState }>('PATCH', endpoint, changed)).state;
  }

  /**
   * Closes (archives) a conversation in the user's list, or reopens it (1.10).
   *
   * @param uuid Conversation uuid.
   * @param archived True to close, false to reopen.
   */
  async archive(uuid: string, archived: boolean): Promise<void> {
    await this.request(archived ? 'POST' : 'DELETE', this.url('archive', uuid), {});
  }

  /**
   * Mutes the conversation for the user until they unmute it, or unmutes it (1.24).
   *
   * @param uuid Conversation uuid.
   * @param muted True to mute, false to unmute.
   * @returns The end of the mute (ISO 8601), or null when unmuted.
   */
  async mute(uuid: string, muted: boolean): Promise<string | null> {
    return (await this.request<{ mutedUntil: string | null }>(muted ? 'POST' : 'DELETE', this.url('mute', uuid), {})).mutedUntil;
  }

  /**
   * Saves the automatic reply (1.11).
   *
   * @param reply The automatic reply.
   * @returns The stored automatic reply.
   */
  async saveAutoReply(reply: AutoReply): Promise<AutoReply> {
    return (await this.post<{ autoReply: AutoReply }>(this.config.endpoints.autoReply ?? '', reply)).autoReply;
  }

  /**
   * The user's quick replies (1.11).
   *
   * @returns The snippets, by title.
   */
  async quickReplies(): Promise<QuickReply[]> {
    return (await this.get<{ quickReplies: QuickReply[] }>(this.config.endpoints.quickReplies ?? '')).quickReplies;
  }

  /**
   * Saves a new quick reply.
   *
   * @param title Title.
   * @param body Text.
   * @returns The snippet.
   */
  async createQuickReply(title: string, body: string): Promise<QuickReply> {
    return (await this.post<{ quickReply: QuickReply }>(this.config.endpoints.quickReplies ?? '', { title, body })).quickReply;
  }

  /**
   * Changes a quick reply.
   *
   * @param id Snippet id.
   * @param title Title.
   * @param body Text.
   * @returns The snippet.
   */
  async updateQuickReply(id: number, title: string, body: string): Promise<QuickReply> {
    return (await this.request<{ quickReply: QuickReply }>('PATCH', `${this.config.endpoints.quickReplies ?? ''}/${id}`, { title, body })).quickReply;
  }

  /**
   * Deletes a quick reply.
   *
   * @param id Snippet id.
   */
  async deleteQuickReply(id: number): Promise<void> {
    await this.request('DELETE', `${this.config.endpoints.quickReplies ?? ''}/${id}`, {});
  }

  /**
   * Pinned messages of a conversation, latest pin first, and whether the user may pin (1.10).
   *
   * @param uuid Conversation uuid.
   * @returns The pins and the permission.
   */
  async pins(uuid: string): Promise<{ pins: ChatMessage[]; canPin: boolean }> {
    return this.get(this.url('pins', uuid));
  }

  /**
   * Pins a message, or unpins it (1.10).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @param pinned True to pin, false to unpin.
   * @returns The pins after the change.
   */
  async pin(uuid: string, messageUuid: string, pinned: boolean): Promise<{ pins: ChatMessage[]; canPin: boolean }> {
    return this.request(pinned ? 'POST' : 'DELETE', this.messageUrl('pin', uuid, messageUuid), {});
  }

  /**
   * 1.33: the address of a message (the full-page chat scrolled to it), for its "Copy link" menu item. The server
   * answers a root-relative path (it never builds a URL from the `Host` header); the page's own origin is prefixed here.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The absolute URL on the page's origin.
   * @throws ChatApiError When the answer is not a root-relative path.
   */
  async messageLink(uuid: string, messageUuid: string): Promise<string> {
    const { path } = await this.request<{ path: string }>('POST', this.messageUrl('messageLink', uuid, messageUuid), {});
    if (typeof path !== 'string' || !/^\/(?![/\\])/.test(path)) {
      throw new ChatApiError(500, 'invalid_response');
    }
    return `${window.location.origin}${path}`;
  }

  /**
   * 1.35: "Mark unread from here": the read marker moves to just before the message.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The read marker now (null: nothing read).
   */
  async markUnread(uuid: string, messageUuid: string): Promise<number | null> {
    return (await this.request<{ readUpTo: number | null }>('POST', this.messageUrl('unread', uuid, messageUuid), {})).readUpTo;
  }

  /**
   * 1.35: saves (or unsaves) a message for later.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @param saved True to save, false to unsave.
   * @returns Whether it is saved now.
   */
  async setSaved(uuid: string, messageUuid: string, saved: boolean): Promise<boolean> {
    return (await this.request<{ saved: boolean }>(saved ? 'PUT' : 'DELETE', this.messageUrl('save', uuid, messageUuid), {})).saved;
  }

  /**
   * 1.35: message info (readers, read times, edit time).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The info.
   */
  async messageInfo(uuid: string, messageUuid: string): Promise<MessageInfo> {
    return this.get(this.messageUrl('info', uuid, messageUuid));
  }

  /**
   * 1.36: the conversations (and, with a query, people) the viewer may forward to.
   *
   * @param query Name filter ('' for the viewer's conversations).
   * @returns The targets.
   */
  async forwardTargets(query: string): Promise<ForwardTarget[]> {
    const q = query.trim();
    const url = this.config.endpoints.forwardTargets ?? '';
    return (await this.get<{ targets: ForwardTarget[] }>(q === '' ? url : `${url}?${new URLSearchParams({ q }).toString()}`)).targets;
  }

  /**
   * 1.36: forwards a message (all targets or none). The key makes a resend after a lost answer one forward.
   *
   * @param uuid Conversation uuid of the message.
   * @param messageUuid Message uuid.
   * @param targets `{conversationUuid}` or `{contactUuid}` each.
   * @param comment Text posted first in each target ('' for none).
   * @param key The `Idempotency-Key`.
   * @returns The forwarded copies with their conversations.
   */
  async forward(uuid: string, messageUuid: string, targets: ({ conversationUuid: string } | { contactUuid: string })[], comment: string, key: string): Promise<{ conversationUuid: string; message: ChatMessage }[]> {
    return (await this.request<{ messages: { conversationUuid: string; message: ChatMessage }[] }>('POST', this.messageUrl('forward', uuid, messageUuid), comment.trim() === '' ? { targets } : { targets, comment }, { 'Idempotency-Key': key })).messages;
  }

  /**
   * 1.36: a page of the message's thread.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid The root (or a reply).
   * @param cursor `before`: older replies; `after`: only newer ones.
   * @returns The page.
   */
  async thread(uuid: string, messageUuid: string, cursor: { before?: number; after?: number } = {}): Promise<ThreadPage> {
    const params = new URLSearchParams();
    if (cursor.before !== undefined) {
      params.set('before', String(cursor.before));
    }
    if (cursor.after !== undefined) {
      params.set('after', String(cursor.after));
    }
    const query = params.toString();
    const url = this.messageUrl('thread', uuid, messageUuid);
    return this.get(query === '' ? url : `${url}?${query}`);
  }

  /**
   * 1.36: replies in the message's thread. The key makes a resend after a lost answer one reply.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid The root.
   * @param body Reply text.
   * @param key The `Idempotency-Key`.
   * @param extra 2.42 (spec 027): the reply's files (draft uuids) and whether it is also sent to the conversation.
   * @returns The reply and its root.
   */
  async threadReply(uuid: string, messageUuid: string, body: string, key: string, extra: ThreadReplyExtra = {}): Promise<{ message: ChatMessage; root: ChatMessage }> {
    return this.request(
      'POST',
      this.messageUrl('thread', uuid, messageUuid),
      { body, ...((extra.attachments ?? []).length > 0 ? { attachments: extra.attachments } : {}), ...(extra.broadcast === true ? { broadcast: true } : {}) },
      { 'Idempotency-Key': key },
    );
  }

  /**
   * 1.36: moves the viewer's read cursor of a thread.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid The root.
   * @param messageId The newest reply read.
   */
  async threadRead(uuid: string, messageUuid: string, messageId: number): Promise<void> {
    await this.request('POST', this.messageUrl('threadRead', uuid, messageUuid), { messageId });
  }

  /**
   * 1.36: the previous texts of an edited message (author and moderators).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The previous texts, newest first.
   */
  async revisions(uuid: string, messageUuid: string): Promise<MessageRevision[]> {
    return (await this.get<{ revisions: MessageRevision[] }>(this.messageUrl('revisions', uuid, messageUuid))).revisions;
  }

  /**
   * Pinned links of a conversation, oldest first, whether the viewer may manage them and the limit (1.19).
   *
   * @param uuid Conversation uuid.
   * @returns The pinned links state.
   */
  async pinnedLinks(uuid: string): Promise<PinnedLinksState> {
    return this.get(this.url('pinnedLinks', uuid));
  }

  /**
   * Pins a link to a conversation.
   *
   * @param uuid Conversation uuid.
   * @param url The link (http(s) URL).
   * @param title Optional title (null or "": none).
   * @returns The new link and the pinned links after the change.
   */
  async addPinnedLink(uuid: string, url: string, title: string | null): Promise<PinnedLinksState & { link: PinnedLink }> {
    return this.post(this.url('pinnedLinks', uuid), { url, title: title === '' ? null : title });
  }

  /**
   * Changes a pinned link.
   *
   * @param uuid Conversation uuid.
   * @param linkUuid Pinned link uuid.
   * @param url The link.
   * @param title Optional title (null or "": none).
   * @returns The link and the pinned links after the change.
   */
  async updatePinnedLink(uuid: string, linkUuid: string, url: string, title: string | null): Promise<PinnedLinksState & { link: PinnedLink }> {
    return this.request('PATCH', this.linkUrl(uuid, linkUuid), { url, title: title === '' ? null : title });
  }

  /**
   * Unpins a link.
   *
   * @param uuid Conversation uuid.
   * @param linkUuid Pinned link uuid.
   * @returns The pinned links after the change.
   */
  async removePinnedLink(uuid: string, linkUuid: string): Promise<PinnedLinksState> {
    return this.request('DELETE', this.linkUrl(uuid, linkUuid), {});
  }

  /**
   * The links panel: pinned links (first page only) and links shared in messages, newest first (1.19).
   *
   * @param uuid Conversation uuid.
   * @param filter `q` text search, `provider` key (or `other`), `before` paging cursor (`next` of the previous page).
   * @returns One page.
   */
  async links(uuid: string, filter: { q?: string; provider?: string; before?: number | null } = {}): Promise<LinksPage> {
    const params = new URLSearchParams();
    if (filter.q !== undefined && filter.q.trim() !== '') {
      params.set('q', filter.q.trim());
    }
    if (filter.provider !== undefined && filter.provider !== '') {
      params.set('provider', filter.provider);
    }
    if (filter.before !== undefined && filter.before !== null) {
      params.set('before', String(filter.before));
    }
    const query = params.toString();
    return this.get(`${this.url('links', uuid)}${query === '' ? '' : `?${query}`}`);
  }

  /**
   * Closes every conversation of the list without unread messages (1.10).
   *
   * @returns How many were closed.
   */
  async archiveRead(): Promise<number> {
    return (await this.post<{ archived: number }>(this.config.endpoints.archiveRead ?? '', {})).archived;
  }

  /**
   * One conversation summary (e.g. a window restored from another tab or a push link).
   *
   * @param uuid Conversation uuid.
   * @returns The conversation summary.
   */
  async conversation(uuid: string): Promise<ConversationSummary> {
    return (await this.get<{ conversation: ConversationSummary }>(this.url('conversation', uuid))).conversation;
  }

  /**
   * People the caller may start a direct conversation with (the application's directory).
   *
   * @param query Search text ("" for the default suggestions).
   * @returns The matching contacts.
   */
  async contacts(query: string): Promise<Contact[]> {
    const url = `${this.config.endpoints.contacts}?q=${encodeURIComponent(query)}`;
    return (await this.get<{ contacts: Contact[] }>(url)).contacts;
  }

  /**
   * Members of a conversation the caller may @mention (filtered by name on the server, at most 20).
   *
   * @param uuid Conversation uuid.
   * @param query Text typed after `@` ("" for the first members).
   * @returns The matching members.
   */
  async members(uuid: string, query: string): Promise<Member[]> {
    return (await this.get<{ members: Member[] }>(`${this.url('members', uuid)}?q=${encodeURIComponent(query)}`)).members;
  }

  /**
   * `/` commands offered in a conversation (no `type`), or the #references matching a query (a type key, or `*`
   * for every offered type). The server offers only what everyone in the conversation may open.
   *
   * @param uuid Conversation uuid.
   * @param type Type key, `*`, or "" for the commands.
   * @param query Search text.
   * @returns The commands and the matching items.
   */
  async references(uuid: string, type: string, query: string): Promise<{ types: ReferenceType[]; references: Reference[] }> {
    return this.get<{ types: ReferenceType[]; references: Reference[] }>(`${this.url('references', uuid)}?type=${encodeURIComponent(type)}&q=${encodeURIComponent(query)}`);
  }

  /**
   * 2.6 (spec 259): the card types, composer actions and message menu slots of a conversation.
   *
   * @param uuid Conversation uuid.
   * @returns The slots (empty lists when the dock has no `slots` settings).
   */
  async slots(uuid: string): Promise<ConversationSlots> {
    const endpoint = this.config.slots?.endpoint;
    if (endpoint === undefined) {
      return { cardTypes: [], composerActions: [], menuSlots: [] };
    }
    return this.get<ConversationSlots>(endpoint.replace('__uuid__', encodeURIComponent(uuid)));
  }

  /**
   * 2.6 (spec 259): one card as the caller sees it in a conversation (the composer chip).
   *
   * @param uuid Conversation uuid.
   * @param type Card type.
   * @param id Card id.
   * @returns The card, or null when it is not available to the caller.
   */
  async card(uuid: string, type: string, id: string): Promise<Reference | null> {
    const pattern = this.config.slots?.card;
    if (pattern === undefined) {
      return null;
    }
    try {
      return (await this.get<{ card: Reference }>(pattern.replace('__uuid__', encodeURIComponent(uuid)).replace('__type__', encodeURIComponent(type)).replace('__id__', encodeURIComponent(id)))).card;
    } catch (error) {
      if (error instanceof ChatApiError && error.status === 404) {
        return null;
      }
      throw error;
    }
  }

  /**
   * 2.16 (Beacon spec 275): the options of a card's `select` action for the caller.
   *
   * @param target Conversation, message, card type, card id and action key.
   * @returns The options (plain text).
   */
  async cardActionOptions(target: CardActionTarget): Promise<CardActionOption[]> {
    return (await this.get<{ options: CardActionOption[] }>(this.cardActionUrl('options', target))).options;
  }

  /**
   * 2.16 (Beacon spec 275): runs a card's `post` action (`value` null) or `select` action, once per `Idempotency-Key`.
   *
   * @param target Conversation, message, card type, card id and action key.
   * @param value The chosen option; null for `post`.
   * @param key The `Idempotency-Key` (the same one on a retry).
   * @returns The notice for the caller and whether an earlier request with the key ran it.
   */
  async runCardAction(target: CardActionTarget, value: string | null, key: string): Promise<{ notice: string; replayed: boolean }> {
    return this.request('POST', this.cardActionUrl('run', target), value === null ? {} : { value }, { 'Idempotency-Key': key });
  }

  private cardActionUrl(kind: 'run' | 'options', target: CardActionTarget): string {
    const pattern = this.config.cardActions?.[kind] ?? '';
    return pattern
      .replace('__uuid__', encodeURIComponent(target.conversation))
      .replace('__message__', encodeURIComponent(target.message))
      .replace('__type__', encodeURIComponent(target.type))
      .replace('__id__', encodeURIComponent(target.id))
      .replace('__action__', encodeURIComponent(target.action));
  }

  /**
   * One message as the caller sees it (its #reference cards resolved for the caller).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The message.
   */
  async message(uuid: string, messageUuid: string): Promise<ChatMessage> {
    return (await this.get<{ message: ChatMessage }>(this.messageUrl('message', uuid, messageUuid))).message;
  }

  /**
   * Opens (or creates) the direct conversation with a person.
   *
   * @param userUuid Public id (uuid) of the other user.
   * @returns The direct conversation summary.
   */
  async openDirect(userUuid: string): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.config.endpoints.direct, { userUuid })).conversation;
  }

  /**
   * Opens (or creates) a channel conversation.
   *
   * @param channelKey Channel key (e.g. "project:<id>").
   * @returns The channel conversation summary.
   */
  async openChannel(channelKey: string): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.config.endpoints.channel, { channelKey })).conversation;
  }

  /**
   * Opens the caller's support conversation with the administrators.
   *
   * @param context Optional page the request comes from (url / label), shown to the agents.
   * @returns The support conversation summary.
   */
  async openSupport(context?: SupportContext): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.config.endpoints.support, context === undefined ? {} : { context })).conversation;
  }

  /**
   * One page of messages of a conversation (newest page by default).
   *
   * @param uuid Conversation uuid.
   * @param cursor `before`: older page before this message id; `after`: only messages newer than this id.
   * @returns The messages, whether older ones exist, the caller's read cursor and the other readers.
   */
  async messages(
    uuid: string,
    cursor: { before?: number; after?: number } = {},
  ): Promise<{ messages: ChatMessage[]; hasMore: boolean; readUpTo: number | null; readers: Reader[]; saved?: string[]; threads?: Record<string, ThreadSummary> }> {
    const params = new URLSearchParams();
    if (cursor.before !== undefined) {
      params.set('before', String(cursor.before));
    }
    if (cursor.after !== undefined) {
      params.set('after', String(cursor.after));
    }
    const query = params.toString();
    return this.get(`${this.url('messages', uuid)}${query === '' ? '' : `?${query}`}`);
  }

  /**
   * Sends a text message.
   *
   * @param uuid Conversation uuid.
   * @param body Message text (Markdown subset, rendered by the server).
   * @returns The stored message.
   */
  async send(uuid: string, body: string, attachments: string[] = []): Promise<ChatMessage> {
    // 2.7: `attachments` only when there are files (a 2.6 server keeps its body shape).
    return (await this.post<{ message: ChatMessage }>(this.url('messages', uuid), attachments.length > 0 ? { body, attachments } : { body })).message;
  }

  /**
   * 2.7 (spec 259): uploads one file as a draft of the caller (scanned before it can be sent).
   *
   * @param uuid Conversation uuid.
   * @param file The file.
   * @param key Idempotency-Key (a retry answers the first upload).
   * @returns The draft.
   */
  async uploadAttachment(uuid: string, file: File, key: string): Promise<AttachmentStub> {
    const form = new FormData();
    form.append('file', file, file.name);
    return (await this.request<{ attachment: AttachmentStub }>('POST', this.attachmentUrl('upload', uuid), form, { 'Idempotency-Key': key })).attachment;
  }

  /**
   * 2.7: the caller's drafts of a conversation (their states).
   *
   * @param uuid Conversation uuid.
   * @returns The drafts.
   */
  async attachmentDrafts(uuid: string): Promise<AttachmentStub[]> {
    return (await this.get<{ attachments: AttachmentStub[] }>(this.attachmentUrl('drafts', uuid))).attachments;
  }

  /**
   * 2.7: one file with a fresh download URL signed for the caller (null while it is not clean).
   *
   * @param uuid Attachment uuid.
   * @returns The file and its URL.
   */
  async attachment(uuid: string): Promise<{ attachment: AttachmentStub; url: string | null }> {
    return this.get(this.attachmentUrl('attachment', uuid));
  }

  /**
   * 2.7: removes a draft, or a file of a message the caller may delete.
   *
   * @param uuid Attachment uuid.
   */
  async removeAttachment(uuid: string): Promise<void> {
    await this.request('DELETE', this.attachmentUrl('attachment', uuid), {});
  }

  /**
   * 2.12: the previews of files of a message list, signed for the caller (files without one are absent).
   *
   * @param uuids Attachment uuids (at most 50).
   * @returns Previews keyed by attachment uuid.
   */
  async attachmentPreviews(uuids: string[]): Promise<Record<string, AttachmentPreview>> {
    const endpoint = this.config.attachments?.previews ?? '';
    if (endpoint === '' || uuids.length === 0) {
      return {};
    }
    const { previews } = await this.get<{ previews: Record<string, AttachmentPreview> }>(`${endpoint}?uuids=${uuids.slice(0, 50).map(encodeURIComponent).join(',')}`);
    return previews;
  }

  /**
   * 2.12: one page of the files shared in a conversation.
   *
   * @param uuid Conversation uuid.
   * @param filter Kind and the previous page's cursor.
   * @returns The page.
   */
  async sharedFiles(uuid: string, filter: { kind?: string; cursor?: string | null } = {}): Promise<SharedFilesPage> {
    const params = new URLSearchParams();
    if ((filter.kind ?? '') !== '') {
      params.set('kind', filter.kind ?? '');
    }
    if ((filter.cursor ?? null) !== null) {
      params.set('cursor', filter.cursor ?? '');
    }
    const query = params.toString();
    const url = (this.config.attachments?.files ?? '').replace('__uuid__', encodeURIComponent(uuid));
    return this.get(`${url}${query === '' ? '' : `?${query}`}`);
  }

  /**
   * 2.12: the link cards of messages of a conversation.
   *
   * @param uuid Conversation uuid.
   * @param messageUuids Message uuids (at most 50).
   * @returns Cards keyed by message uuid.
   */
  async unfurls(uuid: string, messageUuids: string[]): Promise<Record<string, LinkUnfurl[]>> {
    const endpoint = (this.config.unfurls?.cards ?? '').replace('__uuid__', encodeURIComponent(uuid));
    if (endpoint === '' || messageUuids.length === 0) {
      return {};
    }
    const { unfurls } = await this.get<{ unfurls: Record<string, LinkUnfurl[]> }>(`${endpoint}?messages=${messageUuids.slice(0, 50).map(encodeURIComponent).join(',')}`);
    return unfurls;
  }

  /**
   * 2.12: *Remove preview* of the caller's message.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   */
  async removeUnfurls(uuid: string, messageUuid: string): Promise<void> {
    await this.request('DELETE', (this.config.unfurls?.remove ?? '').replace('__uuid__', encodeURIComponent(uuid)).replace('__message__', encodeURIComponent(messageUuid)), {});
  }

  /** 2.7: an attachment endpoint with `__uuid__` replaced ('' while attachments are off). */
  private attachmentUrl(kind: 'upload' | 'drafts' | 'attachment', uuid: string): string {
    return (this.config.attachments?.[kind] ?? '').replace('__uuid__', encodeURIComponent(uuid));
  }

  /**
   * Edits one of the caller's messages (within the edit window).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Uuid of the message to edit.
   * @param body New message text.
   * @returns The updated message.
   */
  async edit(uuid: string, messageUuid: string, body: string): Promise<ChatMessage> {
    return (await this.request<{ message: ChatMessage }>('PATCH', this.messageUrl('message', uuid, messageUuid), { body })).message;
  }

  /**
   * Deletes a message (own message, or moderation by an agent).
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Uuid of the message to delete.
   * @returns The message as a tombstone.
   */
  async remove(uuid: string, messageUuid: string): Promise<ChatMessage> {
    return (await this.request<{ message: ChatMessage }>('DELETE', this.messageUrl('message', uuid, messageUuid), {})).message;
  }

  /**
   * Toggles the caller's reaction on a message.
   *
   * @param uuid Conversation uuid.
   * @param messageUuid Uuid of the message.
   * @param emoji Reaction emoji (one of the configured reactions).
   * @returns The message reactions after the toggle (emoji → user uuids).
   */
  async react(uuid: string, messageUuid: string, emoji: string): Promise<Reactions> {
    return (await this.post<{ reactions: Reactions }>(this.messageUrl('reactions', uuid, messageUuid), { emoji })).reactions;
  }

  /**
   * Link preview cards the application allows this viewer to see.
   *
   * @param urls Links found in messages (at most ten per call).
   * @returns Previews keyed by URL; links without a preview are absent.
   */
  async linkPreviews(urls: string[]): Promise<Record<string, LinkPreview>> {
    const query = urls.map((url) => `url[]=${encodeURIComponent(url)}`).join('&');
    const { previews } = await this.get<{ previews: Record<string, LinkPreview> | unknown[] }>(`${this.config.endpoints.linkPreviews}?${query}`);
    // PHP encodes an empty map as [].
    return Array.isArray(previews) ? {} : previews;
  }

  /**
   * Moves the caller's read cursor.
   *
   * @param uuid Conversation uuid.
   * @param messageId Id of the newest message the caller has seen.
   */
  async markRead(uuid: string, messageId: number): Promise<void> {
    await this.post(this.url('read', uuid), { messageId });
  }

  /**
   * Tells the other participants that the caller is typing.
   *
   * @param uuid Conversation uuid.
   */
  async typing(uuid: string): Promise<void> {
    await this.post(this.url('typing', uuid), {});
  }

  /**
   * Sends a buzz (direct conversations only, rate limited).
   *
   * @param uuid Conversation uuid.
   * @returns The buzz message.
   */
  async buzz(uuid: string): Promise<ChatMessage> {
    return (await this.post<{ message: ChatMessage }>(this.url('buzz', uuid), {})).message;
  }

  /**
   * Marks a support conversation as resolved (agents only).
   *
   * @param uuid Support conversation uuid.
   * @returns The updated conversation summary.
   */
  async resolve(uuid: string): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.url('resolve', uuid), {})).conversation;
  }

  /**
   * The caller's support tickets, newest activity first.
   *
   * @returns The tickets.
   */
  async supportTickets(): Promise<SupportTicket[]> {
    return (await this.get<{ tickets: SupportTicket[] }>(this.config.endpoints.supportTickets)).tickets;
  }

  /**
   * Chooses the topic of the caller's draft (it becomes a ticket) or, as an agent, changes a ticket's topic.
   *
   * @param uuid Draft or ticket uuid.
   * @param topic Topic key.
   * @returns The updated summary and the bot lines posted.
   */
  async chooseTopic(uuid: string, topic: string): Promise<{ conversation: ConversationSummary; messages: ChatMessage[] }> {
    return this.post(this.url('supportTopic', uuid), { topic });
  }

  /**
   * Continues an earlier ticket; the messages of the draft (if given) move into it.
   *
   * @param uuid Ticket uuid.
   * @param draft Uuid of the caller's draft, or null.
   * @returns The ticket summary.
   */
  async resumeTicket(uuid: string, draft: string | null): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.url('supportResume', uuid), draft === null ? {} : { draft })).conversation;
  }

  /**
   * Changes a ticket's status (the requester may only reopen).
   *
   * @param uuid Ticket uuid.
   * @param status New status.
   * @returns The updated summary.
   */
  async setTicketStatus(uuid: string, status: SupportStatus): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.url('supportStatus', uuid), { status })).conversation;
  }

  /**
   * Assigns a ticket to an agent (agents only).
   *
   * @param uuid Ticket uuid.
   * @param assignee Public id of the agent, or null to unassign.
   * @returns The updated summary.
   */
  async assignTicket(uuid: string, assignee: string | null): Promise<ConversationSummary> {
    return (await this.post<{ conversation: ConversationSummary }>(this.url('supportAssign', uuid), { assignee })).conversation;
  }

  /**
   * Mercure settings for this user: hub URL, short-lived subscriber token and private topic.
   *
   * @returns Whether realtime is enabled, the hub URL, the token, the topic and the token expiry.
   */
  async realtime(): Promise<{ enabled: boolean; hubUrl: string | null; token: string | null; topic: string; expiresAt: string }> {
    return this.get(this.config.endpoints.realtime);
  }

  /**
   * Tab heartbeat (`idle`: no input in any tab for the auto-away delay).
   *
   * @param visible Whether this tab is visible.
   * @param idle Whether the user is idle.
   * @returns Online peers, the status each shows and the user's own status.
   */
  async presence(visible: boolean, idle = false): Promise<{ online: string[]; statuses: Record<string, PeerStatus>; me: OwnStatus | null }> {
    const answer = await this.post<{ online: string[]; statuses?: Record<string, PeerStatus>; me?: OwnStatus }>(this.config.endpoints.presence, { visible, idle });
    return { online: answer.online, statuses: answer.statuses ?? {}, me: answer.me ?? null };
  }

  /**
   * Sets the user's own status.
   *
   * @param status The status, with its optional text / emoji and when it clears (never, 30m, 1h, 2h, 4h, today, week).
   * @returns The stored status.
   */
  async setStatus(status: { status: ChatStatus; text?: string | null; emoji?: string | null; clearAfter?: string }): Promise<OwnStatus> {
    return (await this.post<{ status: OwnStatus }>(this.config.endpoints.status ?? '', status)).status;
  }

  /**
   * Saves one preference.
   *
   * @param key Preference key (ChatUserSettings::PREFERENCE_KEYS).
   * @param value Its new value.
   * @returns Every preference after the change.
   */
  async saveSetting(key: string, value: string | number | boolean): Promise<ChatPrefs> {
    return (await this.post<{ prefs: ChatPrefs }>(this.config.endpoints.settings ?? '', { key, value })).prefs;
  }


  /**
   * Endpoint URL of a conversation action (`__uuid__` replaced).
   *
   * @param kind Endpoint name in the configuration.
   * @param uuid Conversation uuid.
   * @returns The URL.
   */
  private url(
    kind: 'conversation' | 'messages' | 'members' | 'references' | 'read' | 'typing' | 'buzz' | 'resolve' | 'supportTopic' | 'supportResume' | 'supportStatus' | 'supportAssign' | 'archive' | 'pins' | 'pinnedLinks' | 'links' | 'mute',
    uuid: string,
  ): string {
    return (this.config.endpoints[kind] ?? '').replace('__uuid__', encodeURIComponent(uuid));
  }

  /**
   * Endpoint URL of a message action (`__uuid__` and `__message__` replaced).
   *
   * @param kind Endpoint name in the configuration.
   * @param uuid Conversation uuid.
   * @param messageUuid Message uuid.
   * @returns The URL.
   */
  private messageUrl(kind: 'message' | 'reactions' | 'pin' | 'messageLink' | 'unread' | 'info' | 'save' | 'forward' | 'thread' | 'threadRead' | 'revisions', uuid: string, messageUuid: string): string {
    return (this.config.endpoints[kind] ?? '').replace('__uuid__', encodeURIComponent(uuid)).replace('__message__', encodeURIComponent(messageUuid));
  }

  /**
   * Endpoint URL of one pinned link (`__uuid__` and `__link__` replaced).
   *
   * @param uuid Conversation uuid.
   * @param linkUuid Pinned link uuid.
   * @returns The URL.
   */
  private linkUrl(uuid: string, linkUuid: string): string {
    return (this.config.endpoints.pinnedLink ?? '').replace('__uuid__', encodeURIComponent(uuid)).replace('__link__', encodeURIComponent(linkUuid));
  }

  /**
   * GET with same-origin credentials, decoded as JSON.
   *
   * @param url Endpoint URL (with its query string).
   * @returns The decoded payload.
   */
  /**
   * 2.19 (spec 010): a read of the channel routes (`GET`).
   *
   * @param url The route.
   * @returns The decoded answer.
   */
  async channelRead<T>(url: string): Promise<T> {
    return this.get<T>(url);
  }

  /**
   * 2.19: a write of the channel routes, with an optional `Idempotency-Key`.
   *
   * @param method The HTTP method.
   * @param url The route.
   * @param body The JSON body.
   * @param key The `Idempotency-Key`, when the write takes one.
   * @returns The decoded answer.
   */
  async channelWrite<T>(method: 'POST' | 'PATCH' | 'DELETE', url: string, body: unknown, key: string | null = null): Promise<T> {
    return this.request<T>(method, url, body, key === null ? {} : { 'Idempotency-Key': key });
  }

  private async get<T>(url: string): Promise<T> {
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    return this.decode<T>(response);
  }

  /**
   * POST a JSON body (CSRF header included).
   *
   * @param url Endpoint URL.
   * @param body Value sent as JSON.
   * @returns The decoded payload.
   */
  private async post<T>(url: string, body: unknown): Promise<T> {
    return this.request<T>('POST', url, body);
  }

  /**
   * Write request with a JSON body and the CSRF token header.
   *
   * @param method HTTP method.
   * @param url Endpoint URL.
   * @param body Value sent as JSON.
   * @param extra 1.36: more headers (`Idempotency-Key`).
   * @returns The decoded payload.
   */
  private async request<T>(method: 'POST' | 'PATCH' | 'PUT' | 'DELETE', url: string, body: unknown, extra: Record<string, string> = {}): Promise<T> {
    if (this.csrfRejected) {
      throw new ChatApiError(403, 'invalid_csrf');
    }
    let used = this.config.csrf;
    const send = async (): Promise<T> => {
      used = this.config.csrf;
      return this.decode<T>(
        await fetch(url, {
          method,
          credentials: 'same-origin',
          // 2.7: a FormData body (an upload) sets its own multipart Content-Type.
          headers: body instanceof FormData ? { ...extra, Accept: 'application/json', 'X-CSRF-TOKEN': used } : { ...extra, 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': used },
          body: body instanceof FormData ? body : JSON.stringify(body),
        }),
      );
    };
    try {
      return await send();
    } catch (error) {
      if (!isCsrfRefusal(error)) {
        throw error;
      }
      // 1.26: the session lost the page's token (a new sign-in, or a parallel request that saved an older copy of an
      // unlocked session): take the session's current token and send this write once more.
      if (!this.csrfRejected && (await this.refreshCsrf(used))) {
        try {
          return await send();
        } catch (retry) {
          if (!isCsrfRefusal(retry)) {
            throw retry;
          }
        }
      }
      if (!this.csrfRejected) {
        this.csrfRejected = true;
        this.hooks.onCsrfRejected?.();
      }
      throw error;
    }
  }

  /**
   * 1.26: asks the server for the session's current CSRF token (`endpoints.csrf`) and keeps it when it belongs to the
   * same person as the page and differs from the refused one. One request at a time, shared by every write refused
   * meanwhile; a write refused with a token already replaced just retries. False without the endpoint, on any failure,
   * for another person (signed in elsewhere in this browser: the page must be reloaded) or for the same token (rare:
   * Symfony masks every token value differently; the real bound is request(), which retries a write once).
   *
   * @param refused The token the server refused.
   * @returns True when another token is in place.
   */
  private async refreshCsrf(refused: string): Promise<boolean> {
    if (this.config.csrf !== refused) {
      return true;
    }
    const endpoint = this.config.endpoints.csrf;
    if (endpoint === undefined || endpoint === '') {
      return false;
    }
    this.refreshing ??= this.get<{ csrf?: unknown; userUuid?: unknown } | null>(endpoint)
      .then((answer) => {
        const token = answer?.csrf;
        if (typeof token !== 'string' || token === '' || answer?.userUuid !== this.config.userUuid || token === this.config.csrf) {
          return false;
        }
        this.config.csrf = token;
        return true;
      })
      .catch(() => false)
      .finally(() => {
        this.refreshing = null;
      });
    await this.refreshing;
    return this.config.csrf !== refused;
  }

  /**
   * Decodes a JSON answer. A 401 clears the chat storage of this device; any non-2xx status throws (a refused CSRF
   * token is handled by request()).
   *
   * @param response Fetch response.
   * @returns The payload (null when the body is not JSON).
   * @throws ChatApiError When the status is not 2xx (code from the body `error`, else "error").
   */
  private async decode<T>(response: Response): Promise<T> {
    // A firewall that redirects to its login page (302 → HTML 200) means the session is gone too (CHAT-SEC-12).
    if (response.redirected === true) {
      clearChatStorage();
      throw new ChatApiError(401, 'unauthorized');
    }
    let payload: unknown;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }
    if (response.status === 401) {
      // Session gone (timeout, logout elsewhere): drafts, layout and cached threads leave this device (CHAT-SEC-10).
      clearChatStorage();
    }
    if (!response.ok) {
      const code =
        typeof payload === 'object' && payload !== null && 'error' in payload ? String(payload.error) : 'error';
      const reason = typeof payload === 'object' && payload !== null && 'message' in payload && typeof payload.message === 'string' ? payload.message : '';
      // Retry-After in seconds when a host or proxy sends it (an HTTP date counts as unknown).
      const retry = Number(response.headers?.get('Retry-After') ?? '');
      const target = typeof payload === 'object' && payload !== null && 'target' in payload && typeof payload.target === 'number' ? payload.target : null;
      const details: Record<string, unknown> = {};
      if (typeof payload === 'object' && payload !== null) {
        for (const [name, value] of Object.entries(payload)) {
          if (!['ok', 'error', 'message'].includes(name)) {
            details[name] = value;
          }
        }
      }
      throw new ChatApiError(response.status, code, reason, Number.isFinite(retry) && retry > 0 ? retry : null, target, details);
    }
    return payload as T;
  }
}
