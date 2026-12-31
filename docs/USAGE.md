# Usage

## Table of contents

- [How it fits together](#how-it-fits-together)
- [Contracts](#contracts)
  - [`ChatDirectoryInterface` (required)](#chatdirectoryinterface-required)
  - [`ChatAccessPolicyInterface` (required)](#chataccesspolicyinterface-required)
  - [`ChatChannelSourceInterface` (optional)](#chatchannelsourceinterface-optional)
  - [`ChatRealtimeTransportInterface` (optional)](#chatrealtimetransportinterface-optional)
  - [`ChatPushSenderInterface` (optional)](#chatpushsenderinterface-optional)
  - [`ChatLinkPreviewProviderInterface` (optional)](#chatlinkpreviewproviderinterface-optional)
  - [`ChatAvatarUrlResolverInterface` (optional, 1.16)](#chatavatarurlresolverinterface-optional-116)
  - [`ChatAuthorBadgeProviderInterface` (optional, 1.29)](#chatauthorbadgeproviderinterface-optional-129)
  - [`ChatReferenceProviderInterface` (optional, one per kind of item)](#chatreferenceproviderinterface-optional-one-per-kind-of-item)
  - [`ChatSidebarSectionProviderInterface` (optional, 1.25)](#chatsidebarsectionproviderinterface-optional-125)
  - [`ChatContextDirectoryInterface` (optional, 2.28)](#chatcontextdirectoryinterface-optional-228)
  - [`ChatWebContextResolverInterface` (optional, 2.24)](#chatwebcontextresolverinterface-optional-224)
    - [Unread in other contexts and the switch offer (2.27)](#unread-in-other-contexts-and-the-switch-offer-227)
  - [`ChatDigestSenderInterface` (optional)](#chatdigestsenderinterface-optional)
  - [`RetentionPolicyProviderInterface` (optional)](#retentionpolicyproviderinterface-optional)
  - [`ChatPurgeHoldInterface` (optional, 2.51)](#chatpurgeholdinterface-optional-251)
  - [`ChatKitConfigProviderInterface` (optional, 2.14)](#chatkitconfigproviderinterface-optional-214)
- [Standard Symfony host](#standard-symfony-host)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
- [Host patterns under the private EM](#host-patterns-under-the-private-em)
- [Host query ports](#host-query-ports)
- [Conversations and permissions](#conversations-and-permissions)
- [Opening conversations from your pages](#opening-conversations-from-your-pages)
- [Support inbox](#support-inbox)
- [Support tickets](#support-tickets)
- [Full-page chat](#full-page-chat)
  - [Page mode (1.13)](#page-mode-113)
  - [Sidebar sections (1.25)](#sidebar-sections-125)
  - [Grouped sidebar hooks (2.26)](#grouped-sidebar-hooks-226)
    - [How the host application adopts it](#how-the-host-application-adopts-it)
- [ChatKit-owned channels (2.19)](#chatkit-owned-channels-219)
  - [Deleting a channel (2.40)](#deleting-a-channel-240)
  - [Host links in *Channel settings* (2.46)](#host-links-in-channel-settings-246)
- [Importing chat history (2.25)](#importing-chat-history-225)
  - [The policy port](#the-policy-port)
  - [The facade](#the-facade)
  - [Importing into an existing channel (2.39)](#importing-into-an-existing-channel-239)
- [Client API for native clients (2.4)](#client-api-for-native-clients-24)
- [Events](#events)
  - [Event id getters (2.0)](#event-id-getters-20)
  - [Refusing to open a channel](#refusing-to-open-a-channel)
- [Mentions](#mentions)
- [References](#references)
- [Typed cards and host slots (2.6)](#typed-cards-and-host-slots-26)
  - [Typed cards (`ChatCardProviderInterface`)](#typed-cards-chatcardproviderinterface)
  - [The generic line of a secret card type (`ChatCardPreviewLineInterface`, 2.29)](#the-generic-line-of-a-secret-card-type-chatcardpreviewlineinterface-229)
  - [Composer actions (`ChatComposerActionProviderInterface`)](#composer-actions-chatcomposeractionproviderinterface)
  - [Message menu slots (`ChatMessageMenuSlotProviderInterface`)](#message-menu-slots-chatmessagemenuslotproviderinterface)
  - [Before send](#before-send)
  - [Card provider rules](#card-provider-rules)
  - [Card updates (2.8)](#card-updates-28)
- [Bot cards and card actions (2.16)](#bot-cards-and-card-actions-216)
  - [Declaring a bot](#declaring-a-bot)
  - [Posting and updating](#posting-and-updating)
  - [Card actions: `post` and `select`](#card-actions-post-and-select)
  - [Card action limits and the "More" menu (2.17)](#card-action-limits-and-the-more-menu-217)
  - [Batched permission checks and the menu's behaviour (2.18)](#batched-permission-checks-and-the-menus-behaviour-218)
- [Attachments (2.7)](#attachments-27)
  - [Setting it up](#setting-it-up)
  - [How a file travels](#how-a-file-travels)
  - [File types](#file-types)
  - [Who may attach (FR-010)](#who-may-attach-fr-010)
  - [Service for DDD hosts](#service-for-ddd-hosts)
  - [Events](#events-1)
  - [Limits](#limits)
  - [Your own storage (2.12)](#your-own-storage-212)
  - [Attachment previews (2.12)](#attachment-previews-212)
  - [Files and links tab (2.12)](#files-and-links-tab-212)
  - [Not in 2.12](#not-in-212)
  - ["Send as a secret" (2.7, D-20261126-11)](#send-as-a-secret-27-d-20261126-11)
- [Link unfurls (2.12)](#link-unfurls-212)
- [Link previews](#link-previews)
- [Profile pictures](#profile-pictures)
- [Author badges](#author-badges)
- [Messages written through an agent (2.20)](#messages-written-through-an-agent-220)
- [Email digest](#email-digest)
- [Customising the markup](#customising-the-markup)
  - [Overridable templates](#overridable-templates)
  - [Forms](#forms)
- [Theme tokens](#theme-tokens)
  - [Code, mentions and links in messages](#code-mentions-and-links-in-messages)
  - [Bottom bars](#bottom-bars)
  - [Keeping content clear of the dock (1.23)](#keeping-content-clear-of-the-dock-123)
  - [Phones (1.23)](#phones-123)
  - [Tucking the dock away](#tucking-the-dock-away)
  - [Stacking with drawers and modals](#stacking-with-drawers-and-modals)
- [Translations](#translations)
- [Front end: IIFE or your bundler](#front-end-iife-or-your-bundler)
  - [Preferences and sounds without the dock](#preferences-and-sounds-without-the-dock)
- [User settings](#user-settings)
- [Chat status](#chat-status)
- [Closing conversations](#closing-conversations)
- [Pinned messages](#pinned-messages)
- [Message menu and context menu](#message-menu-and-context-menu)
  - [Message menu (1.35)](#message-menu-135)
  - [Forward, threads and edit history (1.36)](#forward-threads-and-edit-history-136)
    - [Thread pane (2.41)](#thread-pane-241)
    - [Also send to #channel (2.42)](#also-send-to-channel-242)
- [Links](#links)
- [Message search (1.37)](#message-search-137)
  - [SearchKit palette (1.37)](#searchkit-palette-137)
- [Automatic replies](#automatic-replies)
- [Quick replies](#quick-replies)
- [Formatting](#formatting)
- [Web Push](#web-push)
- [Messenger: retries and failures](#messenger-retries-and-failures)
- [High load](#high-load)
- [Timeouts](#timeouts)
- [Privacy](#privacy)
- [Legal hold](#legal-hold)
  - [What a hold keeps](#what-a-hold-keeps)
  - [When ChatKit refuses](#when-chatkit-refuses)
  - [Ending your holds](#ending-your-holds)
  - [Reading what is kept](#reading-what-is-kept)
  - [Answering a personal data request](#answering-a-personal-data-request)
  - [Rules for your implementation](#rules-for-your-implementation)
  - [Limits](#limits-1)
- [JSON API](#json-api)
  - [Pagination and limits](#pagination-and-limits)
- [Naming conventions](#naming-conventions)
- [Browser console](#browser-console)

## How it fits together

Your application stays the source of truth for **people and permissions** (contracts below). The bundle owns the
**conversations** (Doctrine entities), the **JSON API**, **realtime fan-out**, **presence**, **Web Push selection**,
the **Twig markup** and the **TypeScript dock** that works on it.

## Contracts

### `ChatDirectoryInterface` (required)

```php
public function findByPublicId(string $publicId): ?ChatUserInterface;
public function findByIds(array $ids): array;                       // list<ChatUserInterface>
public function contactsFor(ChatUserInterface $actor, ?string $query, int $limit): array; // list<ChatContact>
public function supportAgents(): array;                             // who answers the support inbox
```

`ChatContact($user, $source, $via)` groups the people picker: `source` is free (`group`, `project`, `search` …) and
picks the heading `chat.people_<source>` (fallback `chat.people_other`); `via` fills `chat.via_<source>`
("Group · Backend"), else the email is shown. The bundle filters contacts with the access policy again.

### `ChatAccessPolicyInterface` (required)

```php
public function isReachable(ChatUserInterface $user): bool;          // active account?
public function isSupportAgent(ChatUserInterface $user): bool;       // answers support, resolves
public function canMessage(ChatUserInterface $actor, ChatUserInterface $other): bool;
```

Evaluated on every request (memoize per request and implement `ResetInterface` for FrankenPHP workers).

### `ChatChannelSourceInterface` (optional)

```php
public function channelsFor(ChatUserInterface $user): array;        // list<ChatChannel>
public function find(string $key): ?ChatChannel;
public function contextChannel(ChatUserInterface $user, ChatRequestContext $page): ?ChatChannel; // the current page's channel
public function canUse(ChatUserInterface $user, ChatChannel $channel): bool;
public function members(ChatChannel $channel): array;               // realtime recipients
```

```yaml
# config/services.yaml
Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface: '@App\Chat\ProjectChannels'
```

2.0: the only interface of the channel port (the 1.x `ChatChannelProviderInterface`, deprecated since 1.27, was removed).
`ChatRequestContext` carries the page's path, route, route parameters and query instead of the `Request`.

`ChatChannel($key, $label)`: a stable key up to 120 characters, e.g. `project:<uuid>`. The channel of the page being
viewed is offered first in the people picker.

#### Room channels (1.24)

`ChatChannel` takes three optional arguments (host application spec 184, chat room channels):

```php
new ChatChannel('channel:' . $room->getUuid(), $room->getName(),
    readOnly: $room->isArchived(),     // members read; nobody writes, edits, reacts, types, pins or changes links
    subtitle: $room->getTopic(),       // under the title instead of "Channel"
    icon: '📣',                        // short text in the avatar bubble instead of #
);
```

The dock writes the subtitle and the icon with `textContent`; the API also trims them, drops control characters, line
separators, bidirectional overrides and zero-width spaces, and cuts them to `ChatChannel::SUBTITLE_MAX_LENGTH` (160) /
`ICON_MAX_LENGTH` (8) characters.

Two optional interfaces, implemented **by your channel source** (the class aliased to `ChatChannelSourceInterface`):

```php
// Who may write in a channel they can read (e.g. only admins in an announcements room). Asked on the server for every
// send, edit, reaction, typing ping, pin and link change; read-only channels never ask it.
final class RoomChannels implements ChatChannelSourceInterface, ChatChannelWritePolicyInterface, ChatChannelMentionPolicyInterface
{
    public function canWrite(ChatUserInterface $user, ChatChannel $channel): bool { /* … */ }

    // @channel (every member) and @here (every member online now). Without this interface nobody may.
    public function canMentionAll(ChatUserInterface $user, ChatChannel $channel, int $memberCount): bool
    {
        return $memberCount <= 20 || $this->rooms->isAdmin($user, $channel->key);
    }
}
```

Read-only rules live in `ChatVoter` / `ChatAccess::canWriteChannel()`, so the API answers `403 read_only` to a send and
`404` to an edit, a reaction or a typing ping, whatever the dock shows (deleting one's own message within the 15-minute
edit window stays allowed, so people can remove what they wrote, as the host application's archived rooms did); the conversation summary has `canSend: false`
and the dock shows "This channel is read only." (`chat.channel_read_only`) instead of the composer. A decorator of
`ChatVoter` written only for this (the host application's `ArchivedChannelVoter`) can be removed.

`@channel` / `@here` are plain words in the message (outside code, e-mail addresses and longer words). When the
policy allows the writer, the members (or the online members) get a mention row and `ChatMentionEvent` like any
@mention, at most `ChatMentions::MAX_GROUP_MENTIONS` (500) people, the message payload gains `mentionAll: "channel" |
"here"` and every reader but the writer gets `mentionsMe: true`. Each writer has a budget,
`limits.mention_all_per_hour` (6); over it, or without the policy, the message is sent as written and nobody is
notified. Members who muted the conversation are left out of group mentions (a direct @mention still reaches them). An edit that keeps the group mention spends nothing; one that drops it removes the rows.

#### System lines (1.24)

`ChatServiceInterface::postSystemLine($conversation, $body, $domain = null, $params = [])` posts a line without an
author ("Ana renamed the channel"), shown centered in the thread and as the list preview, translated for each reader
(`$body` is a key of `$domain`, or plain text when `$domain` is null; `$params` are `name => value` for `%name%`). It
is always escaped text, never HTML or Markdown; nobody can react to, edit, delete or pin it, and it rings no sound and
sends no Web Push. **No API route creates one**: call it from your own use cases, after your own access checks.

```php
$this->chat->postSystemLine($conversation, 'rooms.line.renamed', 'messages', ['actor' => $actor->getName(), 'name' => $room->getName()]);
```

### `ChatRealtimeTransportInterface` (optional)

`MercureChatRealtime` is used when `symfony/mercure-bundle` has a hub; otherwise `NullChatRealtime` (polling). Implement
`ChatRealtimeTransportInterface` and alias it to reuse your own hub configuration (dynamic URLs, same-origin hub URL…):
`browserHubUrl(ChatRequestContext $request)` builds a same-origin URL from `$request->origin()`. 2.0: the only interface
of the realtime port (the 1.x `ChatRealtimeInterface`, deprecated since 1.27, was removed).

### `ChatPushSenderInterface` (optional)

```php
public function send(array $recipients, callable $payloadFor): void; // $payloadFor($user) → title, body, tag, url, icon…
```

The bundle has already chosen the recipients; deliver to their push subscriptions.

### `ChatLinkPreviewProviderInterface` (optional)

```php
public function previews(ChatUserInterface $viewer, array $urls): array; // url => ChatLinkPreview($title, $subtitle, $badge)
```

See [Link previews](#link-previews).

### `ChatAvatarUrlResolverInterface` (optional, 1.16)

```php
public function urlFor(ChatUserInterface $user, int $size): ?string;   // never called by the bundle
public function urlsFor(array $users, int $size): array;               // public id => URL or null, one call per response
```

See [Profile pictures](#profile-pictures).

### `ChatAuthorBadgeProviderInterface` (optional, 1.29)

```php
public function badgesForMany(array $authors): array;   // list<ChatAuthorRef> => reference => list<ChatAuthorBadge>, one call per response
```

See [Author badges](#author-badges).

### `ChatReferenceProviderInterface` (optional, one per kind of item)

```php
public function key(): string;                                    // 'task' — the token type and the /task command
public function label(): string;                                  // 'Task', translated
public function icon(): string;                                   // built-in: issue, task, project, monitor, report, ticket, page, link
public function isAvailable(ChatReferenceScope $scope): bool;     // offer /task at all?
public function search(ChatReferenceScope $scope, string $query, int $limit): array; // list<ChatReference>
public function resolve(ChatReferenceScope $scope, array $ids): array;               // id => ChatReference
```

See [References](#references).

### `ChatSidebarSectionProviderInterface` (optional, 1.25)

Your own sections in the chat sidebar (e.g. **Channels** with the rooms of the viewer and the actions **Browse
channels** / **Create channel**). Autoconfigured (tag `nowo_chat_kit.sidebar_section_provider`); see
[Sidebar sections](#sidebar-sections-125).

### `ChatContextDirectoryInterface` (optional, 2.28)

```php
public function contactsForContext(ChatUserInterface $actor, string $contextKey, ?string $query, int $limit): array; // list<ChatContact>
public function canOpenDirectInContext(ChatUserInterface $actor, ChatUserInterface $other, string $contextKey): bool;
```

The people of one context of the client API (an organization, for example), for `GET contacts` and `POST direct`
([API.md](API.md#contacts-and-direct-conversations-228)). In a request with a context it is the only source of people.
Without it both routes answer `404` there and `me.features.contacts` / `openDirect` are `false`; the alias is the only thing to
set. A host without a context policy uses `ChatDirectoryInterface::contactsFor()` instead, once `client_api.contacts` is `true`.

```yaml
services:
    Nowo\ChatKitBundle\Contract\ChatContextDirectoryInterface: '@App\Chat\MyContextDirectory'
```

- `contactsForContext()` lists the people the actor may start a conversation with in that context, best matches first.
  `source` and `via` are shown to the actor: name nothing of another context. ChatKit filters the answer with
  `ChatAccessPolicyInterface` and asks for up to 101 contacts, to know whether more people match. Honour `$limit`: with a
  lower cap of your own, `truncated` may be `false` although more people match.
- `canOpenDirectInContext()` is asked before a **new** conversation is created, after `canMessage()`: `true` only when both
  people belong to the context now. It is not asked for a pair that already has a conversation: there
  `ChatClientContextPolicyInterface::includes()` decides, as for every other route.
- `includes()` must accept, in the same context, the conversations this port lets people open. Otherwise the conversation is
  created and the answer is `404`. That covers a conversation the pair opened in another context too: refused here, the two
  cannot write to each other in this context.
- Answer from current data on every call, and keep nothing between requests (FrankenPHP worker mode).

### `ChatWebContextResolverInterface` (optional, 2.24)

```php
public function contextFor(ChatUserInterface $user, Request $request): ?string; // a context key, or null: no filter
```

When your application lets people pick an account, organisation or workspace in its own header, the web chat (full
page and dock) can list only the conversations of that context. Implement the port and name it, next to the context
policy of the client API:

```yaml
nowo_chat_kit:
    profiles:
        default:
            realtime_events: ids
            client_api:
                principal_resolver: App\Chat\TokenResolver
                context_policy: App\Chat\ContextPolicy           # required: it places each conversation in a context
                web_context_resolver: App\Chat\WebContextResolver
```

- **Answer** the key of the context the person chose (one of `ChatClientContextPolicyInterface::contextsFor()`), or
  `null` for no filter. A per-person "show every context" preference is simply `null`. A key that does not match
  `ChatClientPrincipal::KEY_PATTERN` throws `UnexpectedValueException`. ChatKit asks once per person and main request
  and keeps the answer on the request (never in a service), so FrankenPHP worker mode without a kernel reset is safe.
  While your resolver runs, the person has no context: a resolver that reads the chat (`channelRefsFor()` …) gets
  unfiltered answers and is not called again. A client API request (Bearer) never asks the resolver: its own context
  header applies.
- **What is narrowed**: the conversation rows of your sidebar sections (`GET …/api/sidebar`), the conversation list
  (`GET …/api/conversations`, dock and page) and its `unreadTotal`, *Close all read*, *Explore channels*
  (`GET …/api/channels`) and `ChatChannelsInterface::channelRefsFor()` while a main request is current. Search,
  mentions, saved messages and the forward picker are not narrowed.
- **Bounds**: with a context, the conversation list (dock and page) reads the person's 500 most recent conversations
  (`ChatWebContext::SCAN_MAX`, one read whatever the number), keeps those of the context and shows the first 50, the
  list's usual limit; a context whose conversations are all older than those 500 shows a short list. *Close all read*
  closes the read conversations among those 50. Sidebar sections keep their own limit of 200 rows each
  (`ChatSidebar::MAX_ITEMS`), taken before the filter.
- **The rule is the client API's**: a ChatKit-owned channel belongs to the context
  `ChatChannelPolicyInterface::contextOf()` maps its scope to; every other conversation is asked to your
  `ChatClientContextPolicyInterface::includes()`, with a principal whose token id is `web` (`ChatWebContext::TOKEN_ID`),
  scope `chat:read` and no bound context. Keep your own rules there (for example: direct messages and support tickets
  in every context, a project channel in its organisation). The filter adds no query per conversation: the channel rows
  and direct peers of a list are read in one query each, as for the client API.
- **Access is unchanged.** The filter only narrows lists: a conversation opened by URL, a link or a notification still
  opens, and joining a channel still works. A conversation opened by URL outside the context opens in the main pane,
  but is not added to the list on the left.
- **`hiddenUnread`**: the conversation list and the sidebar answer it next to their rows: the number of conversations
  with unread messages (muted ones left out) the context hides, so the dock can hint at "unread elsewhere". It is `null`
  without a context. The conversation list's number covers the 500 most recent conversations read above. The
  sidebar's covers only the conversation rows your sections listed: ChatKit-owned channels your section builds from
  `channelRefsFor()` are already narrowed there, so they never count in the sidebar's number (use the conversation
  list's).
- **Realtime** is unchanged: `realtime_events: ids`, which `context_policy` already requires.

Without the port (the default) or with `null`, every list is exactly what it was before 2.24.

#### Unread in other contexts and the switch offer (2.27)

With a context (the resolver answered a key), the session API also tells the person what the context hides, and the
dock offers the switch. **The bundle never switches the context**: it asks your page to, with a DOM event.

- **`GET …/api/conversations`** adds two fields next to `hiddenUnread`:
  - `hiddenUnreadMessages` (`int`): the unread messages (muted conversations left out) of the hidden conversations
    that belong to one of the person's **other** contexts.
  - `hiddenUnreadContexts` (`list<{key, name, unread}>`): the same per context, in the order of your
    `ChatClientContextPolicyInterface::contextsFor()`; `name` is the context's label from there.

  A hidden conversation goes to the first of the person's other contexts whose `includes()` (or, for a ChatKit-owned
  channel, `contextOf()`) takes it. A hidden conversation in none of the contexts `contextsFor()` returns for the
  person now is **not counted** (it still counts in `hiddenUnread`), so nothing is ever said about a context the person
  is not in. Only counts and labels are returned: never a title, preview or message of a hidden conversation. The
  numbers come from the same single unread query as the list (no query per conversation or per context);
  `contextsFor()` is asked once per request.
- **`GET …/api/conversations/{uuid}`** adds `outsideContext`: `{key, name}` of the person's other context the
  conversation is in, or `null` (in the current context, or in none of the person's contexts). It is computed only
  after the usual access check (an unreadable conversation still answers 404) and never changes access. The full page
  `/chat/{uuid}` shows the same notice in its server-rendered header.
- **Without a context** (no resolver, or it answered `null`) none of these fields is sent: both answers are exactly
  those of 2.26.

In the browser:

- The **launcher and edge badges** add `hiddenUnreadMessages` to the unread count of the listed rows. A new message in
  a hidden conversation reloads the list (its event names a conversation the dock does not list), and so does a read
  on another device while hidden messages are unread, so the badge follows live.
- Above the list (dock and full page) one line shows while `hiddenUnreadMessages > 0`: `chat.web_context_hidden_unread`
  ("Unread in other accounts: %count%"), or `chat.web_context_hidden_unread_named` ("Unread in %name%: %count%") when
  one context holds them all, with a **Show** button (`chat.web_context_switch`).
- A conversation opened outside the context shows, under its window header, `chat.web_context_outside` ("This
  conversation is in %name%.") with the same button.
- The button dispatches **`nowo-chat:web-context-switch`** from itself (it bubbles up to your wrapper of the dock and
  to `document`; cancelable; `composed`) with `detail: {context}`: the key to switch to, or `null` when the hidden
  unread messages are in several contexts (offer your own picker). The bundle has no default action: switch the
  context the way your header does (for example, submit its switch form for that key and come back to the current
  URL), and call `preventDefault()` if you want to tell other listeners you handled it.
- **Treat `detail.context` as untrusted input.** It comes from the page: any script on it can dispatch the event with
  any key. Before switching, check on your server that the viewer belongs to that context (the same check your header's
  switch does). Never switch on the key alone.
- **Keep `includes()` cheap.** With a context, the conversation list calls `ChatClientContextPolicyInterface::includes()`
  up to (unread hidden rows × the person's other contexts) times per request, to place the hidden unread messages.
  Answer from memory or from one batched lookup per request (kept on the request, never in a service), not with a query
  per call.

```js
document.addEventListener('nowo-chat:web-context-switch', (event) => {
    event.preventDefault();
    switchContext(event.detail.context ?? null); // your header's own switch
});
```

Override the four `chat.web_context_*` keys in your `translations/NowoChatKitBundle.<locale>.yaml` to change the
wording (for example "organisations" instead of "accounts").

The dock receives its strings untranslated and fills `%count%` itself. Since 2.27 it also reads Symfony choice strings
for every key it shows with a count (the `chat.web_context_hidden_unread*` keys, `chat.unread` …):
`"%count% unread in another account|%count% unread in other accounts"` shows the first form for 1 and the second one
otherwise; explicit forms `{0}`, `{1,2}`, `[2,4]`, `]4,Inf[`, `[-Inf,0[` are tried first, in order, and `||` is a
literal pipe. The browser does not apply the locale's plural rules: two standard forms always mean "1" and "not 1"
(so French `0` takes the second form; add an explicit `{0}` form for it). Strings rendered on the server use Symfony's
own translator as usual.

### `ChatDigestSenderInterface` (optional)

```php
public function send(ChatUserInterface $user, array $items): void; // list<ChatDigestItem($title, $unread, $preview, $url)>
```

See [Email digest](#email-digest).

### `RetentionPolicyProviderInterface` (optional)

```php
public function retentionDays(): ?int; // null: use the configured retention_days
```

Retention days from your own storage, asked on **every** `nowo:chat:purge` run (nothing is cached by the bundle, so a
changed setting applies at the next run, also in a FrankenPHP worker that never resets the kernel). Values below 30
are raised to 30 and values above 36500 (100 years) are lowered to 36500, both with a warning in the log; 0 or less
stops the run (2.14: `RetentionUnavailableException`, nothing deleted; before 2.14 the configured value applied); an exception stops the run before anything is deleted (and is logged,
message included: never put secrets in an exception message). A configured `retention_days` of 0 or less (for example
an `%env(int:…)%` that coerced garbage to 0) makes the purge fail closed: error log, `FAILURE`, nothing deleted.
The provider is global: it overrides `retention_days` for every profile. Validate the value you return (the example
refuses anything that is not an integer of at least 1). Example, reading an administration setting:

```php
final class InstanceSettingsRetention implements RetentionPolicyProviderInterface
{
    public function __construct(private readonly InstanceSettings $settings)
    {
    }

    public function retentionDays(): ?int
    {
        // Read on every call, never memoized in a property: the admin may change it between two purge runs.
        $days = filter_var($this->settings->get('chat.retention_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $days === false ? null : $days;
    }
}
```

```yaml
# config/services.yaml
services:
    Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface: '@App\Chat\InstanceSettingsRetention'
```

`retention_days` stays as the fallback (and may keep `%env(int:CHAT_RETENTION_DAYS)%` during the move).

#### From a runtime setting (1.32)

Instead of writing a provider, let `nowo-tech/runtime-setting-contract` answer the port: set
`runtime.retention_days` (see [CONFIGURATION](CONFIGURATION.md#retention-from-a-runtime-setting-132)) and the bundle
registers the setting (`chat.retention_days`, 30..36500 days) and puts
`Nowo\ChatKitBundle\RuntimeSetting\RuntimeSettingRetentionPolicyProvider` behind `RetentionPolicyProviderInterface`.
Change it live:

```bash
bin/console nowo:runtime-setting:set chat.retention_days 90    # refused outside 30..36500
bin/console nowo:runtime-setting:unset chat.retention_days     # back to retention_days (db_then_env)
bin/console nowo:chat:purge                                    # uses 90 on its next run, no restart
```

An invalid stored value or an unreadable source makes the purge fail (exit code 1, nothing deleted). A DDD host without
Symfony's bridge builds the adapter over its own resolver:

```php
$definition = new RuntimeSettingDefinition('chat.retention_days', RuntimeSettingType::Int, RuntimeSettingSource::DbThenEnv,
    validator: new IntRange(ChatRetention::MIN_DAYS, ChatRetention::MAX_DAYS), configured: $configuredDays, required: true);
$retention  = new RuntimeSettingRetentionPolicyProvider(new RuntimeSettingResolver($mySource, versionTtl: 0), $definition);
```

A DDD host that owns its resolver must call `$resolver->clearRuntimeCache()` at every unit-of-work boundary (request,
message, command, loop iteration): otherwise a long-running process keeps serving the first value it read.

### `ChatPurgeHoldInterface` (optional, 2.51)

What the host keeps from ChatKit's purges and deletes. See [Legal hold](#legal-hold).

### `ChatKitConfigProviderInterface` (optional, 2.14)

```php
namespace Nowo\ChatKitBundle\Settings;

interface ChatKitConfigProviderInterface
{
    public function current(): ChatKitConfig; // asked on every use
}
```

The runtime settings port (REQ-RUNTIME-004): the retention override, the support ticket windows, the automatic-reply and
digest windows, the draft attachment TTL, the `push_url` / `push_icon` / `web_ui.channels_url` links and (2.15) every
limit, size, TTL and push option. `ChatKitConfig` is a plain value object (no framework types) that clamps every number
itself: build it from `ConfiguredChatKitConfigProvider::current()->with(...)` with named arguments and leave out what
you do not serve (null = the configured value; for the retention, the configured `retention_days`). A value left out
of a bare `new ChatKitConfig(...)` is also the configured one when read through the port (2.15, the guard fills it). The list of settings and which are env-only is `ChatKitSettings::SETTINGS` and the table in
[CONFIGURATION](CONFIGURATION.md#runtime-settings-214).

- **Standard Symfony host.** Nothing to write: keep `runtime_settings.source: config`, or set `instance_settings` and
  edit the `chat_kit` section of nowo-tech/instance-settings-bundle. To serve the values from your own store, implement
  the interface and alias it:

  ```yaml
  services:
      Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface: '@App\Chat\ChatSettingsFromDatabase'
  ```

- **DDD / hexagonal host.** The port is the anti-corruption layer: an infrastructure adapter of your settings context
  implements it and maps your own setting names onto `ChatKitConfig`; the chat context never sees your settings model.
  Read your store on every call, or memoize per request and clear the memo on `kernel.reset` (worker mode). Your alias
  is decorated by the bundle's link guard: a link that is not the configured one must be a same-site path or an https
  URL on `runtime_settings.allowed_hosts`. Start from the configured settings and overlay what your store holds:
  `with()` keeps the current value for every argument that is null. Since 2.15 (audit ZFV-M1) the guard also fills any
  number, limit or push option your answer leaves out with the configured value, so leaving one out never loosens the
  configuration to the bundle default.

```php
final readonly class ChatSettingsFromDatabase implements ChatKitConfigProviderInterface
{
    public function __construct(
        private SettingsRepository $settings,
        private ConfiguredChatKitConfigProvider $configured,
    ) {}

    public function current(): ChatKitConfig
    {
        return $this->configured->current()->with(
            retentionDays: $this->settings->int('chat.retention_days'),          // null: retention_days applies
            supportCloseAfterDays: $this->settings->int('support.close_after_days'), // null: the configured value
            pushIcon: $this->settings->string('chat.push_icon'),
            limits: [ChatKitSettings::ATTACHMENTS_MAX_BYTES => $this->settings->int('chat.max_bytes')], // null: configured
            pushPayload: $this->settings->string('chat.push_payload'),
        );
    }
}
```

The retention deletes data: a retention outside 30..36500 days, or an exception in `current()`, stops the purge
(nothing deleted) and the message search answers no rows. Other values out of range are clamped.

## Standard Symfony host

The zero-config path (REQ-ARCH-001): your Doctrine user entity implements `ChatUserInterface` and is mapped through
`user_class` (`doctrine.user_reference: relation`, the default: real foreign keys to your user table), your security
user is the chat participant, and your services implement the ports below (since 2.0 the channel source, the realtime
transport and the current-user resolver through their framework-free interfaces only: `ChatChannelSourceInterface`,
`ChatRealtimeTransportInterface`, `ChatParticipantResolverInterface`). Call the chat through `ChatServiceInterface`
with the bundle's entities, and listen to the events. The bundle reads and writes its rows through its own private
entity manager and never flushes yours ([CONFIGURATION](CONFIGURATION.md#private-entity-manager)): flush your own
changes yourself, and compare users read from chat rows by id.

## Using it from a DDD / hexagonal application

**Layer.** Chat Kit is a bounded context of its own: it owns its entities (conversations, participants,
messages, reactions, mentions, links, quick replies, user settings), its Doctrine mapping and its tables
(`nowo_chat_*`, renameable with `doctrine.table_name_prefix` / `doctrine.table_prefix`). It also ships the
presentation (JSON API, dock, full page) and transport adapters (Mercure, Messenger). Treat it as a neighbouring
context, not as part of your domain model.

**Keeping your domain free of the bundle.**

- Implement the ports in your infrastructure layer, never in domain classes:
  `ChatDirectoryInterface` and `ChatAccessPolicyInterface` (required), and optionally
  `ChatChannelSourceInterface`, `ChatLinkPolicyInterface`, `ChatPinPolicyInterface`,
  `ChatPushSenderInterface`, `ChatLinkPreviewProviderInterface`, `ChatDigestSenderInterface`,
  `ChatSupportTopicProviderInterface`, `ChatAvatarUrlResolverInterface`, `ChatReferenceProviderInterface`, and (1.24)
  `ChatParticipantResolverInterface`, `ChatRealtimeTransportInterface`, `ChatChannelWritePolicyInterface`,
  `ChatChannelMentionPolicyInterface`.
  They take `ChatUserInterface` and the value objects in `Nowo\ChatKitBundle\Model` (`ChatContact`,
  `ChatChannel`, `ChatReference`, `ChatReferenceScope`, ...), so the adapter translates from your own
  repositories and policies.
- React to chat activity with event listeners in your application layer: `ChatMessageSentEvent`,
  `ChatMessageDeletedEvent`, `ChatMentionEvent`, `ChatChannelOpeningEvent` (veto), `ChatSupportStatusChangedEvent`,
  `SupportTicket*Event`, `ChatLink*Event`, `ChatMentionsErasedEvent`. 1.24: read their DTOs, never the entities —
  `messageView()` (`ChatMessageView`: ids, uuids, kind, author public id, body, mentioned public ids, `mentionAll`),
  `conversationView()` / `ticketView()` (`ChatConversationView`), `linkView()` (`ChatLinkView`) and the public-id
  accessors (`byPublicId()`, `mentionedPublicIds()`, `requesterPublicId()`, `assigneePublicId()`). They are snapshots
  of scalars; copy what you need into your own commands.
- 1.24: call the chat through **`ChatServiceInterface`** (aliased to `ChatService`), so your application layer can
  wrap it behind its own port, decorate it (audit, projections) or replace it in tests; the bundle's controllers use
  the interface too, so a decorator sees every API call.
- 1.27: or call it **by id** through **`ChatMessagingInterface`** (aliased to `ChatMessaging`): conversations and
  messages are named by their public uuids and every answer is a read-only view (`ChatConversationView`,
  `ChatMessageView`, `ChatParticipantView`), never an entity. It loads the rows (compared byte for byte; an unknown or
  look-alike uuid throws `ChatNotFoundException` before anything is written) and calls `ChatServiceInterface`, so a
  decoration of that interface applies to both. Unlike `ChatServiceInterface`, it authorizes its actor with the API's
  rules (view, send, pin, edit and delete own messages within the window, resolve for agents); a forbidden conversation
  or message throws the same `ChatNotFoundException` as an unknown one. `can($actor, $conversationUuid, $action,
  $messageUuid)` answers the same question without acting, so you can authorize by uuid without loading entities.
- 1.27: **framework-free port twins** (REQ-ARCH-001 rule 3). Three ports were typed with Symfony classes; each got a
  twin that takes a bundle value object instead. 2.0 removed the old interfaces (deprecated since 1.27); the twins are
  the only host interfaces of these ports:

  | Removed in 2.0 | Interface to implement | Value object instead of |
  |---|---|---|
  | `ChatChannelProviderInterface` | `ChatChannelSourceInterface` | `ChatRequestContext` (method, scheme, host, port, base path, path, route and its scalar parameters, scalar query parameters, locale; never a header, cookie, session or body) instead of `Request` in `contextChannel()` |
  | `ChatRealtimeInterface` | `ChatRealtimeTransportInterface` | `ChatRequestContext` instead of `Request` in `browserHubUrl()` (`$request->origin()` builds a same-origin URL) |
  | `CurrentChatUserResolverInterface` | `ChatParticipantResolverInterface` | `ChatSecurityUser` (class, id, identifier, roles) instead of `UserInterface` |

  Alias the twin's id to a service that implements it; the bundle asks it through an internal gate. A service that does
  not implement the twin fails the container build, and so does any service still on a removed interface (an alias or
  a decorator of the removed id, or a class implementing it: Symfony would otherwise drop it silently). The optional
  `ChatChannelWritePolicyInterface` and `ChatChannelMentionPolicyInterface` go on the channel source.
- 1.24: when your Symfony security user is not the chat participant (a DTO, a wrapper around your domain user), alias
  **`ChatParticipantResolverInterface`** (2.0; 1.x also had `CurrentChatUserResolverInterface`) to an adapter that maps
  one to the other; the voter, the dock and every chat controller ask it (default: the security user when it implements
  `ChatUserInterface`).
- 1.24: with **`doctrine.user_reference: id`** the chat tables keep the user id as a string, without foreign keys or
  `resolve_target_entities`: the class implementing `ChatUserInterface` can be a plain object of your infrastructure
  layer, loaded by your `ChatDirectoryInterface::findByIds()` ([CONFIGURATION](CONFIGURATION.md#user-references-124),
  migration in [UPGRADING](UPGRADING.md#to-1240)). 1.27: with `doctrine.user_reference: string`, users known by a
  string (UUID, IdP subject) implement `ChatUserReferenceInterface` too, and the directory
  `ChatUserReferenceDirectoryInterface::findByReferences()` (exact answers only); the references are compared byte for
  byte (REQ-SEC-006) and the chat refuses to run on folding columns.
- 2.0: the chat always writes through its own private entity manager, so it never flushes your entity manager
  (1.27 to 1.x: opt-in with `doctrine.private_entity_manager: true`).
- Call `ChatPersonalData::export()` / `erase()` from your account-deletion use case, before the account is deleted
  (in id mode nothing cascades: `erase()` is how the rows go). For an account already gone, call
  `eraseFormerAccount($userId, $publicId, $displayName)` with what you kept of it: the public id scrubs the mention
  tokens in other people's messages, the name the bot and system lines. Server side only (a cleanup job), never wired
  to request input; it refuses an id your directory still returns, and works in id mode only.

```php
// src/Infrastructure/Chat/CurrentParticipant.php — the security user is a DTO, the participant comes from the directory.
final readonly class CurrentParticipant implements ChatParticipantResolverInterface
{
    public function __construct(private ChatDirectoryInterface $directory) {}

    public function resolve(?ChatSecurityUser $user): ?ChatUserInterface
    {
        return $user === null ? null : $this->directory->findByPublicId($user->identifier);
    }
}
```

```yaml
# config/services.yaml
Nowo\ChatKitBundle\Contract\ChatParticipantResolverInterface: '@App\Infrastructure\Chat\CurrentParticipant'
```

```php
// src/Infrastructure/Chat/DirectoryAdapter.php
final readonly class DirectoryAdapter implements ChatDirectoryInterface
{
    public function __construct(private UserRepository $users, private ContactPolicy $contacts) {}

    public function findByPublicId(string $publicId): ?ChatUserInterface
    {
        return $this->users->findByUuid($publicId); // your Doctrine user implements ChatUserInterface
    }

    public function findByIds(array $ids): array
    {
        return $this->users->findByIds($ids);
    }

    public function contactsFor(ChatUserInterface $actor, ?string $query, int $limit): array
    {
        return array_map(
            static fn (User $user): ChatContact => new ChatContact($user, 'team'),
            $this->contacts->visibleTo($actor, $query, $limit),
        );
    }

    public function supportAgents(): array
    {
        return $this->users->findByRole('ROLE_SUPPORT');
    }
}
```

**Known limitations.**

- In id mode, users with integer ids go through `ChatDirectoryInterface::findByIds()`; 1.27: with
  `doctrine.user_reference: string` users known by a string implement `ChatUserReferenceInterface` and the directory
  `ChatUserReferenceDirectoryInterface` (no integer surrogate needed; [CONFIGURATION](CONFIGURATION.md#user-references-124)).
- The default `relation` mode still maps `user_class` through `resolve_target_entities` with foreign keys to your user
  table (choose `doctrine.user_reference: id` to avoid it).
- `ChatServiceInterface` methods still take and return the bundle's entities; 1.27's `ChatMessagingInterface` is the
  same service by uuid with views. 2.2 adds `ChatQueryInterface`, `ChatAccessInterface` and
  `ChatSupportInboxInterface` (see [Host query ports](#host-query-ports)); `ChatLinks` has no id-based interface yet
  (use the events' views and `ChatMessagingInterface`).
- There are no events yet for message edits, reactions, pins, read cursors or conversations being opened.

## Host patterns under the private EM

Since 2.0 ChatKit reads and writes its rows through its own entity manager (`ChatKitEntityManager` /
`ChatKitManagerRegistry`, both `@internal`). Work a host used to do on chat rows through its own manager goes through
these public methods, which run in one transaction on ChatKit's runner and flush ChatKit's manager themselves:

| Task | Method |
| --- | --- |
| Delete a conversation for good (e.g. purge deleted rooms after N days) | `ChatMessagingInterface::deleteConversation(string $conversationUuid): bool` |
| Read the text a legal hold keeps of a deleted message (2.51, host code only) | `ChatHeldContentInterface::heldBody(string $messageUuid): ?string`, see [Legal hold](#legal-hold) |
| The same, by application channel key | `ChatMessagingInterface::purgeChannel(string $channelKey): bool` |
| List / count a user's mentions | `ChatMentionInboxInterface::mentions(...)`, `countMentions(...)` |
| List, count and check access by ids (2.2) | `ChatQueryInterface`, `ChatAccessInterface`, `ChatSupportInboxInterface` ([Host query ports](#host-query-ports)) |
| Mark one / several mentions read | `ChatMentionInboxInterface::markMentionRead(ChatUserInterface\|string $user, int\|string $mentionId): bool`, `markMentionsRead(ChatUserInterface\|string $user, array $mentionIds): int` |

- **Deleting a conversation** removes its messages and every row that hangs on them: mentions, reactions, saved rows,
  the link index, previous texts, thread reads, read times, participants and pinned links (thread replies before their
  roots, children before parents, no database cascade relied on). Forwards of its messages in other conversations keep
  a neutral "Forwarded" marker. ChatKit stores no files, so there is nothing to remove in a file store. It is a system
  call without a user: check access in your own use case first. The uuid and the channel key are matched exactly (SQL,
  then a byte-for-byte re-check: a look-alike finds nothing). It returns `false` when nothing matched, and it is
  idempotent under concurrency: two purges of the same conversation at once never throw (the second waits on the row
  lock, then finds it gone). Then `ChatConversationDeletedEvent` (ids only: `conversationId`,
  `conversationUuid`, `kind`, `channelKey`, `messageIds`) tells your listeners, once. It fires once ChatKit's unit of work is done: that is the commit when you call outside a transaction of yours; inside an outer host transaction (ChatKit's unit is then a savepoint of it) the deletion, and so the event's facts, are durable only when your outer transaction commits. Your own rows that point at the
  conversation (a foreign key of yours) are yours: delete them first, or give the key `ON DELETE CASCADE`.
- **Marking mentions read** applies only to mentions of exactly that user: pass the user, or its key (the host user id
  as a string; the `ChatUserReferenceInterface` reference in the `string` mode). Another user's mention id, an unknown
  id and a malformed one are skipped silently. Both methods are idempotent and keep the first read time:
  `markMentionRead()` is true while the id is one of the user's mentions (read now or before), `markMentionsRead()`
  counts the mentions this call turned from unread to read.

```php
final class PurgeDeletedRooms
{
    public function __construct(private ChatMessagingInterface $chat, private RoomRepository $rooms, private EntityManagerInterface $em) {}

    public function __invoke(): int
    {
        $purged = 0;
        foreach ($this->rooms->deletedBefore(new DateTimeImmutable('-30 days')) as $room) {
            $this->chat->purgeChannel($room->channelKey()); // ChatKit's own transaction; false when already gone
            $this->em->remove($room);
            ++$purged;
        }
        $this->em->flush(); // your own rows, your own manager

        return $purged;
    }
}
```

Do not:

- autowire `ChatKitEntityManager` or `ChatKitManagerRegistry`, or fetch ChatKit's manager by its service id;
- load chat entities (or ChatKit's repositories) and `remove()` / change them, then flush any manager;
- wrap chat entities in your transaction runner (or ChatKit's runner `nowo_chat_kit.transaction_runner`) to write them
  yourself. Call the methods above outside your own unit of work: they commit on their own.

## Host query ports

Since 2.2 (DDD-host checklist B1/B7/B8) a host reads, counts and checks the chat by ids, through three interfaces, instead
of injecting ChatKit's repositories, `Security\ChatAccess` or `Service\ChatSupportInbox`, or writing DQL over its
entities. They answer with views (`ChatConversationView`, `ChatMessageView`, `ChatConversationListItem`,
`ChatSupportTicketItem`), uuids, booleans and numbers; the rows are read through ChatKit's own entity manager and never
leave it.

| Interface (alias of) | What for |
| --- | --- |
| `Contract\ChatQueryInterface` (`Query\ChatQuery`) | a user's conversation list (unread, closed, muted, last message), one conversation, a message page, unread counts; system reads by uuids and channel keys; usage counts for billing |
| `Contract\ChatAccessInterface` (`Security\ChatUuidAccess`) | can user X view / post in / pin in / manage the links of conversation uuid Y; view or handle ticket uuid Y; which of these uuids may X read |
| `Contract\ChatSupportInboxInterface` (`Service\ChatSupportDesk`) | the agents' inbox (filters, topic, requester search), open and per-topic counts, assign a ticket, change its status |

**The user** is a `ChatUserInterface`, or the user's public id (`getChatPublicId()`, the id the views carry), looked up
through `ChatDirectoryInterface::findByPublicId()`. The directory's answer counts only when its public id is exactly the
one asked for, so a directory that folds case or padding never hands back a look-alike user. A string that cannot be a
public id (empty, over 255 bytes, invalid UTF-8, control or format characters, whitespace at either end) is not looked up.

**The rules are the JSON API's**: `ChatVoter` and `ChatAccess`, on top of your `ChatAccessPolicyInterface`, the channel
provider (and its `ChatChannelWritePolicyInterface`), `ChatPinPolicyInterface` / `ChatLinkPolicyInterface` and
`links.channel_managers`. Those ports can only narrow an answer: each check first needs the conversation's own rule (one
of the two people of a direct conversation, the requester or an agent for a support thread, a channel the provider lets
the user use), so a policy never grants a conversation outside that scope, and a participant row alone grants nothing.
`ChatAccessInterface::canView()` / `canPost()` / `canPin()` answer exactly as `ChatMessagingInterface::can()` with
`VIEW` / `SEND` / `PIN`.

**No oracle.** Uuids, channel keys and user keys compare exactly — in SQL, then again byte for byte in PHP (house rule
LQ) — so a look-alike never stands for another row. An unknown uuid, a look-alike, an unusable user id and a
conversation the user may not read give the same answer: `false`, `null`, an empty list, or a key left out. The support
inbox answers only a reachable support agent (anybody else: an empty list, `0`, or `ChatNotFoundException` on a write).
`ChatAccessInterface` logs a failure of the store, the directory or a host port with its class only and answers it as the
same refusal.

**Worker mode and concurrency** (FrankenPHP, kernel reset false; REQ-RUNTIME-003). The three services are stateless; the
host ports' answers are memoized on the current main request only. Every call reads again, so an answer is a check at that
moment: never cache it across requests or messages. The writes of `ChatSupportInboxInterface` (`assign()`,
`changeStatus()`) are `ChatSupportTickets`' own unit of work on ChatKit's manager, the ticket row locked first: two agents
changing one ticket queue, and the second one's call sees the first's result. Call them outside your own transaction
runner; they return the ticket as stored after the write.

```php
use Nowo\ChatKitBundle\Contract\ChatAccessInterface;
use Nowo\ChatKitBundle\Contract\ChatQueryInterface;
use Nowo\ChatKitBundle\Contract\ChatSupportInboxInterface;

final readonly class ChatSidebar
{
    public function __construct(
        private ChatQueryInterface $chat,
        private ChatAccessInterface $access,
        private ChatSupportInboxInterface $inbox,
    ) {}

    /** @return list<array{uuid: string, kind: string, unread: int, last: ?string}> */
    public function rows(string $userUuid): array
    {
        $rows = [];
        foreach ($this->chat->conversationsFor($userUuid, limit: 30, kinds: ['direct', 'channel']) as $item) {
            $rows[] = ['uuid' => $item->conversation->uuid, 'kind' => $item->conversation->kind, 'unread' => $item->unread, 'last' => $item->lastMessage?->body];
        }

        return $rows;
    }

    public function mayPost(string $userUuid, string $conversationUuid): bool
    {
        return $this->access->canPost($userUuid, $conversationUuid);
    }

    public function takeTicket(string $agentUuid, string $ticketUuid): void
    {
        $this->inbox->assign($agentUuid, $ticketUuid, $agentUuid); // ChatNotFoundException: not an agent, or no such ticket
    }
}
```

`ChatQueryInterface`:

| Method | Answer |
| --- | --- |
| `conversationsFor($user, $limit = 50, ?$before = null, $archived = false, $kinds = [])` | `list<ChatConversationListItem>`, newest activity first, what the user may read now; next page: the last row's `conversation->lastMessageAt` as `$before` (a page may be short: continue until one is empty) |
| `conversation($user, $uuid)` | `?ChatConversationView` |
| `messages($user, $uuid, $limit = 50, ?$beforeId = null, ?$afterId = null)` | `list<ChatMessageView>` of the main timeline, oldest first (`$afterId` wins: a catch-up) |
| `unreadCounts($user, $uuids)` | `array<uuid, int>`, readable conversations only (0 included) |
| `conversationsByUuids($uuids)` | system read: `array<uuid, ChatConversationView>` |
| `channelConversations($channelKeys)` | system read: `array<channelKey, ChatConversationView>` |
| `countChannelConversations($channelKeys)` | system read: channel conversations of these keys |
| `channelBodyLength($channelKeys)` | system read: summed `LENGTH()` of the bodies of every message of those channels |
| `directBodyLengthByAuthors($authorPublicIds)` | system read: summed `LENGTH()` of the bodies these users wrote in direct conversations |

Limits are clamped to 1–100; at most 500 uuids, keys or public ids are read per call. `LENGTH()` is the database's: bytes
on MySQL / MariaDB, characters on PostgreSQL and SQLite. The system reads have no actor: check access in your own use case
first (a billing job, a back-office page).

`ChatSupportInboxInterface::tickets($agent, $filter = 'open', ?$topic = null, ?$search = null, $limit = 50)` takes the
inbox filters (`open`, `waiting`, `resolved`, `closed`, `mine`, `unassigned`, `all`); `assign()` takes the new assignee's
public id (`null` unassigns; an unknown, look-alike or non-agent assignee is `InvalidArgumentException('assignee')`), and
`changeStatus()` a `SupportStatus` value (anything else is `InvalidArgumentException('status')`). Both post the bot line
and dispatch the ticket events as the JSON API does.

**`ChatSupportInboxInterface::ticket()` and `ChatAccessInterface::canViewTicket()` answer different questions, so do not
read one as the other.** `ticket()` is the agents' inbox read: it answers for any support thread the agent may handle —
a numbered ticket *and* the requester's intake draft (no topic chosen yet, `ticketNumber` null), which the inbox lists
too — and `null` for everything else (not an agent, unknown or look-alike uuid, or a conversation that is not a support
thread, a direct or channel one included). `canViewTicket()` is the requester-or-agent read of a *numbered* ticket, so
it is `false` for an intake draft. A draft is therefore read by `ticket()` while `canViewTicket()` refuses it, and the
writes (`assign()`, `changeStatus()`, like `canHandleTicket()`) refuse it as well with `ChatNotFoundException`: gate a
ticket page on `canViewTicket()`, and the inbox's own thread view on `ticket()`.

## Conversations and permissions

| Kind | Who | Notes |
| --- | --- | --- |
| Direct | two people the policy allows | Stays readable for both when the policy stops allowing it; writable again only if allowed (or replying to a support agent). |
| Channel | everyone `canUse()` allows | One per key. 2.18.1: listed (web list, JSON API, client API, `conversationsFor()`) as soon as `channelsFor()` offers it and `canUse()` allows it, before its first message: the lists create the missing conversation row (`ChatChannelOpeningEvent` first, no participant row; unread 0, no last message). |
| Support | the owner and every support agent | Agents resolve; the owner's next message reopens it. |

Messages: Markdown rendered and sanitised on the server (escape first, closed tag set, http(s) links only). The author
edits or deletes within 15 minutes (tombstone kept); nobody, agents included, deletes someone else's message. Reactions: the
configured emojis. Buzz: direct conversations only, rate limited.

Unknown or foreign UUIDs answer 404 (never 403); every response is `Cache-Control: no-store`.

## Opening conversations from your pages

Any element with `data-nowo-chat-open` opens a conversation in the dock when clicked:

```twig
<a href="#" data-nowo-chat-open="support"
   data-nowo-chat-context-url="{{ app.request.uri }}" data-nowo-chat-context-label="Invoice #42">Report a problem</a>
<a href="#" data-nowo-chat-open="user:{{ colleague.chatPublicId }}">Message</a>
<a href="#" data-nowo-chat-open="channel:project:{{ project.uuid }}">Project chat</a>
<a href="{{ path('nowo_chat_page_conversation', {uuid: thread.uuid}) }}" data-nowo-chat-open="conversation:{{ thread.uuid }}">Open</a>
```

The dock handles the click; without JavaScript the `href` still works (e.g. the full-page chat).

`support` opens (or creates) the user's support thread; the optional context (`url`, `label`) is stored on the thread and
shown to the agents as a "Reported from" banner.

## Support inbox

Support agents (`ChatAccessPolicyInterface::isSupportAgent()`) see every support ticket in the dock. For an inbox page of
your own, `GET /api/support/inbox?status=open|waiting|resolved|closed|mine|unassigned|all&topic=&q=` returns the
tickets (each with its `ticket` block, `owner` and `ownerTickets`, the requester's ticket count), the `open` count and
`topics` (open + waiting tickets per topic); `ChatSupportInbox` gives the same data in PHP (`list()`, `countOpen()`,
`countByTopic()`, `otherTickets()`). `mine` means assigned to the agent. Agents change the status, the topic and the
assignee (`ChatSupportTickets` or the API below); `ChatService::resolveSupport()` / `reopenSupport()` still work.

## Support tickets

Since 1.8 a support conversation is a **ticket**: a readable number (`SUP-000123`, sequential per application), a
topic, a status (`open`, `waiting` for the user, `resolved`, `closed`), created / last activity / resolved / closed
times, the requester and an optional assignee. One user may hold several tickets.

- **Opening support** (`data-nowo-chat-open="support"`, `POST /api/support`) continues the latest ticket while it is
  open or waiting and has had a message in the last `support.resume_after_days` (7). Otherwise it opens the user's
  **intake draft**, where the support assistant greets them with the topics as buttons. When the latest ticket can
  still be continued (resolved, or idle), the assistant asks first: *Continue SUP-000123 (topic, last message date)
  or open a new one?* — Continue moves anything typed meanwhile into that ticket and reopens it; New shows the topics.
- **Choosing a topic** gives the draft the next number, assigns the topic's default `assignee` (when they answer
  support), posts *Ticket SUP-000123 opened: Billing.* and the topic's automatic reply (`support.topic_reply.<key>`,
  e.g. *Tell us the invoice number…*). Text typed before choosing stays the first message (agents see such a draft
  in the inbox with *No topic*).
- **Replies move the status**: an agent's reply turns an open ticket to `waiting`; the requester's reply turns it back
  to `open` and reopens a resolved one. These automatic switches dispatch no event.
- **Earlier tickets**: the assistant lists the requester's tickets (number, topic, status, last activity); each opens
  in the dock. A resolved ticket shows **Reopen** to its requester. A **closed** ticket, or one resolved more than
  `support.close_after_days` (30) ago, is read-only for everyone (agents may still change its status).
- Every status change, assignment, topic change and continuation posts a support-assistant line (`kind: bot`, no
  author, translated for each reader — a realtime line carries `refsPending` and each dock fetches it again in its
  own locale) in the ticket.
- **Emojis** (`support.emojis`, default `true`): a decorative emoji before the ticket status (open 🟢, waiting ⏳,
  resolved ✅, closed 🔒), before the topic label (status line, topic buttons, earlier tickets; ticket blocks carry
  `topicEmoji` / `statusEmoji`, topic options and inbox counts `emoji`) and before each assistant line (🎫 opened,
  🏷️ topic changed, 🔄 continued, 🔁 reopened, ⏳ waiting, ✅ resolved, 🔒 closed, 🙋 assigned, 👤 unassigned, 👋 the
  greeting, 🔄 "continue or new?"; a topic's first reply uses the topic's emoji). They are `<span class="nowo-chat-deco"
  aria-hidden="true">` elements outside the translations, so screen readers, previews, Web Push and the digest read only
  the text. Built-in topics: incident 🐞, billing 💳, how_to ❓, account 🔐, other 💬; set `emoji` per topic (`""`
  for none) or `support.emojis: false` for text only.

Topics come from `support.topics` (see CONFIGURATION). To manage them as data, alias
`ChatSupportTopicProviderInterface` to your service returning `ChatSupportTopic` objects; a topic with a null `domain`
keeps its `label` and `reply` as plain text:

```php
use Nowo\ChatKitBundle\Contract\ChatSupportTopicProviderInterface;
use Nowo\ChatKitBundle\Model\ChatSupportTopic;

final class SupportTopics implements ChatSupportTopicProviderInterface
{
    public function topics(): array
    {
        return [
            new ChatSupportTopic('incident', 'support.topic.incident', 'support.topic_reply.incident', 'tabler:bug', null, 'messages', '🐞'),
            new ChatSupportTopic('sales', 'Sales', 'Which plan are you interested in?'), // plain text
        ];
    }
}
```

## Full-page chat

`/chat/` (route `nowo_chat_page`) and `/chat/{uuid}` (`nowo_chat_page_conversation`) render the list and one thread on
the server: a plain form posts the message and redirects back (works without JavaScript, same permissions, CSRF and
rate limit as the API). Every dock window has an "Open in a page" link to it. The page follows the UiKit page contract
(REQ-UI-003, [TEMPLATES.md](TEMPLATES.md)): it extends the UiKit admin layout (`nowo_ui_kit.layouts.admin`, or
`web_ui.layout_template` per profile), puts its title in the UiKit page header and stacks `css/nowo-chat.css` /
`js/nowo-chat.js` on `nowo_ui_styles` / `nowo_ui_scripts` with `parent()`, so the chat is styled even when your layout
does not include the dock (when it does, the dock does not load them a second time). Include the dock in that layout
(e.g. in `nowo_ui_modals`):

```yaml
nowo_ui_kit:
    layouts:
        admin: 'layouts/admin.html.twig'   # renders the UiKit canonical blocks
nowo_chat_kit:
    profiles:
        default:
            web_ui:
                layout_template: null      # null = nowo_ui_kit.layouts.admin
```

2.0: the 1.x `page_layout` option (deprecated since 1.5), its template `page_legacy.html.twig` and the Twig global
`nowo_chat_kit_page_layout` were removed; setting `page_layout` fails the container build. Use
`web_ui.layout_template`.

Opening `/chat/{uuid}` is a plain GET that changes nothing. With JavaScript, `nowo-chat.js` marks the conversation read
through the CSRF-protected `POST /api/conversations/{uuid}/read` (the page carries the URL, the newest message id and the
header token in `data-nowo-chat-read-*` attributes); without JavaScript, sending a message from the page marks the
conversation read up to that message.

### Page mode (1.13)

With JavaScript the page is the dock in **page mode**: the dock's list panel in the left column and one conversation in
the right column, with every option of the dock — your status (suggestions, **More statuses**), search, the filters
(All, Unread, Projects, Support, Closed, "Close all read"), new conversation, close / reopen, and the whole thread
(formatting toolbar and help, quick replies, emoji, @mentions, #references, edit / delete, reactions, pins, read
receipts, typing, the support assistant, buzz). The server-rendered list and thread above are hidden and stay the page
without JavaScript. The floating dock hides while the page is mounted.

- `/chat/{uuid}` opens that conversation; picking another one updates the address (`history.pushState`), Back / Forward
  show the previous one; `/chat/?archived=1` starts on **Closed**.
- 2.18.1: `/chat/{uuid}?focus=composer` also puts the focus in the composer once the conversation is shown, as picking
  it from the list does (e.g. redirect there right after your page created a channel). It never steals focus: nothing
  happens while a modal dialog is open or when the person already moved focus elsewhere. The parameter is removed from
  the address (`history.replaceState`), so a reload or Back does not focus again.
- Phones (≤ 768px): one column, the list or the conversation with a back button.
- Page mode needs the dock on the page: include `dock.html.twig` in the layout (as on every signed-in page). The
  bundle's `nowo-chat.js` starts it automatically. A host that mounts the dock itself keeps calling `mount(root)` (it
  detects `[data-nowo-chat-page-mode]`), or is explicit:

```ts
import { findChatPage, mount, mountPage, unmount } from '../vendor/nowo-tech/chat-kit-bundle/src/Resources/assets/src/index';

const page = findChatPage();                       // [data-nowo-chat-page-mode] or null
page === null ? mount(root) : mountPage(root, page); // same as mount(root)
mount(root, { page: null });                       // keep the floating dock on the chat page
unmount(root);                                     // the server-rendered page comes back
```

- Height: `--nowo-chat-page-height` (default `max(28rem, 100dvh - 14rem)`).

To change one part of the page without JavaScript, point `web_ui.templates.page` at a template that extends
`@!NowoChatKitBundle/page.html.twig` and overrides `nowo_chat_page_list` or `nowo_chat_page_thread` (page mode is built
from the dock templates, `_templates.html.twig`). Keep the content element with `data-nowo-chat-page-mode`. Theme the page and the dock once with UiKit: the
`--nowo-chat-*` tokens default to the `--nowo-ui-*` tokens. With the route prefix `/chat`, the list lives at `/chat/` (Symfony redirects `/chat` there).

To make the page fill your content area instead of using a height based on the viewport, set
`web_ui.page.full_height: true` (1.21). The page gets the class `nowo-chat-page--fill`; the stylesheet then turns its
parent and, under the UiKit bridge, the element around the host-page wrapper into flex columns, and keeps a minimum of
24rem. Your content area has to end up with a bounded height (a child of a flex column with a fixed height, for example),
or the page stays at that minimum. `--nowo-chat-page-height` does not apply on such a page.

### Sidebar sections (1.25)

The list becomes one grouped, collapsible sidebar (sections) on the full-page chat as soon as one
`ChatSidebarSectionProviderInterface` service exists, and in the floating dock too with
`web_ui.dock.sidebar_sections: true` (both without a provider shows the bundle's own sections only):

1. **Recent** — the five newest conversations, or with **Unread** every conversation with unread messages that is not
   muted (`ChatSidebarSection::POSITION_RECENT`, −1000);
2. your sections, ordered by `position` (default 0), then by provider priority and order;
3. **Direct messages and groups** — every listed conversation none of your sections shows (`POSITION_CONVERSATIONS`,
   1000).

**Rows (1.26).** A conversation row shows what the flat list does: the avatar with its status dot, `data-peer-status`
on the row (`available`, `busy`, `away`, `dnd`, `offline`), the peer's custom status after the name, the last message
under it and, on hover, a Close button (archives the conversation for the viewer, Undo in the notice). Your rows of a
listed conversation keep your icon and show its last message. Presence changes repaint the rows in place.

The search and the filters other than **All** keep listing flat, as in 1.24. Without any conversation and without any
row or action of yours, the list shows its usual empty state. With `web_ui.page.open_recent: true`, `/chat/` also opens
the most recent conversation beside the list on wide screens; it is shown, not read: nothing is marked read (no read
receipt for its people) until the viewer interacts with it: a pointer, touch, wheel or key inside it, or a Tab that
moves the focus into it. 1.25.1: focus alone does not count, so a host script that calls `.focus()` in the thread on
load does not mark it read.

```php
use Nowo\ChatKitBundle\Contract\ChatSidebarSectionProviderInterface;
use Nowo\ChatKitBundle\Model\ChatSidebarAction;
use Nowo\ChatKitBundle\Model\ChatSidebarItem;
use Nowo\ChatKitBundle\Model\ChatSidebarSection;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Nowo\ChatKitBundle\Repository\ChatConversationRepository;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Example: the room channels the viewer belongs to, "Browse channels" and "Create channel". */
#[AsTaggedItem(priority: 10)]
final class RoomChannelsSidebar implements ChatSidebarSectionProviderInterface
{
    public function __construct(
        private readonly RoomChannelAccess $rooms,                 // the host decides who sees which room (deny by default)
        private readonly ChatConversationRepository $conversations,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function sections(ChatUserInterface $viewer): iterable
    {
        \assert($viewer instanceof User);
        $rooms = $this->rooms->channelsOf($viewer);                // only rooms the viewer may read
        // One query for the conversations of these rooms (a room's conversation is created when it is first opened).
        $byKey = [];
        foreach ($this->conversations->findBy(['channelKey' => array_map(static fn (ChatRoomChannel $room): string => 'room:' . $room->getUuid(), $rooms)]) as $conversation) {
            $byKey[$conversation->getChannelKey()] = $conversation->getUuid();
        }
        $items = [];
        foreach ($rooms as $room) {
            $uuid    = $byKey['room:' . $room->getUuid()] ?? null;
            $items[] = new ChatSidebarItem(
                key: $room->getUuid(),
                label: $room->getName(),
                icon: $room->isPublic() ? 'channel' : 'private',
                // Opened in the chat, with the chat's own unread / mentions / muted; before its first message, a link
                // to the room's page (its "Open" creates the conversation).
                conversationUuid: $uuid,
                url: $uuid === null ? $this->urls->generate('chat_channel_show', ['uuid' => $room->getUuid()]) : null,
                subtitle: $room->getTopic(),
            );
        }

        yield new ChatSidebarSection('channels', $this->translator->trans('chat_channels.title'), position: 0, items: $items, actions: [
            new ChatSidebarAction('browse', $this->translator->trans('chat_channels.browse'), 'search',
                url: $this->urls->generate('chat_channels'), dialogUrl: $this->urls->generate('chat_channels_browse_dialog'), dialogSize: 'wide'),
            new ChatSidebarAction('create', $this->translator->trans('chat_channels.create'), 'plus',
                url: $this->urls->generate('chat_channels'), dialogUrl: $this->urls->generate('chat_channels_create_dialog')),
        ]);
    }
}
```

**What the bundle checks.** The provider decides what each viewer sees; the bundle never adds anything to it. It does
not trust it either: a row with a `conversationUuid` is shown only when that conversation exists and
`ChatAccess::canView()` lets the viewer read it (the rule of opening it; otherwise it is left out silently), and its
unread count, unread mentions and muted state always come from the chat — live, through the same Mercure / poll
updates as the list. A row with a `url` is a link with the counts you give. Link URLs follow the `web_ui.channels_url`
rule (a path or an absolute `http(s)` URL); anything else drops the row or the action. Texts are written with
`textContent`; labels and subtitles lose control and bidirectional characters and are cut to 80 / 160 characters.
Repeated section keys (the first provider wins), the reserved keys `recent` and `conversations`, and repeated row /
action keys inside a section are left out. Caps: 20 sections, 200 rows and 6 actions per section (rows past the 200th are
never looked up; the conversations are read 1 000 uuids per query, 4 000 at most). The provider runs on every sidebar
load (each list refresh): keep it to one or two queries, and return only what the viewer sees. A provider that throws
is logged (`error`) and skipped; the other sections still show. 1.25.1: the same happens when a section gets a row
that is not a `ChatSidebarItem` or an action that is not a `ChatSidebarAction` (its constructor throws), or when the
provider yields something that is not a `ChatSidebarSection`. The bundle counts the tagged providers without creating
them, so a provider is only built when the sidebar loads — still, keep its constructor light.

**Icons.** `channel` (#), `private` (a lock), any dock icon name — including one you add under `nowo_chat_kit.icons`
(`icons: {megaphone: 'tabler:speakerphone'}` → `icon: 'megaphone'`) — or a UX Icons name such as
`tabler:speakerphone`, rendered on the server (`iconSvg`, from your icon set; the browser keeps plain SVG shapes only).

**Actions and dialogs.** An action with `dialogUrl` opens a UiKit **remote form dialog** (the standard anatomy: header
with ×, the body that scrolls, the footer outside it; `md` for forms, `wide` for lists). The fragment is fetched
same-origin with credentials (`X-Nowo-Dialog: 1`), its form posts back inside the dialog, a `422` re-renders it, and a
`204` + `X-Nowo-Redirect` (or a step with `X-Nowo-Dialog-Location`) is followed — serve it with UiKit's
`RemoteDialogResponder`. Only same-origin `dialogUrl`s are accepted (checked on the server and again in the browser).
Fragment scripts never run: UiKit drops `<script>`, `iframe[srcdoc]`, non-http(s) iframes, `meta[http-equiv]`,
`<base>`, `<object>` / `<embed>`, SVG `animate` / `set` of `href`, inline `on*` handlers and `javascript:` /
`vbscript:` URLs before inserting it. It is defence in depth, **not a sanitizer**. What a fragment can still do once
inserted (it has the trust of your page), and the CSP directive that bounds each:

- `<style>` / `<link rel="stylesheet">`: restyle or cover the page, CSS attribute-selector exfiltration — `style-src`;
- a form with a cross-origin action, or any `method="get"` form: a native submission that leaves the page — `form-action`;
- `<input form="…">` / `<button form formaction>`: add fields to, or redirect, a form of the host page while the dialog
  is open;
- `<iframe src="https://…">` — `frame-src`; `<img>`, `<a ping>` beacons — `img-src`, `connect-src`;
- `<meta name="referrer">` loosens the referrer policy;
- `popovertarget` / `commandfor`, Stimulus `data-controller`, the chat's own `data-nowo-chat-open` links, and DOM
  clobbering by `id` / `name`.

So serve only your own markup: never user-controlled HTML unescaped, and never a user-chosen URL as `dialogUrl`; keep a
`script-src` without `'unsafe-inline'`. **CSRF:** the fragment's forms post with the session cookie (same-origin fetch,
`credentials: 'same-origin'`); `X-Nowo-Dialog` is not CSRF protection, so keep the form's own CSRF token (Symfony forms
do) and answer with `RemoteDialogResponder`. Behaviour in a fragment comes from delegated listeners or Stimulus
controllers on your page. The dialogs need UiKit's
`js/nowo-ui-dialog.js` (in UiKit's default scripts); without it the action is a plain link to `url` (else to
`dialogUrl`, the same URL in its full-page mode). On pages whose layout does not load it, set
`web_ui.dock.dialog_runtime: true` (1.26): the dock then loads it once (never a second copy, with the page's CSP nonce). When a dialog closes the sidebar reloads (a channel just created or
joined shows up) and the action gets the focus back.

**Keyboard and screen readers.** Each section is a disclosure (`aria-expanded`, `aria-controls`) over a listbox
(`role="option"`, `aria-selected` on the conversation shown); the sidebar is one tab stop: ↑ / ↓ move, ← folds a
section or goes up to its header, → unfolds it or goes in, Home / End, Enter / Space open, Delete closes a conversation
of the bundle's sections (1.26: also the row's Close button on hover — a pointer shortcut out of the tab order; the
option announces `aria-keyshortcuts="Delete"`). Folded sections (`collapsedByDefault` until the viewer opens them) and the Recent / Unread
choice are remembered per viewer on the device (`localStorage`, when available).

**Counts.** A channel row whose conversation the viewer has never opened (no participant row) counts its whole
history as unread, as the list does.

**Testing.** `data-testid="chat-sidebar-section-<key>"`, `chat-sidebar-item-<section>-<key>` (the bundle's rows:
`chat-sidebar-item-recent-<uuid>` / `chat-sidebar-item-conversations-<uuid>`), `chat-sidebar-action-<section>-<key>`,
`chat-sidebar-dialog-md` / `chat-sidebar-dialog-wide`. Keys may contain `-`, which also joins section and row in the
test id: keep keys that cannot meet (`a` + `b-c` and `a-b` + `c` give the same test id). The focus keys use `/`, so the
focus never moves to the wrong row.

### Grouped sidebar hooks (2.26)

Everything here is opt-in: with the defaults the sidebar, the list and *Explore channels* behave as in 2.25.

**Built-in actions.** A section can offer the bundle's own actions without a URL:
`ChatSidebarAction::builtIn('explore_channels' | 'create_channel' | 'new_message' | 'new_group', ?label, ?icon, ?key)`.
The bundle opens its own dialog (*Explore channels* wide, the others `md`, loaded when opened), and shows the action
only to a viewer it would offer it to: *Explore channels* while `channels.enabled`; *Create channel* only when the
channel policy lets the viewer create a channel in a scope of the current web context; *New message* always. A refused
action is left out of the answer, never shown disabled. `new_group` is a valid key kept for group conversations, which
the bundle does not have yet: until then it is never offered (no button, no dialog), and configuring it in
`conversations_actions` or `page.empty_state.actions` logs "new_group has no effect until group conversations exist"
at container build. After a join or a
create from a built-in action, the sidebar reloads and the focus lands on the new channel's row. `?browse=channels`
and `?new=channel` keep opening the dialogs. Since 2.26.1 the dock's own *Create channel* entry and the scope list of the
Create dialog (`GET …/api/channels/scopes`) follow the web context too, so a dialog opened in one context never
preselects a scope of another (creating still asks your policy per scope). `web_ui.sidebar.conversations_actions` puts built-in actions under
**Direct messages and groups**; `web_ui.list.header_channel_actions: false` removes the list header's # and search
buttons.

**Folded sections per person.** With `web_ui.sidebar.state_storage: person` the folded sections and the Recent / Unread
choice are stored with the person's chat preferences (`nowo_chat_user_settings.sidebar_state`). `GET …/api/sidebar`
answers them as `state` and `PATCH …/api/sidebar/state` (`{collapsed: {<key>: bool}, mode: recent|unread}`, CSRF
header, the action rate limiter) stores the keys sent over the stored ones. Only keys of sections this viewer may fold
are accepted (an unknown key is a 422, never stored), at most 20. To know those keys, every write asks your
`ChatSidebarSectionProviderInterface` for the viewer's sections: the write costs at most 3 statements of its own plus
whatever your providers run, so keep them cheap. Writes share the action rate limiter (240 per minute by default). localStorage stays as the first-paint cache. The client
API answers the same state in `me.preferences.sidebar`, and the personal data export and erase include it.

**Section counts.** `web_ui.sidebar.section_counts: true` shows on every header, folded or not, the number of unread
conversations among its rows (muted ones left out) and an @ marker when one has unread mentions. Both are part of the
header's accessible name and follow live messages and reads. The mention marker of a row from your provider comes from
its `mentions` in the sidebar answer and follows the live messages and reads of this person (a read in another window
clears it through the read broadcast); a mention cleared on the server by other means shows from the next sidebar load,
like the unread counts. The answer carries `counts: {unread, mentions}` per
section. A private channel the viewer is not a member of is never listed, counted or named, moderators included.

**Empty state.** `web_ui.page.empty_state` (`enabled`, `image`, `title`, `line`, `actions`) replaces "Pick a
conversation" in the thread column and the list's "No conversations yet" with a picture, a title, a line and built-in
actions (each under the same rule as above).

**Select filter.** `web_ui.list.filter_control: select` replaces the chips with one labelled select (All, Unread,
Mentions, Projects, Support, Closed). It adds an icon-only clear button while a filter is set and gives the search its
own visible label. On phones (≤ 768px) the select moves into a bottom sheet opened by "Filters (n)". The sheet is a
native modal dialog with a title and a close button, closed by the backdrop or Escape. **Mentions** lists the
conversations with unread mentions of the viewer (the list answers `mentions` per row with this option or with
`section_counts`). The icons come from `filter_icon` / `clear_icon`.

**Explore filter bar.** `web_ui.explore.filter_bar: true` gives *Explore channels* a wide dialog with:

- the search with its own label;
- an **Account** select when the person may explore more than one scope (the web context still narrows the scopes);
- **Include my archived channels** (2.26.1 label): the archived channels the person is a member of. An archived
  public channel they never joined is never listed (deny by default);
- icon-only filter and clear buttons;
- pages of 25 with **Join** / **Open**.

The API takes `?scope=`, `?archived=0|1` (absent: as 2.25) and `?facets=1` (the first page then lists
`scopes: [{key, label}]`). Labels come from the optional `ChatChannelScopeLabelInterface::scopeLabel($user, $scopeKey)`
on your channel policy (null or a failure shows the key).

#### How the host application adopts it

1. Apply the schema change of [UPGRADING "To 2.26.0"](UPGRADING.md#to-2260) (one nullable column).
2. Return built-in actions from your `ChatSidebarSectionProviderInterface` instead of your own links, for example:

   ```php
   return [new ChatSidebarSection('channels', 'Channels', items: $rows, actions: [
       ChatSidebarAction::builtIn('explore_channels'),
       ChatSidebarAction::builtIn('create_channel'),
   ])];
   ```

   Then drop your own permission checks for those buttons: the bundle filters them per viewer.
3. Configure what you want:

   ```yaml
   nowo_chat_kit:
       profiles:
           default:
               web_ui:
                   list: { header_channel_actions: false, filter_control: select }
                   sidebar: { state_storage: person, section_counts: true, conversations_actions: [new_message, create_channel] }
                   page: { empty_state: { enabled: true, image: /images/chat-empty.svg, actions: [explore_channels, new_message] } }
                   explore: { filter_bar: true }
   ```

4. Optionally implement `ChatChannelScopeLabelInterface` on the service you set as `channels.policy` to name the
   accounts in the Explore select (return null to show the key; never return a name the viewer may not see).
5. Remove your own folded-section storage, if you had one: with `state_storage: person` the bundle stores it.

**Testing.** `chat-sidebar-action-<section>-<kind>` (built-in buttons, `data-built-in`), `nowo-chat-empty-state`,
`data-part="filter-select"`, `filter-clear`, `filter-sheet-toggle`, `filter-sheet`, `channel-explore-account`,
`channel-explore-archived`, `channel-explore-filter`, `channel-explore-clear`.

## ChatKit-owned channels (2.19)

Off by default (`channels.enabled: false`). Turned on, people can create channels the chat itself owns, next to the
channels your `ChatChannelSourceInterface` offers (spec 010). Their keys start with `channels.key_prefix` (default
`chatkit:`); the resolver answers those keys from ChatKit's tables and everything else from your source, so every
existing feature (lists, unread, mentions, search, client API) works for both.

Your application provides one policy and, optionally, a group source:

```php
use Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface;
use Nowo\ChatKitBundle\Model\ChatChannelDecision;

final class ChannelPolicy implements ChatChannelPolicyInterface
{
    public function scopesOf(ChatUserInterface $user): array { return ['org:' . $user->organisationId()]; }
    public function defaultScope(ChatUserInterface $user, ?ChatRequestContext $page, ?string $clientContext): ?string { return null; }
    public function contextOf(string $scopeKey): ?string { /* scope → client API context; never assume equal */ }
    public function canCreate(ChatUserInterface $user, string $scopeKey): ChatChannelDecision { return ChatChannelDecision::allow(); }
    public function isModerator(ChatUserInterface $user, string $scopeKey): bool { return $user->isAdmin(); }
    public function peopleFor(ChatUserInterface $actor, string $scopeKey, ?string $query, int $limit): array { /* enabled, not anonymised, in the scope */ }
}
```

```yaml
nowo_chat_kit:
  profiles:
    default:
      channels:
        enabled: true
        policy: App\Chat\ChannelPolicy
        group_source: App\Chat\ChannelGroups   # optional: groups as members (two-level picker)
```

- **Members** are people (with a role: `admin` or `member`) and groups (`ChatGroupSourceInterface`, looked up by exact
  `(type, id)`). A member is whoever passes a person or group rule **now**, is in the channel's scope and is reachable.
- **Public / private:** a public channel is visible to everyone in its scope (2.21: they find and join it in *Explore*);
  a private one only to its members. Moderators (`isModerator()`) may manage and archive any channel of their scope but
  never read a private one they are not a member of, and are never named in system lines. 2.47: on a private channel
  they are not a member of, they may not add members (themselves included) or make it public (403
  `manage_forbidden`); rename, archive and removing members stay allowed.
- **Imported direct conversations (2.47):** a channel imported with `ChatImportChannel(direct: true)` has the kind
  `imported_direct`: private, plain members, locked — a member may only leave (every other change is 409
  `imported_direct_locked`); anyone else, moderators included, gets the 404 of an unknown channel. The host hides,
  shows again or discards it through `ChatImportedDirectChannelsInterface` (see UPGRADING 2.47.0). 2.48: pass
  `held: true` too to create it hidden (nobody ever sees it until `unhide()`), filter `list()` by `held`, and members
  find their own imported direct conversations by name in *Explore channels*.
- **Rules:** names are normalised (2–60 characters, a letter or number, no control or bidi characters, no mixed
  scripts) and look-alikes of a taken name are refused (409 `name_taken`); the last admin cannot leave or step down
  while others remain (409 `last_admin`); someone who is a member through a group is told to close the channel
  instead of leaving (422 `leave_through_group`); an archived channel is read-only for everyone.
- **Web UI:** *Create channel* next to *New message* (and `?new=channel` on any page with the dock), *Channel settings*
  and *Add members* in the window header of an owned channel. 2.21: *Explore channels* next to them (and
  `?browse=channels`): a search over the public channels of the person's scopes and their own channels (name and
  description, look-alike spellings folded), a page at a time, with **Join** or **Open** on each row.
- **Client API v1:** `/channels…` routes when `me.features.channelManagement` is true; an owned channel belongs to the
  context `contextOf()` maps its scope to. See `docs/openapi/chat-client-v1.yaml`.
- **Host code and MCP tools:** `Nowo\ChatKitBundle\Contract\ChatChannelsInterface` (create, update, archive, leave,
  rules, `channelsOf($scope)`, `canWrite($user, $channelUuid)`; 2.21: `explore($user, $q, $cursor, $limit, $context)`
  and `join($user, $uuidOrKey, origin: mcp, idempotencyKey: …)`; 2.23: `channelRefsFor($user)`), with the same checks
  and codes. Recommended agent
  tools: `explore` and `join` on by default (read tools and a join only add the agent's own person to a public channel).
- **A sidebar of the person's channels (2.23):** `ChatChannelsInterface::channelRefsFor($user)` returns
  `list<ChatChannelRef>` (`key`, `uuid`, `conversationUuid`, `name`, `visibility`, `archived`, `unread`, `mentioned`;
  `toArray()` for JSON) — the channels `channelsFor()` returns, in creation order, in a constant number of queries
  (the channel list, the unread counts and the unread mentions; the group source once per scope of the person). Use it
  on every page load instead of `channelsFor()`, which builds the full view (member count, permissions) per channel.
  Host code only: neither filters by client context (every scope of the person); for a client bound to one context,
  keep the channels whose scope `contextOf()` maps to it. `ChatChannelsInterface` is implemented by ChatKit and may
  gain methods in minor versions: decorate the service rather than implementing the interface.
- **Your own channels in *Explore* (2.21, optional):** implement `ChatChannelDiscoveryInterface::discoverable($user,
  $scope, $query, $cursor, $limit)` and set `channels.discovery_source`. They are listed after ChatKit's channels, scope
  by scope, read only (people join them in your application).
- **Who finds what, and where channels may be public (2.22, optional):** implement on your `channels.policy` service
  `ChatChannelExplorePolicyInterface::explorableScopesOf($user)` (the scopes whose public channels the person may find,
  open and join; a subset of `scopesOf()`, which keeps deciding membership) and / or
  `ChatChannelVisibilityPolicyInterface::allowsPublic(?$actor, $scope)` (create and *make public* answer `403
  visibility_forbidden` when it says no; the import makes such channels private and reports how many). Example: a scope
  shared by every organization keeps its members' channels while only platform managers find and create public ones.
- **Events:** `ChatChannelChangedEvent` (one per change: `created`, `renamed`, `member_added` …, with the actor's
  reference, their capacity and the origin) and `ChatChannelDeniedEvent` for your audit log.
- **Import:** `bin/console nowo:chat:channels:import [--dry-run] [--batch=100] [--after-key=…]` moves your channels in
  through `ChatChannelImportSourceInterface`, keeping keys and uuids (so messages, mutes, read state and links stay).

### Deleting a channel (2.40)

*Channel settings* → **Delete channel** puts a ChatKit-owned channel in a trash for `channels.trash_days` (30 by
default); its admins restore it from **Explore channels** → **Deleted channels**, and the daily `nowo:chat:purge`
deletes it for good afterwards. Host code uses the facade:

```php
$channels->deleteChannel($actor, $channelUuid, 'ops');      // the channel's name, typed again
$channels->trashedChannels($actor, 'org:acme');             // what the actor may restore
$channels->restoreChannel($actor, $channelUuid);            // ['channel' => …, 'renamed' => bool]
```

Who: the channel's admins and the moderators of its scope; for a **private** channel a moderator must be a member of
it (anyone else gets `404 not_found`, as for an unknown channel). Mark the channels that must stay with
`channels.undeletable_names` or a `ChatChannelDeletePolicyInterface` on `channels.policy` (a rename does not escape
the port, which identifies channels by key and uuid). 2.43: implement `ChatChannelBatchDeletePolicyInterface` instead
(it extends it) so a host call of `ChatChannelsInterface::channelsFor()` (a host application or MCP channel list) asks at most
once, and only when it first needs a delete permission — `undeletableUuids(list<ChatChannelDeleteRef>)` answers the
uuids of the list
that must stay, for the channels whose name is not configured; single reads still call `isUndeletable()`. A failing
or malformed batch answer marks the whole list undeletable (fail closed), uuids not asked are ignored (answer them
byte for byte as given), `undeletableUuids()` must not call back into ChatKit, and a decorator of the policy must
forward the interface. See [API.md](API.md#channel-delete-and-trash-240).

### Host links in *Channel settings* (2.46)

*Channel settings* can list links to pages of your application, for example the host application's *Previous histories* for the
people who manage the channel. Implement the optional port; with autoconfiguration the service is tagged
`nowo_chat_kit.channel_settings_links` (several providers are asked in tag priority order):

```php
use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

final readonly class ChannelSettingsLinks implements ChatChannelSettingsLinksInterface
{
    public function linksFor(ChatUserInterface $viewer, ChatChannelView $channel): array
    {
        return $channel->canManage
            ? [new ChatHostLink('Previous histories', '/chat/channels/' . $channel->uuid . '/histories', 'history')]
            : [];
    }
}
```

- **Per viewer:** `ChatChannelView` is the channel as the viewer sees it (`uuid`, `key`, `conversationUuid`,
  `scopeKey`, `name`, `visibility`, `archived`, `myRole` — `admin`, `member` or null for a moderator or a visitor of a
  public channel —, `canManage`). Return only what this person may follow, and check them again on the page.
- **Values:** `ChatHostLink` validates in its constructor (`InvalidArgumentException` otherwise): `label` is plain
  text you already translated (1–80 characters, no control or bidirectional characters); `url` is a same-origin path:
  one leading `/`, printable ASCII only (percent-encode the rest), never `//`, a backslash, a scheme, whitespace or a
  control character, at most 2048 bytes; `icon` matches `^[a-z0-9-]{1,64}$`.
- **Where:** the dock's `GET /chat/api/channels/{uuid}` answers `links: [{label, url, icon}]` next to `channel` when
  at least one provider exists (none: no `links` key, the answer is as before). The dialog draws them as plain links
  under *Related pages* (`chat.channel_links`), each label through `textContent` and its icon from the dock's icon
  helper (`icons` map with `icon_set: ux_icon`, for example `icons: {history: 'tabler:history'}`; else a built-in dock
  icon; else `link`). The links are read again on every settings read (open and after each change). The client API
  v1 and MCP do not carry them (the paths are web pages of your application).
- **Limits and failures:** at most 10 links (`ChatChannelSettingsLinks::MAX_LINKS`; once full, later providers are
  not asked). A provider that throws — also a `ChatHostLink` refused while it builds its list — shows none of its
  links for that request; an element that is not a `ChatHostLink` is dropped alone. Both are logged as warnings with
  the classes only, never the exception message, and the settings always open (fail closed, the other providers still
  answer).
- **Worker mode:** asked on every read and never memoised by ChatKit; keep the provider cheap and stateless.

## Importing chat history (2.25)

ChatKit can take the history of another chat system (messages, threads, reactions, pins) into its own channels. The
import is a PHP facade for **host code only** (a console command or a Messenger job of yours that reads the export): there
is no HTTP route and no MCP tool. Direct messages are out of scope; files are not stored yet (they are counted and
listed, the message is kept).

```yaml
nowo_chat_kit:
    profiles:
        default:
            channels: { enabled: true, policy: App\Chat\ChannelPolicy }
            import:
                enabled: true
                policy: App\Chat\ImportPolicy   # required with enabled
                # chunk_size: 200, chunk_bytes: 2097152, max_guests: 500, lease_seconds: 120
```

### The policy port

```php
use Nowo\ChatKitBundle\Contract\ChatImportPolicyInterface;
use Nowo\ChatKitBundle\Model\ChatUserInterface;

final class ImportPolicy implements ChatImportPolicyInterface
{
    public function mayImport(?ChatUserInterface $actor, string $scopeKey, string $source): bool
    {
        // $actor is who began the run (null for a console job). Answer from current data: it is asked on every call
        // of the facade, never remembered, so revoking the right stops a running import at its next call.
        return $actor === null || $this->admins->managesScope($actor, $scopeKey);
    }
}
```

### The facade

`Nowo\ChatKitBundle\Contract\ChatImportInterface` (autowire it). Every call may throw
`Nowo\ChatKitBundle\Import\ChatImportException` with a `$reason` (`import_disabled`, `import_forbidden`, `run_not_found`,
`run_finished`, `run_busy`, `channel_not_found`, `channel_sealed`, `channel_busy`, `channel_has_native_messages`,
`channel_conflict` (2.39), `target_forbidden` (2.39), `channels_not_sealed`, `invalid_external_id`, `invalid_name`,
`chunk_too_large`, `conflict`) and, for `run_busy` and `conflict` (`CONFLICT_001`), a `$retryAfterSeconds`.

| Call | What it does |
|------|--------------|
| `begin(ChatImportStart)` | Opens a run, idempotent by `(scopeKey, source, runKey)`: the same key answers the same run (`resumed: true`). |
| `upsertChannel(run, ChatImportChannel)` | Creates or updates the channel of an external key in the run's scope (name, topic, visibility, archived, members as person rules), or (2.39) imports into an existing channel (`targetChannelUuid`, [below](#importing-into-an-existing-channel-239)). 2.39: a name another channel of the scope holds is refused (`channel_conflict`) unless `allowSuffix: true`, which gets `-2`, `-3` … (`renamed: true`); a refused name gets `import-<id>`. The visibility is `private` unless you pass one. **The channel stays hidden** (no list, Explore, search, client API, write) until it is sealed. Members outside the scope or unreachable are skipped and counted (`membersSkipped`; `membersAdded` counts the new rules). The view says `target: created` or `existing`. |
| `upsertGuests(run, list<ChatImportGuest>)` | People of the source without an account: a guest author row each (never a user), idempotent by external id. Returns `externalId => guest uuid`. |
| `importMessages(run, channelKey, list<ChatImportMessage>)` | At most `chunk_size` messages per call, idempotent by external id (a re-run counts `duplicates`; 2.39: a message already imported into a channel the key pointed at before counts `duplicatesElsewhere` and is not written). The channel key is ChatKit's key or the external key. |
| `sealChannel(run, channelKey)` | Ends the channel's import: thread counters, the newest `max_pins` pins kept, a system line "Imported from <source> on <date>" (in the reader's language), the read floor, the activity time; the channel becomes visible. |
| `discardChannel(run, channelKey)` | Drops what the run imported into the channel: a new channel goes entirely; a delta keeps the history that was there. |
| `finish(run)` | Closes the run (`channels_not_sealed` while one is still importing) and reports the totals. |
| `status(run)` | The run's channels and counts (works after `finish` too). |

What a chunk does with each message:

- **Bodies** are Markdown, sanitised as `send` does; card tokens (`!link[…](…)`) and references (`#[…](…)`) become plain
  text; a mention `@[Name](publicId)` stays one only for the people you list in `mentionable` (in the scope and
  reachable, at most 20); others become `@Name`. Bodies over 4000 characters are cut at a word with
  "… (shortened on import)". A body that is not UTF-8 is skipped (`invalid_body`).
- **Times**: `createdAt` (and `editedAt`) are kept; a time in the future or before 2000 is skipped (`invalid_timestamp`);
  a message older than `retention_days` on its original time is never imported (`retention`).
- **Authors**: `ChatImportAuthor::user($user)` or `ChatImportAuthor::guest($externalId, $name)` (the name creates or
  renames the guest inline; without one the guest must exist: `unknown_guest`). A person outside the run's scope (or
  unreachable), as for members, is never written: the message is skipped (`unknown_author`); a reactor is dropped
  (`reactorsDropped`), a pin by such a person too (`pinsDropped`), and a channel creator is not kept. An erased guest
  is never written to again (`unknown_guest`); a later delta that names the same source id creates a new guest, so stop
  importing an erased person (or map them to nobody).
- **Threads**: `threadParentExternalId` puts a reply in its root's thread. A reply that comes before its root gets a
  placeholder root ("Original message not imported", authored by no one: "Unknown author") that the root fills in
  place when it arrives.
- **Reactions** of mapped people with accepted emoji are stored; others are dropped and counted
  (`reactionsDropped`, `reactorsDropped`, plus your own `unmappedCount`). Map the source's emoji to the accepted list
  **exactly**: the comparison is byte for byte, so `❤` without the variation selector U+FE0F is not `❤️`, and a
  skin-tone variant is not its base emoji. Two entries with the same emoji (variants you mapped to one) are one emoji;
  each person counts once.
- **Nothing else happens**: no notification, push, unread count, Mentions-feed row, realtime event, digest, link card or
  message event. Members see the channel on their next list after the seal; everything imported is read for everyone.
- Imported messages cannot be edited and do not offer "Mark unread"; their mapped author may delete them at any time.

```php
$run = $import->begin(new ChatImportStart('org:42', 'other_chat', 'workspace-T1', $admin));
$channel = $import->upsertChannel($run->uuid, new ChatImportChannel('other_chat:T1:C1', 'general', 'Company news',
    members: [new ChatImportMember($ana), new ChatImportMember($luis, ChatChannelRole::Admin)]));
$import->upsertGuests($run->uuid, [new ChatImportGuest('U9', 'Former colleague')]);
foreach ($export->chunks('C1', 200) as $chunk) {
    $view = $import->importMessages($run->uuid, $channel->channelKey, array_map(fn ($m) => new ChatImportMessage(
        $m['ts'], $m['user'] ? ChatImportAuthor::user($m['user']) : ChatImportAuthor::guest($m['guest']),
        $m['text'], $m['at'], threadParentExternalId: $m['thread_ts'], mentionable: $m['mentioned'],
    ), $chunk));
    // $view->imported, $view->duplicates, $view->skipped (externalId + reason), $view->counts
}
$import->sealChannel($run->uuid, $channel->channelKey);
$report = $import->finish($run->uuid);
```

**Resuming** after a crash: call `begin()` with the same key and send the same chunks again; what was stored counts as
`duplicates`. **Later deltas**: a new run may add newer messages to a sealed channel as long as nobody has written in
it since (`channel_has_native_messages` otherwise). A delta never changes what the channel's admins decided since the
first seal: the source's visibility and members apply only until then (a channel made private stays private, a person
removed stays out); the name, topic and archiving still follow the source. A channel that another run is still
importing is refused (`channel_busy`): finish or discard that run first. A channel's `createdAt` outside
2000-01-01 … now + 5 minutes is refused (`invalid_timestamp`).

### Importing into an existing channel (2.39)

When the scope already has the channel (created by hand, or by an earlier import under another key), name it as the
target: `new ChatImportChannel($key, $name, targetChannelUuid: $channelUuid)`. ChatKit maps the external key to that
channel and **keeps the channel as it is**: its name, description, visibility, admins and archive state never change,
and a private channel never becomes public. The source's members join only with `addMembers: true`, always as
`member` (never `admin`; existing rules never change; the run's actor is never added). The channel is hidden while it
is imported, like a new one, and visible again at the seal or the discard; a run you abandon keeps it hidden, so
finish or discard every run (`status()` lists its importing channels). A discard deletes only the rows its run wrote
(a channel line or a host bot's card written meanwhile stays). Its own lines ("created the channel" …)
stay first and read; the imported history follows them, in the source's time order. The seal posts the import line as
usual. A later run of the same key, with or without a target, still keeps the channel as it is.

The target is checked on every call, under the channel's lock:

| Refusal | When |
|---------|------|
| `channel_not_found` | Unknown uuid, another scope's channel, or a direct, support or project conversation |
| `channel_busy` | Another run is importing that channel |
| `target_forbidden` | A run without an actor (a console job); the actor is not in the scope; the channel is private and the actor is not a member (a moderator too); the actor is neither an admin of the channel nor the scope's moderator; the channel is archived |
| `channel_conflict` | `conflictReason: key_in_use`: another external key imports into that channel; `key_importing`: this key is being imported into another channel right now (discard it there first) |
| `channel_has_native_messages` | A person's message, a bot card or a buzz is already in the channel (channel lines do not count) |

**Name clashes without a target.** A source channel whose name (or a look-alike) another channel of the scope holds,
archived ones included, is refused with `channel_conflict` and `conflictReason: name_taken`. When the run's actor could
choose that channel as the target, `ChatImportException::$channelUuid` is its uuid; when the actor can see it or could
choose it, `$archived` says whether it is archived (null otherwise, like the uuid, and always null for a console run).
`$refused->details()` gives all of it as JSON-ready details (`reason`, and `conflictReason`, `channelUuid`, `archived`,
`retryAfterSeconds` only when set) for your own API or UI. To offer a target: offer it ("import into #name"), or pass `allowSuffix: true`
for a new channel `name-2`. A public channel is never created next to a private channel of the same name, even with
`allowSuffix` (pass `private`, or another name).

**Moving a key.** A key already imported into channel X may be pointed at another channel by a later run (with a
target): the key moves, X keeps everything it holds, and the messages X holds are not written again
(`duplicatesElsewhere` in the chunk view and counts). Discarding the target drops only what that run wrote and the
key's mapping it made.

```php
try {
    $view = $import->upsertChannel($run->uuid, new ChatImportChannel($key, 'cofundadores', null, ChatChannelVisibility::Public));
} catch (ChatImportException $refused) {
    if ($refused->conflictReason !== ChatImportException::CONFLICT_NAME_TAKEN || $refused->channelUuid === null) {
        throw $refused;
    }
    // The admin chose "import into the existing channel".
    $view = $import->upsertChannel($run->uuid, new ChatImportChannel($key, 'cofundadores', targetChannelUuid: $refused->channelUuid, addMembers: false));
}
// $view->target === 'existing'; $view->count('membersAdded'), $view->count('membersSkipped')
```

**One call per run at a time**: every call takes the run's lease; a second call of the same run meanwhile gets
`run_busy` (retry after `$retryAfterSeconds`). Process a run's channels one after another, or use one run per channel.
A worker killed mid-call frees the lease after `lease_seconds`.

**Events** (audit): `ChatImportedEvent` per sealed channel, `ChatChannelChangedEvent` (`imported`, origin `import`,
capacity `system`), `ChatImportFinishedEvent` per run. No message event is dispatched for imported rows.

**Privacy**: imported messages of mapped people are theirs (`ChatPersonalData::export()` marks them `imported`,
`erase()` removes them like any other). Guests: find one with `ChatGuestAuthorsInterface::find($scopeKey, $source,
$externalId)`, then `ChatPersonalData::exportGuest($uuid)` / `eraseGuest($uuid)` (messages become text-less
tombstones shown as "Deleted user", the source id is forgotten, `ChatGuestErasedEvent`). Deleting a conversation also
deletes its import mappings.

## Client API for native clients (2.4)

Desktop and mobile apps do not use the dock's session API. They use the versioned client API at `<prefix>/chat/v1`,
with Bearer tokens of your own token system. To turn it on:

1. Implement `ChatClientPrincipalResolverInterface` and, optionally, `ChatClientContextPolicyInterface`.
2. Name them under `client_api`.
3. Import the `nowo_chat_kit_client_api` routes.
4. Give the path a stateless firewall.

[API.md](API.md) is the reference: routes, token bodies, contexts, limits, errors, and a host application example.

Since 2.24 the same `context_policy` can also narrow the web chat's lists to the context the person chose in your
header: see [`ChatWebContextResolverInterface`](#chatwebcontextresolverinterface-optional-224).

Since 2.18 every conversation, message and thread carries `webUrl` for "Open in the browser" once you alias
`Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface` to your own resolver (the default answers `null`). It gets a
`ChatWebUrlTarget` (`type` `conversation`, `message` or `thread`, the reader's public id, the conversation, the message
or thread root, the client context) for items the reader may open, and must return an absolute `https:` / `http:` URL
or `null`; build it with the router, without a query. See [API.md, "Web links and deleted
messages"](API.md#web-links-and-deleted-messages-218).

Since 2.5 the API also writes (send, thread replies, reactions, edit and delete of one's own message) once you set
`client_api.writes: true` and your resolver grants `chat:write`. Every write needs an `Idempotency-Key` and goes through
the same service as the dock. See [API.md, "Writes"](API.md#writes-25).

Since 2.28 clients can search the people one may write to (`GET contacts`) and open a direct conversation
(`POST direct`). Both are off until you set `client_api.contacts: true` or, with a context policy, alias
[`ChatContextDirectoryInterface`](#chatcontextdirectoryinterface-optional-228).

Since 2.30 clients can read one card's current state, mark a conversation unread from a message and mark a thread as
read with no setting (the dock's own rules and services). Running a card's `post` / `select` action needs
`client_api.card_actions: true`, which is **off by default**: check your `ChatCardActionHandlerInterface` handlers
first. Through the client API they receive the same `ChatCardScope` as from the dock, plus `$api = true` and
`$contextKey` (the request's context); there is no web session and no organization open in it, so a handler must decide
from the scope alone. A handler that checks the permission again in `handle()` keeps working. Until the switch is on (and
for tokens without `chat:write`, or with `client_api.writes` off) the client API lists no `post` / `select` action on any
card. See [API.md, "Card actions and read markers"](API.md#card-actions-and-read-markers-230).

```yaml
nowo_chat_kit:
    profiles:
        default:
            client_api:
                writes: true
                card_actions: true # 2.30, after checking your card action handlers
```

Since 2.31 clients search too, with no new setting: `GET search/messages` is the web's message search (`search.enabled`,
off by default) narrowed to the request's context, and `GET conversations?q=` filters the list as the dock's search box.
People are found with `GET contacts` (2.28). A client never finds a message the person cannot find on the web, and the
web search and every client of the person share one budget (`limits.searches_per_minute`). A host that wants no search in
clients keeps `search.enabled` off. See [API.md, "Search"](API.md#search-231).

Since 2.32 clients have the message tools of the dock, with no new setting: message info (`message_menu.message_info`),
edit history (`message_menu.edit_history`), save and the Saved list (`message_menu.save`), pins, a message's link and the
resolution of a chat link. Each follows its web item and rule; save and pin also need `client_api.writes` and
`chat:write`. See [API.md, "Message tools"](API.md#message-tools-232).

Since 2.33 clients forward messages as the dock does (`message_menu.forward`, no new setting): `GET forward-targets` and
`POST …/forward`, with `client_api.writes` and `chat:write`. The source and every target must be in the request's context;
files and typed cards are never forwarded. See [API.md, "Forward"](API.md#forward-233).

Since 2.34 clients change the person's own state as the dock does, with no new setting: status, automatic reply, chat
settings, quick replies and (with `web_ui.sidebar.state_storage: person`) the sidebar state, plus "Close all read",
typing and buzz. Every write needs `client_api.writes` and `chat:write`; typing takes no `Idempotency-Key` and has the
dock's typing budget. These settings are one per person, the same in every context; "Close all read", typing and buzz
follow the request's context. See [API.md, "The person"](API.md#the-person-234).

Since 2.35 clients read and change the pinned links of a conversation as the dock does (`links.enabled`; writes need
`client_api.writes` and `chat:write`), with `client_api.link_previews` (off by default) ask the host's link previews for
the links of a draft (`GET link-previews`, only the host's provider; ChatKit fetches nothing) and, with `client_api.host_entries` (off by default), list the host's composer
actions and message menu entries with the host page each one opens. See [API.md, "Links and composer"](API.md#links-and-composer-235).

## Events

| Event | When | Typical use |
| --- | --- | --- |
| `ChatMessageSentEvent` | a message or buzz was stored and published | counters, bots, audit |
| `ChatClientApiWriteEvent` | 2.5: a client wrote through the client API (action, token id, conversation and message uuids, `replayed`; never the text or the token). Dispatched again on an Idempotency-Key replay (`replayed: true`); listeners must not throw (the write is committed) | audit which device wrote |
| `ChatMessageDeletedEvent` | a message was deleted (by its author; `moderated` is true only on tombstones from before 1.4) | audit |
| `ChatSupportStatusChangedEvent` | a support thread was resolved (`by` = agent) or reopened (`by` = owner) | inbox counters, notifications |
| `SupportTicketCreatedEvent` | a requester chose a topic and a ticket opened (`ticket`, `requester`) | notify the support agents |
| `SupportTicketReopenedEvent` | a ticket went back to open: Continue, Reopen, the requester's reply to a resolved ticket, an agent (`by`) | notify the agents / the assignee |
| `SupportTicketStatusChangedEvent` | a deliberate status change (`previous`, `by`); not the automatic open ↔ waiting switch | notify the requester |
| `SupportTicketAssignedEvent` | a ticket was assigned or unassigned (`assignee` null), by an agent or by the topic's default assignee | notify the assignee |
| `ChatMentionEvent` | a stored message mentions members (`users`: only the people an edit adds; `edited`) | notify the mentioned people |
| `ChatChannelOpeningEvent` | 1.21: before a channel's conversation is created; a listener can refuse (`channelKey`, `scope`, `channel`, `user`, `deny(reason)`) | plan limits, quotas ([below](#refusing-to-open-a-channel)) |
| `ChatLinkAddedEvent` | 1.19: a link was pinned to a conversation (`link`, `by`) | notify, audit |
| `ChatLinkUpdatedEvent` | 1.19: a pinned link changed (`link`, `by`, `previousUrl`, `previousTitle`) | audit |
| `ChatLinkRemovedEvent` | 1.19: a pinned link was removed (`conversation`, `uuid`, `url`, `title`, `by`) | audit |
| `ChatConversationDeletedEvent` | 2.0: a conversation was deleted for good by `deleteConversation()` / `purgeChannel()` (ids only: `conversationId`, `conversationUuid`, `kind`, `channelKey`, `messageIds`), once, after ChatKit's unit of work (durable only when an outer transaction of yours commits) | drop your references (search index, projections) |

Browser (DOM) events of the dock are described with their feature: `nowo-chat:before-send`, `nowo-chat:insert-card`,
`nowo-chat:slot-payload`, `nowo-chat:secret-handoff` and, since 2.27, `nowo-chat:web-context-switch`
([Unread in other contexts and the switch offer](#unread-in-other-contexts-and-the-switch-offer-227)). The
`detail.context` of `nowo-chat:web-context-switch` comes from the page: any script can dispatch it with any key, so
check on your server that the viewer belongs to that context before switching.

### Event id getters (2.0)

Read ids, not objects: with the private entity manager the event's entities and users are ChatKit's instances, so a
listener stores references by id (`$em->getReference(User::class, (int) $event->byReference())`,
`$em->getReference(ChatConversation::class, $event->conversationId())`) and flushes its own manager. The `*Reference()`
getters return the key the chat stores for the user (the host user id as a string; the `ChatUserReferenceInterface`
reference in the string mode); the public id is the chat's own `getChatPublicId()`. The entity and user properties of
the events are deprecated since 2.0 and removed in 3.0.

| Event | Row ids | User keys (host user id) | Public ids |
| --- | --- | --- | --- |
| `ChatMessageSentEvent` | `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()`, `threadRootUuid()` | `authorReference()` (nullable) | `authorPublicId()` (nullable) |
| `ChatMessageEditedEvent` | `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()` (`revisionId` property) | `authorReference()` (nullable) | via `messageView()` |
| `ChatMessageDeletedEvent` | `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()` | `byReference()` | `byPublicId()` |
| `ChatMessageSavedEvent`, `ChatMessageUnsavedEvent` | `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()` | `userReference()` | `userPublicId()` |
| `ChatMentionEvent` | `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()` | `mentionedReferences()` | `mentionedPublicIds()` |
| `ChatThreadReplyEvent` | `rootId()`, `rootUuid()`, `replyId()`, `replyUuid()`, `conversationId()`, `conversationUuid()` | `replyAuthorReference()` (nullable) | via `replyView()` |
| `ChatMessageForwardedEvent` | `sourceId()`, `sourceUuid()`, `sourceConversationId()`, `sourceConversationUuid()`, `messageId()`, `messageUuid()`, `conversationId()`, `conversationUuid()` | `actorReference()` | `actorPublicId()` |
| `ChatMessageForwardingEvent` | `sourceId()`, `sourceUuid()`, `sourceConversationId()`, `sourceConversationUuid()`, `targetConversationId()`, `targetConversationUuid()` (nullable) | `actorReference()`, `recipientReference()` (nullable) | `actorPublicId()`, `recipientPublicId()` (nullable) |
| `ChatConversationMarkedUnreadEvent` | `conversationId()`, `conversationUuid()`, `fromMessageUuid` | `userReference()` | `userPublicId()` |
| `ChatSupportStatusChangedEvent` | `conversationId()`, `conversationUuid()` | `byReference()` (nullable) | `byPublicId()` (nullable) |
| `SupportTicketCreatedEvent` | `ticketId()`, `ticketUuid()` | `requesterReference()` | `requesterPublicId()` |
| `SupportTicketAssignedEvent` | `ticketId()`, `ticketUuid()` | `assigneeReference()` (nullable), `byReference()` | `assigneePublicId()` (nullable), `byPublicId()` |
| `SupportTicketReopenedEvent`, `SupportTicketStatusChangedEvent` | `ticketId()`, `ticketUuid()` | `byReference()` | `byPublicId()` |
| `ChatLinkAddedEvent`, `ChatLinkUpdatedEvent` | `linkId()`, `linkUuid()`, `conversationId()`, `conversationUuid()` | `byReference()` | `byPublicId()` |
| `ChatLinkRemovedEvent` | `conversationId()`, `conversationUuid()`, `uuid` (the removed link) | `byReference()` | `byPublicId()` |
| `ChatChannelOpeningEvent` | `channelKey`, `scope` | `userReference()` | `userPublicId()` |
| `ChatMentionsErasedEvent` | `messageIds`, `skippedMessageIds` (scalars already) | `publicId` | `publicId` |
| `ChatConversationDeletedEvent` | `conversationId()`, `conversationUuid()`, `messageIds` (scalars already; the rows are gone) | — | — |

### Refusing to open a channel

`ChatChannelOpeningEvent` (1.21) runs in `ChatService::openChannel()` and (2.18.1) `ChatService::channelConversation()`,
the only places a channel conversation is created, after the access check and before anything is written. It runs only
when the conversation does not exist yet: a channel already in use always opens.

2.18.1: the conversation lists (web page and dock, JSON API, client API `GET conversations` first page,
`ChatQueryInterface::conversationsFor()` first page) create the missing rows of the channels `channelsFor()` offers and
`canUse()` allows (at most 100 per list call), so a channel whose members come from its audience is listed before
anyone posts. The event therefore also runs on a list, with the viewer as its user: a refusal there just leaves the
channel out of that list (no error), and the next list asks again. Existing installations backfill lazily this way.
`$event->origin` says why: `open` (`ChatChannelOpeningEvent::ORIGIN_OPEN`, someone opens the channel) or `list`
(`ORIGIN_LIST`, a list is read); 2.19 adds `create` and `import` for ChatKit-owned channels. A quota listener charges only on `open`:

```php
if (ChatChannelOpeningEvent::ORIGIN_OPEN !== $event->origin) {
    return; // a list read: nobody asked for this channel, take no lock and charge nothing
}
```

`channels.create_on_list: false` (env-only) turns the creation on lists off (the 2.18.0 behaviour).

```php
#[AsEventListener]
final readonly class ChannelQuota
{
    public function __invoke(ChatChannelOpeningEvent $event): void
    {
        if ('project' !== $event->scope) {
            return;
        }
        $plan = $this->plans->lockForChannel($event->channelKey); // SELECT … FOR UPDATE, before counting
        if ($this->channels->countFor($plan) >= $plan->channelLimit()) {
            $event->deny($this->translator->trans('chat.channel_limit'));
        }
    }
}
```

- `scope` is what the key says before its first `:` (`project` for `project:<uuid>`), null when it has none.
- After `deny()` no conversation and no participant row exist, and later listeners do not run. The API answers 403
  `{ok: false, error: "channel_denied", message: <reason>}` (no `message` without a reason); the dock prints the reason as
  text in the people picker, or in a notice of the opened list after a `data-nowo-chat-open` link. Without a reason it
  shows its generic error.
- The reason goes to the person who asked: give it translated, plain, and without other people's data.
- Code of yours that calls `ChatService::openChannel()` catches `ChatChannelDeniedException` (`channelKey`, `reason`). Inside
  your own transaction on MySQL's repeatable read, losing a first opening to someone else throws the unique-key error
  instead, because your snapshot cannot see their row: retry after your transaction.
- The event and the create share one transaction. For an exact limit, lock your own row with `SELECT … FOR UPDATE`, on the
  connection of the chat's EntityManager, then count. Make the lock the first read in your listener: on MySQL's repeatable
  read, an earlier plain read, such as loading the entity you are about to lock, fixes the snapshot and the count goes
  stale. A count with no lock lets two people opening two new channels at the same moment both pass, and a transaction
  your listener commits itself ends before the conversation is written.
- A refusal or an exception from a listener writes no conversation or participant row, and the EntityManager stays open.
  What your listener flushed stays, even on a refusal; what it did not flush stays pending, and the bundle does not flush it.
- This is a limit on creating channels, not a per-user limit or an access check: once a channel exists, everyone
  `canUse()` allows opens it without the event. Two people opening the same new channel can both fire it: one creates the
  row and the other gets that conversation, even if your listener denied them. Do not record anything on the event as if
  the channel now existed.
- `find()` of your channel provider must return the canonical key, or null: `scope` is the plain text of that key.
- The row is written through DBAL in a savepoint, so Doctrine lifecycle events do not fire for a new channel conversation,
  and the database must support savepoints (MySQL, MariaDB, PostgreSQL and SQLite do; DB2 does not).

## Mentions

Typing `@` in the composer or the inline editor opens the conversation's members (`GET
/api/conversations/{uuid}/members?q=`: the people who may read it now, not the caller, at most 20). Picking one writes
`@Name` in the box and sends the token `@[Name](publicId)`. On send and edit `ChatMentions` keeps a token only for a
member who may read the conversation (never the author; at most 20), rewrites its name to the current display name and
stores a `ChatMessageMention` row; any other token becomes plain `@name` text. The message renders the token as a chip
(`.nowo-chat-mention[data-mention]`), and a message that mentions the viewer gets `nowo-chat-msg--mentioned`.

Notify the people in your own channels (toast, push, e-mail) from the event, after checking they can still read the
conversation:

```php
#[AsEventListener]
public function __invoke(ChatMentionEvent $event): void
{
    foreach ($event->users as $user) {
        // $event->message, $event->conversation; one event per message and person (edits carry only new people)
    }
}
```

For an inbox of "messages that mention me" use `ChatMentionInboxInterface` (2.0; the repository is not public API):
`mentions($user, $channelKeys, $isSupportAgent, $limit, $unreadOnly, $since, $channelsOnly)` and `countMentions()`
return only mentions in direct threads, the channels you pass (`ChatChannelSourceInterface::channelsFor()` keys) and the
support threads the user may read, as read-only `ChatMentionView`s (`id`, `unread`, `createdAt`, `readAt`, the
`ChatMessageView` with the conversation uuid, kind and channel key, `authorDisplayName`, and `peerReference`: the other
person's user key in a direct thread). `read_at` is set when the user reads the conversation past the message, or with
`markMentionRead($user, $mentionId)` / `markMentionsRead($user, $ids)` (see
[Host patterns under the private EM](#host-patterns-under-the-private-em)).

```php
public function __construct(private ChatMentionInboxInterface $mentions) {}

$rows   = $this->mentions->mentions($user, $channelKeys, $isAgent, 20, unreadOnly: true);
$marked = $this->mentions->markMentionsRead($user, array_map(static fn (ChatMentionView $row): int => $row->id, $rows));
```

## References

`/` at the start of a message opens the command menu — one command per registered provider the conversation may use
(`/task`, `/issue` …); after a command the text typed searches its items (`/task deploy`). `#` anywhere searches every
offered type. Picking an item writes `#Title`; the message carries the token `#[Title](type:id)`. Commands only insert
references in this version; they never act (no `/assign`, `/resolve`).

Implement `ChatReferenceProviderInterface` for each kind of item (autoconfigured; tag
`nowo_chat_kit.reference_provider`). The contract is generic — issues, tasks, projects, monitors, reports, tickets, a
wiki page — and **permissions are the provider's job, deny by default**:

- `ChatReferenceScope::$audience` lists everyone who must be able to open the item: the writer, plus the other person of
  a direct conversation. Filter **inside your query** by the permission of each of them (never fetch then filter after
  a `LIMIT`, which leaks counts and empty pages).
- `ChatReferenceScope::channelKey()` is set in a channel: offer and accept only that channel's items (e.g. a project
  channel keeps its project).
- `isAvailable()` decides whether the command is listed: no `/monitor` for someone who may open no monitor in scope. An
  empty search answer never says why.
- Return nothing for a user or a type without an explicit permission mapping. Do not rely on the security token:
  `resolve()` also runs in Messenger handlers (Web Push, digest) for the recipient.

On send and edit, `ChatReferences::validate()` keeps a token only when `resolve()` returns the item for the writer's
scope (its title becomes the item's current title); anything else — forged, foreign, unknown, unreadable, or past 10 per
message — is stored as the plain text `#Title`. The stored HTML holds an empty slot per token; each reader's payload
fills it through `resolve()` with `ChatReferenceScope::reader($viewer)`: a card (`.nowo-chat-ref`, icon, type, title,
subtitle, badge with a tone, link — root-relative or http(s) only) or the neutral chip
`.nowo-chat-ref--restricted` with *Content not visible* (`chat.reference_restricted`), never a title, project, status or
id. `ChatReferences::plainText()` gives the same per-reader text for previews, push bodies and digests; use it (and the
same string) in your own notifications. A page of messages resolves its references in one `resolve()` per type,
cached for the request.

**Code formatting (1.37).** Text shaped like a reference token inside an inline code span or a fenced block is shown
as `#[…](type:id)`, never with its title: a reference title never appears inside code, whatever the backticks around
it. Token titles never contain a backtick (it becomes a space).

## Typed cards and host slots (2.6)

Spec 259 block A. Three optional host ports, autoconfigured by interface; nothing shows until one is registered.

### Typed cards (`ChatCardProviderInterface`)

A typed card is an item the host shares in a message (the host application: `vault_item`, `one_time_secret`). It is stored as a
reference token `#[…](type:id)`: the title is always the neutral `…`, the id is an **opaque host id**
(`[A-Za-z0-9_-]{1,64}`) that must never decrypt or reveal anything on its own.

```php
use Nowo\ChatKitBundle\Contract\ChatCardProviderInterface;
use Nowo\ChatKitBundle\Enum\{ChatCardActionKind, ChatCardState};
use Nowo\ChatKitBundle\Model\{ChatCard, ChatCardAction, ChatCardFact, ChatCardScope};

final class VaultItemCards implements ChatCardProviderInterface
{
    public function key(): string { return 'vault_item'; }
    public function label(): string { return $this->translator->trans('chat.vault_item'); }
    public function icon(): string { return 'key'; }
    public function isSecret(): bool { return true; }

    public function canShare(ChatCardScope $authorScope, string $id): bool
    {
        return $this->vault->maySharePublicId($authorScope->viewerPublicId, $id, $authorScope->conversationUuid);
    }

    public function render(ChatCardScope $readerScope, array $ids): array
    {
        $cards = [];
        foreach ($this->vault->visibleTo($readerScope->viewerPublicId, $ids) as $item) {   // one query
            $cards[$item->publicId] = $item->granted
                ? new ChatCard(ChatCardState::Open, $item->title, $item->vaultName, facts: [new ChatCardFact('Vault', $item->vaultName)],
                    actions: [new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/vault/items/' . $item->publicId)])
                : new ChatCard(ChatCardState::Locked, $item->title, $item->vaultName,
                    actions: [new ChatCardAction('request_access', 'Request access', ChatCardActionKind::RequestAccess, '/vault/items/' . $item->publicId . '/request', dialog: true)]);
        }

        return $cards;   // ids left out: the neutral "Content not visible" chip
    }
}
```

- **Send.** `canShare()` is asked once per card and message, outside any lock or transaction. `false` (or an exception)
  refuses the whole message: 422 `card_not_allowed`, nothing written. A card never becomes plain text. Cards count
  towards the 10 references of a message.
- **Read.** `render()` is asked per reader, at most 50 ids per call, one call per type and conversation for a page,
  memoised for the request only. It must have no side effect (never burn a one-time secret). The scope is scalars:
  `viewerPublicId`, `conversationUuid`, `conversationKind`, `channelKey`, `contextKey` (client API context, null on the
  web) and `api` (true for the desktop client).
- **Text.** Every string is plain text (control and bidi characters removed, clipped); facts at most 4, actions at most
  5 (2.17; 3 before, see *Card action limits and the "More" menu*); action URLs are same-origin paths (`/…`); an action with `dialog: true` opens in the dock's dialog.
- **Secrets.** With `isSecret(): true` the title never leaves the reader's own card: push, digest, previews and search
  read "🔑 Shared a secret" (`chat.card_secret`, or 2.29: the type's own generic line, below), even with
  `push_preview: true`; a reader who may not see the card reads
  "Content not visible".
- **Edits** change the text only: the message keeps its cards as sent. **Forward** is refused for a message with cards.
- **Events.** `ChatCardSharedEvent` after the commit, once per card (ids only).
- The client API shows a card as a `reference` token with a `card` object (see [API.md](API.md#message-bodies)), and
  takes `cards: [{type, id}]` next to `text` on send and thread reply.

### The generic line of a secret card type (`ChatCardPreviewLineInterface`, 2.29)

"🔑 Shared a secret" is wrong for a type that is a secret only to keep its titles out of push and e-mail, such as an alert.
Implement this optional contract on the same provider to say what the type is:

```php
use Nowo\ChatKitBundle\Contract\ChatCardPreviewLineInterface;

final class IssueAlertCards implements ChatCardPreviewLineInterface   // extends ChatCardProviderInterface
{
    public function isSecret(): bool { return true; }

    public function previewLine(?string $locale = null): string
    {
        return $this->translator->trans('chat.issue_alert_line', locale: $locale);   // "🚨 Issue alert"
    }

    // key(), label(), icon(), canShare(), render() as above
}
```

- **Where.** The conversation lists (web and client API), push, digest, message search, notification previews, the edit
  history, and in the dock *Reply*, *Quote*, *Copy text*, the live list preview, the pins bar and the screen-reader
  announcement (from the card's `data-card-line` attribute).
- **Keep it generic.** It reaches lock screens and e-mails. The method gets no card id, reader or conversation: never answer
  a title or anything remembered from `render()`.
- **Use `$locale`.** Push, digest and notification previews are written in the recipient's language; `null` means the
  current one, as in Symfony's translator.
- **Plain text.** Never read as Markdown or HTML; one line, at most 80 characters. *Reply* and *Quote* put a line that holds
  Markdown or an address in the message as inline code, so it reads as written and is no link (a backtick in it becomes `'`).
  An unpaired backtick typed before the card on the same row can still make the line render as Markdown there.
  An empty or blank line, or an exception (logged by class name), falls back to "🔑 Shared a secret".
- A type with `isSecret(): false` keeps `#Title`, and its line is not asked. A reader who may not see the card still reads
  "Content not visible".

### Composer actions (`ChatComposerActionProviderInterface`)

```php
public function actions(ChatComposerScope $scope): iterable
{
    if ($this->secrets->mayCreate($scope->viewerPublicId, $scope->conversationUuid)) {
        yield new ChatComposerAction('secret', 'One-time secret', 'lock', '/secrets/chat-dialog', slash: 'secret', order: 10);
    }
}
```

Asked when the person opens a conversation they may write in. The dock shows a button (and `/secret` typed alone opens
it) that loads the page in its UiKit dialog with `?conversation=<uuid>`. The page inserts a card by dispatching, from
inside the dialog:

```js
element.dispatchEvent(new CustomEvent('nowo-chat:insert-card', { detail: { type: 'one_time_secret', id }, bubbles: true }));
```

The card waits as a chip above the text box (rendered for the writer) and is sent after the text. The dialog never
receives the draft. Keys are unique (the first wins); a slash that is a reference or card type, or repeated, is dropped.

### Message menu slots (`ChatMessageMenuSlotProviderInterface`)

```php
public function slots(ChatComposerScope $scope): iterable
{
    yield new ChatMenuSlot('save_vault', 'Save to vault', 'key', ChatMenuSlotTarget::Selection, '/vault/chat-save');
}
```

Asked once per conversation (not per message). A slot targets the `Message`, a `Selection` (shown only while text of
the message is selected) or a `Card` of the given card types; `ownOnly` keeps it to one's own messages. Place it with
`message_menu.order: [reply, slot:save_vault, …]`; unlisted slots come last. The dialog URL gets
`?conversation=&message=(&card=type:id)`; the **selection** reaches the dialog element in the browser only:

```js
dialog.addEventListener('nowo-chat:slot-payload', (event) => prefill(event.detail.selection));
```

### Before send

The dock dispatches `nowo-chat:before-send` on its root (it bubbles) before every send, thread reply and edit:
`{conversationUuid, text, kind, sendAnyway()}`, frozen, with `kind` one of `send`, `thread` or `edit`. Call
`preventDefault()` to stop it and warn (for example a password pasted as text), then `sendAnyway()` when the person
confirms. The text never leaves the browser before that.

### Card provider rules

- `render()` may be asked for ids that no message of the conversation holds yet (the composer chip route takes any
  `type/id` in a conversation the reader can view). Decide from the item's own access rules, or its binding to
  `$readerScope->conversationUuid`, never from membership of the conversation alone.
- `canShare()` and `render()` get the scope the person writes or reads from: `api: true` and the token's `contextKey`
  through the client API, `api: false` and no context in the dock.
- *Reply*, *Quote*, *Copy text*, the list preview, the pins bar and the screen-reader announcement read a secret card
  as the generic "🔑 Shared a secret" line (2.29: or its type's own line), and another card as `#Title`: never facts, badges or actions.
- An inserted card goes to the composer only while the dialog its action opened is open.

### Card updates (2.8)

When the item behind a card changes after the message was posted (the host application: a Teams call that ended), tell the open
clients through `Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface` (autowired, BC-promised):

```php
use Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface;

public function __construct(private ChatCardUpdatesInterface $cardUpdates) {}

public function endCall(Call $call): void
{
    $this->entityManager->wrapInTransaction(static fn () => $call->end());
    // After the commit: render() must already read the new state.
    $this->cardUpdates->changed('teams_call', $call->publicId(), $call->conversationUuid());
}
```

- It sends the existing `message_updated` event for every message of that conversation that holds `#[…](type:id)`
  outside code: thread replies included, deleted messages left out, with the message's reactions. Your
  `render()` then runs for each viewer again: the dock re-resolves the card (`refsPending`), the desktop client re-reads the
  message (`GET conversations/{uuid}/messages/{messageUuid}`). The event carries **no card content** in either
  `realtime_events` mode, so a viewer who may not see the card keeps the neutral chip.
- **Call it after your transaction commits.** ChatKit runs on its own connection and cannot see your transaction; a
  hint sent before the commit makes the clients render the old state again.
- Scope: one conversation, by public uuid; type, id and uuid are matched byte for byte. An unknown conversation, a type
  that is not a registered card type, or a card no message holds sends nothing (`0`).
- Bounds: the newest `ChatCardUpdatesInterface::SCAN_WINDOW` (1,000) top-level messages of the conversation are
  searched, with the thread replies posted since the oldest of them (two indexed queries); at most 80 candidates are
  read and `MAX_MESSAGES` (20, the newest holders) are signalled per call. Older messages show the new state on their
  next load. It returns how many messages were signalled.
- Do not call it while ChatKit's own unit of work holds unflushed changes to one of those messages: the holders are
  re-read from the database and such changes would be discarded (ChatKit's services flush at once).
- A malformed type or id throws `InvalidArgumentException('invalid_card')`. A database or hub failure is logged (class
  name only) and never thrown; the clients' catch-up covers a lost hint. Stateless (FrankenPHP worker mode) and
  idempotent: a second call only sends the hint again.

## Bot cards and card actions (2.16)

host application spec 275 (issue alerts in channels). Your application posts a typed card **as a bot**, optionally as a thread
reply, updates that card in place later, and lets readers act on it (*Resolve*, *Assign to…*) without leaving the chat.
Everything is opt-in: without `bots` and handlers nothing changes. No migration.

### Declaring a bot

```yaml
nowo_chat_kit:
    bots:
        alerts:
            name: 'Project alerts'           # plain text, at most 60 characters
            avatar_url: '/images/bot.png'   # same-origin path or null (initials)
            card_types: [issue_alert]       # the card types this bot posts
```

- Automatic replies hold no typed card: saving one answers `422 card_not_allowed`, and a stored reply is validated
  for its author in the conversation when it is posted, as a send (a card it may not share there skips the reply).
- A bot is not a user: its messages have no author (`kind: card`), show the bot's name and a **Bot** badge, never
  count as `mine`, and cannot be edited or deleted by anyone through the UI or the APIs.
- The card types of a bot are **bot-only**: a person who sends `#[…](issue_alert:…)` (typed or through the `cards`
  field) gets `422 card_not_allowed`, whatever `canShare()` answers. No route posts as a bot: only your PHP code does,
  through `ChatBotCardsInterface`.
- Every card type a bot posts still needs its `ChatCardProviderInterface` (see Typed cards): the card is rendered for
  each reader by `render()`, as any card. A reader `render()` leaves out sees the neutral chip, and push, previews and
  search treat the card like any other (secret cards read as the generic line).

To name the bot per tenant or per channel, implement `ChatBotIdentityProviderInterface` (autoconfigured). It can rename a
configured bot, never create one; the identity is stored with the message when it is posted.

```php
use Nowo\ChatKitBundle\Contract\ChatBotIdentityProviderInterface;
use Nowo\ChatKitBundle\Model\ChatBotIdentity;

final class TenantBotIdentity implements ChatBotIdentityProviderInterface
{
    public function identity(string $botKey, string $conversationUuid, ?string $channelKey): ?ChatBotIdentity
    {
        $tenant = $channelKey === null ? null : $this->tenants->forChannelKey($channelKey);

        return $tenant === null ? null : new ChatBotIdentity($botKey, $tenant->name() . ' alerts', $tenant->botAvatarPath());
    }
}
```

An answer for another key is ignored; a provider that throws is logged (class name) and skipped; with no answer the
configured name and avatar are used.

### Posting and updating

`Nowo\ChatKitBundle\Contract\ChatBotCardsInterface` (autowired, BC-promised):

```php
public function post(string $conversationUuid, string $botKey, string $type, string $id, ?string $threadRootUuid = null): ChatMessageView;
public function update(string $conversationUuid, string $messageUuid, string $type, string $id, ?int $expectedRevision = null): ChatMessageView;
```

```php
use Nowo\ChatKitBundle\Contract\ChatBotCardsInterface;

public function __construct(private ChatBotCardsInterface $botCards) {}

public function onIssueCreated(Issue $issue, string $channelUuid): void
{
    $view = $this->botCards->post($channelUuid, 'alerts', 'issue_alert', $issue->publicId());
    $issue->setChatMessage($view->uuid, $view->cardRevision);   // keep both for the updates
}

public function onIssueRegressed(Issue $issue, string $channelUuid): void
{
    // A follow-up in the thread of the first alert.
    $this->botCards->post($channelUuid, 'alerts', 'issue_alert', $issue->publicId(), $issue->chatMessageUuid());
}

public function onIssueChanged(Issue $issue, string $channelUuid): void
{
    $view = $this->botCards->update($channelUuid, $issue->chatMessageUuid(), 'issue_alert', $issue->publicId(), $issue->chatRevision());
    $issue->setChatRevision($view->cardRevision);
}
```

- `post()` checks the bot (`unknown_bot`), the card (`invalid_card` for a malformed type or id, `card_not_allowed` for
  a type that is not registered or not one of the bot's `card_types`) and the conversation (byte-exact uuid;
  `ChatNotFoundException` otherwise). It posts like a message: realtime `message`, unread counts, push and digest, an
  archived conversation reopened. The card is **not** checked with `canShare()`: the bot is your code.
- With `$threadRootUuid` the card is a thread reply. The root must be a top-level, not deleted message of **the same
  conversation** (`ChatNotFoundException('message')` otherwise; a reply or a message that cannot carry a thread:
  `not_threadable`), and threads must be on (`message_menu.threads.enabled`; `not_threadable` otherwise).
- `update()` replaces the card of a bot message in place (same message, same position, no "edited" mark) and sends
  `message_updated`, so every open dock and client renders it again for its viewer. Only bot cards can be updated
  (`not_bot_card`), only with one of the same bot's card types, only in their own conversation (`not_found` for any
  other uuid). It runs under the conversation's row lock; with `$expectedRevision` a stale revision is refused with
  `card_conflict` (two writers that read the same revision: the second is refused and changes nothing). Without it the
  last writer wins. To show a new state of the **same** card id, `ChatCardUpdatesInterface::changed()` is enough.
- Every refusal is an `InvalidArgumentException` whose message is the code (constants of `ChatBotCardsInterface`), or
  a `ChatNotFoundException`. Call both methods after your own transaction commits (ChatKit writes on its own
  connection). Stateless: safe in FrankenPHP worker mode.

### Card actions: `post` and `select`

A card's `render()` can now offer two action kinds that run on the server, next to `open`, `request_access` and `host`:

```php
new ChatCard(ChatCardState::Open, $issue->title(), …, actions: [
    ChatCardAction::post('resolve', 'Resolve'),        // one click
    ChatCardAction::select('assign', 'Assign'),        // pick one of your options
    new ChatCardAction('open', 'Open', ChatCardActionKind::Open, '/issues/' . $issue->publicId()),
]);
```

Offer them only to readers who may use them: `render()` runs per reader, and an action that is not in the reader's
render is refused. Then register one `ChatCardActionHandlerInterface` per card type (autoconfigured; a second handler
for the same type fails the first request loudly):

```php
use Nowo\ChatKitBundle\Contract\ChatCardActionHandlerInterface;
use Nowo\ChatKitBundle\Model\ChatCardActionOption;
use Nowo\ChatKitBundle\Model\ChatCardActionResult;
use Nowo\ChatKitBundle\Model\ChatCardScope;

final class IssueAlertActions implements ChatCardActionHandlerInterface
{
    public function cardType(): string
    {
        return 'issue_alert';
    }

    public function isAllowed(ChatCardScope $scope, string $id, string $action): bool
    {
        // Deny by default: decide from your own permissions for this person and this item.
        return $this->issues->canTriage($scope->viewerPublicId, $id);
    }

    public function options(ChatCardScope $scope, string $id, string $action): iterable
    {
        foreach ($this->issues->assignableMembers($id) as $member) {
            yield new ChatCardActionOption($member->publicId(), $member->name());
        }
    }

    public function handle(ChatCardScope $scope, string $id, string $action, ?string $value): ChatCardActionResult
    {
        // Idempotent: set a state, do not toggle.
        match ($action) {
            'resolve' => $this->issues->resolve($id, $scope->viewerPublicId),
            'assign'  => $this->issues->assign($id, (string) $value, $scope->viewerPublicId),
        };

        return new ChatCardActionResult('Done');   // optional short notice for the person (plain text, ≤ 160)
    }
}
```

The dock calls two routes (session, CSRF and the action rate limit, as every dock write):

| Route | What |
| --- | --- |
| `GET /chat/api/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}/options` | `{options: [{value, label}]}` of a `select` |
| `POST /chat/api/conversations/{uuid}/messages/{messageUuid}/cards/{type}/{id}/actions/{action}` | Runs the action. Body `{}` (`post`) or `{"value": "…"}` (`select`); `X-CSRF-TOKEN` and `Idempotency-Key` required. Answer `{ok, notice, replayed}` |

Each request is checked, in this order: the conversation can be read (404 `not_found` as an unknown one), the message
belongs to it and is not deleted, it holds `#[…](type:id)` outside code, a handler exists for the type, the card renders
for this person (404: a card the reader can't see answers like one the message doesn't hold); the card
rendered **for this person** offers the action with that kind, and `isAllowed()` says yes (403
`card_action_forbidden`; an `isAllowed()` that throws is a no); for `select`, the value is one of the options
`options()` gives **now** (422 `card_action_invalid_value`). Then `handle()` runs once per `Idempotency-Key`: a repeat
answers `replayed: true` without running it again, another request with the same key is `422 idempotency_mismatch`.
A handler that throws is `422 card_action_failed` (logged by class name) and frees the key for a retry. After a run,
`ChatCardUpdatesInterface::changed()` refreshes the card for every reader (a replay changed nothing and refreshes nothing).

- Values are `[A-Za-z0-9_.:-]{1,64}`, labels plain text (80 characters); at most 100 options are listed, repeats
  dropped. An `options()` that fails lists nothing.
- In the dock, `post` is a button disabled while it runs; `select` loads the options into a native `<select>` (a
  disabled placeholder first; Escape or leaving it closes it). The client API v1 lists both kinds (empty `url`) but
  cannot run them: a native client shows them read-only or opens the item.
- Keep `handle()` short: it runs inside ChatKit's transaction (claim, run, complete). **Atomicity with the key
  (audit ZJK-3):** the `Idempotency-Key` is claimed and completed on ChatKit's connection. If `handle()` writes through
  the **same** connection (ChatKit's entity manager shares your default connection, `doctrine.private_entity_manager`
  off), its writes commit or roll back together with the key. On another connection (a private chat connection, a
  remote API) they commit on their own, so a failure after `handle()` returned could let a retry run it again:
  `handle()` must then be idempotent (set a state, never toggle or append).
- A retry with a key that already ran answers `replayed: true` before the card is checked again (audit ZJK-2), so the
  second click of a double submit is not refused because the first one changed the card.
- A bot-only type is honoured only in a card message of a bot that lists it: in a person's message or automatic reply
  (for example one stored before the type became bot-only) it is the neutral chip and its actions answer 404 (audit
  ZJK-1).

### Card action limits and the "More" menu (2.17)

host application spec 275 FR-017 (an issue card with *Resolve*, *Archive*, *Assign*, *Analyze with AI* and *Open issue*).

- **At most 5 actions per card** (`ChatCard::MAX_ACTIONS`, 3 before 2.17). A card keeps the first 5 actions your
  `render()` lists, in order, and drops the rest: a sixth is never rendered, and the card action route refuses it
  (`403 card_action_forbidden`) because it is not in the reader's card. Put the most used actions first.
- **Refused actions never render.** For each `post` / `select` action of a reader's card, ChatKit asks your handler's
  `isAllowed()` while rendering (an exception counts as a refusal and is logged by class name) and leaves out what it
  refuses: inline, in the **More** menu and in the client API alike. The route still asks `isAllowed()` again before
  `handle()`. Link actions (`open`, `request_access`, `host`) are your provider's own decision, and a card type without
  a handler is rendered as is. Keep `isAllowed()` cheap: it runs once per handled action, card and reader for each
  page of messages (batch your permission lookups per request if needed).
- **Inline first, then "More".** The dock shows the first 3 actions inline, or 2 when the card is narrow (a CSS
  container query on the card's actions, `max-width: 20rem`: a phone, a split dock), and lists the others in a **More**
  menu right after them. The server renders each action inline with `data-card-slot` (0–4) and repeats the ones from
  the third on as menu items; CSS shows every action in exactly one place, so no width is measured in script.
- **The menu is a menu button.** `<button aria-haspopup="menu" aria-expanded>` and a `popover="auto"` holding a
  `focusgroup="menu nomemory"` list (named *More actions*): Enter, Space or ArrowDown open it on the first item, a
  pointer opens it without moving focus, ArrowUp / ArrowDown / Home / End move (wrapping), Escape closes it and puts
  focus back on **More**, Tab leaves it, choosing an item closes it. Without native focusgroup the dock sets the
  `menu` / `menuitem` roles and handles the arrows; without CSS anchor positioning it places the menu under **More**
  from script; without the Popover API every action stays inline.
- **Same path as inline.** A menu item is the same `post` button, `select` button or link as its inline twin: a `post`
  sends the same request (`X-CSRF-TOKEN` header, a fresh required `Idempotency-Key`), a `select` loads the same options
  and shows its native drop-down in place of **More** (Escape or a choice puts **More** back and focuses it), and the
  server checks it in the same order before `handle()`. There is no other route.
- **Labels.** `chat.card_more` (*More*) and `chat.card_more_actions` (*More actions*, the menu's accessible name) in
  the `NowoChatKitBundle` domain; override them in your translations.
- **Native clients.** The client API v1 keeps `card.actions` a **flat** list of at most 5 `{key, label, kind, url,
  dialog}`, already filtered for the caller; it has no slot or menu field. Clients render their own overflow (for
  example 2 or 3 buttons and a "More" sheet), keeping the list order.

### Batched permission checks and the menu's behaviour (2.18)

Follow-ups of the 2.17 audit (ZJS).

- **One permission question per batch.** Implement `Nowo\ChatKitBundle\Contract\ChatCardActionBatchHandlerInterface`
  (it extends `ChatCardActionHandlerInterface`) and ChatKit asks `allowedActions($scope, [cardId => [actionKey, …]])`
  once per card type and batch of cards (`ChatCards::RENDER_BATCH`, 50) while rendering, instead of `isAllowed()` once
  per action and card. Return `[cardId => [allowedKey, …]]`: only the listed keys of an asked id stay (deny by default;
  a missing id, a value that is not a list, or an exception refuses them). Numeric ids may arrive as integer keys, as
  in `render()`. The card action routes (options and run) still call `isAllowed()` for their one action, so both must
  agree. Optional: a handler without it works as before.
- **A failing handler is logged once per render**, not once per action (class names only, as before); every action
  it fails on is still refused.
- **The menu** is named by its **More** button (`aria-labelledby`, set by the dock; the server's `aria-label` is the
  fallback before the script runs) and closes when focus lands outside it and **More** (Modern Web Guidance: outside
  focus). Without CSS anchor positioning it flips above **More** when it would overflow the bottom of the viewport and
  is kept 8 px inside the viewport on both axes; CSS caps its height to the viewport, so a long menu scrolls.
- **A `select` from the menu** shows its drop-down after the menu, so **More** and its popover stay next to each
  other.
- **Thread panel.** `post` / `select` actions of the cards in the thread panel (root and replies) now run like in the
  timeline (same route, checks and `Idempotency-Key`); what happened shows in the panel's status line.

## Attachments (2.7)

Spec 259 block B. Off by default (`attachments.enabled`). Files are stored through nowo-tech/storage-kit-bundle ^2.2 in
the StorageKit file context `chat` (context id = the conversation uuid), and every file is scanned by **your** scanner
before anyone else can see it. There is no fail-open path: unscanned, blocked or failed files are never served.

### Setting it up

```bash
composer require nowo-tech/storage-kit-bundle:^2.2 symfony/messenger
```

```yaml
# config/packages/nowo_chat_kit.yaml
nowo_chat_kit:
  profiles:
    default:
      attachments:
        enabled: true
        scanner: App\Chat\ClamAvScanner          # required (the build fails without it)
        scope_resolver: App\Chat\TenantBuckets   # optional: bucket scope and owner per conversation
        max_bytes: '%env(int:CHAT_ATTACHMENTS_MAX_BYTES)%'   # 25 MiB by default, per instance

# config/packages/messenger.yaml — the scan must never run in a web request
framework:
  messenger:
    routing:
      'Nowo\ChatKitBundle\Attachment\Message\ScanChatAttachment': async
      'Nowo\ChatKitBundle\Attachment\Message\RemoveChatAttachmentObjects': async
```

Run `messenger:consume async` and, from cron every minute or two, `nowo:chat:attachments:sweep`.

```php
use Nowo\ChatKitBundle\Contract\ChatAttachmentScannerInterface;
use Nowo\ChatKitBundle\Enum\ChatScanOutcome;
use Nowo\ChatKitBundle\Model\ChatScanSubject;
use Nowo\ChatKitBundle\Model\ChatScanVerdict;

final readonly class ClamAvScanner implements ChatAttachmentScannerInterface
{
    public function scan(ChatScanSubject $subject): ChatScanVerdict
    {
        // clamd INSTREAM with connect / read timeouts under $subject->timeoutSeconds; stream $subject->stream in chunks.
        // Answer Clean, Infected (with the signature), Unscannable or Retry; throwing counts as Retry.
        return new ChatScanVerdict(ChatScanOutcome::Clean, 'clamav-1.4');
    }
}
```

### How a file travels

1. **Upload** (`POST <chat prefix>/api/conversations/{uuid}/attachments`, multipart `file`, optional
   `Idempotency-Key`; client API: `chat:write` and a required key). The name is sanitized (NFC, no control or bidi
   characters, no path separators, at most 255 bytes); the **server** decides the type: ext-fileinfo's magic and the
   extension's allow-list must agree (`type_mismatch` otherwise), and the stored type comes from the allow-list. Office
   files are recognised by their first ZIP / OLE header, never decompressed. The bytes go to StorageKit **before** any
   lock; then one short unit writes the row. The file is a **draft**: only its uploader sees it.
2. **Scan** (Messenger). A compare-and-set takes the file's lease, your scanner reads a bounded stream, and a second
   compare-and-set writes the verdict: `clean`, `blocked` (infected; unscannable unless `scan.unscannable: allow`), or
   back to `uploaded` with a backoff (30 s, 2 min, 10 min, 30 min, 2 h) and `failed` after `scan.max_attempts`. The
   uploader's open clients get a realtime `attachment` event (ids and the state).
3. **Send.** `POST …/messages` with `attachments: [uuid…]` (the text may be empty). Under the conversation's lock each
   file must be a clean draft of the author in this conversation, or the whole send is refused (`409
   attachment_not_ready`, `422 attachment_invalid`). The dock waits until every file is clean ("send when ready").
4. **Read.** Message payloads carry `attachments` (clean files only: uuid, name, extension, mediaType, kind, size,
   state). The dock asks `GET <chat prefix>/api/attachments/{uuid}` for a URL signed for the reader at click time; the
   client API embeds `urls.original` and `expiresAt` per token and context.
5. **Download** (`GET <chat prefix>/files/{uuid}/original?e=…&s=…`). Signature and expiry (5 minutes), the reader's
   live access (reachable, member, the message not deleted), the clean state and the download budget are checked on
   every request; every refusal is the same empty 404. StorageKit's `FileRangeDeliveryInterface` serves it: a 302 to a
   bucket URL pre-signed for 60 s, or the stream (`Range` → 206). Always `nosniff`, `default-src 'none'; sandbox` and
   `attachment`; audio and video may play inline. With `download.bind_session: false` (audit ZCO-L3) a web URL needs no session: it carries the reader's public id in `v=` and, for its lifetime (`url_ttl_seconds`, 5 minutes by default), is a **bearer link** — whoever holds it downloads as that reader (spending that reader's budget), and the public id reaches access and proxy logs. Access is still re-checked live for that reader. Keep it `true` unless a non-session client (a native webview) needs it, and then keep `url_ttl_seconds` short.
   Client API downloads always need the Bearer token too (owner decision 2026-11-26).
6. **Gone.** Removing a draft or a sent file (its message's deleter), deleting the message, a conversation purge and
   a GDPR erasure mark the rows `deleted` in the same unit of work as the change; the retention purge marks them in
   its own statement just before deleting the batch's messages (audit ZCO-I3: a crash in between only marks files of
   messages that are past the cutoff anyway; the next run deletes those messages). The StorageKit objects are removed
   after the commit (Messenger `RemoveChatAttachmentObjects`, and the sweep for whatever a lost message left). Open
   clients are told about a message delete, a remove and a block (`message_updated`); after an erasure or a purge the
   file cards stay until the next load and a click gets the uniform 404 (audit ZCO-I6).
7. **StorageKit's own upload route refuses the chat context** (audit ZCO-L1): `POST <storage prefix>/upload/chat/{uuid}`
   answers 404, so chat files come only through ChatKit's upload.

### File types

Groups (`attachments.types`): `image` (PNG, JPEG, GIF, WebP), `pdf`, `text` (txt, log, csv, tsv), `markdown`, `code`
(about 30 source extensions, always stored as `text/plain`: an `.html` file is text, never a page), `office` (OOXML,
ODF, legacy OLE), `audio` (mp3, m4a, aac, ogg, opus, wav), `video` (mp4, webm). `archive` (zip, 7z, gz, tar) is
opt-in. SVG, HTML pages and executables are in no group; `extra_types` adds an extension as kind `other` (always a
download; the sniffed type must equal the declared one).

### Who may attach (FR-010)

Optional: implement `Nowo\ChatKitBundle\Contract\ChatAttachmentPolicyInterface::mayAttach(ChatComposerScope $scope)`
and set `attachments.policy`. Attaching is then denied unless it answers true; it is asked on every upload and again on
every send that carries files, with the person, the conversation (kind, channel key) and the client API context. A
refusal (or an exception) is `403 attachments_not_allowed`. Without it, whoever may write in a conversation may attach.
Moderators hide a file with `block()`; there is no per-file removal by moderators.

### Service for DDD hosts

`Nowo\ChatKitBundle\Contract\ChatAttachmentsInterface` (by public uuid, views only): `upload()`, `drafts()`,
`attachmentsOf()`, `find()`, `downloadUrl()`, `remove()`, `send()` (a message with files; an optional idempotency
key) and `block()` (a moderator or a re-scan: clean → blocked, objects removed). `ChatMessagingInterface::send()` is
unchanged (adding a parameter to an interface would break its implementations).

### Events

`ChatAttachmentUploadedEvent`, `ChatAttachmentScannedEvent` (state, outcome, engine, signature: for the audit only),
`ChatAttachmentBlockedEvent` (`scan` or `host`), `ChatAttachmentRemovedEvent`, `ChatAttachmentDownloadedEvent` (only
with `audit_downloads`) and `ChatAttachmentScanOverdueEvent` (the 5-minute alert hook of the sweep). All after the
commit, ids and scalars only, never a file name.

### Limits

`max_bytes` (the smallest of it, PHP's `upload_max_filesize` / `post_max_size` and StorageKit's
`upload.files.max_bytes` wins), `max_per_message` (10), `max_pending_per_user` (20 drafts), `pending_ttl_hours` (24),
`limits.uploads_per_minute` (20), `limits.upload_bytes_per_hour` (500 MiB), `limits.downloads_per_minute` (600).

### Your own storage (2.12)

By default the bytes go through StorageKit (`nowo-tech/storage-kit-bundle`, context `chat`). A host that keeps files in
its own storage (for example one bucket per organization) implements `Contract\ChatAttachmentStorageInterface` and sets
`attachments.storage`; StorageKit is then not needed:

```yaml
nowo_chat_kit:
    profiles:
        default:
            attachments:
                enabled: true
                scanner: App\Chat\ClamdScanner
                storage: App\Chat\FilesModuleChatStorage
                scope_resolver: App\Chat\OrganizationScopes   # its target is passed to put()
```

| Method | Called | Contract |
|---|---|---|
| `put(ChatAttachmentPut)` | on upload, before the row is written, outside any lock | store the local file; return `ChatStoredFile` (key 1–36 of `[A-Za-z0-9._-]`, size, SHA-256); throw `ChatAttachmentRefused` (`storage_unavailable`…) to refuse |
| `open(ChatStoredFileRef)` | by the scan and by host previews | a bounded `ChatFileStream` (ChatKit closes it) |
| `deliver(ChatStoredFileRef, ChatFileDeliveryRequest)` | after ChatKit checked the signed URL and the reader | a `ChatFileDelivery` (no HTTP type in the port): `redirect($url)` to a short-lived storage URL, `stream($fileStream)` with every byte, or `partial($fileStream, $first, $last, $total)` for a range (`206`); ChatKit builds the answer: streamed bytes get the allow-listed `Content-Type`, `nosniff`, `private, no-store`, the sandbox CSP and `Content-Disposition`; **a redirect target serves the bytes itself** and must send those headers (see below); throw for "not deliverable" (404) |
| `delete(ChatStoredFileRef)` | after a removal or a block commits, and for a copy whose row was never written | idempotent; throw to have the sweep try again |
| `exists(ChatStoredFileRef)` | after `delete()` | the sweep keeps the row waiting while the bytes are still there |

The scan stays mandatory, downloads stay signed per reader and checked live, and the port never decides who may read
a file. Implementations keep no per-request state (FrankenPHP worker mode).

- **Streams.** Build the `open()` answer with `ChatFileStream::fromResource($stream, $size)` (BC-promised): reads are
  bounded to `$size` and the resource is closed with the stream (for example over a filesystem `readStream()`).
- **Transformed bytes.** `put()` may store other bytes than the upload (for example an image with its EXIF data
  stripped): ChatKit keeps the size and SHA-256 `put()` returns (the row, the client API, the scan subject) and never
  compares them with the upload.
- **Full storage.** Throw `ChatAttachmentRefused::STORAGE_FULL` (`storage_full`, HTTP 507; the dock says "Your plan's
  file storage is full") when the plan's storage is full; `storage_unavailable` (503) for anything transient.
- `ChatAttachmentPut` also carries the conversation's kind and channel key, and the scope resolver's target.
- **Redirects.** After `ChatFileDelivery::redirect($url)` the browser fetches the bytes from your target, with your
  target's headers: ChatKit's only reach the `302`. The target must answer with `ChatFileDeliveryRequest::$mediaType`,
  `X-Content-Type-Options: nosniff`, `Content-Disposition: attachment` (`inline` only when `$request->inline`, audio and
  video), `Cache-Control: private, no-store` and a sandbox CSP (`default-src 'none'; sandbox`). For a pre-signed bucket
  URL, set them as response-header overrides of the signature. A root-relative target is served by your own origin:
  never serve stored bytes inline there.
- **Ranges.** Answer `partial()` only when `$request->range` is set, with the stored file's size as the total; anything
  else is the uniform 404.

### Attachment previews (2.12)

Clean files of messages get a preview in the message:

- **Built-in** (`attachments.previews.builtin_images: true`, default): images show inline from the signed original
  (lazy, with a `<dialog>` lightbox), through the `thumbnail` variant of the file routes: images of sent messages
  only, on their own per-reader budget (the download limiter, key `nowo_chat_thumbnail_*`), and never a
  `ChatAttachmentDownloadedEvent` (`audit_downloads` counts real downloads only). A host that must audit every
  image view sets `attachments.previews.builtin_images: false`: images then open only through the audited download.
- **Host previews**: implement `Contract\ChatAttachmentPreviewProviderInterface` and set `attachments.previews.provider`.
  `previews($viewer, $subjects)` is called once per message list with the clean files the reader may see and answers
  `ChatAttachmentPreview` (`frame` or `image`, width, height) per file; `render($subject, $open)` draws one preview
  from the stored bytes (`$open()`), after ChatKit checked the request, and returns a `ChatPreviewDocument`:
  `ChatPreviewDocument::html($page, $policy = null)` (a page without scripts) or `::image($bytes, $mediaType)` (PNG,
  JPEG, WebP, GIF or AVIF), at most 8 MiB; throw for "no preview". The
subject carries the stored SHA-256 (a cache key). A page whose `$policy` is at least as strict keeps it, with
`frame-ancestors 'self'`: `default-src 'none'`, a bare `sandbox` (no `allow-*` token), only `img-src`, `style-src`,
`font-src`, `media-src`, `base-uri` and `form-action` besides, and only local sources (`'none'`, `data:`, `blob:`,
`'sha256-…'` / `'nonce-…'`, `'unsafe-inline'` for `style-src`; never a host, a scheme such as `https:`, `'self'` or
`*`, and no `report-uri`). Any other answer gets the default policy below.

The preview URL is the `preview` variant of the file routes (`<prefix>/files/{uuid}/preview`, and on the client API
`/chat/v1/files/{uuid}/preview`), signed for the reader and the file (`previews.url_ttl_seconds`, default 120; on the
client API also for the token and the context) and checked on every request like a download: live membership, never a
draft, never a file that is not clean, the download budget. The answer is served with
`Content-Security-Policy: default-src 'none'; img-src data: blob:; style-src 'unsafe-inline'; font-src data:;
frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox`, `nosniff`, `no-store`, `no-referrer`,
`Cross-Origin-Resource-Policy: same-origin` and `inline`, whatever the provider set. The dock frames it in an
`<iframe sandbox="">` with `referrerpolicy="no-referrer"` and `loading="lazy"`, so nothing of a file runs in your
origin. Any failure is the uniform 404.

The dock asks `GET <prefix>/api/attachments/previews?uuids=…` once per drawn message list; the client API adds
`urls.preview` and `preview` to files.

### Files and links tab (2.12)

With `attachments.files_tab: true` (default) each conversation window gets a *Files and links* button: the files shared
in it (newest message first, filtered by kind, paged by a keyset cursor) and, with `links.enabled`, the links shared in
its messages. The rules are the timeline's for that reader: only conversations they may read now, only clean files of
messages that are not deleted; `#references` are not links and never appear. `Contract\ChatSharedFilesInterface` is
ChatKit's own service (autowire it to read the same list), **not a port to implement**: hosts only turn on `files_tab`; routes: `GET <prefix>/api/conversations/{uuid}/files` and, on the
client API, `GET /chat/v1/conversations/{uuid}/files` and `/links`.

**Thread replies (2.15, audits ZFP-I2 / ZFP-I4).** Files sent in a thread reply are listed in the tab under the reply
(`messageUuid` is the reply's), and the web thread panel shows them under each reply, as the timeline does. With
`message_menu.threads.enabled: false` the replies themselves are hidden (the thread routes answer 404), but their
files stay in the Files tab and downloadable, by design: the audience is the conversation's members, who could already
see them, and the Links panel keeps indexing links of replies the same way. Delete the reply to remove its files.

### Not in 2.12

Built-in PDF, Markdown, text and office previews (use a host preview provider), editing files in chat and file names in
push. Forwarding a message with files is refused (`has_attachments`).

### "Send as a secret" (2.7, D-20261126-11)

A host whose before-send detector flags a secret may let the person hand the draft to its own secret dialog:

1. `web_ui.dock.secret_handoff: true`, **and** a listener that answers the probe on pages where the dialog exists:

   ```js
   document.addEventListener('nowo-chat:secret-handoff-probe', (event) => event.preventDefault());
   ```

2. In the detector (`nowo-chat:before-send`, cancelable), call `event.detail.warn()` for the dock's inline warning
   (*Send as a secret*, *Send anyway*, *Cancel*; the first only with both opt-ins) or call `event.detail.handOff()`
   from your own button (present only with both opt-ins).
3. Listen to `nowo-chat:secret-handoff` (`detail: {text, conversation, kind}`; `kind` is `send`, `thread` or `edit`):
   open your dialog prefilled with `text`, and after sealing insert the `one_time_secret` card with
   `nowo-chat:insert-card`. The dock has cleared the draft and its stored copy and sent nothing; call
   `event.preventDefault()` to keep the draft instead.

The text never leaves the browser through ChatKit. This is the one deliberate exception to "a host dialog never
receives the draft" ([SECURITY.md](SECURITY.md)). Without the opt-in the dock behaves exactly as in 2.6.

## Link unfurls (2.12)

External links of a message can get an Open Graph card (title, description, site name, image). **ChatKit never fetches
a URL**: the host implements `Contract\ChatLinkUnfurlFetcherInterface` and runs the request through its outbound URL
guard (no private or loopback addresses, size and time caps).

```yaml
nowo_chat_kit:
    profiles:
        default:
            unfurls:
                enabled: true
                fetcher: App\Chat\OpenGraphFetcher
                max_per_message: 3
```

Needs symfony/messenger: after a send or an edit commits, `Unfurl\Message\UnfurlChatMessageLinks` is queued (route it
to an asynchronous transport); its handler asks the fetcher for the first `max_per_message` plain links that have no
card yet and caches the answer per message and link (table `nowo_chat_message_unfurl`), then sends `message_updated`.
A fetcher that throws or answers null means "no card" (logged by class name, never the URL, and not retried). A
database failure in the handler is left to Messenger's retry strategy and failure transport: the handler is safe to run
again (one row per message and link, a second write is a no-op).

What is kept: plain text only (control and format characters removed, title ≤ 200, description ≤ 300, site name ≤ 80
characters) and the image only when it is a **root-relative** URL of your host (its image proxy or a signed URL); any
other image URL is dropped, so a reader's browser never loads a third-party image. Clients render the card as text, the
link only when it is http(s), with `rel="noopener noreferrer nofollow"` and no referrer.

The author can *Remove preview* (`DELETE <prefix>/api/conversations/{uuid}/messages/{messageUuid}/unfurls`, CSRF; client
API with `chat:write`): the cards become `removed` and the message is never fetched again, also when it had no link yet
and a later edit adds one. An edit that removes a link removes its card for every reader at once (cards are only
served for links the text holds now, and the worker drops the row); a message never has more than `max_per_message`
cards, and a link already carded is not fetched again. A deleted message loses its cards, also when it is deleted or
its author erased while your fetcher runs. Reads: `GET <prefix>/api/conversations/{uuid}/unfurls?messages=…` (one call per drawn list) and
`GET /chat/v1/conversations/{uuid}/unfurls`.

## Link previews

Messages that contain links to your application (absolute or root-relative URLs) can show a small card. The dock asks
`GET /api/link-previews?url[]=…` (at most 10 URLs per request, batched and cached per page) and your
`ChatLinkPreviewProviderInterface` answers **for the viewer**: leave out any URL the viewer may not see, so a preview
never leaks a title. The default provider returns nothing (no cards).

The first three distinct web links **typed by the author** count (2.29). The actions of a typed card, `#reference` chips,
link cards and `mailto:` links are not previewed and do not count; the client API's `previews` follow the same rule.

## Profile pictures

Since 1.16 the dock can show a picture over the initials of a person's bubble (list rows, the window header, the empty
thread, message authors, the people picker, the @mention list and the user's own button). The default resolver returns
nothing, so the bubbles keep their initials and every new field is `null`.

Alias the interface to your resolver:

```yaml
# config/services.yaml
Nowo\ChatKitBundle\Contract\ChatAvatarUrlResolverInterface: '@App\Chat\AvatarUrlResolver'
```

```php
final class AvatarUrlResolver implements ChatAvatarUrlResolverInterface
{
    public function __construct(private UrlGeneratorInterface $urls) {}

    public function urlFor(ChatUserInterface $user, int $size): ?string
    {
        return $this->urlsFor([$user], $size)[$user->getChatPublicId()] ?? null;
    }

    public function urlsFor(array $users, int $size): array
    {
        $urls = [];
        foreach ($users as $user) {
            // Read what is already loaded on the user: no query per user.
            $file = $user instanceof User ? $user->getAvatarFileUuid() : null;
            $urls[$user->getChatPublicId()] = $file === null ? null : $this->urls->generate('file_download', [
                'uuid' => $file, 'variant' => $size * 2 <= 64 ? 's64' : 's128',
            ]);
        }

        return $urls;
    }
}
```

- **One call per response.** The bundle collects the people of a response after its access filters and calls
  `urlsFor()` once (never `urlFor()`). The answers are kept for the request and reset between requests
  (`kernel.reset`). `$size` is the largest CSS size in px of the response's bubbles: 56 in 1.16; accept any value
  from 1 to 512. Return a URL or `null` per public id; missing keys mean `null` and unknown keys are ignored.
- **Who is resolved.** The peer of a direct conversation, the requester of a support thread seen by an agent, message
  authors, contacts, members and the viewer (`me`). Channels, the support bot, deleted or erased authors and the
  requester's own support thread never get a picture. Presence, typing, read receipts and tickets carry no URL.
- **Which URLs.** `https://host[:port]` URLs without user info, or same-origin paths that start with a single `/`.
  Anything else becomes `null`, with a `debug` log line that names the user, never the URL: `http:`, `javascript:`,
  `data:` (images included), `blob:` and other schemes, `//host`, relative paths without a leading `/`, IPv6 literal
  hosts, ports outside 1–65535 or with a leading zero, invalid UTF-8, backslashes, quotes (`"`, `'`, backtick), `<`,
  `>`, whitespace or control characters (a trailing line feed included) and more than 2048 UTF-8 bytes. The browser
  runs the same check before it sets `src`. Never return a URL a user typed: every viewer's browser fetches it.
- **Stable, access-checked URLs.** URLs travel in realtime events (`message`, `message_updated`) and stay in the dock
  while the page is open. Return a stable URL that your application checks when the browser fetches it (for example a
  route that redirects to a short-lived signed link, sent with `Cache-Control: private, max-age=…` shorter than the
  signature), never a URL that carries a bearer signature. If an image fails (403, 404, expired), the bubble goes back
  to the initials and that URL is not requested again until the page reloads; nothing is stored.
- **Failures.** A resolver that throws gives `null` for the whole response and a `warning` log line; the chat keeps
  working.
- **Markup.** `<img class="nowo-chat-avatar__image" alt="" loading="lazy" decoding="async" referrerpolicy="same-origin"
  width height>` inside the existing `aria-hidden` bubble, which gets `has-image`; the initials stay underneath. No
  inline style or handler (the error fallback is an event listener in `nowo-chat.js`). Your `img-src` CSP must allow
  the origins your URLs (and their redirects) point to.

JSON fields: `avatarUrl` on conversation summaries (also in the support inbox and the page context), contacts and
members; `authorAvatarUrl` on messages (also in realtime events); `me.avatarUrl` in the dock config.

## Author badges

1.29 (host application spec 234): pills next to a message author's name, decided by your application — typically an **Agent**
pill on messages written by service accounts (API tokens, MCP agents). They show in the dock, on the full page and in
the message JSON (`authorBadges`, also in realtime events). Without a provider nothing is asked and every output is
exactly as in 1.28.

The port is framework-free (REQ-ARCH-001 rule 3): authors come as `ChatAuthorRef` (`reference`: the key the chat
stores for the user — the integer id as a string in the `relation` and `id` modes, the `ChatUserReferenceInterface`
reference in `string` mode; `publicId`), badges go back as `ChatAuthorBadge` values. Answer by `reference` **exactly
as given** (byte for byte: `Bob` and `bob` are two people); keys you were not asked about and values that are not a
`ChatAuthorBadge` are ignored. `ChatAuthorBadge` takes plain text only — `label` 1–40 characters, an optional `title`
(tooltip) up to 120 characters, a `variant` among `neutral`, `info`, `success`, `warning`, `agent` — and refuses
control, format and bidi characters; the bundle escapes both texts, so never pass HTML.

The bundle asks once per response for the authors it shows (one call for a page of messages, the pinned bar, the full
page; one for a single message) and keeps the answer for that request only, so a change (an account turned into a
service account) shows on the next request, also in FrankenPHP worker mode. Do not run a query per author, and keep
no state in the provider between requests. A provider that throws gives no badge and a `warning` log line.

**Badges are public.** Every reader of a message sees the same badges. Decide them from the author alone — never from
the signed-in user (no badge only admins see, nothing that depends on who is looking) and never with data the
author's readers may not see: the realtime payload of a message is built once, in the author's request (or the
request that edits or deletes it), and sent as is to every recipient of the conversation. A message deleted by a
moderator keeps its author's badges on the tombstone (the author line stays, as it does today).

**Standard Symfony host** — the provider reads your user entity by id:

```php
// src/Chat/ServiceAccountBadges.php
final readonly class ServiceAccountBadges implements ChatAuthorBadgeProviderInterface
{
    public function __construct(private UserRepository $users) {}

    public function badgesForMany(array $authors): array
    {
        $ids    = array_map(static fn (ChatAuthorRef $author): int => (int) $author->reference, $authors);
        $badges = [];
        foreach ($this->users->findServiceAccountIds($ids) as $id) {   // one query
            $badges[(string) $id] = [new ChatAuthorBadge('Agent', ChatAuthorBadgeVariant::Agent, 'Service account')];
        }

        return $badges;
    }
}
```

```yaml
# config/services.yaml
Nowo\ChatKitBundle\Contract\ChatAuthorBadgeProviderInterface: '@App\Chat\ServiceAccountBadges'
```

**DDD / hexagonal host** (`doctrine.user_reference: id` or `string`) — an infrastructure adapter over your own
read model; the domain never sees the bundle:

```php
// src/Infrastructure/Chat/AgentBadges.php
final readonly class AgentBadges implements ChatAuthorBadgeProviderInterface
{
    public function __construct(private ServiceAccountQuery $accounts) {}   // your application port

    public function badgesForMany(array $authors): array
    {
        $references = array_map(static fn (ChatAuthorRef $author): string => $author->reference, $authors);
        $badges     = [];
        foreach ($this->accounts->agentsAmong($references) as $agent) {   // exact match, one query
            $badges[$agent->reference] = [new ChatAuthorBadge('Agent', 'agent', $agent->tokenName)];
        }

        return $badges;
    }
}
```

**Markup.** Full page: `_author_badges.html.twig`, block `nowo_chat_author_badges`, prints
`<span class="nowo-chat-author-badge nowo-chat-author-badge--<variant>" data-variant title>label</span>` after the
name (`page.html.twig`). Dock: the `<template data-nowo-chat-template="author-badge">` of
block `nowo_chat_template_author_badge` in `_templates.html.twig` (rendered only when a provider is aliased; the
script puts the label in its `data-part="label"` element, or the element itself, with `textContent`, and adds the
variant class and the title). In a direct thread, where the dock normally hides the author line, it appears for an
author with badges. Override either block like any other ([Overridable templates](#overridable-templates)) or restyle
the `.nowo-chat-author-badge` classes.

**JSON.** `authorBadges: [{label, variant, title}]` on a message whose author has badges (absent otherwise), in every
message answer of the [JSON API](#json-api) and in the realtime `message` / `message_updated` events. Bot and system
lines, deleted accounts and erased authors never have badges.

## Messages written through an agent (2.20)

A host that writes for a person through an agent (an MCP server, an assistant) can say so on the message. The origin is
a lowercase slug (`^[a-z][a-z0-9_-]{0,31}$`, e.g. `mcp`) stored on the message; it is **a label for readers, never a
credential**: permissions, rate limits and policies never read it, and it is whatever your code passed.

```php
use Nowo\ChatKitBundle\Contract\ChatMessageActionsWithOriginInterface;
use Nowo\ChatKitBundle\Contract\ChatMessagingWithOriginInterface;

public function __construct(
    private ChatMessagingWithOriginInterface $messaging,
    private ChatMessageActionsWithOriginInterface $actions,
) {}

$sent   = $this->messaging->send($user, $conversationUuid, $text, 'mcp');          // $sent->origin === 'mcp'
$reply  = $this->actions->replyInThread($user, $conversationUuid, $parentUuid, $text, $idempotencyKey, 'mcp');
$edited = $this->messaging->edit($user, $conversationUuid, $messageUuid, $text, 'mcp'); // ->editedOrigin === 'mcp'
```

- `origin` is set once, on send or thread reply, and never changes; an edit records its own origin in `editedOrigin`
  (`null` when a person made the latest edit). A thread reply's idempotency hash includes the origin.
- The payloads (web, realtime, client API v1, search hits) carry `origin` / `editedOrigin` only when set.
- Readers see a "via agent" badge next to the author (dock bubble, full page, thread panel, search results) with a
  screen-reader sentence. Pick the label per origin with `origins.labels` (slug → translation key in the
  `NowoChatKitBundle` domain); without one it is `chat.origin.agent`. The badge's markup is
  `_origin_badge.html.twig` (block `nowo_chat_origin_badge`) and `origin.ts` in the dock; tokens
  `--nowo-chat-origin-badge-*` ([Theme tokens](#theme-tokens)).
- An MCP search tool narrows message search to the conversations the tool may show:
  `$search->query($text, conversationUuids: $allowed)` (`null` = all readable, `[]` = none). It never widens access.
- To send realtime events, push and ChatKit events only once the application's transaction commits (an MCP tool that
  writes its audit row and the message in one transaction), turn on `defer_side_effects_to_commit`
  ([CONCURRENCY](CONCURRENCY.md#side-effects-after-the-applications-commit-220)).

## Email digest

```yaml
nowo_chat_kit:
    profiles:
        default:
            digest: { enabled: true, delay_minutes: 15, interval_minutes: 60 }
```

Each new message schedules (through Messenger, with a delay) one check per recipient. When it runs, conversations still
unread are collected and passed to your `ChatDigestSenderInterface` — unless the user has the application open, opted out
(`ChatUserSettings::setEmailDigest(false)`) or got a digest less than `interval_minutes` ago. You send the email with your
own mailer and templates. Route `SendChatDigestMessage` to an async transport.

## Customising the markup

`@NowoChatKitBundle/dock.html.twig` renders the root and includes `@NowoChatKitBundle/_templates.html.twig`: every
piece of the UI is a `<template data-nowo-chat-template="…">` the script clones and fills through `data-part` hooks
(text always via `textContent`).

Change part of it — e.g. add a class to the message bubble — by extending the original:

```twig
{# templates/bundles/NowoChatKitBundle/_templates.html.twig #}
{% extends '@!NowoChatKitBundle/_templates.html.twig' %}

{% block nowo_chat_template_messages %}
    {# copy the block, keep the data-part / data-icon attributes, change the rest #}
{% endblock %}
```

Blocks: `nowo_chat_template_dock`, `_row`, `_list_state`, `_picker`, `_overflow_item`, `_window`, `_messages`,
`nowo_chat_icons`. 1.24 hooks for channels: `nowo_chat_dock_header_actions` (empty, before **New message** in the
panel header) and `nowo_chat_window_header_actions` (empty, first in a conversation's header; the window carries
`data-kind` and, for channels, `data-channel-key`, so your script knows which channel a button is for), and
`nowo_chat_template_picker_channels`: the **Browse or create channels** link of the people picker, shown when
`web_ui.channels_url` is set ([CONFIGURATION](CONFIGURATION.md#reference)).

```twig
{% block nowo_chat_window_header_actions %}
    <button type="button" class="nowo-chat-icon-btn" data-app-channel-settings aria-label="Channel settings"><span data-icon="hash"></span></button>
{% endblock %}
```

In `dock.html.twig`: `nowo_chat_assets` (the `<link>` / `<script>`; empty it when your bundler
ships them) and `nowo_chat_root`.

Rules: keep every `data-part` (the script throws a clear error naming a missing one), `data-filter` on the filter chips
and `data-icon` on icon slots. An empty `data-icon` span gets the icon; put your own SVG inside it to replace one icon.

### Overridable templates

Any file below can be overridden by creating `templates/bundles/NowoChatKitBundle/<subpath>` in the application; the
application's copy always wins.

| `<subpath>` | What it renders | Blocks |
| --- | --- | --- |
| `dock.html.twig` | Dock root (config attribute) and assets | `nowo_chat_assets`, `nowo_chat_root`, `nowo_chat_sidebar_dialogs` (1.25) |
| `_templates.html.twig` | Every `<template>` the dock clones | `nowo_chat_template_dock`, `_row`, `_list_state`, `_picker`, `_overflow_item`, `_window`, `_messages`, `_author_badge` (1.29, only with a badge provider), `_sidebar` (1.25), `nowo_chat_icons` |
| `_author_badges.html.twig` | 1.29: the author badges after a name on the full page | `nowo_chat_author_badges` |
| `page.html.twig` | Full-page chat (list + thread + composer form), UiKit layout | `nowo_ui_document_title`, `nowo_ui_styles`, `nowo_ui_scripts`, `nowo_chat_page_script` (the `nowo-chat.js` tag), `nowo_ui_page_header`, `nowo_ui_content`, `nowo_chat_page_list`, `nowo_chat_page_thread` |

**Procedure.** Create the file under `templates/bundles/NowoChatKitBundle/`, start it with
`{% extends '@!NowoChatKitBundle/<subpath>' %}` and override only the blocks you need, then
`php bin/console cache:clear`.

**Freeze vs upgrade.** Extending and overriding single blocks keeps you on the bundle's markup for everything else, so
upgrades bring fixes automatically. Copying a whole file freezes it: you own it from then on and must re-apply
upstream changes yourself (check `UPGRADING.md` on every upgrade). Prefer the smallest override.

### Forms

All chat forms are **FormKit Types** (`#[FormKitConfig('chat_kit')]` + `FormOptionsTrait`): `nowo-tech/form-kit-bundle`
is a required dependency, `NowoFormKitBundle` must be registered, and the field classes / translation domain come from
the `nowo_form_kit.profiles.chat_kit` profile ([CONFIGURATION](CONFIGURATION.md#formkit-profile)), not from a
`form_themes` entry.

The full-page composer is a Symfony Form (`ChatPageMessageType`, CSRF token id `nowo_chat_page`) rendered with
`form_start` / the `{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}…` loop / `form_end`; overrides
of `page.html.twig` must keep that pattern and never reintroduce hand-written form tags or inputs.

The dock markup in `_templates.html.twig` follows the same rule: its search boxes, window composer and inline message
editor are Symfony Form views from `nowo_chat_dock_forms()` (`ChatDockSearchType` — children `query` and `people`,
`ChatDockComposerType` and `ChatDockEditType` — child `body`), rendered with `form_start` / `form_widget` / the child
loop / `form_end`. The types carry the attributes the script relies on (`class`, `data-part`, `rows`, `autocomplete`);
the template adds the placeholder and `aria-label` translated in the dock locale. The script clones these `<template>`
copies, gives each cloned control a unique `id`, cancels the submit and sends JSON to the API with the CSRF token in the
`X-CSRF-TOKEN` header. The types keep Symfony form CSRF on with the API token id (`nowo_chat`), so the hidden `_token`
carries the same token the API checks (the dock is rendered for signed-in users, inside a session). When you
override those blocks, keep the Form helpers and the `data-part` hooks; `make check-no-raw-html-form` has no exception.

## Theme tokens

`css/nowo-chat.css` defines the tokens on `:where(:root)` (light, dark under `prefers-color-scheme`, or forced with
`<html data-theme="dark|light">`). Override them after it, on `:root` or `.nowo-chat`:

```css
.nowo-chat {
  --nowo-chat-accent: var(--brand-600);
  --nowo-chat-accent-strong: var(--brand-700);
  --nowo-chat-on-accent: #fff;
  --nowo-chat-text: var(--ink);
  --nowo-chat-surface: var(--surface);
  --nowo-chat-surface-muted: var(--surface-2);
  --nowo-chat-border: var(--line);
  --nowo-chat-danger: var(--red-600);
  --nowo-chat-warn: var(--amber-500);
  --nowo-chat-mist: var(--blue-100);
  --nowo-chat-font-display: var(--font-heading);
  --nowo-chat-bottom-offset: 0px;   /* extra offset; footers are better marked with data-nowo-chat-avoid */
  --nowo-chat-z-index: 60;
}
```

Shapes and sizes are tokens too (defaults shown):

| Token | Default | Used by |
| --- | --- | --- |
| `--nowo-chat-radius-window` | `12px` | panel, windows (top corners), popovers, full page |
| `--nowo-chat-radius-bubble` | `16px` | message bubbles |
| `--nowo-chat-radius-input` | `18px` | composer field |
| `--nowo-chat-radius-control` | `8px` | search, rows, notices, link previews, code blocks (inline tags use half) |
| `--nowo-chat-radius-pill` | `999px` | chips, reactions, badges, day separators, mobile launcher |
| `--nowo-chat-radius-button` | `50%` | icon buttons, send, emoji |
| `--nowo-chat-radius-avatar` / `--nowo-chat-radius-avatar-square` | `50%` / `10px` | people / channels and support |
| `--nowo-chat-shadow-dock` | upward elevation | panel and windows (clipped at the bottom edge so they come out of it) |
| `--nowo-chat-shadow` / `--nowo-chat-shadow-soft` | elevation | menus, jump button / reaction bar |
| `--nowo-chat-window-width` / `--nowo-chat-panel-width` | `336px` / `312px` | conversation windows / list panel |
| `--nowo-chat-font-size` | `0.875rem` | base text size of the dock |
| `--nowo-ui-scrollbar-size` / `-thumb` / `-thumb-hover` / `-track` | `6px` / text colour at 28% / 45% / transparent | every scroller (the UiKit thin scrollbar tokens; the fallbacks apply when they are not set) |

### Code, mentions and links in messages

2.39.1: code (inline and blocks), @mention chips and plain links in a message body have their own tokens. They apply in
every bubble (the dock, the full page, threads, message info), the same whoever wrote the message: code sits on a
neutral panel with a 1px edge and is never tinted by the accent bubble of your own messages, and the chips are opaque.
Light and dark follow the colour scheme (or `data-theme`); `prefers-contrast: more` gets stronger values; in forced-colors
mode code and chips use `Canvas` / `CanvasText`, and a mention of the viewer `Highlight` / `HighlightText`. Every
default pair below is at least 4.5:1 (checked by `theme-contrast.test.ts`). The code tokens are literal values on
`:root`. The mention and link colours are not declared on `:root`: each use falls back to a mix of the accent / warn /
surface tokens in effect on the element, so mapping `--nowo-chat-accent` / `-surface` on a subtree (`.nowo-chat`,
`.nowo-chat-page`, a dialog) is enough, and setting one of them anywhere overrides it. Only their tint strengths
(`--nowo-chat-mention-tint` 14%, `--nowo-chat-mention-me-tint` 32%, `--nowo-chat-link-tint` 6%; 8% / 24% / 0% with
more contrast) are on `:root`.

| Token | Light | Dark | More contrast (light / dark) | Used by |
| --- | --- | --- | --- | --- |
| `--nowo-chat-code-bg` | `#f8f8f8` | `#222529` | `#ffffff` / `#111315` | inline code and code blocks |
| `--nowo-chat-code-border` | `#dddddd` | `#3b3d40` | `#595959` / `#8a8d91` | their 1px edge |
| `--nowo-chat-code-text` | `#1d1c1d` (16.0:1) | `#d1d2d3` (10.2:1) | `#000000` (21:1) / `#ffffff` (18.6:1) | code blocks |
| `--nowo-chat-code-inline-text` | `#c41a4f` (5.5:1) | `#e8912d` (6.2:1) | `#a3103f` (7.8:1) / `#ffb366` (10.5:1) | inline code |
| `--nowo-chat-code-font-size` / `--nowo-chat-code-line-height` | `0.875em` / `1.5` | same | same | code (blocks scroll sideways, never wrap) |
| `--nowo-chat-mention-text` | falls back to `--nowo-chat-mention`, then the accent (5.2:1) | accent (5.0:1) | accent-strong (7.8:1 / 7.2:1) | mention chip text |
| `--nowo-chat-mention-bg` | accent `--nowo-chat-mention-tint` (14%) on surface | same | 8% | mention chip (also search highlights, mention list hover) |
| `--nowo-chat-mention-mine-text` / `-mine-bg` | fall back to the two above | same | same | the chip in your own messages (override only to differ there) |
| `--nowo-chat-mention-me-text` | falls back to `--nowo-chat-text` (11.9:1) | same (6.5:1) | same (12.8:1 / 8.0:1) | chip naming the viewer (`is-me`) |
| `--nowo-chat-mention-me-bg` | warn `--nowo-chat-mention-me-tint` (32%) on surface | same | 24% | chip naming the viewer |
| `--nowo-chat-mention-me-mine-text` | falls back to `--nowo-chat-mention-me-text`, then the inverse of `--nowo-chat-on-accent` (`rgb(from … calc(255 - r) …)`, 15.9:1); no relative colours: `--nowo-chat-text` (11.9:1) | same (7.0:1) | same (17.1:1 / 8.7:1) | 2.44: chip naming the viewer in your own bubble |
| `--nowo-chat-mention-me-mine-bg` | falls back to `--nowo-chat-mention-me-bg`, then warn `--nowo-chat-mention-me-tint` (32%) mixed with `--nowo-chat-on-accent`; no relative colours: the chip of every bubble | same | 24% | 2.44: the same chip, on your own accent bubble |
| `--nowo-chat-code-mine-bg` | `color-mix(in srgb, <inverse of --nowo-chat-on-accent> 30%, --nowo-chat-accent)`; no relative colours: `--nowo-chat-code-bg` | same | same | 2.44: inline code and code blocks in your own bubble |
| `--nowo-chat-code-mine-text` | falls back to `--nowo-chat-on-accent` (9.9:1); no relative colours: `--nowo-chat-code-inline-text` | same (8.8:1) | same | 2.44: their text (inline code, and code blocks unless `-block-text` is set) |
| `--nowo-chat-code-mine-block-text` | falls back to `--nowo-chat-code-mine-text`; no relative colours: `--nowo-chat-code-text` | same | same | 2.44: the text of code blocks (`<pre>`) in your own bubble |
| `--nowo-chat-code-mine-border` | `color-mix(in srgb, <inverse of --nowo-chat-on-accent> 50%, --nowo-chat-accent)`; no relative colours: `--nowo-chat-code-border` | same | same | 2.44: their 1px edge and the scrollbar thumb of a code block |
| `--nowo-chat-link-text` | accent (5.3:1) | accent (5.1:1) | accent-strong (7.9:1 / 7.2:1) | plain links in other people's messages |
| `--nowo-chat-link-bg` | accent `--nowo-chat-link-tint` (6%), translucent | same | 0% (transparent) | their background |
| `--nowo-chat-link-mine-text` | falls back to `--nowo-chat-on-accent` (6.3:1) | same (7.1:1) | same | plain links in your own messages |

2.44: in your own bubble the code panel and the chip naming the viewer have their own tokens (`--nowo-chat-code-mine-*`,
`--nowo-chat-mention-me-mine-*`). Like the other mention and link colours they are not declared on `:root`: the defaults
are mixes of the bubble colours (`--nowo-chat-accent`, `--nowo-chat-on-accent`, `--nowo-chat-warn`) and the INVERSE of the
text on the accent (`rgb(from var(--nowo-chat-on-accent) calc(255 - r) calc(255 - g) calc(255 - b))`), so the panel
moves away from the bubble text whatever the theme: white text on a dark accent gets a darker panel, dark text on a
light accent a lighter one, and the chip text is opaque white or black, chosen on the relative luminance (0.179) of the chip colour in effect, a host `--nowo-chat-mention-me-bg` included (at least 4.58:1 on that colour). The text is judged on the chip colour itself: a translucent chip is judged without what lies behind it (the host application's 32% amber over transparent reads 4.4:1 over the default green bubble, 4.7:1 over `#1264a3`), so a host should prefer an opaque `--nowo-chat-mention-me-mine-bg`. Both are 4.5:1 or more when the text on the accent is near white or near black (a host with accent `#1264a3`, white on it and light page text: code 9.8:1, chip
17.2:1). Browsers without relative colour syntax (`@supports (color: rgb(from red calc(255 - r) calc(255 - g) calc(255 - b)))`) keep the neutral code panel
and the chip of every other bubble (the 2.43 look). A subtree that maps those tokens gets matching panels, and setting
one of them anywhere overrides it. The bubble is never
wider than the message column (`max-inline-size: 100%`): a long line of a code block scrolls inside its `<pre>`, and inline
code that wraps keeps its edge and padding on every line (`box-decoration-break: clone`).

The ratios are for the built-in palette (no UiKit tokens); with your own accent / surface, check them again. The
`--nowo-chat-mention` token (1.7) still sets the chip text when `--nowo-chat-mention-text` is not set; the 1.7
`--nowo-chat-mentioned-bg` / `-edge` fall back the same way (warn 10% / warn).

```css
/* Square, flat look */
.nowo-chat, .nowo-chat-page {
  --nowo-chat-radius-window: 4px;
  --nowo-chat-radius-bubble: 4px;
  --nowo-chat-radius-input: 4px;
  --nowo-chat-radius-avatar: 6px;
  --nowo-chat-shadow: 0 1px 2px rgba(0, 0, 0, 0.2);
}
```

### Bottom bars

The dock sits flush with the bottom of the viewport. Mark anything the application pins or scrolls into that area
(typically its footer) with `data-nowo-chat-avoid`: the dock rests just above its visible part (recomputed on scroll and
resize). The Symfony web debug toolbar is detected automatically at its real height (collapsed, open, two rows).

```twig
<footer class="site-footer" data-nowo-chat-avoid>…</footer>
```

### Keeping content clear of the dock (1.23)

The folded dock covers the bottom-right corner of every page. While the floating dock is shown (not tucked, not the
full-page chat) the script marks `<body>` with `nowo-chat-dock-shown` and sets `--nowo-chat-dock-reserve` on `<html>`:
the height the folded dock covers above the bottom of the viewport (the launcher or list tab, plus any bar it rests on),
plus an 8px gap. It is measured on load, resize, scroll and whenever the dock or a bottom bar changes; while the list
or a phone sheet is open it keeps the folded value, so the page does not jump. Pad the element that scrolls:

```css
.app-main { padding-bottom: var(--nowo-chat-dock-reserve, 0px); }
```

or mark it and let `nowo-chat.css` do it (it sets `padding-bottom` while the dock is shown):

```twig
<main class="app-main" data-nowo-chat-dock-reserve>…</main>
```

### Phones (1.23)

Below 768px the root carries `is-mobile` and the dock is a round launcher (`--nowo-chat-fab-size`, default `48px`,
never under 44px) at the bottom-right; the user's own status button appears in the open sheet's header only.

| Token / class | Default | Use |
| --- | --- | --- |
| `--nowo-chat-fab-size` | `48px` | Size of the folded phone launcher |
| `--nowo-chat-sheet-z-index` | `1000` | Layer of the open phone sheet (list or conversation, root class `is-sheet-open`): above a fixed host header and the page-edge tabs, below UiKit overlays (1040+) |
| `--nowo-chat-status-top` | `env(safe-area-inset-top) + 8px` | Where the "Reconnecting…" / "Back online" notice of the folded dock shows on phones (a pill at the top; set it under your fixed header) |
| `.nowo-chat.is-reconnecting` | — | The live connection dropped after it worked; the folded phone launcher shows a warning ring |

On phones and touch screens (`(max-width: 768px), (hover: none)`) the row's Close / Reopen button has its own column, so
the tag, the time and the unread count are never covered, and the tag and time are at least 12px.

### Tucking the dock away

The list header has a **Hide to the side** button (`data-part="tuck"`): the list and every open window leave the screen
and a single tab on the right edge (`.nowo-chat-edge`, chat icon and unread count) brings them back exactly as they were.
The choice is part of the shared dock layout (kept across pages, mirrored to the other browser tabs); opening a
conversation from a link, the list or a push notification shows the dock again. Move the tab with
`--nowo-chat-edge-offset` (distance above the dock baseline, default `24px`); restyle it through `.nowo-chat-edge` or the
`nowo_chat_template_edge` block.

### Stacking with drawers and modals

The dock's layer is public API (stable for 1.x):

| Token | Default | Place |
| --- | --- | --- |
| `--nowo-chat-z-index` | `60` | Above the UiKit shell (sidebar 30, header 40, header menus 50), below the page-edge tabs (`--nowo-ui-edge-tab-z`, 74) and every overlay (UiKit side panel backdrop `--nowo-ui-side-panel-z` 1040, drawer 1041, modal 1050, toasts 1100) |

Native `<dialog>` modals opened with `showModal()` live in the browser's top layer: they always cover the dock and the
browser makes it inert. Drawers and overlays that are not top layer are what the overlay contract is for.

**Overlay contract (1.17).** While a modal overlay is open the floating dock steps aside, according to
`dock.overlay` ([CONFIGURATION](CONFIGURATION.md)):

| `dock.overlay` | Root while an overlay is open | Effect |
| --- | --- | --- |
| `hide` (default) | `data-overlay="hidden"`, `inert` | `visibility: hidden` (launcher, list, windows, edge tab): out of sight and out of the accessibility tree, no layout change |
| `inert` | `data-overlay="inert"`, `inert` | Still painted, takes no click or focus |
| `none` | — | 1.16 behaviour |

The dock listens to two `CustomEvent`s on `document` and one attribute; it does not need UiKit at runtime:

- `nowo:overlay-open` / `nowo:overlay-close`, `detail: {depth, kind, owner}`, where `depth` is the number of open
  overlays **after** the change (`depth > 0` = suppressed). UiKit 2.28 emits them for its dialogs and overlay side
  panels, and `window.NowoUiOverlay.acquire()` lets host drawers do the same. Without a `depth` the dock reads the
  attribute below.
- `html[data-nowo-overlay="<depth>"]` while an overlay is open: read when the dock starts (an overlay opened before it).

Any script can speak the contract:

```js
document.documentElement.dataset.nowoOverlay = '1';
document.dispatchEvent(new CustomEvent('nowo:overlay-open', { detail: { depth: 1, kind: 'drawer', owner: drawer } }));
// … on close
delete document.documentElement.dataset.nowoOverlay;
document.dispatchEvent(new CustomEvent('nowo:overlay-close', { detail: { depth: 0, kind: 'drawer', owner: drawer } }));
```

**From a host drawer: `acquireOverlay()` (1.18).** Hand-written events break as soon as two overlays are open at once (a
UiKit dialog over a drawer: the drawer's `depth: 0` brings the dock back while the dialog is still open). Ask the chat for
a handle instead; it shares UiKit's depth when UiKit's registry is on the page (`window.NowoUiOverlay`, UiKit 2.28+, also
inside `nowo-ui-dialog.js` / `nowo-ui-side-panel.js`) and keeps its own count otherwise:

```js
// e.g. a host drawer: open
this.overlay = window.NowoChat?.acquireOverlay(slider, { kind: 'drawer' }) ?? null;
// close (idempotent; also call it when the drawer is disconnected)
this.overlay?.release();
this.overlay = null;
```

| API | Meaning |
| --- | --- |
| `acquireOverlay(owner, { kind = 'drawer', inertShell = false })` | `kind`: `dialog` \| `side-panel` \| `drawer` \| `host`. `inertShell` is passed to UiKit (its shell regions `[data-nowo-ui-shell] > header`, `[data-nowo-ui-aside]`, `[data-nowo-ui-overlay-region]` become inert); `false` by default because a host drawer usually manages its own shell, and ignored without UiKit |
| `handle.release()` / `handle.active()` | Ends the overlay (idempotent) / whether it still counts |
| `OVERLAY_OPEN_EVENT`, `OVERLAY_CLOSE_EVENT`, `OVERLAY_ROOT_ATTR` | `nowo:overlay-open`, `nowo:overlay-close`, `data-nowo-overlay` |

It is exported by the IIFE (`window.NowoChat.acquireOverlay`) and by the source entry (`import { acquireOverlay }` from
`src/Resources/assets/src/index.ts`). When UiKit's registry is not on the page the chat's own count dispatches the same
events and sets `html[data-nowo-overlay]`; load UiKit's registry before the first acquire if both are used (a count
started without UiKit is not merged into UiKit's later). A host that loads UiKit can call
`window.NowoUiOverlay.acquire(owner, { kind: 'drawer', inertShell: false })` directly: the result is the same.

For overlays that announce nothing, `dock.watch_aria_modal: true` also suppresses the dock while a modal `<dialog>`
(`:modal`, or `aria-modal="true"`) or a shown `[aria-modal="true"]` element is open **outside** the dock (one
`MutationObserver` on the body, one scan per animation frame; off by default for its cost on busy pages).

Rules: the full-page chat (page mode) is never suppressed; tucking stays independent (the dock is inert while tucked
**or** suppressed, and closing an overlay never un-tucks it); nothing is written to the shared layout or sent to the
other tabs; an `inert` your layout wrote on the root is never lifted; unread counts keep updating and show again on
close. A `[data-nowo-chat-open]` link clicked inside a modal opens the conversation, which shows when the modal closes.

Without the events (ChatKit ≤ 1.16, or overlays that emit nothing and no watcher), lower or hide the dock yourself:

```css
html:has(.my-drawer.is-open) .nowo-chat {
  visibility: hidden; /* or: --nowo-chat-z-index: 1; */
}
```

## Translations

Domain `NowoChatKitBundle` (en, es, fr, de, it, pt, nl). Override any key in your own
`translations/NowoChatKitBundle.<locale>.yaml` — e.g. call the support inbox "Administrators" or channels "Projects":

```yaml
chat:
  support_title: 'Administrators'
  filter_channels: 'Projects'
  channel: 'Project channel'
```

The dock is translated in the request's locale (markup and script strings alike).

## Front end: IIFE or your bundler

- **IIFE** (default): `dock.html.twig` loads `js/nowo-chat.js`, which exposes `window.NowoChat` (`mount`, `unmount`,
  `mountAll`, `mountPage`, `findChatPage`) and starts on `DOMContentLoaded` / `turbo:load` — in page mode on the
  full-page chat (1.13).
- **Your bundler**: empty the `nowo_chat_assets` block and import the TypeScript source:

```ts
import { mount, unmount } from '../vendor/nowo-tech/chat-kit-bundle/src/Resources/assets/src/index';
// e.g. in a Stimulus controller: connect() { mount(this.element) }  disconnect() { unmount(this.element) }
```

- **Host-mounted dock next to the IIFE** (1.5.2): the chat page (`page.html.twig`) always loads `nowo-chat.js`, whose
  automatic start mounts every `[data-nowo-chat-config]` root on the page — a dock your layout mounts itself would be
  mounted twice. Mark it manual and the automatic start (first paint, `turbo:load`, `turbo:before-render` cleanup)
  skips it; `mount()` / `NowoChat.mount(root)` still mount it when you call them:

```twig
{{ include('@NowoChatKitBundle/dock.html.twig', {nowo_chat_manual: true}) }}
{# or, on your own root: <div data-nowo-chat-config="…" data-nowo-chat-manual …> #}
```

  To drop the bundle stylesheet and script from the chat page as well, set `web_ui.assets: false` (1.21); no template
  override needed. A layout that includes the dock with `with_context = false` must pass `nowo_chat_assets: false` to it
  too, because the option reaches that dock only through the shared context. To replace only the script, empty `nowo_chat_page_script` in the
  `web_ui.templates.page` override: `{% block nowo_chat_page_script %}{% endblock %}`.

- **Bundler hosts** (1.6): `nowo_chat_assets: false` leaves the bundle `<link>` / `<script>` out of the dock (you ship
  `nowo-chat.css` and the script), and `nowo_chat_root_attr` adds attributes to the dock root — `class` is appended, the
  dock's own attributes (`data-nowo-chat-config`, `data-testid`, …) cannot be replaced, `false` / `null` values are
  skipped. A Stimulus controller that mounts the dock needs no template override:

```twig
{{ include('@NowoChatKitBundle/dock.html.twig', {
    nowo_chat_manual: true,
    nowo_chat_assets: false,
    nowo_chat_root_attr: {'data-controller': 'chat-dock'},
}) }}
```

### Preferences and sounds without the dock

A settings screen of your own imports the public entry (1.21), which loads neither the dock nor its API client:

```ts
import { PREFS_EVENT, playSound, saveChatPreference, SOUND_NAMES } from '../../vendor/nowo-tech/chat-kit-bundle/src/Resources/assets/src/public';
import type { ChatPrefs, SoundName } from '../../vendor/nowo-tech/chat-kit-bundle/src/Resources/assets/src/public';
```

This entry and `src/index` are the supported imports: the other files of that folder (`prefs`, `sounds`, `types` …) are
internal and can move in any release.

## User settings

Per-user settings live in the bundle (`ChatUserSettings`), so your user table needs no columns. Read / save them with
`ChatUserSettingsRepository::forUser($user)` (unsaved defaults until changed) and `save($settings)`. Hiding presence is
reciprocal; call `ChatPresence::forget($user)` to hide it at once.

| Preference (1.10 key) | Default | Effect in the dock |
| --- | --- | --- |
| `soundMessage` · `soundMention` · `soundBuzz` · `soundSupport` | `pop` · `chime` · `buzz` · `ding` | sound of a new message, a message that @mentions the user, a buzz, a support reply: `none`, `pop`, `chime`, `ding`, `bell`, `blip`, `knock`, `buzz` (`getSound()` / `setSound()` stay the new-message sound) |
| `volume` | `80` | 0 – 100 |
| `soundBackgroundOnly` | `false` | sounds only while the tab is hidden or unfocused |
| `buzzEnabled` | `true` | off: a buzz is only a line in the thread |
| `buzzOpenWindow` | `true` | off: a buzz rings (and shakes a window already open) without opening it |
| `openOnMessage` | `false` | an incoming message opens its window (off: only the unread badge) |
| `sendKey` | `enter` | `enter` (Shift+Enter: new line) or `ctrl_enter` (Ctrl/⌘+Enter sends, Enter: new line); the composer hint follows |
| `pushPreview` | `true` | off: Web Push says only "New message" even when the application enables `push_preview` |
| `presenceVisible` | `true` | reciprocal online dot |
| `emailDigest` | `true` | unread-messages email |
| `pushEnabled` | `false` | Web Push (your page also needs the browser subscription; not in the JSON allow-list) |

Three ways to offer them:

- **One control at a time** (an "interface preferences" drawer): `POST /api/settings` `{key, value}` with the
  `nowo_chat` CSRF header — keys from `ChatUserSettings::PREFERENCE_KEYS`, values of their type (bool, int 0 – 100,
  sound or send-key name); `422 invalid_setting` otherwise. From TypeScript, `saveChatPreference(url, csrf, key, value)`
  (exported by the entry point) posts it and dispatches `nowo-chat:prefs`, so the dock of the page applies it at once;
  the user's other tabs follow through the realtime `prefs` event. `playSound(name, volume)` previews a sound.
- **A whole form**: `Nowo\ChatKitBundle\Form\ChatPreferencesType` (bound to `ChatUserSettings`; each sound select has
  `data-nowo-chat-sound-select="<event>"` for a ▶ preview button). Persist the entity after a valid submit.
- **Your own form type** reading and writing the same getters / setters (`getSoundFor()` / `setSoundFor()`,
  `getVolume()`, `isOpenOnMessage()` …).

## Chat status

Each user picks a status **from the chat itself** — the avatar button at the top of the dock's list opens the status menu
(an ARIA menu: ↑ ↓ Home End, Enter / Space, Escape), and a button with `data-nowo-chat-status-open` anywhere on the page
(the full-page chat has one at the top of its list) opens the same menu:

| Status | Others see | Effect for the user |
| --- | --- | --- |
| `available` | green dot | — (shown **away** while idle: no keyboard or pointer input in any tab for `auto_away_minutes`, default 10) |
| `busy` | red dot | — |
| `away` | amber dot | — |
| `dnd` | red dot with a bar | no sounds, no buzz opening / shaking, no opening on a message, no Web Push — the badge only |
| `invisible` | offline (no dot, no custom text) | the user keeps seeing everyone |

Plus an optional custom status — an emoji (at most 16 characters, no letters or digits) and a text (at most 80) — and
when it all clears: never, 30 minutes, 1 hour, 2 hours, 4 hours, end of today, end of this week (`clearAfter`: `never`,
`30m`, `1h`, `2h`, `4h`, `today`, `week`; then back to available, without text). `POST /api/status`
`{status, text?, emoji?, clearAfter?}` stores it (`422 invalid_status` otherwise) and publishes it live: the user's
direct contacts get a `status` event (what others see), the user's other tabs a `my_status` event.

Suggested statuses (1.12): the menu shows a few one-click buttons (lunch, meeting, working from home, sick, on holiday)
and a **More statuses** drop-down grouped by *Work* (focusing, in a call, presenting, reviewing, commuting, working
remotely, at the office, in training, on support duty, on a business trip) and *Personal* (coffee break, back soon,
doctor's appointment, offline for the day, sick, on holiday, parental leave). Picking one fills the emoji, the text and
when it clears, and saves it. Both lists come from the `status_presets` option (see
[CONFIGURATION](CONFIGURATION.md)): set `quick` and / or `more` to replace them, or `more: []` to hide the drop-down.

```yaml
nowo_chat_kit:
    profiles:
        default:
            status_presets:
                quick:
                    - { emoji: '🍕', label: 'chat.status_preset_lunch', clear_after: '1h' }
                    - { emoji: '🚀', label: 'app.status.deploying', clear_after: '2h' } # your key, NowoChatKitBundle domain
                more:
                    - label: 'app.status.group_ops'
                      statuses:
                          - { emoji: '🛟', label: 'chat.status_preset_support', clear_after: 'today' }
                          - { emoji: '🧯', label: 'Firefighting', clear_after: '4h' } # a plain text works too
```

Where it shows: the dot on the avatar of a direct conversation (list, window header, people picker), the label and the
custom status in the window subtitle and after the name in the list, the dot and text in the @mention list
(`/members` carries `status`, `statusText`, `statusEmoji`), and the full-page chat header. Conversation summaries carry
`peerStatus` (`available`, `busy`, `away`, `dnd`, `offline`), `peerStatusText`, `peerStatusEmoji`; the heartbeat
answers `statuses` by public id and the user's own status (`me`).

Privacy: an invisible user, or one who hides presence, is `offline` to everyone; an invisible user's custom text is never
sent; a viewer who hides their own presence sees nobody's dot (reciprocal) but still the custom text; the status only
reaches people who already see the user in the chat (direct contacts, members of a conversation the viewer can read).
Storage: four columns on `nowo_chat_user_settings` (see [UPGRADING](UPGRADING.md#to-1100)).

## Closing conversations

Each person tidies their own list (1.10): the **Close** button on a row of the dock (on hover, focus or touch; the
`Delete` key on a row does the same) takes the conversation out of their list with an **Undo** notice; the **Closed**
filter lists them, each with **Reopen**; the archive button next to the filters closes every conversation without
unread messages ("Close all read"; 2.18.1: except channels nobody has written in yet). The full-page chat has a *Closed* link and a Close / Reopen button per row
(`data-nowo-chat-archive` / `data-nowo-chat-unarchive="<uuid>"`, handled by the dock's script).

**Mute (1.24).** The bell in a conversation's header mutes it for the person until they unmute it: no Web Push, no
e-mail digest, no `@channel` / `@here`, no sound, no window opened by a buzz, not counted in the launcher's total
(`unreadTotal`); `ChatMentionEvent` still fires for direct @mentions, so filter muted users in your own notification
listeners if you want the same; the row keeps its own unread
count and the `mutedUntil` of the summaries says until when. API: `POST /api/conversations/{uuid}/mute` (JSON
`{minutes}`, 1 to 525600, for a timed mute; without it until unmuted) and `DELETE` to unmute; same access as reading it
(404 otherwise), CSRF header and the action budget; the person's other tabs get a `list` event. From PHP:
`ChatServiceInterface::mute($user, $conversation, $until)`.

Nothing is deleted and nobody else is affected (`nowo_chat_participant.archived_at`). A closed conversation is back in
the list as soon as a new message arrives — unless the person muted it, and except a resolved or closed support
ticket, which stays closed. API: `POST` / `DELETE /api/conversations/{uuid}/archive`, `POST
/api/conversations/archive-read`, `GET /api/conversations?archived=1`; the person's other tabs get a realtime `list`
event.

## Pinned messages

Messages can be pinned to the top of a conversation (1.10) from the message's actions or its **More actions** menu
(Pin / Unpin; keyboard reachable like the other actions). The pinned bar above the thread shows the latest pin (a click scrolls to the
message, loading older pages if needed, and highlights it) and **All pinned (n)** lists every pin with Unpin. A line
"X pinned a message" appears in the thread (translated for each reader, no sound or push); every reader's bar updates
live (realtime `pins`); deleting a pinned message unpins it. Pins are shared by the conversation, at most `max_pins`
(default 20; `422 too_many_pins` beyond).

Who may pin: both people of a direct conversation; support agents in tickets; in channels only whom your access policy
allows by also implementing `ChatPinPolicyInterface::canPinInChannel()` — nobody otherwise (deny by default). Others
get no Pin action and the API answers `403 pin_forbidden` (`404` when they cannot read the conversation). API:
`GET /api/conversations/{uuid}/pins` (`{pins, canPin}`), `POST` / `DELETE /api/conversations/{uuid}/messages/{messageUuid}/pin`.
Summaries carry `canPin`, messages `pinned` (and a pin line `pinnedMessage`). The personal data export lists the pins a
person made.

## Message menu and context menu

*(1.33)* Every message of the dock has a **More actions** kebab (UiKit's `_kebab.html.twig`, block
`nowo_chat_message_menu` of `_templates.html.twig`) next to its hover actions, with:

| Item | Shown to | Endpoint (checked again by the server) |
|------|----------|-----------------------------------------|
| **Reply** | whoever may write in the conversation | the composer starts with `> Name: excerpt`; sending is `POST …/messages` (SEND voter) |
| **Edit** | the author, within 15 minutes, while they may write | `PATCH …/messages/{messageUuid}` (EDIT voter: author, window) |
| **Copy link** | whoever sees the message | `POST …/messages/{messageUuid}/link` → `{path}` (CSRF header, same origin, VIEW voter; 404 deleted / not visible); the dock prefixes the page's origin |
| **Pin / Unpin** | who may pin (both people of a direct conversation, agents in tickets, `ChatPinPolicyInterface` in channels) | `POST` / `DELETE …/messages/{messageUuid}/pin` |
| **Delete** | the author, within 15 minutes | `DELETE …/messages/{messageUuid}` (DELETE voter: author, window) |

The menu is a view: an item hidden or shown by mistake still meets the server's answer. Deleted messages and lines
(pins, buzzes, system lines) have no menu. Every message is focusable (`tabindex="0"`): Tab reaches its actions and the
kebab (Enter / Space opens it, Escape closes it and returns to the toggle).

**Context menu.** With UiKit 2.54's context-menu runtime, a right-click on a message, Shift+F10 or the ContextMenu key on
a focused message, or a long press on a touch screen opens **the same items** at the pointer (the runtime forwards each
click to the kebab item, so nothing else can run). Selected text, links and Shift / Ctrl + right-click keep the
browser's menu. Off by default:

```yaml
nowo_ui_kit:
    theme:
        context_menus: true          # every UiKit kebab, the messages included (your scripts partial loads the runtime)

nowo_chat_kit:
    profiles:
        default:
            web_ui:
                message_context_menu: true   # or force it for messages only (the dock loads the runtime); false = never
```

With `true` the dock loads UiKit's runtime only from the page's own origin: when UiKit's asset package uses a CDN
`base_url`, nothing is loaded (the kebab still works); load the runtime from your layout (UiKit's `scripts` partial or the
theme flag) instead.

A copied link is the full-page chat of the conversation with `?message=<uuid>`; opening it scrolls to the message and
highlights it (`?chat=<uuid>&message=<uuid>` does the same in the dock). Message bodies never carry UiKit's
`data-nowo-ui-context-menu*` / `data-nowo-ui-card` attributes (stripped on the server and again in the browser), so a
message cannot open another element's menu.

### Message menu (1.35)

*(1.35, host application request, owner decision D-20261118-02)* The kebab and its context menu offer the everyday message actions
(react, quote, copy, save, mark unread, info). They are configured under `message_menu` ([CONFIGURATION](CONFIGURATION.md#reference)), and
every one is checked again on the server:

| Item | Shown to | Server |
|------|----------|--------|
| **Quick reactions** (row) and **More…** | whoever may react | the reaction endpoint; with `quick_reactions.picker` it accepts the picker's curated emoji too (`ChatEmojiCatalog`) |
| **Quote** | whoever may write | client side: `> **Name** wrote:` and the plain text, with mentions as names (nobody is notified); sending is the usual `POST …/messages` |
| **Copy text** | whoever sees the message | client side: the text the viewer sees (Markdown stripped, mentions as names, references as shown, links as `text (address)`) |
| **Save for later** / **Remove from saved** | whoever sees the message (`save.enabled`) | `PUT` / `DELETE …/messages/{m}/save` (idempotent; `422 not_savable`, `422 too_many_saved`) |
| **Mark unread from here** | whoever sees someone else's message | `POST …/messages/{m}/unread` → `{readUpTo}` |
| **Message info** | the author; moderators on every message (`message_info.enabled`) | `GET …/messages/{m}/info` |

Separators go between groups. On phones (below 40rem) the kebab and the context menu open as a bottom sheet (UiKit
2.58). In the row, Left / Right move between the emoji and Up / Down leave it.

**Saved list.** `GET /chat/saved` (route `nowo_chat_page_saved`) lists the viewer's saved messages, newest save first,
and works without JavaScript: each entry links to its message. With nothing saved the page shows UiKit's `empty` state:
one sentence and a link back to the conversations. With `save.dock_entry` the dock header links to it.
`GET /chat/api/saved?before=<next>` returns the same list as JSON:
`{items: [{savedAt, conversation: {uuid, kind, title}, message}], next}`. A saved message of a conversation the viewer
may no longer read is hidden, not removed: it comes back with the access. Deleted messages are not listed.

**Mark unread.** The viewer's read marker moves to just before the message, and the list shows the unread badge again
(realtime `unread` to the viewer's tabs, then `list`). Other people keep the receipt they saw, because
`nowo_chat_participant.receipt_message_id` only moves forward. ✓✓, "Seen by" and message info never go back. The
window stops marking the conversation read until the viewer scrolls, types or sends again.

**Message info and read times.** `GET …/info` returns:

```json
{"mode": "people", "memberCount": 3, "readCount": 2, "readTimes": true, "editedAt": null,
 "readers": [{"uuid": "…", "name": "Ana", "initials": "A", "avatarUrl": null, "read": true, "readAt": "2026-11-18T10:01:00+00:00"}]}
```

- Above `per_person_max_members` people besides the author it answers `mode: "counts"` with no names, and no read time
  is stored for that conversation.
- Read times are recorded when a person's receipt moves (a read, or their own message). They are stored only with
  `read_times` on and only for people who keep **Share read times**.
- That preference (`shareReadTimes`, `ChatPreferencesType`, settings endpoint) is **reciprocal**: off, the person's
  read times are deleted (in the same flush, whatever saves the setting) and no longer stored, and they see nobody's
  read times. Times stored before sharing is turned back on are never shown. Everybody's read state (✓✓, "Seen by",
  who read it) stays.

**DDD hosts.** `ChatMessageActionsInterface` (by uuid): `markSaved()`, `savedMessages()`, `markUnreadFrom()` and
`messageInfo()`. `ChatMessagingInterface::can()` answers `SAVE`, `MARK_UNREAD` and `INFO`. The voter attributes are
`nowo_chat.message.save`, `nowo_chat.message.mark_unread` and `nowo_chat.message.info`. The events are
`ChatMessageSavedEvent`, `ChatMessageUnsavedEvent` and `ChatConversationMarkedUnreadEvent`, all dispatched after the
commit.

**Template.** The items are kebab items with `data-part="menu-<name>"` (`menu-quote`, `menu-copy-text`, `menu-save`,
`menu-mark-unread`, `menu-info`; the row is `menu-reactions` with `menu-react` items carrying `data-emoji`, and
`menu-react-more`; the separators are `menu-separator`). A host that overrides `nowo_chat_message_menu` keeps those
parts for the items it wants.

### Forward, threads and edit history (1.36)

*(1.36, host application request, owner decision D-20261118-02)* Three more items, all off by default because they store data:

| Item | Shown to | Server |
|------|----------|--------|
| **Reply in thread** (`menu-thread`) | whoever may write, on a message of the main timeline (`threads.enabled`) | `GET` / `POST …/messages/{m}/thread`, `POST …/messages/{m}/thread/read` |
| **Forward** (`menu-forward`) | whoever sees a text message (`forward.enabled`) | `GET /chat/api/forward-targets?q=`, `POST …/messages/{m}/forward` |
| **Edits** in message info | the info's readers; previous texts for the author and moderators (`edit_history.enabled`) | `GET …/messages/{m}/revisions` |

**Dialogs (1.36.1).** Message info and Forward are native modal `<dialog>` elements with the standard dialog anatomy of
`.nowo-chat-dialog` (a header with the title and a close button, a scrolling body, a footer; width and height from
`--nowo-dialog-width-md` / `--nowo-dialog-height-md`) and set `margin: auto` themselves, so they stay centred under a
host CSS reset that zeroes margins (Tailwind preflight). The sheets on phones keep their own margins.

**Forward.** The dialog lists the viewer's conversations where they may write (tickets for support agents only) and,
when a name is typed, people for a new direct conversation. The viewer picks up to `forward.max_targets` and may add a
comment. `POST …/forward {targets: [{conversationUuid} | {contactUuid}], comment?}` needs an `Idempotency-Key` header
(400 `idempotency_key_required` without it):

- **All or nothing.** Every target is checked before anything is written: SEND there, tickets for agents only, a person
  the viewer may start a direct conversation with and write to, `ChatMessageForwardingEvent` (call `deny('reason')`)
  and `ChatForwardPolicyInterface::mayForward(ChatForwardRequest)`. One refusal answers 403 `forward_forbidden` with
  the `target` index (and the veto's `reason`), and nothing is written.
- **The copy.** The text is copied with mention tokens turned into plain names and `@channel` / `@here` as plain
  words, so nobody is notified again. `#reference` tokens stay, so each reader sees what they may open. Links are
  indexed again in the target. The comment is posted first, as the forwarder's own message.
- **The marker.** A reader who may read the source conversation sees "Forwarded from #channel" (or "from a direct
  conversation"); everyone else sees a neutral "Forwarded". The source's author is never named. The marker is computed
  for each reader when the message is read, so it follows access changes, and it turns neutral once the source is
  purged or its author erased.
- **Replays.** The same key and request answer the first forward again (200 `replayed: true`); the same key with
  another request answers 422 `idempotency_mismatch`. Keys are kept a day.
- `ChatMessageForwardedEvent` is dispatched after the commit, once per target.

**Threads.** A thread is one level deep: a reply to a reply goes to its root.

- `POST …/messages/{m}/thread {body}` (with an `Idempotency-Key`) posts a reply through the send pipeline: mentions,
  references, links, the send rate limit.
- `GET …/thread?before=&after=` → `{root, replies, hasMore, replyCount, readUpTo, following}`.
- Replies never show in the main timeline and never count in the conversation's unread badge. The root carries
  `thread: {count, lastReplyAt}`, and `GET …/messages` adds `threads` with each root's view for the reader: `unread`,
  `following` and up to three `repliers`.
- The root's author, everyone who replied and everyone a reply names with an @mention follow the thread (`@channel` and `@here` notify but do not make anyone follow)
  (`nowo_chat_thread_read`). Followers get the Web Push of new replies and the realtime `thread` event
  (`{rootUuid, replyCount, lastReplyAt}`), which marks the root with "new replies".
- A reply takes edit, delete, reactions, save and info through the usual message endpoints. It is never pinned.
- `ChatThreadReplyEvent` is dispatched after the commit, and `ChatMessageSentEvent::threadRootUuid()` tells a reply
  apart.

The thread opens in the thread pane (2.41, below).

#### Thread pane (2.41)

*(2.41, [spec 026](../specs/026-thread-pane/spec.md))* The thread opens in a **non-modal pane** inside the conversation
window, an `<aside>` labelled "Thread in #channel" (a complementary landmark; nothing is dimmed and focus is not trapped):

- **Full-page chat.** The pane docks at the right edge of the conversation, which narrows next to it and stays readable,
  scrollable and usable. Drag the divider, or focus it and press ← / → (Shift: bigger steps), Home or End to resize it;
  the width is kept in this browser (`localStorage` key `nowo-chat-thread-pane-width`). Below 580 px of conversation
  width (a container query on the conversation column) it behaves as in the dock.
- **Floating dock, phones.** The pane slides over the conversation window, with a back arrow ("Back to #channel").
- **Header.** "Thread", the conversation's name (`#name`, or the person's name in a direct conversation) as a link that
  shows the root in the conversation, and a labelled close button.
- **Content.** The root in full (avatar, name, time, reactions, files, actions), a "N replies" line, then the replies
  drawn as the channel's own message lines: avatars, names, times, grouping of consecutive replies, hover actions and
  the message menu (react, edit, delete, copy link, quote, save …; never Pin, Reply in thread or Mark unread there),
  reactions, files, code and mentions. Replies start at the top, the reply box is pinned at the bottom, and the pane
  opens on the latest reply.
- **Reply box.** A copy of the conversation's composer: format toolbar and shortcuts, quick replies, emoji, @mentions,
  #references, the viewer's send key and its hint, the counter. 2.42: with attachments on, the files button and tray
  too (the same upload, scan and limits as the conversation's). No cards or composer actions.
- **Keyboard.** Opening focuses the reply box; Escape closes the pane (after an open mention list, emoji picker, editor
  or menu has used it) and focus returns to the root's "N replies" button. A copied link of a reply
  (`?message=<reply uuid>`) opens the pane at that reply, highlighted.
- **Motion.** The slide-in runs only with `prefers-reduced-motion: no-preference` (or `html[data-motion="full"]`); the
  docked pane never animates.

Restyle it with these tokens (set them on `:root`, `.nowo-chat` or the page):

| Token | Default | What |
|-------|---------|------|
| `--nowo-chat-thread-pane-width` | `min(440px, 40vw)` | Docked width (the divider overrides it on the window element) |
| `--nowo-chat-thread-pane-min-width` | `300px` | Narrowest docked pane |
| `--nowo-chat-thread-pane-channel-min-width` | `280px` | Narrowest conversation left next to it |
| `--nowo-chat-thread-pane-divider` | `var(--nowo-chat-border)` | The divider and the "N replies" line |
| `--nowo-chat-thread-pane-divider-active` | `var(--nowo-chat-accent)` | The divider while hovered, focused or dragged |
| `--nowo-chat-thread-pane-divider-hit` | `8px` | The divider's pointer area |

Hooks: `.nowo-chat-window.has-thread-pane`, `[data-part="thread-panel"]` and its parts (`thread-root`,
`thread-count`, `thread-replies`, `thread-composer`, `thread-resizer` …), `.nowo-chat-msg--thread-root` and
`[data-thread-role="root" | "reply"]` on the lines.

#### Also send to #channel (2.42)

*(2.42, [spec 027](../specs/027-thread-broadcast/spec.md))* The pane's composer has a native checkbox **"Also send to
#channel"** ("Also send to Ana Ruiz" in a direct conversation; never in support conversations). It is unchecked when
the pane opens and after every send, and shows only when `GET …/thread` answers `canBroadcast` (the viewer may post in
the conversation). A reply sent with it ticked is **one message** in two places:

- in its thread, marked "Also sent to #channel" (`[data-part="thread-broadcast-marker"]`);
- in the conversation's timeline, at its time, as a new author group headed by a context row "replied to a thread:
  *excerpt of the root*" (`[data-part="thread-broadcast-context"]`, a button that opens the thread at the reply). The
  excerpt is at most 80 characters of plain text; a deleted root says "Original message deleted", an import placeholder
  "Original message not imported", and a root holding a `#reference` shows no excerpt.

It counts once for unread, the badge, the sound and previews. Reactions and edits are shared; deleting it removes it
from the timeline and leaves a tombstone in the thread. It is never pinned, and the flag cannot be set or cleared
after the send (an edit ignores it). Reading the conversation does not move the thread's read cursor.

Configuration: `message_menu.threads.broadcast` (default `true`, needs `threads.enabled`). Rights: the voter attribute
`ChatVoter::THREAD_BROADCAST` (`ChatMessagingInterface::THREAD_BROADCAST`): the reply's rights plus the right to post in
the conversation. A host channel companion implementing `ChatChannelThreadReplyPolicyInterface` may let members who
cannot post reply in threads (text only in 2.42); they never get the checkbox. From PHP,
`ChatMessageActionsWithBroadcastInterface::replyInThread(…, broadcast: true)` or
`ChatThreads::reply(…, broadcast: true)`.

**Edit history.** Each edit keeps the text it replaced (up to `edit_history.max_revisions` per message, in the edit's
own write). Message info lists the edit times (`edits: [{editedAt}]`). `GET …/revisions` →
`{revisions: [{editedAt, text, html}]}` is for the author, moderators (support agents outside direct conversations)
and whom `ChatHistoryPolicyInterface::mayReadHistory(ChatHistoryRequest)` allows; anyone else gets 403
`history_forbidden`. The previous texts are rendered for the reader when they are read, so a `#reference` shows only
what that reader may open (`text` is plain text and `html` the sanitised render; the stored Markdown is never returned). Deleting a message deletes its previous texts. Saving the same text again is no edit.
`ChatMessageEditedEvent` (with the revision id) is dispatched after every edit.

**Optional key on send.** `POST …/messages` accepts an `Idempotency-Key` too (Q-B15): the same key and text answer the
first message again. Without the header nothing changes.

**DDD hosts.** `ChatMessageActionsInterface` gains `forward()`, `thread()`, `replyInThread()` and `revisions()`.
`ChatMessagingInterface::can()` answers `FORWARD`, `THREAD` and `HISTORY`. The voter attributes are
`nowo_chat.message.forward`, `nowo_chat.message.thread` and `nowo_chat.message.history`. The ports
`ChatForwardPolicyInterface` (default: allow) and `ChatHistoryPolicyInterface` (default: nobody else) take their own
value objects.

## Links

1.19. Links such as a team's video-meeting link, in a channel or in a direct conversation:

- **Pinned links** — a compact bar under the conversation header shows the conversation's links as chips (provider
  icon + title; a click opens the link in a new tab). Members with the right add, edit and remove them through a dialog
  (URL + optional title; the provider is detected while typing). Who: both people of a direct conversation, support
  agents in tickets, and in channels every member (`links.channel_managers: members`, default) or only whom your access
  policy allows (`admins`): implement `ChatLinkPolicyInterface::canManageLinksInChannel()` on it (without it, `admins`
  uses `ChatPinPolicyInterface::canPinInChannel()`, and denies without that too). Writing to the conversation is also
  required (a read-only member only reads). At most `links.max_pinned` (default 20) per conversation, also under concurrent
  adds (the conversation row is locked and the count checked again in the transaction). Open clients
  reload the bar on the realtime `links` event.
- **Attach link** — the composer's link action inserts a link card `!link[Title](https://…)` (title optional) into the
  message; it renders as a rich chip with the provider icon, the title and the provider · host.
- **Known providers** — Microsoft Teams (`teams.microsoft.com`, `teams.live.com`, e.g. `/l/meetup-join/…`), Google Meet,
  Zoom (any `*.zoom.us`), Jitsi, Webex; anything else is a generic link that shows its host. Configure them with
  `links.providers` ([CONFIGURATION](CONFIGURATION.md#reference)). Detection only matches the hostname, never the path.
- **Links panel** — the **Links** button of the conversation header lists every link of the conversation: the pinned
  links first, then the links shared in messages (link cards, Markdown links and autolinked URLs), most recently shared
  first, with icon, title or host, who shared it and when, and **Open**, **Copy link** and **Go to message**; a search
  box (title and URL) and a provider filter (a provider or *Others*); 30 per page. Members only.

**Security.** A link is accepted only as an absolute `https:` URL (`http:` too with `links.allow_http`): no
`javascript:`, `data:` or other scheme, no user information (`user:pass@`), no spaces or control characters, at most 2048
characters. The server normalises it (lowercase scheme and host, an internationalised host in its ASCII form, no default
port, quotes, parentheses and non-ASCII characters percent-encoded) and caps titles at 120 characters; everything is
rendered escaped, with `target="_blank"` and `rel="noopener noreferrer"`. **No link is ever fetched** by the bundle: no
server-side preview, no DNS lookup, so the feature adds no SSRF surface. The existing per-viewer
`ChatLinkPreviewProviderInterface` is unchanged (link cards are not sent to it). If you want rich previews, build them in
that provider from data you already have, or fetch through OutboundUrlGuardBundle — the bundle does not do it.

**The link index.** The panel reads `nowo_chat_message_link`, filled when a message is sent or edited (its rows are
replaced) and emptied when it is deleted, purged (`nowo:chat:purge`) or erased; the history is never scanned per request.
Messages written before 1.19: run `bin/console nowo:chat:links:backfill` once (idempotent; `--after-id`, `--batch`).
Each row stores the provider found when it was indexed: run the backfill again after changing `links.providers`.

**Privacy.** `ChatPersonalData::erase()` **deletes every link the user pinned**, in every conversation (direct,
channel, ticket): their URL and title may be personal (a 1:1 room, a meeting link with its password). One
`ChatLinkRemovedEvent` per removed link of a conversation that survives the erasure (`by` = the erased user; the user's
own tickets are deleted whole), then a `links` broadcast per conversation, after the commit. The index rows of the user's
own messages go with their text. `export()` lists the links the user pinned (`links`: conversation, URL, title, dates).
**Retention:** `nowo:chat:purge` also deletes pinned links whose last change (else their creation) is older than
`retention_days`; the link index follows its messages.

**Events** (dispatched after the flush, before the `links` broadcast): `ChatLinkAddedEvent` (`link`, `by`),
`ChatLinkUpdatedEvent` (`link`, `by`, `previousUrl`, `previousTitle`; only when something changed),
`ChatLinkRemovedEvent` (`conversation`, `uuid`, `url`, `title`, `by`).

**API** (CSRF header on changes; unknown or foreign conversation → 404):

| Method | Path | |
| --- | --- | --- |
| GET | `/api/conversations/{uuid}/pinned-links` | `{links, canManage, max}` (oldest first) |
| POST | `/api/conversations/{uuid}/pinned-links` `{url, title?}` | `201 {link, links, canManage, max}`; `403 links_forbidden`, `422 invalid_link_url` / `invalid_link_title` / `too_many_links` |
| PATCH / DELETE | `/api/conversations/{uuid}/pinned-links/{linkUuid}` | change `{url, title?}` / remove |
| GET | `/api/conversations/{uuid}/links?q=&provider=&before=` | `{pinned, links, hasMore, next, providers, canManage}`; `pinned` on the first page only; `provider` = a key or `other`; `before` = the previous `next` |

A pinned link: `{uuid, url, title, label, host, provider: {key, label, icon, fallbackIcon}|null, createdBy: {uuid, name}|null,
createdAt, updatedAt}`. A shared link: `{id, url, title, label, host, provider, kind: card|link, messageId, messageUuid,
author: {uuid, name}|null, createdAt}`. The dock configuration carries `links` (`enabled`, `allowHttp`, `maxPinned`,
`titleMaxLength`, `urlMaxLength`, `providers` with their `hosts`) and the endpoints `pinnedLinks`, `pinnedLink`, `links`.

## Message search (1.37)

Off by default (`search.enabled: false`). Build the full-text index first ([UPGRADING.md](UPGRADING.md#to-1370),
`nowo:chat:search-index`), then turn it on. It adds:

- the page **`GET /chat/search`** (route `nowo_chat_page_search`): a FormKit form (UiKit form theme) with the words,
  "From" (anyone / me), a date range, "Has a link" and, when it is opened with `?conversation=<uuid>`, that
  conversation only; then one page of results, newest first, each with the conversation title, the author, the time,
  a plain-text excerpt with the words marked, and an "Open" link to the message in its conversation
  (`/chat/{uuid}?message=<uuid>`); "More results" loads the next page. It works without JavaScript. Since 1.39.1 the
  page follows the UiKit page anatomy: a back link in the page header (the referring page when it is on the same site,
  otherwise the chat home), the primary "Search" button, the filters folded in a `<details>` (open when one is set)
  and a results area with an empty state before searching and when nothing matches. Twig blocks:
  `nowo_chat_search_bar` (title and back link when the host's header presentation hides the page header),
  `nowo_chat_search_form`, `nowo_chat_search_filters` (inside the form block) and `nowo_chat_search_results`.
- the endpoint **`GET /chat/api/search`** (route `nowo_chat_api_search`), [below](#json-api);
- a search link in the dock header (`search.dock_entry`, default true; `data-part="message-search"`).
- 1.40: a search button in each conversation header (`search.conversation_entry`, default true): a modal over the
  conversation (UiKit `confirm_dialog` anatomy, wide size; a full-screen sheet on phones). It searches this conversation
  by default, "All my conversations" widens it, the rare filters fold under "More filters". A result in this
  conversation closes the modal, scrolls to the message and highlights it; one in another conversation opens it at the
  message. The results come from `GET /chat/search/results` (route `nowo_chat_search_results`, an HTML fragment: the
  same search, rules and budget as the page; GET only; `scope=all`, or `scope=current` without `conversation`, searches
  every conversation the viewer may read). Without JavaScript the button opens
  `/chat/search?conversation=<uuid>`.

  <img src="images/demo/search-modal.webp" alt="The search modal over a conversation: scope, words, More filters, one result with the word marked, Close and Search in the footer" width="640" />
  <img src="images/demo/search-modal-phone.webp" alt="The search modal as a full-screen sheet on a phone" width="220" />

**What is found.** Messages that contain **every** word (case-insensitive; a word also finds longer words that start
with it: `inv` finds `invoice`), written by people (`text` and automatic replies; never system, bot, buzz or pin lines),
not deleted, inside the retention window of `nowo:chat:purge` (`retention_days` or your
`RetentionPolicyProviderInterface`; if the retention cannot be read, nothing is found), with their thread root inside it
too. GDPR erasure turns a person's messages into tombstones, so they are never found again.

**Who sees what.** The filter is part of the SQL statement, evaluated on every search (nothing is cached):

| Conversation | Readable by the viewer when |
| --- | --- |
| Direct | the viewer is one of its two people (their participant row) |
| Support ticket | the viewer owns it, or is a support agent (`ChatAccessPolicyInterface::isSupportAgent()`): agents search **every** ticket, assigned or not — the same rule as the conversation page and the inbox (owner decision 2026-11-19) |
| Channel | your channel provider lists it for the viewer now (`channelsFor()`) and `canUse()` allows it |

**What the database searches.** Not the stored Markdown, but a viewer-neutral search text kept next to it
(`nowo_chat_message.search_text`, written with the message, its edits, its deletion and GDPR erasure in the same unit
of work): the plain text with every `#reference` token as a neutral `#…` (no title), mentions as `@Name` (no public
id), links as their text (no URL), code as text (a token inside it is a `#…` too) and no Markdown markers. It holds no
hidden text — no reference title, link URL or mention id — so a message is **never found through hidden text**; `…` in
a query is ignored. **Accepted loss:** the
titles of `#references` are not searchable, even for readers who may open them. Rows written before 1.37 have no search
text until `nowo:chat:search-backfill` fills it and are never found until then (fail closed; see UPGRADING).

Each row is checked again with the same rule as the conversation page (`ChatAccess::canView()`) and against the text
the viewer sees; rows that fail are skipped without shortening the page. There is no count anywhere, and a conversation, author or cursor the
viewer may not read answers exactly like an unknown one: `{"items": [], "next": null}`.

**Bounds.** At least `search.min_query_length` (2) and at most `search.max_query_length` (200) characters, the first 8
distinct words, `search.page_size` (20) rows per page, `limits.searches_per_minute` (30) searches per user and minute
for the page and the API together (429 above it); the SearchKit palette has its own bucket of the same size (below).

**Engines** (on the search text). MySQL 8.4 / MariaDB 11.4: `MATCH … AGAINST` in boolean mode on the FULLTEXT index for words of letters and
digits at least `search.mysql_min_token_length` (3) long. PostgreSQL 16: `to_tsvector` / `to_tsquery` with
`search.postgresql_config` (`simple`) on the GIN index. Every other word (shorter, or with punctuation such as `C-12`)
and every other platform: `LIKE` with escaped wildcards. Only letters and digits reach a full-text operator, so the
characters of the boolean and `tsquery` syntaxes (`+ - " * ( ) : & | !`) are plain text. On those three databases a
search needs at least one word the index can use: a text made only of short or punctuated words (`ok`, `C-12`) answers
no rows instead of scanning the whole table. `search.fulltext: false` uses `LIKE` only (no index needed; every search
scans the table, so keep it to small installations).

**The FULLTEXT index and schema diffs (MySQL / MariaDB).** With `search.enabled` and `search.fulltext` on, the index is
part of the mapped schema, so `doctrine:migrations:diff` creates it. With either option off, the index stays in the
mapped schema only while it exists in the database: turning search off never makes the next diff drop it, and a host
that never enabled search never gets one. To remove it, run `nowo:chat:search-index --drop --force`. The options are
read when the schema is generated, so `%env()%` values work.

**Paging.** A full page always has a "More results" link (the next page may turn out empty) and a page that is not full
has none, so hidden text never changes the answer. A page that is not full has one only when the search stopped
reading early (five reads of candidates the per-row checks dropped); it then goes on from the last readable row read.

**Excerpts.** Plain text: the JSON carries text, the page escapes every segment and wraps the words in `<mark>`
elements itself, the palette gets text that SearchKit escapes. No message HTML is ever reused in a result.

**From PHP.** `Nowo\ChatKitBundle\Search\ChatMessageSearch` (`query()` then `search($viewer, $query)`) returns a
`ChatMessageSearchPage` of `ChatMessageSearchHit` (plain values). Stateless; safe in FrankenPHP worker mode.

### SearchKit palette (1.37)

With `nowo-tech/search-kit-bundle` ^1.10 installed, `search_kit.enabled: true` **and SearchKit's recents revalidated**
(`nowo_search_kit.recent.revalidate: true`, or recents off with `recent.enabled: false`), the bundle registers two
groups in the Ctrl/⌘+K palette and on SearchKit's results page: **Messages** (key `messages`, 1.37) and
**Conversations** (key `chat_channels`, 1.38, below). Since 1.38 both run on SearchKit's provider base: SearchKit's
generic `EntitySearchProvider` around a ChatKit definition (`ChatMessageSearchDefinition`,
`ChatConversationSearchDefinition`), so they share SearchKit's flow — a bounded candidate window, ChatKit's own per-row
checks, then the host's `SearchKitEvents::ITEM_VISIBILITY` votes (a deny wins; subjects of type `chat_message` and
`chat_conversation`), and a total counted from the visible rows only. Each group can be turned off on either side
(`search_kit.messages.enabled` / `search_kit.channels.enabled`, or SearchKit's `nowo_search_kit.groups.<key>.enabled`).

ChatKit has no tenants: SearchKit's "tenant" of a chat search is the viewer's own participant key, and every hook
resolves the signed-in user again. Rows only for the signed-in user whose identifier is the query's; a search run by
identifier for someone else (`SearchEngineInterface::searchFor()`) gets no chat rows (the providers are not
`IdentifierAwareSearchProviderInterface`). A scoped search answers no rows (ChatKit has no scopes).

**Messages** (`ChatMessageSearchProvider`, tag priority `search_kit.priority`, 30), with the same rules as the search
above:

- Rows: the excerpt as the title, "conversation · author" as the subtitle, the message link, the date; the visible
  total within the window. "See all" opens `/chat/search?q=…`.
- Filter `from:` (`from:me`, `from:<public id>`). A negated or repeated `from:`, any other filter key, and a scoped
  search answer no rows (deny by default).
- Window: `search_kit.messages.max_candidates` (100) messages are read and checked per search; the palette and
  SearchKit's results page go as deep as that window. Older matches are on ChatKit's own search page ("See all",
  `/chat/search`, keyset paging over every readable message).
- The palette has **its own budget**: the same limiter as the page (`nowo_chat_search`, `limits.searches_per_minute`),
  with a separate key per user (`nowo_chat_search_palette_<public id>`), so typing in the palette never uses up the
  page and API budget. Since 1.38 every call costs one token (one query, whatever the results page). Over the budget the
  group is left out. ChatKit relies on SearchKit's input debounce (`debounce_ms`) to keep keystrokes from becoming one
  search each; keep it at its default or above.

**Conversations** (`ChatConversationSearchProvider`, tag priority `search_kit.channels.priority`, 35): the
conversations the viewer can open on ChatKit's own pages, found by their name, titled as the viewer's list shows them.

| Kind | Who finds it | Matched on | Title / subtitle |
| --- | --- | --- | --- |
| Direct | The two people of the pair (their participant row, then the exact pair) | The other person's name | The other person ("Deleted user" when gone) / "Direct message" (never their e-mail address) |
| Channel | Members: `channelsFor()` ∩ `canUse()` | `#label` | `#label` / the channel's subtitle or "Channel" |
| Support ticket | Its owner, and every support agent (as the inbox and the conversation page allow) | The ticket label `SUP-000123 · Topic` | The owner (agents) or the label / as in the list |

- Only names the viewer already sees in their own list are matched or shown: never message text (that is the
  Messages group), never a channel's members, never a ticket's owner name as a match (agents see it as the title).
- The names do not live in ChatKit's tables (people come from the directory, channel labels from the channel provider,
  topic labels from the configuration), so they are matched in PHP, ignoring case and accents, as plain substrings
  (`%`, `_`, `!` and `\` are literal); only the matching ids, channel keys, topic keys and ticket numbers reach SQL, as
  bound parameters. A topic that is no longer configured is matched on its stored key with SearchKit's escaped LIKE.
  A word of the prefix (`sup`) matches every ticket the viewer may open.
- Direct conversations are matched within the viewer's newest `search_kit.channels.direct_scan` (200) ones: an older
  direct conversation is not found by name (it is still in the list and on the conversation page). When the scan is
  full, the group's total is marked not exact (a lower bound), so the palette never claims it found everything.
- Ticket numbers: search by the whole number (`123`, `000123`, `SUP-000123`) or by the full label; a part of a number
  (`12` for ticket 123) does not match.
- The group has **its own budget** of `limits.searches_per_minute` (key `nowo_chat_search_conversations_<public id>`,
  one token per call); over it the group is left out.
- Conversations the viewer **closed** in their list are found (they still open, from the list's closed view as from a
  link); resolved and closed tickets are found too (they open read-only). Intake drafts (support conversations without a
  ticket number) are not. A channel the provider no longer lists for the viewer (left, removed), or one it never lists
  (opened by key only), is not found; neither is a listed channel nobody has opened yet (it has no conversation page).
- No "see all" link: ChatKit has no page that lists conversations by name; SearchKit's results page pages the group.
- Window: `search_kit.channels.max_candidates` (100) conversations per search.

Both groups:

- **Recents must be revalidated.** With SearchKit's default (`recent.revalidate: false`) the palette stores the title
  and subtitle of a picked row — a message excerpt, a person's or a private channel's name — in the browser's
  localStorage and shows it again later, even after the message was deleted or the viewer lost access. The providers
  are therefore not registered unless revalidation is on (or recents are off): fail closed, no chat groups in the
  palette. Both groups are also `sensitive()` for SearchKit, which keeps them off at run time in that mode.
- Recents (`SearchReferenceResolverInterface`): a stored row is read again through every check on each display and is
  kept only with the same URL; references are shape-checked (route `nowo_chat_page_conversation`, UUIDs only).
- Paging on the results page (`PaginatedSearchProviderInterface`) within the candidate window.
- **Membership is decided in SQL**, before the window: direct conversations by the viewer's participant row and the
  pair (1.38, the message search page too), tickets by their owner (every ticket for agents), channels by the listed and
  usable keys, messages also by kind, deletion and the retention window. A row the viewer may not open therefore never
  takes a slot of the window, the total or the "exact" flag. What PHP still checks per row (byte-exact pairs and
  channel keys, the text the viewer sees, the host's `ITEM_VISIBILITY` votes) only drops rows that are rare by
  construction; a host deny does take a window slot (SearchKit marks such a total as not exact).
- Display data (titles, excerpts, the other people of direct conversations) is loaded once per page for the shown rows
  only (SearchKit 1.10 `prepareItems()`), into SearchKit's per-render context.
- Stateless and read-only: nothing about a viewer is kept in a service (FrankenPHP worker mode, kernel reset off; the
  people and channels of a search are kept on the current request by `ChatAccess`), and the groups never write, flush,
  clear or open a transaction on any entity manager. A search costs a constant number of queries (Messages: the search,
  the messages, their people; Conversations: the viewer's direct conversations, their people, the search).

## Automatic replies

Set from the chat (1.11): the **Automatic reply** section of the status menu — on / off, a Markdown text (at most 500
characters), when it applies (*while I am away, busy or in do not disturb* — auto-away included — or *between two
dates*, out of office) and whether it also answers @mentions in channels. When someone writes to the person in a direct
conversation (or @mentions them in a channel, if chosen), the reply is posted as a message of that person, kind `auto`,
marked "Automatic reply" (`nowo-chat-msg--auto`, `data-auto`), at most once per conversation per
`auto_reply_interval_hours` (default 4). Never to an automatic or assistant message (no loops), never in support
tickets, never for an unreachable account; it rings no sound and sends no Web Push or digest.
`POST /api/auto-reply {enabled, text, when, from?, until?, mentions}`; the dock config carries `autoReply`.

## Quick replies

Each person's saved snippets (1.11): the ⚡ button under the composer lists them (a click inserts the text at the caret),
with **New quick reply**, Edit and Delete (title ≤ 80, text ≤ 2000 characters, at most 50 each). Table
`nowo_chat_quick_reply`; `GET` / `POST /api/quick-replies`, `PATCH` / `DELETE /api/quick-replies/{id}` (someone else's →
404). The personal data export lists them and the erasure deletes them.

## Formatting

The **Aa** button under the composer shows the formatting toolbar (remembered in the browser): bold, italic,
strikethrough, code (a code block for several lines), link (`[text](https://…)` with the URL selected), quote (`> `),
list (`- `) and a formatting help. <kbd>Ctrl</kbd>/<kbd>⌘</kbd>+<kbd>B</kbd>, <kbd>I</kbd> and <kbd>K</kbd> do the
same. The server renders the Markdown escape-first with a closed tag set: `[text](url)` only with http(s) or mailto
URLs (the text stays plain), bare `http(s)://`, `www.` (as https) and e-mail addresses (as mailto) become links, `> `
lines a quote; anything else stays text.

## Web Push

With `push: true`, each new message queues `DeliverChatPushMessage` (route it to an async transport; handled inline
without Messenger). At delivery time the bundle keeps participants who enabled push, have not read it, have not muted
the conversation, are not in "do not disturb" and do not have the app open in any visible tab (buzzes only to people
who accept them), then calls your `ChatPushSenderInterface`. The message text goes in only with `push_preview: true` and
the recipient's own `pushPreview` preference on. One notification per conversation (`tag`), replaced by the next.

## Messenger: retries and failures

`DeliverChatPushMessage` and `SendChatDigestMessage` carry ids only; their handlers are registered with `sign: true` and
re-check everything at delivery time (reachability, settings, mute, read state, open tabs). Without Messenger they run
inline.

- **Transport:** route both to an asynchronous transport (`SendChatDigestMessage` needs one: it uses a `DelayStamp`).
- **Retries:** the transport's retry strategy applies (Symfony default: 3 retries with backoff). An exception thrown by
  your `ChatPushSenderInterface` / `ChatDigestSenderInterface` triggers a retry; catch and log the errors you do not want
  retried (e.g. an expired push subscription).
- **Failure transport:** configure `framework.messenger.failure_transport` to keep messages that exhausted their retries.
- **Idempotency:** a redelivered digest message is a no-op inside `digest.interval_minutes` (a "sent" marker in the
  cache pool); a redelivered push message sends the notification again with the same `tag`, which replaces the first one
  on the device.

## High load

1.30 (host application spec 239): ChatKit is built for 1,000 concurrent users / 300 requests per second on long-running workers
(FrankenPHP worker mode with the kernel reset off, RoadRunner, Messenger consumers).

- **One unit of work per write.** Every write runs in one transaction on ChatKit's own runner
  (`nowo_chat_kit.transaction_runner`; the services type-hint nowo-tech/transaction-contract's
  `TransactionRunnerInterface`). Side effects (Mercure, events, push, automatic replies) follow the commit. After a
  failure no transaction is left open (the connection is closed only when the rollback fails, as after a MySQL deadlock
  inside a nested flush), ChatKit's private manager is replaced (or forgets only what the run touched after a refusal),
  and a transient failure surfaces as
  `TransientStorageFailure`.
- **Your entity manager is yours.** ChatKit never runs its writes on a runner you bind to `TransactionRunnerInterface`
  (DoctrineDeadlockRetryBundle's adapter, your own): it drives your manager, would commit your pending work with a chat
  write and reset your manager after a chat failure. A chat write runs on ChatKit's own private manager and never
  flushes, clears or closes yours (REQ-ARCH-001 rule 6; since 2.0 the only mode).
- **No retries inside ChatKit.** Transient failures answer `409 Conflict` with `Retry-After` (1 s; 503 with the `nowo_transaction_doctrine.conflict_response.status: 503` opt-in) on
  ChatKit's routes, a unique-key conflict `409 Conflict` too, as `{ok: false, error: "unavailable" | "conflict"}` on the API. Your own
  controllers that call the ChatKit services map failures themselves (or enable DoctrineDeadlockRetryBundle's
  `http_mapping`).
- **Races without failures.** A first opening that meets the row another request wrote at the same moment (a channel
  membership, a read cursor, a reaction, a direct conversation) inserts in a savepoint and reads that row: nothing else is
  undone and the caller's entities stay managed, so the next write of the same request works.
- **One lock order.** Every unit of work that writes a conversation's rows locks the conversation row first (exclusive
  for new lines, edits, pins, reactions, archives; shared for read cursors and mutes; `FOR NO KEY UPDATE` / `FOR SHARE`
  on PostgreSQL). Messages of one busy conversation queue (each for a few milliseconds) instead of deadlocking, and read
  cursors do not wait for each other. Markdown is rendered before the lock. Opening a ticket locks the draft and one
  counter row, never the conversation table.
- **Bounded reads.** Message pages, pins, mentions, the conversation list and the inbox are paged; the GDPR export
  reads in pages of 500 and releases them; quick replies (50) and pinned links (200) are capped.
- **Workers.** ChatKit resets its own per-request state at every boundary. For connections and managers left by other
  code, enable DoctrineDeadlockRetryBundle's `worker_guard` (HTTP and Messenger), or DoctrineBundle's
  `doctrine_ping_connection` / `doctrine_clear_entity_manager` Messenger middlewares.
- **DDD hosts** use `TransactionRunnerInterface` in their own application services with the runner of their choice;
  ChatKit's ports stay framework-free and ChatKit keeps its own runner.

## Timeouts

The bundle makes no outbound HTTP call or subprocess itself:

- **Mercure** publishing goes through the application's `HubInterface` (Symfony HttpClient). Give that client explicit
  timeouts (e.g. `framework.http_client.default_options.timeout: 5`) **below** PHP's `max_execution_time` and the
  FrankenPHP / proxy request timeout (innermost first: HttpClient < PHP < web server). A failed publish is logged and
  never fails the user's request (clients catch up by polling).
- **Web Push and email** run in Messenger workers through your senders: set the HTTP / SMTP timeouts there.

## Privacy

- `nowo:chat:purge` — retention (messages, their reactions and link index rows; 1.19: pinned links not changed within
  `retention_days`).
  2.51: a [legal hold](#legal-hold) of the host keeps what it names.
- `ChatPersonalData::export($user)` — own messages and settings (not other people's messages). 2.51: what a hold keeps of
  a deleted message is not in it, and it does not say so ([the host can ask](#answering-a-personal-data-request)).
- `ChatPersonalData::erase($user)` — authored messages become tombstones without author or text; reactions, read cursors,
  settings, mention rows and the user's own support threads are deleted; @mentions of the user in other people's
  messages become a plain `@…` (no name, no public id, HTML rendered again, `message_updated` to open clients); the
  pinned-by, deleted-by, assignee and resolved-by pointers to the user become null (an assigned ticket returns to the
  queue; a message the user removed as a moderator still reads "Removed by a moderator" through `meta.moderated`,
  without naming anyone); support bot lines in other people's tickets show `…` instead of the user's name; 1.19: the
  links the user pinned are deleted in every conversation (`ChatLinkRemovedEvent`, `links` broadcast) — see
  [Links](#links).
  - Call `erase()` **before** you anonymize the account: bot lines are matched on the current display name.
  - The rewrites are bulk DQL updates, which fire no Doctrine lifecycle events. If the host keeps its own copies of
    message text (search index, exports, analytics), re-index the conversations of the erased user.
  - Realtime updates and Web Push notifications or e-mail digests already delivered cannot be recalled.

- `ChatPersonalData::eraseMentions($user, $label = '@…')` (1.18, DATA-CHAT-MENTION-ERASE; the mention part of `erase()`,
  same design and naming as WikiBundle 1.17 `WikiCommentService::eraseMentions()`): every `@[Name](publicId)` of the
  user in a message that is not deleted becomes `$label` (body and re-rendered HTML, not marked as edited) and the user's
  mention rows are deleted. Use it alone for accounts erased before 1.15.2, or from a host eraser that keeps the rest.
  - Candidates are the messages with a mention row of the user **or** whose body contains `](publicId)`, walked in
    batches of `ChatPersonalData::ERASE_BATCH` (200) paged by id, each flushed and then released from the entity
    manager, all inside **one transaction** (a failure rolls everything back). Only the messages the lookup loaded
    itself are detached; instances your code already held stay managed. A flush writes every pending change of the
    entity manager, yours included.
  - **Never writes on a failure:** a message whose text cannot be scanned (invalid UTF-8, any regex failure) is skipped
    and reported, and keeps its mention row so a second run finds it again.
  - **The erased public id always goes:** a mention the rewrite would form from the text around the token (e.g.
    `@[x @[Ana](id)](other)` → `@[x @…](other)`) becomes its plain `@name` text instead (`@x @…`), as `ChatMentions`
    does for a non-member; a crafted message cannot block the erasure.
  - **A label that could render as a mention is refused** (`InvalidArgumentException`): empty, invalid UTF-8, `[`, `]`,
    `(` or `)` anywhere, a handle character or `-` first, `@` followed by a handle character, or `@` last. `@…` (default)
    and `«deleted user»` are fine.
  - Returns `ChatMentionErasure` (countable: rewritten messages; `messageIds`, `skippedMessageIds`, `skipped()`,
    `publicId`). `ChatMentionsErasedEvent` (`publicId`, `messageIds`, `skippedMessageIds`) is dispatched after the
    commit when a message was rewritten or skipped (inside an outer transaction of yours it fires before your commit):
    refresh your copies of the listed messages and report the skipped ones. **Listeners must not log the `publicId`**
    (it is the erased person's identifier): log counts or message ids. Then open clients get `message_updated` for the
    rewritten messages, in chunks of `ERASE_BATCH`; a failed broadcast is logged (`logger`), never thrown, since the
    erasure is already committed and clients catch up on their next load.
  - `erase()` runs it with the default label and, since 1.18, runs entirely in one transaction, dispatches the same
    event and returns the `ChatMentionErasure`.
  - **Entity manager:** call `erase()` / `eraseMentions()` on a fresh entity manager, or one you flushed and cleared,
    so no pending host change is written by the erasure's flush. After a call that threw (rolled back), `clear()` the
    entity manager (or use a fresh one): instances it still holds may carry redacted text that the database no longer
    has.
  - **Not scrubbed:** other people's private quick replies (`ChatQuickReply`, a snippet may hold a pasted name or
    token; they are the owner's text and are deleted only with the owner's own erasure), and Web Push notifications,
    e-mail digests and realtime updates that were already delivered (they cannot be recalled).

ChatKit has no eraser of its own in UserKit's personal-data chain (`nowo_user_kit.personal_data.eraser`): register a
host eraser that calls `erase()` (or `eraseMentions()`) with the user, before the eraser that anonymizes the display
name. Wire them into your GDPR export / erasure flow.

## Legal hold

2.51 (spec 028). A host application that has to preserve some conversations or some people's messages implements one port
and aliases it. Nothing is held without it, and there is no option to set.

```php
use Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface;

final readonly class ChatLegalHold implements ChatPurgeHoldInterface
{
    public function __construct(private HoldRepository $holds)
    {
    }

    public function heldConversations(array $conversations): array
    {
        // Each: ['conversation' => uuid, 'scope' => scope key or '', 'channel' => channel uuid or null].
        return $this->holds->conversationsAmong(array_column($conversations, 'conversation'));
    }

    public function heldAuthors(array $authorKeys): array
    {
        return $this->holds->authorsAmong($authorKeys); // user references, as strings
    }

    public function keepsDeletedBody(string $conversationUuid, string $authorKey): bool
    {
        return $this->holds->conversationsAmong([$conversationUuid]) !== [] || $this->holds->authorsAmong([$authorKey]) !== [];
    }
}
```

```yaml
services:
    Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface: '@App\Chat\ChatLegalHold'
```

### What a hold keeps

| What would delete it | Held conversation | Held author |
| --- | --- | --- |
| Retention (`nowo:chat:purge`) | Its messages with their reactions, mentions, links, previous texts and files; its pinned links and read times | Their messages, wherever they are, with the same rows |
| Channel trash | The whole channel, still hidden | The whole channel, still hidden, if they wrote in it |
| `deleteConversation()`, `purgeChannel()` | `false`, one log line, nothing deleted | The same |
| Discard of an imported direct conversation | `discarding` with the reason `ChatRefusalReason::Held`, nothing (more) deleted | The same |
| A person deletes a message (`keepsDeletedBody()`) | The usual tombstone for everybody; text, previous texts and files stay stored | The same |
| A person edits a message (`keepsDeletedBody()`) | The replaced text stays stored when `message_menu.edit_history` does not keep it | The same |
| The host replaces a bot card (`ChatBotCardsInterface::update()`) | The card tokens it had stay stored | Asked with the author key `''`: a card has no author |
| A link preview (unfurl) is dropped: *Remove preview*, an edit that removes its link, or a delete | It stays stored | The same, for the author of the message |

- **An expired message that is kept is hidden from everybody.** From the first purge run that passes it over, the
  conversation answers like one whose expired messages were deleted: pages and cursors, threads and reply counts, pins,
  links, files, search, mentions, saved messages, unread counts, link previews, the client API, realtime and exports. A
  permalink says "not found", and a forward loses its source as when the source is deleted. Only
  [your code](#reading-what-is-kept) reads it.
- A hidden message never comes back, also when you raise the retention later. When its hold ends, the next run deletes it.
- What other people hung on it for themselves (saved, followed thread) goes, as when the message is deleted. An expired
  thread root takes its whole thread with it: a held reply keeps the root's text, and the replies nobody holds are deleted.
- A message with something kept is not deleted by the retention until that is cleared.
- A purge of a channel that began before the hold stops: nothing more of it is deleted while the hold lasts. What was
  deleted before is gone, and the channel can no longer be restored.
- When `keepsDeletedBody()` answers `false` for something kept, the next `nowo:chat:purge` run deletes it, up to
  `--max-batches` units per run.
- The command prints ` Kept: N.`: expired messages, channels in the trash and messages with a kept text or file, each
  message once. The log has them apart (`kept`, `kept_channels`, `kept_texts`, `released`).

### When ChatKit refuses

A refusal lasts as long as the hold. **Do not retry in a loop**: call again once you ended the hold, or once a day.

- `ChatImportedDirectChannelsInterface::discard()` answers a `ChatImportedDirectDiscardResult`. Its `reason` is
  `ChatRefusalReason::Held` when a hold stopped the call, before it began or half way. It is `null` in every other case, so
  `discarding` without a reason still means "call again to go on".
- `deleteConversation()` and `purgeChannel()` answer a `bool`, which cannot carry a reason. `false` also means "not found"
  and "a channel ChatKit owns". Ask your own hold service, or read the log line *a conversation was kept by a hold*.
- Moving a channel to the trash is never refused. `ChatChannelTrash::purge()` counts the held ones in `kept`.
- A hold service that fails counts as a hold here too. So does one that is missing, for a conversation or channel of which
  a hold kept something: see [Ending your holds](#ending-your-holds).

```php
$result = $imported->discard($channelUuid);
if ($result->reason === ChatRefusalReason::Held) {
    return; // not before the hold ends
}
```

### Ending your holds

While your service is there, end a hold in it: the next `nowo:chat:purge` run deletes what it kept. That is all you need,
and you can leave the service in place.

A service can also be missing by mistake: registered in one environment only, excluded from the container, or lost in a
rollback. ChatKit cannot tell that from the end of your holds, so **a missing service counts as one that fails while
anything a hold kept is stored** (a hidden conversation, a kept text or a held file):

- `nowo:chat:purge` deletes nothing at all, the channel trash and expired files included. It logs the error *Chat purge
  aborted: no hold service is configured…*, says what to do and exits with 1.
- `deleteConversation()`, `purgeChannel()`, `discard()` and `ChatChannelTrash::purge()` refuse a conversation or channel of
  which something was kept, as when the service fails, and log an error. The others go as always.

To give up the feature, remove the service and run **once**:

```bash
php bin/console nowo:chat:purge --without-holds
```

It says that your holds have ended. The run then also deletes the kept texts and files and everything that is hidden,
whatever your retention is by then. If `--max-batches` ends it early it says so: run it again the same way. Do not put the
option in your schedule. With a service configured it is refused: nothing is deleted and the exit code is 2.

### Reading what is kept

For your own legal export, from host code only. These methods check no permission; ChatKit has no route, client API field
or agent tool for them.

- `ChatHeldContentInterface::expiredMessages($conversationUuid, $limit = 100, $after = null)` — the hidden messages of a
  conversation in the order they were stored: `uuid`, `kind`, `author`, `guest`, `text`, `sentAt`, `editedAt`,
  `deletedAt`, `threadRoot` and `reactions`. For the next page pass the last `uuid` as `$after`.
- `ChatHeldContentInterface::expiredLinks($conversationUuid)` — its expired pinned links.
- `ChatHeldContentInterface::heldBody($messageUuid): ?string` — the text of a deleted message.
- `ChatHeldContentInterface::previousTexts($messageUuid)` — `text` and `editedAt`, oldest first.
- `ChatHeldContentInterface::files($messageUuid)` — `uuid`, `name`, `mediaType`, `sizeBytes`, `sha256` and `storageKey`, the
  key of the bytes in your storage.
- `ChatHeldContentInterface::linkPreviews($messageUuid)` — `url`, `title`, `description`, `siteName`, `image` and
  `removedAt`.

Messages that are not expired and not deleted are where they always are: read them with `ChatQueryInterface`.

For a bot card message `previousTexts()` gives the card tokens it had (`#[…](alert:42)`). What the card said is in your
own card provider: preserve it there.

### Answering a personal data request

`ChatPersonalData::export()` never says that something is kept, so you can hand it over as it is. Ask apart, for yourself:

- `ChatHeldContentInterface::countsForAuthor($authorKey): ChatHeldCounts` — `messages` and `files` of that person that are
  stored but hidden, the expired ones included. `$authorKey` is `ChatUserReferences::key($user)`.
- `ChatHeldContentInterface::countsForGuest($guestUuid): ?ChatHeldCounts` — the same for an imported guest; `null` when
  there is none.

They count rows and do not ask your hold service, so a failing service never gives a false zero. What a hold that ended
kept counts until `nowo:chat:purge` clears it. Do not add the counts to what the person receives before your legal team
decided it.

### Rules for your implementation

- **Answer from current data.** ChatKit asks in every unit of work and keeps no answer, also in worker mode.
- **Only read.** The question is asked inside ChatKit's unit of work, in a savepoint when it is on the same connection.
- **Answer fast.** Up to 500 messages and their conversations are locked while ChatKit waits for you, and ChatKit sets no
  time limit. A slow answer makes people wait who write there. Give your own reads a timeout.
- **Exceptions keep everything.** The batch, or the text a person is deleting, stays, one warning is logged with ids
  only, and the run goes on. An answer that is not a list of strings counts as an exception. A deadlock, a lock wait
  timeout or a lost connection reported by DBAL is not an answer: the unit of work ends with that exception and nothing is
  deleted. If your service reads another server, catch its connection errors and throw an exception of your own.
- **Watch for a service that fails.** An expired message is hidden or deleted only by a run that got an answer about it.
  While your service fails, the expired messages stay where they are and people can go on reading them. Set an alert on
  the warning *the hold service failed; everything asked about is kept.* and run `nowo:chat:purge` again once it answers.
- **Alias one service.** The container does not build when a service implements the interface and nothing is aliased to
  it, or when the alias points at a missing or a wrong service. An implementation you do not use must not be a service:
  exclude its class. The *Chat purge started.* log line says `holds`.
- **When a hold takes effect.** A hold committed before a unit of work starts is honoured by it. One committed while the
  unit runs applies from the next unit on (at most 500 messages later).
- **An erasure does not ask you.** `ChatPersonalData::erase()` and `eraseGuest()` also delete the person's kept texts and
  files, hidden messages included. Decide before you call them. `ChatMentionsErasedEvent`, `ChatGuestErasedEvent` and the
  `ChatMentionErasure` you get back name no hidden message, so that nothing puts one back into an index of yours. A hidden
  text that cannot be scanned for mentions is reported by a warning in the log, without its id.
- **Erasing the owner of a support ticket deletes the whole ticket**, with the messages and kept texts of everybody who
  wrote in it, held or not.
- **Events of a real deletion name every message.** When a conversation or channel is deleted for good after its hold ended,
  `ChatConversationDeletedEvent` lists the ids of the messages that were hidden too, and `purged` counts them, so that you
  can clean your index.

### Limits

- Content deleted before the hold started cannot be brought back.
- A person erased before the hold was created is no longer the author of their messages. Only a hold on the conversation
  protects what is left of them.
- The same goes for an account whose row you delete: the foreign key empties the author of its messages, so a hold on the
  person no longer protects them from the retention. Keep the account row while the hold lasts, or hold the conversations.
- A preview that a worker stores at the moment its message is deleted may not be kept.
- Files the scanner blocked are not kept: their bytes go as always.
- Discarding an import that is not sealed yet also deletes what a hold kept of it, without asking you. Nobody saw those
  messages in ChatKit, and the source of the import still has them.
- A card holds a type and an id. ChatKit keeps those, not what your provider rendered. A preview's image is the URL your
  fetcher gave.
- A bot card counts for nobody and belongs to no author: hold its conversation.
- **A hold that has kept nothing yet leaves no trace.** If your service goes missing then, ChatKit cannot know that there
  was a hold: `nowo:chat:purge` runs as without one and deletes the expired messages. Set an alert on `"holds": false` in the
  *Chat purge started.* log line.
- Without your service a message that a person deletes or edits is not kept, whatever was kept before.

## JSON API

Under your route prefix (e.g. `/chat`), `X-CSRF-TOKEN` header (token id `nowo_chat`) on every write:

| Method | Path | |
| --- | --- | --- |
| GET | `/api/conversations` | list with unread counts and presence |
| GET | `/api/sidebar` | the caller's host sidebar sections (1.25, [Sidebar sections](#sidebar-sections-125)) |
| GET | `/api/contacts?q=` | people picker |
| POST | `/api/direct` `{userUuid}` · `/api/channel` `{channelKey}` · `/api/support` `{context?}` | open (support: the active ticket or the intake draft, whose summary carries `intake`) |
| GET | `/api/conversations/{uuid}` | one conversation |
| GET | `/api/conversations/{uuid}/members?q=` | members the caller may @mention |
| GET | `/api/conversations/{uuid}/references` (`?type=key\|*&q=`) | without `type`: the `/` commands offered; with it: the items everyone in the conversation may open (rate limited) |
| GET | `/api/conversations/{uuid}/messages/{messageUuid}` | one message as the caller sees it (its reference cards) |
| GET / POST | `/api/conversations/{uuid}/messages` (`?before=` / `?after=`) | page / send `{body}` |
| PATCH / DELETE | `/api/conversations/{uuid}/messages/{messageUuid}` | edit `{body}` / delete |
| POST | `/api/conversations/{uuid}/messages/{messageUuid}/reactions` `{emoji}` | toggle a reaction |
| POST | `/api/conversations/{uuid}/read` `{messageId}` · `/typing` · `/buzz` · `/resolve` · `/reopen` | |
| GET | `/api/support/inbox?status=open\|waiting\|resolved\|closed\|mine\|unassigned\|all&topic=&q=` | agents only: tickets, open count, counts per topic |
| GET | `/api/support/tickets` (`?owner=<public id>`, agents) | the caller's (or a requester's) tickets |
| POST | `/api/support/{uuid}/topic` `{topic}` | requester: the draft becomes a ticket (`{conversation, messages}`); agent: change the topic |
| POST | `/api/support/{uuid}/resume` `{draft?}` | requester: continue the ticket (the draft's messages move into it) |
| POST | `/api/support/{uuid}/status` `{status}` | agents: any status; requester: `open` (Reopen) only |
| POST | `/api/support/{uuid}/assign` `{assignee}` | agents: an agent's public id, or null |
| GET | `/api/search?q=&conversation=&from=me\|<public id>&after=Y-m-d&before=Y-m-d&link=1&cursor=` | 1.37, `search.enabled`: messages the caller may read that contain every word, newest first: `{items: [{uuid, threadRootUuid, conversation: {uuid, kind, title}, author: {name, publicId}\|null, createdAt, snippet, link}], next}` (plain text; `before` includes that day; 400 `query_too_short` / `query_too_long`, 429 `rate_limited`) |
| GET | `/api/link-previews?url[]=…` | previews from your provider, per viewer |
| GET | `/api/realtime` | hub URL + subscriber token for the caller's topic |
| GET | `/api/csrf` | the session's current `nowo_chat` CSRF token and the caller's public id (1.26, route `nowo_chat_api_csrf`; the dock asks once after a `403 invalid_csrf`, then retries the write; never cached, `nosniff`). Never enable credentialed CORS on the chat prefix: this answer carries the session's CSRF token |
| POST | `/api/presence` `{visible, idle?}` | heartbeat; online direct contacts, their `statuses`, the caller's own status (`me`) |
| POST | `/api/status` `{status, text?, emoji?, clearAfter?}` | set the caller's chat status (1.10) |
| POST | `/api/settings` `{key, value}` | save one chat preference (1.10); answers every preference |
| POST / DELETE | `/api/conversations/{uuid}/archive` · POST `/api/conversations/archive-read` | close / reopen in the caller's list, close all read (1.10) |
| POST / DELETE | `/api/conversations/{uuid}/mute` `{minutes?}` | mute / unmute for the caller (1.24, `{mutedUntil}`) |
| POST | `/api/auto-reply` `{enabled, text, when, from?, until?, mentions}` | the caller's automatic reply (1.11) |
| GET / POST | `/api/quick-replies` · PATCH / DELETE `/api/quick-replies/{id}` | the caller's quick replies (1.11) |
| GET | `/api/conversations/{uuid}/pins` · POST / DELETE `/api/conversations/{uuid}/messages/{messageUuid}/pin` | pinned messages, pin / unpin (1.10) |
| POST | `/api/conversations/{uuid}/messages/{messageUuid}/link` | `{path}`, the root-relative address of a message (1.33; CSRF header, same origin) |
| POST | `/api/conversations/{uuid}/messages/{messageUuid}/unread` | mark unread from here (1.35, `{readUpTo}`) |
| PUT / DELETE | `/api/conversations/{uuid}/messages/{messageUuid}/save` · GET `/api/saved?before=` | save / unsave, the Saved list (1.35, `message_menu.save`) |
| GET | `/api/conversations/{uuid}/messages/{messageUuid}/info` | message info (1.35, `message_menu.message_info`) |
| GET / POST | `/api/conversations/{uuid}/pinned-links` · PATCH / DELETE `/api/conversations/{uuid}/pinned-links/{linkUuid}` | pinned links (1.19, [Links](#links)) |
| GET | `/api/conversations/{uuid}/links?q=&provider=&before=` | the Links panel (1.19) |

1.29: every message object may carry `authorBadges` (`[{label, variant, title}]`, plain text; absent when the author
has none), see [Author badges](#author-badges).

### Pagination and limits

Every list is bounded server-side (constants, not configuration); nothing returns an unbounded collection:

| Endpoint | Default / cap | Paging |
| --- | --- | --- |
| `GET /api/conversations` | 50 most recent conversations (DMs, channels, support merged by last message) | none (the list is a recent-activity view) |
| `GET /api/conversations/{uuid}/messages` | 30 messages per page | `?before={messageId}` (older page) / `?after={messageId}` (catch-up), response `hasMore` |
| `GET /api/contacts?q=` | 30 contacts from `ChatDirectoryInterface::contactsFor()` | narrow with `q` |
| `GET /api/conversations/{uuid}/members?q=` | 20 members (cached recipient ids, one user query) | narrow with `q` |
| `GET /api/support/inbox` | 50 threads (`ChatSupportInbox::list()` default) | narrow with `status` / `q` |
| `GET /api/conversations/{uuid}/references` | 8 items (`ChatReferences::SEARCH_LIMIT`), query capped at 80 characters | narrow with `q` |
| `GET /api/link-previews?url[]=…` | 10 URLs per request (500 characters each) | the dock batches |
| `GET /api/conversations/{uuid}/links` | 30 shared links per page (all pinned links, at most `links.max_pinned`, on the first page) | `?before={next}`, response `hasMore` / `next` |
| Full page `/chat/`, `/chat/{uuid}` | 50 conversations, last 50 messages | none (server-rendered view) |

The conversation list loads unread counts, last messages and direct peers in batched queries, and a message page loads
authors and reactions in batch (no per-row queries).

## Naming conventions

| Item | Value |
| --- | --- |
| Composer package | `nowo-tech/chat-kit-bundle` |
| PHP namespace | `Nowo\ChatKitBundle` |
| Bundle class | `NowoChatKitBundle` |
| Configuration root / asset package | `nowo_chat_kit` |
| Twig namespace | `@NowoChatKitBundle` (REQ-TWIG-002) |
| Translation domain | `NowoChatKitBundle` (REQ-I18N-003) |
| Route names | `nowo_chat_api_*` |
| CSS classes / tokens | `.nowo-chat-*` / `--nowo-chat-*` |
| Tables | `nowo_chat_*` (`doctrine.table_name_prefix` replaces `nowo_chat_`) |

## Browser console

The bundle's script logs one line when it loads (`📦 [chat-kit] script loaded, build: 2026-11-23 14:05 UTC`) so a developer can tell which build a page runs. To silence it, set `<html data-nowo-console="quiet">` or `globalThis.NOWO_CONSOLE = 'quiet'` before the script loads; nothing is printed then. The default is unchanged.
