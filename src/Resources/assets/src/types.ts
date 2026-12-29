/** Shapes of the chat JSON API (ChatPresenter) and of the dock configuration (`nowo_chat_dock_config()`). */

export type ConversationKind = 'direct' | 'channel' | 'support';

/** Emoji → public ids of the people who reacted with it. */
export type Reactions = Record<string, string[]>;

/** 2.27 (spec 305): one of the person's other web contexts (the host's `contextsFor()` key and label). */
export interface WebContextRef {
  key: string;
  name: string;
}

/** 2.27 (spec 305): unread messages the host's web context hides, in one of the person's other contexts. */
export interface HiddenUnreadContext extends WebContextRef {
  unread: number;
}

/** 2.27 (spec 305): `GET conversations` — the list, its unread total and, with a host web context, what it hides. */
export interface ConversationList {
  conversations: ConversationSummary[];
  unreadTotal: number;
  /** 2.24: conversations with unread messages the host's web context hides (null without one). */
  hiddenUnread?: number | null;
  /** 2.27: their unread messages (not muted), in the person's other contexts; absent without a web context. */
  hiddenUnreadMessages?: number;
  /** 2.27: the same per context, in the host's display order; absent without a web context. */
  hiddenUnreadContexts?: HiddenUnreadContext[];
}

/**
 * 2.27 (spec 305): the detail of the bubbling, cancelable `nowo-chat:web-context-switch` DOM event the "Show" buttons
 * dispatch. The bundle never switches the context itself: the host does (its own header switch). `context` is the key
 * to switch to, or null when the hidden unread messages are in several contexts.
 */
export interface WebContextSwitchDetail {
  context: string | null;
}

export interface ConversationSummary {
  uuid: string;
  kind: ConversationKind;
  title: string;
  subtitle: string;
  initials: string;
  /** 1.16: picture of the person the bubble shows (direct peer, requester for an agent); null: the initials. */
  avatarUrl?: string | null;
  peerUuid: string | null;
  channelKey: string | null;
  supportStatus: SupportStatus | null;
  /** Support only: where the problem was reported from. */
  supportContext?: { url?: string; label?: string } | null;
  /** Support only: the ticket (a draft has a null `number`); null for other kinds. */
  ticket?: SupportTicket | null;
  /** The requester's own draft only: the topic question or "continue or new?", and their earlier tickets. */
  intake?: SupportIntake;
  canSend: boolean;
  peerOnline: boolean;
  /** 1.10: the viewer closed it (listed under the "Closed" filter). */
  archived?: boolean;
  /** Direct only (1.10): what the viewer sees of the other person's status (absent before 1.10 = offline). */
  peerStatus?: VisibleStatus;
  /** Direct only (1.10): the other person's custom status text and emoji. */
  peerStatusText?: string | null;
  peerStatusEmoji?: string | null;
  unread: number;
  lastMessageAt: string | null;
  /** 1.26.1: id of the newest message (null without one; absent from older servers): an open window that lacks it catches up. */
  lastMessageId?: number | null;
  /** 2.39: `system` marks a channel or system line (no author prefix in the list). */
  lastMessage: { preview: string; deleted: boolean; moderated?: boolean; buzz?: boolean; pin?: boolean; system?: boolean; mine: boolean; authorName: string | null } | null;
  /** 1.10: the viewer may pin and unpin messages here. */
  canPin?: boolean;
  /** 1.24: muted for the viewer until then (ISO 8601); null or absent: not muted. */
  mutedUntil?: string | null;
  /** 2.27 (spec 305): with a host web context, the person's other context this conversation is in (null: the current one). */
  outsideContext?: WebContextRef | null;
  /** 2.19 (spec 010): a ChatKit-owned channel (the detail answers it; null or absent otherwise). */
  channel?: ChannelBlock | null;
  /** 2.26: unread mentions of the viewer (with the Mentions filter or the section counts; absent otherwise). */
  mentions?: number;
}

/** 1.29: how an author badge looks (ChatAuthorBadgeVariant). */
export type AuthorBadgeVariant = 'neutral' | 'info' | 'success' | 'warning' | 'agent';

/** 1.29 (Beacon spec 234): a pill next to a message author's name (ChatAuthorBadge). */
export interface AuthorBadge {
  label: string;
  variant: AuthorBadgeVariant;
  title: string | null;
}

export interface ChatMessage {
  id: number;
  /**
   * 2.45: the timeline position (microseconds since the epoch, a JSON integer). Timelines and threads sort by
   * `(sortKey, id)`; absent from an older server: id order.
   */
  sortKey?: number;
  /** 2.45: written by a `merge` / `replace` import: never unread, never "new", its text never edited. */
  history?: boolean;
  uuid: string;
  authorUuid: string | null;
  /** 2.39: null on a channel or system line (`kind: system`). */
  authorName: string | null;
  authorInitials: string;
  /** 1.16: the author's picture; null: the initials. */
  authorAvatarUrl?: string | null;
  /** 1.29: the application's badges of the author (e.g. "Agent"); absent when it has none. Plain text, rendered with textContent. */
  authorBadges?: AuthorBadge[];
  mine: boolean;
  /** `pin` (1.10): "X pinned a message" line (`pinnedMessage` = its uuid). */
  /** `system` (1.24): a line posted by the application (no author), shown centered. */
  /** `card` (2.16): a typed card posted by a bot of the host (`authorBot`; shown with the "Bot" badge). */
  kind: 'text' | 'buzz' | 'bot' | 'pin' | 'auto' | 'system' | 'card';
  /** 2.16: the bot key of a bot card (never a person: no profile, no direct message). */
  authorBot?: string;
  /** 2.16: the card revision of a bot card. */
  cardRevision?: number;
  /** 1.24: the message mentions the whole channel (`channel`) or its online members (`here`). */
  mentionAll?: 'channel' | 'here';
  /** 1.10: pinned to the top of the conversation. */
  pinned?: boolean;
  pinnedMessage?: string | null;
  html: string;
  createdAt: string;
  edited: boolean;
  deleted: boolean;
  moderated: boolean;
  reactions?: Reactions;
  /** Members the message @mentions (public id and the name written in the message). */
  mentions?: MentionRef[];
  /** The viewer is one of them (false in viewer-neutral realtime payloads: use `mentions`). */
  mentionsMe?: boolean;
  /** #references the viewer may open (the editor turns their cards back into tokens). */
  references?: Reference[];
  /** 2.6: the message holds typed cards (it cannot be forwarded in v1). */
  hasCards?: boolean;
  /** 2.7 (spec 259): the message's clean files (present while attachments are on). */
  attachments?: AttachmentStub[];
  /** Viewer-neutral realtime payload: its reference cards are fetched for the viewer (`GET` the message). */
  refsPending?: boolean;
  /** 1.36: a forward: where it came from (`from`/`label` only when the viewer may read the source; else "Forwarded"). */
  forwarded?: { from: 'channel' | 'direct' | 'support' | null; label: string | null };
  /** 1.36: a thread reply: its root's uuid (never shown in the main timeline). */
  threadRootUuid?: string;
  /** 1.36: a thread root: its replies. */
  thread?: { count: number; lastReplyAt: string | null };
  /** 2.42 (spec 027): a thread reply also sent to the conversation: shown in the timeline and in its thread. */
  threadBroadcast?: true;
  /** 2.42 (spec 027): "replied to a thread" of a broadcast reply (absent once it is deleted). */
  threadContext?: ThreadContext;
  /** 2.20 (CK-MCP-ORIGIN): written through an agent (`mcp`, `api`, …); absent when a person typed it. */
  origin?: string;
  /** 2.20: the latest edit was made through an agent; absent otherwise. */
  editedOrigin?: string;
  /** 2.25 (spec 011): written by an import (`source`, `importedAt`); absent on native messages. */
  imported?: { source: string; importedAt: string };
  /** 2.25: a thread root whose original message was not imported; absent otherwise. */
  importPlaceholder?: true;
  /** 2.25: an imported guest author (no account: no uuid, profile or direct message); absent otherwise. */
  authorGuest?: { id: string; source: string };
}

/** 1.36: the viewer's view of a thread on a page (`threads` of `GET …/messages`). */
export interface ThreadSummary {
  count: number;
  lastReplyAt: string | null;
  unread: boolean;
  following: boolean;
  repliers: { uuid: string; name: string; initials: string; avatarUrl: string | null }[];
}

/** 1.36: a page of a thread (`GET …/thread`). */
export interface ThreadPage {
  root: ChatMessage;
  replies: ChatMessage[];
  hasMore: boolean;
  replyCount: number;
  readUpTo: number | null;
  following: boolean;
  /** 2.42 (spec 027): the viewer may also send a reply to the conversation (a hint; the send decides). */
  canBroadcast?: boolean;
}

/** 2.42 (spec 027): what a thread reply carries besides its text. */
export interface ThreadReplyExtra {
  /** Draft uuids (clean files of the viewer in this conversation). */
  attachments?: string[];
  /** Also send the reply to the conversation ("Also send to #channel"). */
  broadcast?: boolean;
}

/** 2.42 (spec 027): the root of a broadcast reply, as the timeline's context line shows it. */
export interface ThreadContext {
  rootUuid: string;
  author: { name: string; publicId: string | null } | null;
  excerpt: string | null;
  deleted: boolean;
  placeholder?: true;
}

/** 1.36: a conversation (or a person for a new direct conversation) the forward picker offers. */
export interface ForwardTarget {
  conversationUuid: string | null;
  contactUuid: string | null;
  kind: 'direct' | 'channel' | 'support';
  title: string;
  initials: string;
  avatarUrl: string | null;
}

/** 1.36: a previous text of an edited message (`GET …/revisions`). */
export interface MessageRevision {
  editedAt: string;
  /** Plain text for the viewer (a #reference the viewer may not open is the neutral placeholder). */
  text: string;
  html: string;
}

/** A #reference the viewer may open: an issue, a task, a project … (ChatReference). */
export interface Reference {
  type: string;
  id: string;
  title: string;
  url: string;
  subtitle: string;
  badge: string;
  tone: string;
  /** 2.6 (spec 259): a typed card (state, facts, actions); absent for references. */
  card?: CardView;
}

/** 2.6 (spec 259): what a typed card adds to its reference (plain text; same-origin URLs). */
export interface CardView {
  state: 'open' | 'locked';
  facts: { label: string; value: string }[];
  actions: { key: string; label: string; kind: string; url: string; dialog: boolean }[];
}

/** 2.6: a card type of the conversation (composer chips, the insert check). */
export interface CardType {
  key: string;
  label: string;
  icon: string;
  secret: boolean;
}

/** 2.6: a host action of the composer. */
export interface ComposerAction {
  key: string;
  label: string;
  icon: string;
  slash: string | null;
  dialogUrl: string;
}

/** 2.6: a host item of the message menu. */
export interface MenuSlot {
  key: string;
  label: string;
  icon: string;
  target: 'message' | 'selection' | 'card';
  cardTypes: string[];
  ownOnly: boolean;
  dialogUrl: string;
}

/** 2.6: what the host adds to one conversation (`GET …/slots`). */
export interface ConversationSlots {
  cardTypes: CardType[];
  composerActions: ComposerAction[];
  menuSlots: MenuSlot[];
}

/** 2.6: the `slots` section of the dock configuration (only with a card, action or slot provider). */
export interface SlotSettings {
  /** `GET` the slots of a conversation (`__uuid__`). */
  endpoint: string;
  /** `GET` one card for the writer (`__uuid__`, `__type__`, `__id__`). */
  card: string;
  /** Id of the host dialog. */
  dialog: string;
  /** UiKit's dialog runtime, loaded by the dock when the page lacks it. */
  dialogRuntime?: string;
}

/** A `/` command: one type of item the conversation may refer to. */
export interface ReferenceType {
  key: string;
  label: string;
  icon: string;
}

/** One @mention of a message: public id and display name. */
export interface MentionRef {
  uuid: string;
  name: string;
}

/** A conversation member offered by the @mention list. */
export interface Member extends MentionRef {
  initials: string;
  /** 1.16: the member's picture; null: the initials. */
  avatarUrl?: string | null;
  /** 1.10: the member's status as the viewer sees it, and their custom status. */
  status?: VisibleStatus;
  statusText?: string | null;
  statusEmoji?: string | null;
}

/** A message typed here and not yet confirmed by the server (optimistic send). */
export interface PendingMessage {
  clientId: string;
  body: string;
  createdAt: string;
  status: 'sending' | 'failed';
  error?: string;
  /** 2.7: the clean drafts sent with it. */
  attachments?: string[];
}

export interface Contact {
  uuid: string;
  name: string;
  email: string | null;
  initials: string;
  /** 1.16: the contact's picture; null: the initials. */
  avatarUrl?: string | null;
  /** Free-form source from the application's directory (`group`, `project`, `search` …). */
  source: string;
  via: string;
}

export type SoundName = 'none' | 'pop' | 'chime' | 'ding' | 'bell' | 'blip' | 'knock' | 'buzz';

/** Events with their own sound (1.10). */
export type SoundEvent = 'message' | 'mention' | 'buzz' | 'support';

/** A status the user picks (1.10); `invisible` shows them offline to everyone. */
export type ChatStatus = 'available' | 'busy' | 'away' | 'dnd' | 'invisible';

/** A status as others see it (invisible people are offline). */
export type VisibleStatus = 'available' | 'busy' | 'away' | 'dnd' | 'offline';

/** The user's own status (ChatUserSettings::statusView()). */
export interface OwnStatus {
  status: ChatStatus;
  text: string | null;
  emoji: string | null;
  /** When it goes back to available (ISO 8601); null = never. */
  expiresAt: string | null;
}

/** The user's automatic reply (1.11). */
export interface AutoReply {
  enabled: boolean;
  text: string;
  /** `status`: while away, busy or in do not disturb; `range`: between `from` and `until`. */
  when: 'status' | 'range';
  from: string | null;
  until: string | null;
  mentions: boolean;
}

/** A saved snippet (1.11). */
export interface QuickReply {
  id: number;
  title: string;
  body: string;
}

/** What others see of someone's status. */
export interface PeerStatus {
  status: VisibleStatus;
  text: string | null;
  emoji: string | null;
}

/** The user's chat preferences (ChatUserSettings::preferences()); fields after `presence` are 1.10. */
export interface ChatPrefs {
  /** Sound of a new message (the 1.x single sound). */
  sound: SoundName;
  buzz: boolean;
  presence: boolean;
  sounds?: Record<SoundEvent, SoundName>;
  /** 0 – 100. */
  volume?: number;
  /** Sounds only while the tab is hidden or unfocused. */
  backgroundOnly?: boolean;
  /** A buzz opens its window (false: it rings and shakes a window already open). */
  buzzOpenWindow?: boolean;
  /** An incoming message opens its window (false: only the badge). */
  openOnMessage?: boolean;
  sendKey?: 'enter' | 'ctrl_enter';
  pushPreview?: boolean;
  push?: boolean;
  emailDigest?: boolean;
  /** 1.35: share read times (reciprocal). */
  shareReadTimes?: boolean;
}

/** 1.35: what the message menu offers (`message_menu`). */
export interface MessageMenuSettings {
  order: string[];
  items: Record<string, boolean>;
  quick: string[];
  picker: boolean;
  /** 2.50 (CK-REACTION-TONES): the picker offers a skin tone (`reaction_skin_tones`). */
  skinTones?: boolean;
  quoteMaxLength: number;
  saveDockEntry: boolean;
  /** 1.36: conversations one forward may go to. */
  forwardMaxTargets?: number;
  /** 1.36: edit history is kept (the info dialog lists the edits). */
  editHistory?: boolean;
  /** 2.42 (spec 027): "Also send to #channel" is offered in the thread pane. */
  threadBroadcast?: boolean;
}

/** 1.35: one person of message info. */
export interface MessageInfoReader {
  uuid: string;
  name: string;
  initials: string;
  avatarUrl: string | null;
  read: boolean;
  readAt: string | null;
}

/** 1.35: message info (`GET …/info`). */
export interface MessageInfo {
  mode: 'people' | 'counts';
  memberCount: number;
  readCount: number;
  readTimes: boolean;
  readers: MessageInfoReader[];
  editedAt: string | null;
  /** 1.36: when the message was edited (edit history on), newest first. */
  edits?: { editedAt: string }[];
}

/** Another participant's read cursor (✓✓ in DMs, "Seen by N" in channels). */
export interface Reader {
  userUuid: string;
  name: string;
  messageId: number;
}

/**
 * 2.4 (`realtime_events: ids`, Q-BD-13): a new or changed message named by its ids only; the dock fetches it through
 * the API for its own user.
 */
export interface MessageIdsEvent {
  type: 'message' | 'message_updated';
  conversationUuid: string;
  messageUuid: string;
  messageId: number;
  deleted: boolean;
  /** A thread reply names its root. */
  threadRootUuid?: string;
}

/** Events on the caller's private topic (ChatNotifier). */
export type RealtimeEvent =
  | { type: 'message'; conversationUuid: string; message: ChatMessage }
  | { type: 'message_updated'; conversationUuid: string; message: ChatMessage }
  | MessageIdsEvent
  /** 2.4 (`realtime_events: ids`): `userName` is left out. */
  | { type: 'read'; conversationUuid: string; userUuid: string; userName?: string; messageId: number }
  | { type: 'typing'; conversationUuid: string; userUuid: string; userName?: string }
  | { type: 'conversation'; conversationUuid: string }
  /** 2.4 (`realtime_events: ids`): `text` and `emoji` are left out. */
  | ({ type: 'status'; userUuid: string } & Pick<PeerStatus, 'status'> & Partial<Pick<PeerStatus, 'text' | 'emoji'>>)
  | { type: 'my_status'; status: OwnStatus }
  | { type: 'prefs'; prefs: ChatPrefs }
  | { type: 'list' }
  | { type: 'pins'; conversationUuid: string }
  | { type: 'links'; conversationUuid: string }
  | { type: 'unread'; conversationUuid: string; readUpTo: number | null }
  | { type: 'saved'; conversationUuid: string; messageUuid: string; saved: boolean }
  | { type: 'thread'; conversationUuid: string; rootUuid: string; replyCount: number; lastReplyAt: string | null }
  /** 2.7 (spec 259): one of the viewer's own attachments changed state (ids and the state only). */
  | { type: 'attachment'; conversationUuid: string; attachmentUuid: string; state: AttachmentState }
  /** 2.40 (spec 025): a channel the person could see was deleted: its window closes and its row leaves the list. */
  | { type: 'channel_deleted'; conversationUuid: string; channelUuid: string }
  /**
   * 2.45 (C3): an import placed history among the conversation's messages (a merge or replace seal, a restore): an open
   * window loads its page again (no notification, no sound).
   */
  | { type: 'chat.history_reloaded'; conversation: string };

/** 2.7 (spec 259): where a file is in its life (readers only ever see `clean`). */
export type AttachmentState = 'uploaded' | 'scanning' | 'clean' | 'blocked' | 'failed';

/** 2.7: a file as the server describes it (no URL: downloads are signed per reader on demand). */
export interface AttachmentStub {
  uuid: string;
  name: string;
  extension: string;
  mediaType: string;
  kind: string;
  size: number;
  state: AttachmentState;
}

/** 2.7: the dock's attachment endpoints (`__uuid__`: conversation, or attachment for `attachment`) and limits. */
export interface AttachmentSettings {
  upload: string;
  drafts: string;
  attachment: string;
  maxBytes: number;
  maxPerMessage: number;
  extensions: string[];
  /** 2.12 (spec 008): previews of a message list (absent before 2.12). */
  previews?: string;
  /** 2.12: the "Files and links" tab (`__uuid__`: conversation; '' or absent while it is off). */
  files?: string;
}

/** 2.12 (spec 008): how a file's preview is shown — a sandboxed frame, or an image with a lightbox. */
export interface AttachmentPreview {
  mode: 'frame' | 'image';
  /** Root-relative URL signed for this reader (short-lived). */
  url: string;
  width: number | null;
  height: number | null;
  expiresAt: string;
}

/** 2.12: a file of the "Files and links" tab. */
export interface SharedFile extends AttachmentStub {
  messageUuid: string | null;
  createdAt: string;
}

/** 2.12: one page of the tab's files. */
export interface SharedFilesPage {
  files: SharedFile[];
  nextCursor: string | null;
}

/** 2.12 (spec 008): the link card of an external link (plain text; the image is a root-relative host URL). */
export interface LinkUnfurl {
  url: string;
  title: string;
  description: string | null;
  siteName: string | null;
  image: { url: string; width: number | null; height: number | null } | null;
}

/** 2.12: the unfurl endpoints (`__uuid__`: conversation, `__message__`: message). */
export interface UnfurlSettings {
  cards: string;
  remove: string;
}

/** 1.17: `hide` (invisible and inert), `inert` (painted, inert) or `none` (1.16 behaviour). */
export type DockOverlayMode = 'hide' | 'inert' | 'none';

/** 2.19 (spec 010): the `channel` block of a ChatKit-owned channel. */
export interface ChannelBlock {
  uuid: string;
  visibility: 'public' | 'private';
  archived: boolean;
  myRole: 'admin' | 'member' | null;
}

/** 2.19: a ChatKit-owned channel as the viewer sees it (`GET channels/{uuid}`). */
export interface ChannelView {
  uuid: string;
  key: string;
  conversationUuid: string;
  name: string;
  description: string | null;
  visibility: 'public' | 'private';
  archived: boolean;
  archivedAt: string | null;
  archivedBy: { name: string } | { moderator: true } | null;
  scope: string;
  version: number;
  membersCount: number;
  myRole: 'admin' | 'member' | null;
  /** 2.22: `makePublic` (absent before 2.22: treated as allowed). */
  /** 2.40: `delete` (into the trash; never for an undeletable channel). */
  permissions: { manage: boolean; archive: boolean; leave: boolean; addMembers: boolean; makePublic?: boolean; delete?: boolean };
}

/**
 * 2.46: a host link of *Channel settings* (`links` of `GET /chat/api/channels/{uuid}`, ChatChannelSettingsLinksInterface):
 * a translated plain-text label, a same-origin path and an icon key. Present only when the host has a provider.
 */
export interface HostLink {
  label: string;
  url: string;
  icon: string;
}

/** 2.19: a person in a channel picker or rule. */
export interface ChannelPerson {
  uuid: string;
  name: string;
  initials: string;
  avatarUrl: string | null;
}

/** 2.19: a group in the two-level picker (a project with roles below it). */
export interface ChannelGroup {
  type: string;
  id: string;
  label: string;
  memberCount: number | null;
  icon: string | null;
  hasChildren: boolean;
  assignable: boolean;
}

/** 2.19: one membership rule of a channel. */
export interface ChannelRule {
  ruleId: string;
  kind: 'user' | 'group';
  role: 'admin' | 'member';
  addedAt: string;
  user?: ChannelPerson | null;
  group?: { type: string; id: string; label: string | null; memberCount: number | null } | null;
}

/** 2.19: the routes of ChatKit-owned channels (`__uuid__` and `__rule__` placeholders). */
export interface ChannelEndpoints {
  scopes: string;
  create: string;
  people: string;
  groups: string;
  channel: string;
  archive: string;
  leave: string;
  members: string;
  member: string;
  role: string;
  /** 2.21: *Explore channels* (`GET`, `?q=&cursor=&limit=`). */
  explore: string;
  /** 2.21: join a channel (`POST`, `__uuid__`). */
  join: string;
  /** 2.40: *Deleted channels* (`GET`, `?scope=&limit=`); the delete is `DELETE` on `channel`. */
  trash?: string;
  /** 2.40: restore a deleted channel (`POST`, `__uuid__`). */
  restore?: string;
}

/** 2.40 (spec 025): a row of *Deleted channels* (`GET channels/trash`). */
export interface TrashedChannel {
  uuid: string;
  name: string;
  visibility: 'public' | 'private';
  scope: string;
  deletedAt: string;
  purgeAt: string;
}

/** 2.21: a row of *Explore channels* (`GET channels`). */
export interface ExploreChannel {
  key: string;
  name: string;
  description: string | null;
  membersCount: number;
  /** Audit ZMH-L1: the count stopped early; `membersCount` is a lower bound (shown as "1000+"). */
  membersCountCapped?: boolean;
  joined: boolean;
  canJoin: boolean;
  uuid: string | null;
  conversationUuid: string | null;
  visibility: 'public' | 'private' | null;
  archived: boolean;
}

export interface ChatConfig {
  /** 2.19 (spec 010): ChatKit-owned channels (absent while `channels.enabled` is false). */
  channels?: { canCreate: boolean; endpoints: ChannelEndpoints; exploreFilterBar?: boolean; trashDays?: number };
  /** 2.26 (`web_ui.list`): absent keeps the 2.25 header and chips. */
  list?: ListSettings;
  /** 2.26 (`web_ui.page.empty_state`): the empty state of the thread column and of the list (absent: off). */
  emptyState?: EmptyStateSettings;
  userUuid: string;
  csrf: string;
  locale: string;
  /** Channel of the page being viewed, offered first in the people picker. */
  contextChannel: { key: string; label: string } | null;
  pollMs: number;
  maxLength: number;
  editWindowSeconds: number;
  reactions: string[];
  /** 1.24: host page to browse or create channels (`web_ui.channels_url`); absent: no link. */
  channelsUrl?: string;
  /** 1.33 (`web_ui.message_context_menu: true`): address of UiKit's js/nowo-ui-context-menu.js, loaded by the dock. */
  contextMenuRuntime?: string;
  endpoints: {
    conversations: string;
    contacts: string;
    direct: string;
    channel: string;
    support: string;
    supportInbox: string;
    /** The caller's tickets. */
    supportTickets: string;
    /** Ticket actions (`__uuid__`): choose the topic, continue, change the status, assign. */
    supportTopic: string;
    supportResume: string;
    supportStatus: string;
    supportAssign: string;
    linkPreviews: string;
    /** Full-page view of a conversation (`__uuid__`). */
    page: string;
    /** `__uuid__` is replaced with the conversation UUID (and `__message__` with a message UUID). */
    conversation: string;
    messages: string;
    /** Members a message may @mention (`__uuid__`). */
    members: string;
    /** `/` commands and #reference search (`__uuid__`). */
    references: string;
    message: string;
    reactions: string;
    read: string;
    typing: string;
    buzz: string;
    resolve: string;
    realtime: string;
    presence: string;
    /** 1.10: set the own status (`POST {status, text, emoji, clearAfter}`). */
    status?: string;
    /** 1.10: save one preference (`POST {key, value}`). */
    settings?: string;
    /** 1.10: close (`POST`) or reopen (`DELETE`) a conversation in the user's list (`__uuid__`). */
    archive?: string;
    /** 1.26: `GET` the session's current CSRF token (a refused token is refreshed once before giving up). */
    csrf?: string;
    /** 1.10: close every read conversation. */
    archiveRead?: string;
    /** 1.10: pinned messages of a conversation (`__uuid__`). */
    pins?: string;
    /** 1.10: pin (`POST`) / unpin (`DELETE`) a message (`__uuid__`, `__message__`). */
    pin?: string;
    /** 1.33: `POST` → `{url}`, the address of a message (`__uuid__`, `__message__`; "Copy link" of its menu). */
    messageLink?: string;
    /** 1.11: save the automatic reply. */
    autoReply?: string;
    /** 1.24: mute (`POST {minutes?}`) / unmute (`DELETE`) a conversation (`__uuid__`). */
    mute?: string;
    /** 1.11: the user's quick replies (`GET`, `POST`; `/{id}` `PATCH` / `DELETE`). */
    quickReplies?: string;
    /** 1.19: pinned links of a conversation (`__uuid__`): `GET` list, `POST` create. */
    pinnedLinks?: string;
    /** 1.19: one pinned link (`__uuid__`, `__link__`): `PATCH`, `DELETE`. */
    pinnedLink?: string;
    /** 1.19: the links panel of a conversation (`__uuid__`; `?q=&provider=&before=`). */
    links?: string;
    /** 1.35: "Mark unread from here" (`POST`, `__uuid__`, `__message__`). */
    unread?: string;
    /** 1.35: message info (`GET`, `__uuid__`, `__message__`). */
    info?: string;
    /** 1.35: save (`PUT`) / unsave (`DELETE`) a message (`__uuid__`, `__message__`). */
    save?: string;
    /** 1.35: the Saved list (`GET`, `?before=`) and its page. */
    saved?: string;
    savedPage?: string;
    /** 1.40: the search modal of the conversation header — its results fragment and the no-script page (absent while off). */
    searchResults?: string;
    /** 2.10.0: the search modal's markup, fetched when it opens (`GET /chat/search/dialog`). */
    searchDialog?: string;
    searchPage?: string;
    /** 1.36: the forward picker (`GET ?q=`). */
    forwardTargets?: string;
    /** 1.36: forward (`POST`), the thread (`GET`, `POST`), its read cursor (`POST`), the previous texts (`GET`) (`__uuid__`, `__message__`). */
    forward?: string;
    thread?: string;
    threadRead?: string;
    revisions?: string;
  };
  /** 1.35: the message menu (absent before 1.35: the 1.33 items only). */
  menu?: MessageMenuSettings;
  prefs: ChatPrefs;
  /** 1.10: the user's own status (absent before 1.10: no status menu). */
  status?: OwnStatus;
  /** 1.10: minutes without input before the user shows as away (0 = never). */
  autoAwayMinutes?: number;
  /** 1.11: the automatic reply (status menu). */
  autoReply?: AutoReply;
  /** 1.10: the user's own name and initials (status button); 1.16: and picture. */
  me?: { name: string; initials: string; avatarUrl?: string | null };
  isAgent: boolean;
  /** Decorative emojis of the support assistant's own lines (`support.emojis`; absent before 1.9.1 = shown). */
  supportEmojis?: boolean;
  /** The application resolves link previews (issue cards …). */
  linkPreviews: boolean;
  /** The application registers reference providers: `/` commands and the `#` picker are offered. */
  references?: boolean;
  /**
   * 1.17: what the floating dock does while the page shows a modal overlay (`dock` config; absent before 1.17 = `hide`
   * without the watcher). Driven by the `nowo:overlay-open` / `nowo:overlay-close` events and `html[data-nowo-overlay]`.
   */
  dock?: { overlay?: DockOverlayMode; watchAriaModal?: boolean; secretHandoff?: boolean };
  /** 2.7 (spec 259): attachments (absent while they are off). */
  attachments?: AttachmentSettings;
  /** 2.12 (spec 008): link unfurls (absent while they are off). */
  unfurls?: UnfurlSettings;
  /** 1.19: pinned links and the links panel (absent or `enabled: false`: no links UI). */
  links?: LinksSettings;
  /** 1.25: the full-page chat opens the most recent conversation (`web_ui.page.open_recent`; absent = no). */
  openRecent?: boolean;
  /** 1.25: the grouped sidebar (absent: the 1.24 list everywhere). */
  sidebar?: SidebarSettings;
  /** 2.6 (spec 259): typed cards and host slots (absent: none). */
  slots?: SlotSettings;
  /** 2.16 (Beacon spec 275): the card action addresses (absent: no action handler). */
  cardActions?: CardActionSettings;
  i18n: Record<string, string>;
  /** 2.20 (CK-MCP-ORIGIN): the "via agent" badge label of each configured origin (`origins.labels`); others: `origin.agent`. */
  originLabels?: Record<string, string>;
}

/**
 * 2.16 (Beacon spec 275): addresses of the card action routes, with `__uuid__`, `__message__`, `__type__`, `__id__` and
 * `__action__` placeholders.
 */
export interface CardActionSettings {
  /** `POST` a `post` or `select` action. */
  run: string;
  /** `GET` the options of a `select` action. */
  options: string;
}

/** 2.16: the card action a request names. */
export interface CardActionTarget {
  conversation: string;
  message: string;
  type: string;
  id: string;
  action: string;
}

/** 2.16: one option of a `select` card action (plain text). */
export interface CardActionOption {
  value: string;
  label: string;
}

/** 1.25: the `sidebar` section of the dock configuration. */
export interface SidebarSettings {
  /** The full-page chat shows the grouped list. */
  page: boolean;
  /** The floating dock shows it too (`web_ui.dock.sidebar_sections`). */
  dock: boolean;
  /** `GET` the host sections; null without a section provider. */
  endpoint: string | null;
  /** Ids of the UiKit remote form dialogs of the actions, by size. */
  dialogs: Record<SidebarDialogSize, string>;
  /**
   * 1.26 (`web_ui.dock.dialog_runtime`): address of UiKit's js/nowo-ui-dialog.js, loaded by the dock when the page has
   * not loaded it (absent: the host loads it).
   */
  dialogRuntime?: string;
  /** 2.26: `person` — the folds live with the person's preferences (`state`, written to `stateEndpoint`). */
  stateStorage?: 'person';
  /** 2.26: the person's stored state at page render. */
  state?: SidebarState;
  /** 2.26: `PATCH` the state. */
  stateEndpoint?: string;
  /** 2.26 (`web_ui.sidebar.section_counts`): every header shows its counts. */
  sectionCounts?: boolean;
  /** 2.26: built-in actions of "Direct messages and groups" offered to the viewer. */
  conversationsActions?: SidebarAction[];
}

export type SidebarDialogSize = 'md' | 'wide';

/** 2.26: the bundle's built-in actions. */
export type BuiltInAction = 'explore_channels' | 'create_channel' | 'new_message' | 'new_group';

/** 2.26: the folded sections (key => folded) and the Recent / Unread choice. */
export interface SidebarState {
  collapsed: Record<string, boolean>;
  mode: 'recent' | 'unread';
}

/** 2.26 (`web_ui.list`). */
export interface ListSettings {
  /** false: the list header leaves out Explore / Create channel. */
  headerChannelActions?: boolean;
  /** `select`: one labelled select instead of the chips. */
  filterControl?: 'select';
  /** The select's label (translated). */
  filterLabel?: string;
  /** Dock icon names. */
  filterIcon: string;
  clearIcon: string;
}

/** 2.26 (`web_ui.page.empty_state`). */
export interface EmptyStateSettings {
  image: string | null;
  title: string;
  line: string | null;
  actions: SidebarAction[];
}

/** 1.25: a host section of the sidebar (ChatSidebarSectionProviderInterface). */
export interface SidebarSection {
  key: string;
  label: string;
  position: number;
  collapsible: boolean;
  collapsedByDefault: boolean;
  items: SidebarItem[];
  actions: SidebarAction[];
  /** 2.26 (`section_counts`): unread conversations (muted left out) and rows with unread mentions. */
  counts?: { unread: number; mentions: number };
}

/** 1.25: a row of a host section: a conversation (counts from the chat) or a link. */
export interface SidebarItem {
  key: string;
  label: string;
  subtitle: string | null;
  /** `channel`, `private` or a dock icon name; with `iconSvg`, the name used when the SVG cannot be shown. */
  icon: string | null;
  /** A UX Icons SVG rendered by the server (sanitised again before it is inserted). */
  iconSvg?: string;
  conversationUuid: string | null;
  url: string | null;
  unread: number;
  mentions: number;
  muted: boolean;
}

/** 1.25: an action of a host section: a link, or a same-origin fragment shown in a UiKit dialog. */
export interface SidebarAction {
  key: string;
  label: string;
  icon: string | null;
  iconSvg?: string;
  url: string | null;
  dialogUrl: string | null;
  dialogSize: SidebarDialogSize;
  /** 2.26: a built-in action (no URL: the bundle opens its own dialog). */
  builtIn?: BuiltInAction;
}

/** A link provider of the configuration (Teams, Meet, Zoom …): the hosts it matches (and their subdomains). */
export interface LinkProvider extends LinkProviderRef {
  hosts: string[];
}

/** The provider of a link, as the API reports it. */
export interface LinkProviderRef {
  key: string;
  label: string;
  /** Dock icon name (`provider_<key>`, the application's UX Icon). */
  icon: string;
  /** Built-in icon used when the application has no SVG for `icon`. */
  fallbackIcon: string;
}

/** 1.19: the `links` section of the dock configuration. */
export interface LinksSettings {
  enabled: boolean;
  /** `http:` links are accepted (otherwise `https:` only). */
  allowHttp: boolean;
  /** Pinned links per conversation. */
  maxPinned: number;
  titleMaxLength: number;
  urlMaxLength: number;
  providers: LinkProvider[];
}

/** Someone who pinned or shared a link (null after their erasure). */
export interface LinkPerson {
  uuid: string;
  name: string;
}

/** A link pinned to a conversation (the bar under the header). */
export interface PinnedLink {
  uuid: string;
  url: string;
  /** The title as typed (null: none). */
  title: string | null;
  /** What to show: the title, else the provider label, else the host. */
  label: string;
  host: string;
  provider: LinkProviderRef | null;
  createdBy: LinkPerson | null;
  createdAt: string;
  updatedAt: string | null;
}

/** The pinned links of a conversation and whether the viewer may manage them. */
export interface PinnedLinksState {
  links: PinnedLink[];
  canManage: boolean;
  max: number;
}

/** A link card shared in a message (the links panel). */
export interface SharedLink {
  id: number;
  url: string;
  title: string | null;
  label: string;
  host: string;
  provider: LinkProviderRef | null;
  kind: 'card' | 'link';
  messageId: number;
  messageUuid: string;
  author: LinkPerson | null;
  createdAt: string;
}

/** One page of the links panel (`pinned` only on the first page). */
export interface LinksPage {
  pinned?: PinnedLink[];
  links: SharedLink[];
  hasMore: boolean;
  next: number | null;
  providers: LinkProviderRef[];
  canManage: boolean;
}

export interface LinkPreview {
  title: string;
  subtitle: string;
  badge: string;
}

/** Status of a support ticket. */
export type SupportStatus = 'open' | 'waiting' | 'resolved' | 'closed';

/** A support ticket (ChatPresenter::ticket()). */
export interface SupportTicket {
  uuid: string;
  /** Readable number (SUP-000123); null for the intake draft. */
  number: string | null;
  topic: string | null;
  topicLabel: string;
  /** Decorative emoji of the topic ("" when none or `support.emojis` is off; absent before 1.9.1). */
  topicEmoji?: string;
  status: SupportStatus;
  statusLabel: string;
  /** Decorative emoji of the status ("" when `support.emojis` is off; absent before 1.9.1). */
  statusEmoji?: string;
  requester: { uuid: string; name: string } | null;
  assignee: { uuid: string; name: string } | null;
  createdAt: string;
  lastMessageAt: string;
  resolvedAt: string | null;
  /** Closed, or resolved too long ago: nobody writes, the requester cannot reopen. */
  readOnly: boolean;
}

/** A topic offered when a ticket opens. */
export interface SupportTopicOption {
  key: string;
  label: string;
  icon: string | null;
  /** Decorative emoji ("" when none or `support.emojis` is off; absent before 1.9.1). */
  emoji?: string;
}

/** The intake panel of the requester's draft. */
export interface SupportIntake {
  /** `topic`: pick a topic; `resume`: continue `resume` or open a new ticket. */
  prompt: 'topic' | 'resume';
  topics: SupportTopicOption[];
  resume: SupportTicket | null;
  tickets: SupportTicket[];
  resumeAfterDays: number;
}

/** Where a support request comes from ("Report this problem" links). */
export interface SupportContext {
  url?: string;
  label?: string;
}

/** Layout shared by every browser tab of the same user (localStorage + BroadcastChannel). */
export interface DockState {
  listOpen: boolean;
  /** Whole dock tucked into a tab on the right edge (list and windows hidden, layout kept). */
  tucked: boolean;
  tabs: { uuid: string; minimised: boolean }[];
  drafts: Record<string, string>;
}
