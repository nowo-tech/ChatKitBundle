# Upgrading

This guide lists the changes integrators must apply when upgrading between versions.

## Table of contents

- [Unreleased](#unreleased)
  - [Before you upgrade: a reserved channel key](#before-you-upgrade-a-reserved-channel-key)
  - [Schema: kept texts](#schema-kept-texts)
  - [Turning the hold on](#turning-the-hold-on)
  - [What changes without a hold service](#what-changes-without-a-hold-service)
  - [Imported direct conversations: why a discard stopped](#imported-direct-conversations-why-a-discard-stopped)
  - [If you implement or build ChatKit classes yourself](#if-you-implement-or-build-chatkit-classes-yourself)
- [To 2.50.0 (unreleased)](#to-2500-unreleased)
  - [Schema](#schema)
  - [Configuration](#configuration)
  - [Import: author-only authors (spec 263 T013)](#import-author-only-authors-spec-263-t013)
  - [Extending the import repository](#extending-the-import-repository)
  - [Client API](#client-api)
- [To 2.49.0 (unreleased)](#to-2490-unreleased)
- [To 2.48.0 (unreleased)](#to-2480-unreleased)
- [To 2.47.0 (unreleased)](#to-2470-unreleased)
  - [Schema](#schema-1)
  - [Imported direct conversations](#imported-direct-conversations)
  - [Moderators and private channels](#moderators-and-private-channels)
  - [Other changes](#other-changes)
- [To 2.46.0 (unreleased)](#to-2460-unreleased)
- [To 2.45.0 (unreleased)](#to-2450-unreleased)
- [To 2.44.0 (unreleased)](#to-2440-unreleased)
- [To 2.43.0 (unreleased)](#to-2430-unreleased)
- [To 2.42.0 (unreleased)](#to-2420-unreleased)
- [To 2.41.0 (unreleased)](#to-2410-unreleased)
- [To 2.40.0 (unreleased)](#to-2400-unreleased)
- [To 2.39.1 (unreleased)](#to-2391-unreleased)
- [To 2.39.0 (unreleased)](#to-2390-unreleased)
- [To 2.38.1](#to-2381)
- [To 2.38.0](#to-2380)
- [To 2.37.0 (unreleased)](#to-2370-unreleased)
- [To 2.36.0 (unreleased)](#to-2360-unreleased)
- [To 2.35.0 (unreleased)](#to-2350-unreleased)
- [To 2.34.0](#to-2340)
- [To 2.33.0](#to-2330)
- [To 2.32.0](#to-2320)
- [To 2.31.0](#to-2310)
- [To 2.30.0](#to-2300)
- [To 2.29.0](#to-2290)
- [To 2.28.0](#to-2280)
- [To 2.27.0](#to-2270)
- [To 2.26.1](#to-2261)
- [To 2.26.0](#to-2260)
- [To 2.25.0](#to-2250)
- [To 2.24.0](#to-2240)
- [To 2.23.0](#to-2230)
- [To 2.22.0](#to-2220)
- [To 2.21.0](#to-2210)
- [To 2.20.1](#to-2201)
- [To 2.20.0](#to-2200)
  - [Schema: `origin` and `edited_origin`](#schema-origin-and-edited_origin)
  - [Writing through an agent (optional)](#writing-through-an-agent-optional)
  - [Search narrowed to conversations (optional)](#search-narrowed-to-conversations-optional)
  - [`defer_side_effects_to_commit` (optional, DBAL 4)](#defer_side_effects_to_commit-optional-dbal-4)
- [To 2.19.1](#to-2191)
- [To 2.19.0](#to-2190)
- [To 2.18.1](#to-2181)
- [To 2.18.0](#to-2180)
- [To 2.17.0](#to-2170)
- [To 2.16.0](#to-2160)
- [To 2.15.0](#to-2150)
- [To 2.14.1](#to-2141)
- [To 2.14.0](#to-2140)
- [To 2.12.0](#to-2120)
- [To 2.11.0](#to-2110)
- [To 2.10.0](#to-2100)
- [To 2.9.0](#to-290)
- [To 2.8.0](#to-280)
- [To 2.7.0](#to-270)
  - [the host application adoption (spec 259 block B, after 2.7.0)](#the-host-application-adoption-spec-259-block-b-after-270)
- [To 2.6.0](#to-260)
  - [the host application adoption (spec 259 block A, v1.180/181)](#the-host-application-adoption-spec-259-block-a-v1180181)
- [To 2.5.0](#to-250)
- [To 2.4.1](#to-241)
- [To 2.4.0](#to-240)
  - [To 2.4.0](#to-240-1)
- [To 2.3.1](#to-231)
- [To 2.3.0](#to-230)
- [To 2.2.2](#to-222)
- [To 2.2.1](#to-221)
- [To 2.2.0](#to-220)
- [To 2.1.0](#to-210)
- [To 2.0.1](#to-201)
- [To 2.0.0](#to-200)
  - [Before you upgrade](#before-you-upgrade)
  - [Default flip: the private entity manager is the only mode](#default-flip-the-private-entity-manager-is-the-only-mode)
  - [Removed](#removed)
  - [Port interfaces](#port-interfaces)
  - [Configuration, templates and the Twig global](#configuration-templates-and-the-twig-global)
  - [Private manager only](#private-manager-only)
  - [Host patterns under the private EM](#host-patterns-under-the-private-em)
  - [Unchanged](#unchanged)
- [To 1.40.2](#to-1402)
- [To 1.40.1](#to-1401)
- [To 1.40.1](#to-1401-1)
- [To 1.40.0](#to-1400)
- [To 1.39.1](#to-1391)
- [Preparing for 2.0](#preparing-for-20)
- [To 1.39.0](#to-1390)
- [To 1.38.1](#to-1381)
- [To 1.38.0](#to-1380)
- [To 1.37.0](#to-1370)
- [To 1.36.1](#to-1361)
- [To 1.36.0](#to-1360)
- [To 1.35.0](#to-1350)
- [To 1.34.0](#to-1340)
- [To 1.33.0](#to-1330)
- [To 1.32.0](#to-1320)
- [To 1.31.1](#to-1311)
- [To 1.31.0](#to-1310)
- [To 1.30.0](#to-1300)
- [To 1.29.0](#to-1290)
- [To 1.28.0](#to-1280)
- [To 1.27.1](#to-1271)
- [To 1.27.0](#to-1270)
  - [Framework-free port twins (REQ-ARCH-001 rule 3)](#framework-free-port-twins-req-arch-001-rule-3)
  - [Private entity manager (REQ-ARCH-001 rule 6, opt-in)](#private-entity-manager-req-arch-001-rule-6-opt-in)
  - [String user references (REQ-ARCH-001 rule 2, opt-in `doctrine.user_reference: string`)](#string-user-references-req-arch-001-rule-2-opt-in-doctrineuser_reference-string)
  - [Calling the chat by id](#calling-the-chat-by-id)
- [To 1.26.4](#to-1264)
  - [Exact channel keys (house rule LQ)](#exact-channel-keys-house-rule-lq)
- [To 1.26.3](#to-1263)
- [To 1.26.2](#to-1262)
- [To 1.26.1](#to-1261)
- [To 1.26.0](#to-1260)
- [To 1.25.1](#to-1251)
- [To 1.25.0](#to-1250)
  - [Target 1.25.0: sidebar sections](#target-1250-sidebar-sections)
- [To 1.24.0](#to-1240)
  - [Chat room channels (host application spec 184)](#chat-room-channels-host-application-spec-184)
  - [DDD / hexagonal ports](#ddd--hexagonal-ports)
  - [Optional: `doctrine.user_reference: id`](#optional-doctrineuser_reference-id)
- [To 1.23.0](#to-1230)
- [To 1.22.1](#to-1221)
- [To 1.22.0](#to-1220)
- [To 1.21.0](#to-1210)
- [To 1.20.0](#to-1200)
- [To 1.19.0](#to-1190)
- [To 1.18.0](#to-1180)
- [To 1.17.0](#to-1170)
- [To 1.16.1](#to-1161)
- [To 1.16.0 (profile pictures)](#to-1160-profile-pictures)
- [To 1.15.3](#to-1153)
- [To 1.15.2](#to-1152)
- [To 1.15.1](#to-1151)
- [To 1.15.0](#to-1150)
- [To 1.14.1](#to-1141)
- [To 1.14.0](#to-1140)
- [To 1.13.2](#to-1132)
- [To 1.13.0](#to-1130)
- [To 1.12.0](#to-1120)
- [To 1.11.3](#to-1113)
- [To 1.11.2](#to-1112)
- [To 1.11.1](#to-1111)
- [To 1.11.0](#to-1110)
- [To 1.10.1](#to-1101)
- [To 1.10.0](#to-1100)
- [To 1.9.2](#to-192)
- [To 1.9.1](#to-191)
- [To 1.9.0](#to-190)
- [To 1.8.0](#to-180)
- [To 1.7.0](#to-170)
- [To 1.6.0](#to-160)
- [To 1.5.5](#to-155)
- [To 1.5.4](#to-154)
- [To 1.5.2](#to-152)
- [To 1.5.1](#to-151)
- [To 1.5.0](#to-150)
  - [Template contract (1.5)](#template-contract-15)
- [1.4.1 (2026-10-18)](#141-2026-10-18)
- [1.4.0 (2026-10-16)](#140-2026-10-16)
- [1.3.1 (2026-10-16)](#131-2026-10-16)
- [1.3.0 (2026-10-16)](#130-2026-10-16)
- [1.2.0 (2026-10-16)](#120-2026-10-16)
- [1.1.1 (2026-10-16)](#111-2026-10-16)
- [1.1.0 (2026-10-16)](#110-2026-10-16)
- [1.0.0 (2026-10-16)](#100-2026-10-16)

## Unreleased

From **2.50.x**. A minor release with a **schema change**: one new, empty table. No existing table changes.

### Before you upgrade: a reserved channel key

ChatKit now uses conversations of its own whose `channel_key` is `chat-kit.held:` and a uuid. If your application has a
channel with exactly such a key, **ChatKit takes it for one of its own and `nowo:chat:purge` could delete its messages**,
recent ones included; without a hold service it refuses to run while the channel is there. Look for one before the new code runs, and give it another key:

```sql
SELECT id, channel_key FROM nowo_chat_conversation WHERE LOWER(channel_key) LIKE 'chat-kit.held:%';
```

The table has another name if you set a table prefix. A channel with the prefix and anything else after it, like
`chat-kit.held:ops`, keeps working; only new ones are refused
([below](#what-changes-without-a-hold-service)).

### Schema: kept texts

`nowo_chat_message_held` holds the texts, cards and link previews a legal hold keeps. Run `doctrine:schema:update`, or a
migration of your own. It is a plain `CREATE TABLE`: the message table is not rebuilt and no row is rewritten, so its
size does not matter. The foreign key needs a short metadata lock on `nowo_chat_message` (PostgreSQL: `SHARE ROW
EXCLUSIVE`), which waits for the transactions open on it: set a `lock_wait_timeout` (PostgreSQL: `lock_timeout`) and
retry on a busy database. **Create the table before the new code runs.** Without it these operations fail, with or without a hold service:

- `deleteConversation()` and `purgeChannel()`, and the channel trash (`nowo:chat:purge` with a channel to delete);
- `ChatPersonalData::erase()`, `eraseGuest()`, `eraseFormerAccount()` and `eraseMentions()`;
- the import: discarding a channel, merge, replace, the restore of a history snapshot and `nowo:chat:import:sweep`;
- the discard of an imported direct conversation.

Sending, editing and deleting a message, the personal data export and the retention purge work without it as long as no
hold service is aliased.

```sql
-- MySQL 8.4 / 9.7 and MariaDB (give message_id the exact type of nowo_chat_message.id)
CREATE TABLE nowo_chat_message_held (
    id INT AUTO_INCREMENT NOT NULL,
    message_id INT NOT NULL,
    kind VARCHAR(8) NOT NULL,
    body LONGTEXT NOT NULL,
    edited_at DATETIME DEFAULT NULL,
    author_key VARCHAR(64) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE utf8mb4_bin,
    held_at DATETIME NOT NULL,
    INDEX idx_nowo_chat_message_held_msg (message_id, id),
    INDEX idx_nowo_chat_message_held_by (author_key),
    PRIMARY KEY (id),
    CONSTRAINT fk_nowo_chat_message_held_msg FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4;

-- PostgreSQL
CREATE TABLE nowo_chat_message_held (
    id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL,
    message_id INT NOT NULL,
    kind VARCHAR(8) NOT NULL,
    body TEXT NOT NULL,
    edited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    author_key VARCHAR(64) DEFAULT NULL,
    held_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_nowo_chat_message_held_msg FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE
);
CREATE INDEX idx_nowo_chat_message_held_msg ON nowo_chat_message_held (message_id, id);
CREATE INDEX idx_nowo_chat_message_held_by ON nowo_chat_message_held (author_key);
```

Doctrine generates its own foreign-key name (and an index on `message_id` of its own); prefer the statements
`doctrine:schema:update --dump-sql` prints for your mapping. The table prefix options apply to it (`message_held`).

**PostgreSQL with `SEQUENCE` ids** (Doctrine asks a sequence before each insert): the sequence
`nowo_chat_message_held_id_seq` has to exist, or keeping a text fails. The statement above creates it, because the
sequence of an identity column has that name, and it accepts the ids Doctrine gives. If you write the column as a plain
`id INT NOT NULL`, add `CREATE SEQUENCE nowo_chat_message_held_id_seq INCREMENT BY 1 MINVALUE 1 START 1;`.

The attachment table keeps its columns. `state` has one more value, `held` (it fits the column).

### Turning the hold on

Alias `Nowo\ChatKitBundle\Contract\ChatPurgeHoldInterface` to your service. There is no option. **The container build
fails** when a service implements the interface and nothing is aliased to it, or when the alias points at a missing or a
wrong service, so that a hold is never off in silence. See
[Legal hold](USAGE.md#legal-hold) for the port, the reads and the limits. Check that `nowo:chat:purge` logs
`"holds": true` in *Chat purge started.*, and set an alert on `"holds": false` there.

If you remove the service later, `nowo:chat:purge` deletes nothing and exits with 1 while anything a hold kept is stored.
Run it once with `--without-holds` to say that your holds have ended. See
[Ending your holds](USAGE.md#ending-your-holds).

### What changes without a hold service

- `nowo:chat:purge` prints ` Kept: 0.` after its result. Its *Chat purge finished.* log line gains `kept`,
  `kept_channels`, `kept_texts` and `released`, all 0. The retention purge runs the statements of 2.50.
- An edit, a delete, the removal of a sent file and the update of a bot card lock the message row right after the
  conversation's, and read it again there. An erasure locks the conversations and the messages it changes first.
- Deleting a conversation, purging a channel and erasing a person also look in the new, empty table, and for a hidden
  conversation (one indexed read each).
- A new application channel cannot take a key that starts with `chat-kit.held:`, in any case (`Chat-Kit.Held:` too).
  Opening one answers `not_found` (`ChatNotFoundException`, a `LogicException`), the conversation lists leave it out, and
  `channels.key_prefix` refuses it. **A channel you have with such a key keeps working**, and no purge takes it for a hidden
  conversation, unless a uuid follows the prefix ([above](#before-you-upgrade-a-reserved-channel-key)).
- Each `nowo:chat:purge` run first looks whether a hold kept anything, in case its service is missing: three existence
  reads by an index and, when they find nothing, one pass over the keys of the conversations, which no sort order of the
  column can mislead. `deleteConversation()`, `purgeChannel()` and the discard of an imported direct conversation make three
  reads of their own conversation only. A missing `nowo_chat_message_held` table counts as empty there.

### Imported direct conversations: why a discard stopped

`ChatImportedDirectDiscardResult` has a new last property, `?ChatRefusalReason $reason`: `Held` when a hold keeps the
conversation, `null` otherwise (always without a hold service). The states do not change. If you call `discard()` until it
is done, stop when there is a reason.

### If you implement or build ChatKit classes yourself

- The interfaces you may implement do not change. What the host reads of a hold is in the new `ChatHeldContentInterface`,
  which only ChatKit implements.
- **Queries of your own over ChatKit's tables** see the expired messages a hold keeps: they are in conversations whose
  `channel_key` is `chat-kit.held:` and a uuid. Leave those out.
- `ChatService`, `ChatLinkUnfurls`, `ChatConversationPurger`, `ChatChannelTrash`, `ChatAttachments`, `ChatImportHistory` and
  `ChatPurgeCommand` take new optional last constructor arguments. Autowired services need no change. **Built by hand
  without them, these classes ignore the hold.**
- `ChatAttachmentState` has a new case, `Held`. A `match` over the states needs it. A held file is never served.

## To 2.50.0 (unreleased)

This is a minor release from **2.49.x**. It has a **schema change**: one nullable column.

### Schema

`nowo_chat_import` gets `last_call_at` (`doctrine:schema:update`, or a migration of your own). There is no new index.
The sweep reads the running runs by id, and those are few.

```sql
-- MySQL / MariaDB
ALTER TABLE nowo_chat_import ADD last_call_at DATETIME DEFAULT NULL;

-- PostgreSQL
ALTER TABLE nowo_chat_import ADD last_call_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;

-- SQLite
ALTER TABLE nowo_chat_import ADD COLUMN last_call_at DATETIME DEFAULT NULL;
```

Existing runs have `NULL` in this column, so their start time counts as their last activity. A run that started
more than `import.abandon_after_hours` ago and still has no call becomes due for the sweep.

### Configuration

```yaml
nowo_chat_kit:
  profiles:
    default:
      # CK-REACTION-TONES: also accept an accepted emoji with one skin tone (default false).
      reaction_skin_tones: true
      import:
        # CK-IMPORT-SWEEP: hours without a call after which nowo:chat:import:sweep finishes a running run (default 24).
        abandon_after_hours: 24
```

- **`reaction_skin_tones`** is a profile key, next to `reactions`. `reactions` stays a plain list, so the option
  cannot live under it. With the option on, a toned form of an accepted emoji whose base takes a modifier is also
  accepted. It is stored exactly as sent, for example `👍🏽`, and the base without its VS16 is used (`✌🏽`). The dock
  picker then offers the tones, and `message_menu.quick_reactions.emojis` may list toned emoji.
- **The sweep.** Schedule `nowo:chat:import:sweep` hourly. `--dry-run` lists what it would do. The command exits
  non-zero when a run could not be swept, and a later run goes on. `--max` bounds the due runs handled, and
  `--batch 1` keeps a run whose cleanup fails in storage from holding back the others. Listen to `ChatImportFinishedEvent` with `swept`
  for your audit log.

### Import: author-only authors (spec 263 T013)

Replace any per-call admission of disabled import accounts in your channel or access policies with
`ChatImportAuthor::authorOnly($user, $run->scopeKey)` on the message. The host application's `ImportedAuthorAdmission` is one such
admission and can be removed. The mark lasts for that message in that call only.

- The account must not be reachable (`ChatAccessPolicyInterface::isReachable()` answers `false`). A reachable person
  outside the run's scope is skipped as before.
- Reactions, pins and mentions of that account still follow the scope rule, so they are dropped or kept as text.
- The account's data follows `ChatPersonalData::export()` and `erase()`.

### Extending the import repository

`ChatImportRepository::claimLease()` has a new optional last parameter, `bool $call = true`, and is now `@internal`.
Only a subclass that overrides the method has to add the parameter.

### Client API

`GET me` → `reactions` adds two fields. The change is additive.

- `skinTones` (bool).
- `toneable`, the accepted emoji that take a tone. The list is empty when the option is off.

## To 2.49.0 (unreleased)

From **2.48.x**. A minor release with a **schema change** (indexes only) that makes four foreign keys hold on
MySQL 9.7.

**Why.** MySQL 9.7 checks foreign keys in the SQL layer by default (`innodb_native_foreign_keys=OFF`). In that mode the
server skips the check on the child row, and accepts an orphan, when the first index of the table led by the
foreign-key column is a composite index and the written row has NULL in a later column of that index. MySQL orders a
table's indexes as PRIMARY, the UNIQUE ones, then the plain ones in creation order. With the 2.48 schema these
foreign keys were not checked on MySQL 9.7 (every other server, MySQL 8.4 included, always checked them):

| Foreign key | First index led by the column (2.48) | NULL later column |
|---|---|---|
| `nowo_chat_message.conversation_id` | `idx_nowo_chat_message_unread` | `thread_root_id` (every top-level message) |
| `nowo_chat_channel_rule.channel_id` | UNIQUE `uniq_nowo_chat_channel_rule_user` | `user_id` (group rules) |
| `nowo_chat_attachment.uploader_id` | UNIQUE `uniq_nowo_chat_attachment_idem` | `idempotency_key` |
| `nowo_chat_message_mention.user_id` | `idx_nowo_chat_mention_user` | `read_at` |

The last two are foreign keys in `doctrine.user_reference: relation` mode only. 2.49 changes the mapping so that the
first index led by each of them is a single-column index (or a UNIQUE one with NOT NULL later columns):

- `nowo_chat_message`: new `idx_nowo_chat_message_conv (conversation_id)` before the composite ones (it replaces the
  schema tool's `IDX_A40D82CC9AC0396` on the same column);
- `nowo_chat_channel_rule`: `uniq_nowo_chat_channel_rule_user (user_id, channel_id)` and
  `uniq_nowo_chat_channel_rule_group (group_type, group_id, channel_id)` (the columns reversed; the same uniqueness).
  Rules by channel use `IDX_873A75A472F5A1AA (channel_id)`;
- `nowo_chat_attachment`: `uniq_nowo_chat_attachment_idem (idempotency_key, uploader_id)` (reversed) and new
  `idx_nowo_chat_attachment_uploader (uploader_id)` before `idx_nowo_chat_attachment_drafts` (it replaces
  `IDX_A3D5E65616678C77`);
- `nowo_chat_message_mention`: new `idx_nowo_chat_mention_member (user_id)` before `idx_nowo_chat_mention_user` (it
  replaces `IDX_9DF33B9BA76ED395`).

Every host applies the change, whatever its server: the schema diff of 2.49 is not empty on a 2.48 database.

**Index order on MySQL / MariaDB.** `doctrine:schema:update` and `doctrine:migrations:diff` rename the indexes and
rebuild the unique keys, but they cannot move an index: on MySQL the new single-column indexes would land after the
composite ones and MySQL 9.7 would still skip the checks. On MySQL and MariaDB, run the statements below instead of the
generated ones (they rebuild the composite indexes so that they come after the single-column ones). On PostgreSQL and
SQLite the generated DDL is enough; the statements below do the same.

**1. Orphan check** (MySQL 9.7 hosts could have orphans; run it everywhere, before the DDL; `app_user` stands for the
application's user table). Every count must be 0:

```sql
-- doctrine.user_reference: relation
SELECT 'nowo_chat_message.conversation_id' AS fk, COUNT(*) AS orphans FROM nowo_chat_message x
  WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = x.conversation_id)
UNION ALL SELECT 'nowo_chat_channel_rule.channel_id', COUNT(*) FROM nowo_chat_channel_rule x
  WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = x.channel_id)
UNION ALL SELECT 'nowo_chat_attachment.uploader_id', COUNT(*) FROM nowo_chat_attachment x
  WHERE x.uploader_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = x.uploader_id)
UNION ALL SELECT 'nowo_chat_message_mention.user_id', COUNT(*) FROM nowo_chat_message_mention x
  WHERE NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = x.user_id);

-- doctrine.user_reference: id or string (the user columns have no foreign key)
SELECT 'nowo_chat_message.conversation_id' AS fk, COUNT(*) AS orphans FROM nowo_chat_message x
  WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = x.conversation_id)
UNION ALL SELECT 'nowo_chat_channel_rule.channel_id', COUNT(*) FROM nowo_chat_channel_rule x
  WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = x.channel_id);
```

An orphan is a row whose parent was never there (an insert with a wrong id) or a row a host wrote by hand. Remove
them as the foreign keys' `ON DELETE` would have done (all platforms):

```sql
-- doctrine.user_reference: relation
DELETE FROM nowo_chat_message WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_conversation p WHERE p.id = nowo_chat_message.conversation_id);
DELETE FROM nowo_chat_channel_rule WHERE NOT EXISTS (SELECT 1 FROM nowo_chat_channel p WHERE p.id = nowo_chat_channel_rule.channel_id);
UPDATE nowo_chat_attachment SET uploader_id = NULL WHERE uploader_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = nowo_chat_attachment.uploader_id);
DELETE FROM nowo_chat_message_mention WHERE NOT EXISTS (SELECT 1 FROM app_user p WHERE p.id = nowo_chat_message_mention.user_id);

-- doctrine.user_reference: id or string: the first two statements only
```

**2. Schema** (`doctrine.user_reference: relation`; the id / string variant follows each block). With a
`doctrine.table_name_prefix`, the `idx_` / `uniq_` names change like every other ChatKit name, and the `IDX_` names
are the schema tool's names for the prefixed table: read them from your schema (`SHOW INDEX FROM ...`, `\d ...`). For
`table_name_prefix: chat_` they are `IDX_FAB3FC169AC0396` (`chat_message`), `IDX_BEAE9C1D16678C77`
(`chat_attachment`) and `IDX_119AF996A76ED395` (`chat_message_mention`).

```sql
-- MySQL / MariaDB (online; if the server refuses LOCK=NONE, as MariaDB can on a table that ever had the search
-- FULLTEXT index, use LOCK=SHARED)
ALTER TABLE nowo_chat_message RENAME INDEX IDX_A40D82CC9AC0396 TO idx_nowo_chat_message_conv,
  DROP INDEX idx_nowo_chat_message_unread, DROP INDEX idx_nowo_chat_message_timeline, DROP INDEX idx_nowo_chat_message_broadcast,
  ADD INDEX idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at, history),
  ADD INDEX idx_nowo_chat_message_timeline (conversation_id, thread_root_id, sort_key, id),
  ADD INDEX idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, sort_key, id), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE nowo_chat_attachment RENAME INDEX IDX_A3D5E65616678C77 TO idx_nowo_chat_attachment_uploader,
  DROP INDEX idx_nowo_chat_attachment_drafts, DROP INDEX uniq_nowo_chat_attachment_idem,
  ADD INDEX idx_nowo_chat_attachment_drafts (uploader_id, state, message_id),
  ADD UNIQUE INDEX uniq_nowo_chat_attachment_idem (idempotency_key, uploader_id), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE nowo_chat_channel_rule DROP INDEX uniq_nowo_chat_channel_rule_user, DROP INDEX uniq_nowo_chat_channel_rule_group,
  ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_user (user_id, channel_id),
  ADD UNIQUE INDEX uniq_nowo_chat_channel_rule_group (group_type, group_id, channel_id), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE nowo_chat_message_mention RENAME INDEX IDX_9DF33B9BA76ED395 TO idx_nowo_chat_mention_member,
  DROP INDEX idx_nowo_chat_mention_user,
  ADD INDEX idx_nowo_chat_mention_user (user_id, read_at, created_at), ALGORITHM=INPLACE, LOCK=NONE;

-- MySQL / MariaDB, doctrine.user_reference: id or string (the nowo_chat_message statement above, then). The user
-- columns have no foreign key in this mode, but the composites led by them are rebuilt after the new single-column
-- index too: a later switch back to relation (its Doctrine diff adds the foreign keys) is then checked on MySQL 9.7.
ALTER TABLE nowo_chat_attachment DROP INDEX uniq_nowo_chat_attachment_idem, DROP INDEX idx_nowo_chat_attachment_drafts,
  ADD UNIQUE INDEX uniq_nowo_chat_attachment_idem (idempotency_key, uploader_id),
  ADD INDEX idx_nowo_chat_attachment_uploader (uploader_id),
  ADD INDEX idx_nowo_chat_attachment_drafts (uploader_id, state, message_id), ALGORITHM=INPLACE, LOCK=NONE;
-- (the nowo_chat_channel_rule statement above)
ALTER TABLE nowo_chat_message_mention DROP INDEX idx_nowo_chat_mention_user,
  ADD INDEX idx_nowo_chat_mention_member (user_id),
  ADD INDEX idx_nowo_chat_mention_user (user_id, read_at, created_at), ALGORITHM=INPLACE, LOCK=NONE;
```

```sql
-- PostgreSQL (outside a transaction: CONCURRENTLY)
ALTER INDEX IDX_A40D82CC9AC0396 RENAME TO idx_nowo_chat_message_conv;
ALTER INDEX IDX_A3D5E65616678C77 RENAME TO idx_nowo_chat_attachment_uploader;
ALTER INDEX IDX_9DF33B9BA76ED395 RENAME TO idx_nowo_chat_mention_member;
CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem_2 ON nowo_chat_attachment (idempotency_key, uploader_id);
DROP INDEX CONCURRENTLY uniq_nowo_chat_attachment_idem;
ALTER INDEX uniq_nowo_chat_attachment_idem_2 RENAME TO uniq_nowo_chat_attachment_idem;
CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user_2 ON nowo_chat_channel_rule (user_id, channel_id);
DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_user;
ALTER INDEX uniq_nowo_chat_channel_rule_user_2 RENAME TO uniq_nowo_chat_channel_rule_user;
CREATE UNIQUE INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group_2 ON nowo_chat_channel_rule (group_type, group_id, channel_id);
DROP INDEX CONCURRENTLY uniq_nowo_chat_channel_rule_group;
ALTER INDEX uniq_nowo_chat_channel_rule_group_2 RENAME TO uniq_nowo_chat_channel_rule_group;

-- PostgreSQL, doctrine.user_reference: id or string: the same, with these two statements instead of the
-- IDX_A3D5E65616678C77 and IDX_9DF33B9BA76ED395 renames
CREATE INDEX CONCURRENTLY idx_nowo_chat_attachment_uploader ON nowo_chat_attachment (uploader_id);
CREATE INDEX CONCURRENTLY idx_nowo_chat_mention_member ON nowo_chat_message_mention (user_id);
```

```sql
-- SQLite
DROP INDEX IDX_A40D82CC9AC0396;
CREATE INDEX idx_nowo_chat_message_conv ON nowo_chat_message (conversation_id);
DROP INDEX IDX_A3D5E65616678C77;
CREATE INDEX idx_nowo_chat_attachment_uploader ON nowo_chat_attachment (uploader_id);
DROP INDEX IDX_9DF33B9BA76ED395;
CREATE INDEX idx_nowo_chat_mention_member ON nowo_chat_message_mention (user_id);
DROP INDEX uniq_nowo_chat_attachment_idem;
CREATE UNIQUE INDEX uniq_nowo_chat_attachment_idem ON nowo_chat_attachment (idempotency_key, uploader_id);
DROP INDEX uniq_nowo_chat_channel_rule_user;
CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_user ON nowo_chat_channel_rule (user_id, channel_id);
DROP INDEX uniq_nowo_chat_channel_rule_group;
CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (group_type, group_id, channel_id);

-- SQLite, doctrine.user_reference: id or string: the same without DROP INDEX IDX_A3D5E65616678C77 and
-- DROP INDEX IDX_9DF33B9BA76ED395
```

**3. Check the result** (MySQL 8.0 and later; the InnoDB tables of `information_schema` need the `PROCESS`
privilege; with a `doctrine.table_name_prefix`, change `nowo\_chat\_%`). For each foreign key of the chat tables it
gives the first index led by the column in MySQL's index order, the one MySQL 9.7 uses for the check.
`information_schema.STATISTICS` has no index position, so the order is the one in which `INNODB_INDEXES` lists the
table's indexes (the data dictionary order, which `SHOW INDEX FROM ...` shows too: compare with it if in doubt). Every
row must say `checked`; `NOT CHECKED` means that index is a composite one with a nullable later column, and MySQL 9.7
skips that check. Before the DDL (on MySQL 8.4 too, before moving to 9.7) it lists the foreign keys of the table above.

```sql
WITH ordered AS (
  SELECT TABLE_ID, NAME, ROW_NUMBER() OVER () AS position FROM information_schema.INNODB_INDEXES
), idx AS (
  SELECT s.TABLE_NAME, s.INDEX_NAME, MAX(IF(s.SEQ_IN_INDEX = 1, s.COLUMN_NAME, NULL)) AS lead_column,
    COUNT(*) AS columns, SUM(s.SEQ_IN_INDEX > 1 AND s.NULLABLE = 'YES') AS nullable_later
  FROM information_schema.STATISTICS s
  WHERE s.TABLE_SCHEMA = DATABASE() AND s.INDEX_TYPE <> 'FULLTEXT'
  GROUP BY s.TABLE_NAME, s.INDEX_NAME
), ranked AS (
  SELECT k.TABLE_NAME, k.COLUMN_NAME, idx.INDEX_NAME, idx.columns, idx.nullable_later,
    ROW_NUMBER() OVER (PARTITION BY k.TABLE_NAME, k.COLUMN_NAME ORDER BY o.position) AS n
  FROM information_schema.KEY_COLUMN_USAGE k
  JOIN idx ON idx.TABLE_NAME = k.TABLE_NAME AND idx.lead_column = k.COLUMN_NAME
  JOIN information_schema.INNODB_TABLES it ON it.NAME = CONCAT(DATABASE(), '/', k.TABLE_NAME)
  JOIN ordered o ON o.TABLE_ID = it.TABLE_ID AND o.NAME = idx.INDEX_NAME
  WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL AND k.TABLE_NAME LIKE 'nowo\_chat\_%'
)
SELECT TABLE_NAME AS table_name, COLUMN_NAME AS fk_column, INDEX_NAME AS first_index, columns,
  IF(nullable_later = 0, 'checked', 'NOT CHECKED') AS on_mysql_97
FROM ranked WHERE n = 1 ORDER BY table_name, fk_column;
```

On a live MySQL 9.7 server the checks stay skipped until each `ALTER TABLE` ends: run the orphan check of step 1
again after the DDL, and the clean-up if a count is not 0.

**Cost on big tables:** on MySQL / MariaDB the three composite indexes of `nowo_chat_message` are rebuilt online (about
the size they have now; minutes to hours on tens of millions of messages, with brief metadata locks), plus the small
attachment, rule and mention indexes. The renames are metadata only. Plan a quiet window. The new single-column
indexes replace the schema tool's ones on the same column, so the index count only grows in `id` / `string` mode
(two small indexes).

**Queries.** The lookups keep an index: rules by channel (`IDX_873A75A472F5A1AA`), by channel and user or by channel
and group (the reversed unique keys, equality on every column), by user (`idx_nowo_chat_channel_rule_member`); an
attachment by uploader and idempotency key (the reversed unique key); drafts (`idx_nowo_chat_attachment_drafts`);
unread mentions (`idx_nowo_chat_mention_user`); the timeline, unread and broadcast reads (unchanged composites).

## To 2.48.0 (unreleased)

From **2.47.x**. A minor release with no schema change.

- **Import hidden:** `new ChatImportChannel(..., direct: true, held: true)` creates the imported direct conversation
  hidden, in the same unit of work as its insert: nobody sees it at any moment and no realtime hint is sent. A `hidden`
  `ChatChannelChangedEvent` (origin `system`, `details: {reason: null, members}`) follows the commit, as for
  `ChatImportedDirectChannelsInterface::hide()`. `held` without `direct` is `invalid_body`. It counts only in the run
  that creates the conversation: later runs ignore it, and a run into a conversation the host hides is still
  `channel_held`. Show it with `unhide()`. The creating run itself is refused with `channel_sealed` (not
  `channel_held`) when it upserts the conversation again after its own seal, as for any sealed channel, even once the
  host hid it.
- **Seal events:** `ChatImportedEvent` has a new trailing `bool $held` (default `false`), and the `imported`
  `ChatChannelChangedEvent` carries `details.held` (`true` when the conversation was hidden from everyone at the seal);
  `ChatImportedEvent::$counts` stays counts only.
- **List filter:** `ChatImportedDirectChannelsInterface::list($scopeKey, $afterUuid, $limit, $held)` — `true` for
  the hidden ones only, `false` for the visible ones only, `null` (default) for all; the cursor is unchanged.
  Decorators and other implementations of `ChatImportedDirectChannelsInterface::list()` must add the
  `?bool $held = null` parameter and forward it.
- **Push:** a queued Web Push is dropped at delivery when its recipient may no longer read the conversation (hidden,
  removed, out of scope). For ChatKit's own channels the delivery reads the channel and its members once, whatever
  the number of recipients; a hidden or gone channel drops the whole delivery. The push dispatcher takes an optional
  `ChatOwnedChannels $owned` (autowired).
- **Explore:** members find their own imported direct conversations by name; nobody else ever does.
- **Docker:** the bundle's PHP image installs `pdo_pgsql` (rebuild it: `make up`).

## To 2.47.0 (unreleased)

From **2.46.x**. A minor release with a **schema change** and two behaviour changes.

### Schema

Two columns and an index on `nowo_chat_channel` (`doctrine:schema:update` or a migration of your own):

```sql
-- MySQL / MariaDB
ALTER TABLE nowo_chat_channel ADD kind VARCHAR(16) DEFAULT 'channel' NOT NULL, ADD held_at DATETIME DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_kind ON nowo_chat_channel (scope_key, kind);

-- PostgreSQL
ALTER TABLE nowo_chat_channel ADD kind VARCHAR(16) DEFAULT 'channel' NOT NULL;
ALTER TABLE nowo_chat_channel ADD held_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_kind ON nowo_chat_channel (scope_key, kind);

-- SQLite
ALTER TABLE nowo_chat_channel ADD COLUMN kind VARCHAR(16) DEFAULT 'channel' NOT NULL;
ALTER TABLE nowo_chat_channel ADD COLUMN held_at DATETIME DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_kind ON nowo_chat_channel (scope_key, kind);
```

Every existing row becomes a plain channel (`kind = 'channel'`, not held).

### Imported direct conversations

- Pass `direct: true` on `ChatImportChannel` for a source direct message or group direct message (for Slack: `im` and
  `mpim`). The channel is private, its members are plain members, nobody may add people, change it, archive it or
  delete it (`409 imported_direct_locked` to a member, `404` to anyone else, moderators included); a member may leave.
  `direct` with `targetChannelUuid` is `invalid_body`; an import never targets one (`target_forbidden`).
- A key imported once keeps its kind: `kind_changed` when `direct` differs; `channel_held` while the host hides it;
  `channel_discarded` once discarded (the mapping is a tombstone, so a later import never brings it back).
- **Backfill:** ChatKit cannot tell which existing channels came from a direct message. If you imported some before
  2.47, call `ChatImportedDirectChannelsInterface::markImportedDirect($scopeKey, $externalKeys)` with their source
  keys (at most 500 a call): each one becomes private and locked (a public one loses its non-members' sight; a
  `visibility_changed` event is dispatched), and its name stops holding a name. Skipped, and not counted: a channel
  the import did not create (an existing channel imported into with `targetChannelUuid`), a channel with a group rule
  (remove the group rules first) and a channel an import is writing now.
- On an imported direct conversation only person rules count: a group rule grants nothing. Its `name_key` is
  `-direct-<uuid>`, so its name never clashes with a name people choose (no `name_taken`).
- Hide, unhide and discard go through the host port only (no member actor): `hide()` / `unhide()` return false when
  nothing changes; `discard()` is resumable — `DISCARDING` until its purge is done, then `DISCARDED`, then `GONE`; a
  discard cut short is also finished by `nowo:chat:purge`. A conversation an import is writing is `channel_busy`;
  so is one whose import run was abandoned while open, until the host discards that run
  (`ChatImportInterface::discardChannel()`).
  Reasons match `^[a-z0-9_]{1,40}$`; the operator reference is at most 191 characters with no control characters.

### Moderators and private channels

A moderator who is not a member of a private channel may no longer add members (themselves included) or make it public
(`403 manage_forbidden`); they may still rename it, archive it and remove members. To add people to such a channel,
have one of its members add them. `permissions.addMembers` and `permissions.makePublic` in the channel views are false
in that case.

### Other changes

- A re-import never changes the members of a channel after the run that created it (it reported `membersAdded` for an
  empty channel before).
- `ChatMessagingInterface::purgeChannel()` and `deleteConversation()` return `false` for a channel ChatKit owns:
  delete it through the trash (`deleteChannel`, `nowo:chat:purge`) or, for an imported direct conversation, the new
  port.

## To 2.46.0 (unreleased)

From **2.45.x**. A minor release with no schema change and nothing to do: *Channel settings* in the dock may now show
links to pages of your application. Nothing changes until a service implements the new optional port.

To add links (the host application: *Previous histories* for managers), implement
`Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface`; with autoconfiguration the service is tagged
`nowo_chat_kit.channel_settings_links` (without it, add the tag yourself):

```php
use Nowo\ChatKitBundle\Contract\ChatChannelSettingsLinksInterface;
use Nowo\ChatKitBundle\Model\ChatChannelView;
use Nowo\ChatKitBundle\Model\ChatHostLink;
use Nowo\ChatKitBundle\Model\ChatUserInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ChannelSettingsLinks implements ChatChannelSettingsLinksInterface
{
    public function __construct(private TranslatorInterface $translator, private UrlGeneratorInterface $urls)
    {
    }

    public function linksFor(ChatUserInterface $viewer, ChatChannelView $channel): array
    {
        if (!$channel->canManage) {
            return [];
        }

        return [new ChatHostLink($this->translator->trans('chat.previous_histories'), $this->urls->generate('app_chat_histories', ['channel' => $channel->uuid]), 'history')];
    }
}
```

- Decide per viewer inside the port and check the person again on the page (a link is not a grant).
- `ChatHostLink` throws `InvalidArgumentException` for a label that is empty, longer than 80 characters or carries
  control / bidirectional characters, a URL that is not a same-origin path in printable ASCII (one leading `/`, no
  `//`, backslash, scheme, whitespace or control character; percent-encode the rest), or an icon outside
  `^[a-z0-9-]{1,64}$`. A throw while you build the list drops every link of your provider for that request (logged
  with the classes only); build each link defensively if one bad value must not hide the others.
- Icons are drawn by the dock's icon helper: with `icon_set: ux_icon` add the key to the `icons` map (for example
  `icons: {history: 'tabler:history'}`), otherwise a built-in dock icon of that name, else the `link` icon.
- At most 10 links are shown. The port is asked on every settings read of the dock: keep it cheap and stateless.
- A JavaScript client of `GET /chat/api/channels/{uuid}` may now see a `links` key next to `channel` (only when a
  provider exists).

## To 2.45.0 (unreleased)

From **2.44.x**. A minor release: an import into a kept channel that already holds native messages may now **merge**
the imported history among them by time, or **replace** the channel's history (the old one goes into a restorable,
trashed snapshot). Nothing changes until an import asks for it (`ChatImportChannel::$nativeMode`, default `refuse`), but
**the schema changes** and every timeline now reads by a new timeline position (`sort_key`), so apply the DDL and run
the backfill command.

**1. Schema** (before deploying the 2.45 code; with a `doctrine.table_name_prefix` the names change like every other
ChatKit name; Doctrine's schema tool and `doctrine:migrations:diff` produce the same DDL without the algorithm
clauses). Every new column has a default, so 2.44 code still running during a rolling deploy keeps working.

```sql
-- MySQL / MariaDB (see the 2.42 notes above for tables that ever had the search FULLTEXT index: INSTANT then fails,
-- use ALGORITHM=INPLACE, LOCK=NONE on MySQL, ALGORITHM=INPLACE, LOCK=SHARED on MariaDB)
ALTER TABLE nowo_chat_message ADD sort_key BIGINT DEFAULT 0 NOT NULL, ADD history TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
ALTER TABLE nowo_chat_conversation ADD last_sort_key BIGINT DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
ALTER TABLE nowo_chat_channel ADD shadow_of_id INT DEFAULT NULL, ADD shadow_kind VARCHAR(8) DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_shadow ON nowo_chat_channel (shadow_of_id);
CREATE INDEX idx_nowo_chat_import_ref_container ON nowo_chat_import_ref (kind, container_id, external_id) ALGORITHM=INPLACE LOCK=NONE;
ALTER TABLE nowo_chat_import_channel ADD native_mode VARCHAR(8) DEFAULT NULL, ADD phase VARCHAR(12) DEFAULT NULL,
  ADD checkpoint_id BIGINT DEFAULT NULL, ADD shadow_channel_id INT DEFAULT NULL;
CREATE INDEX idx_nowo_chat_message_timeline ON nowo_chat_message (conversation_id, thread_root_id, sort_key, id) ALGORITHM=INPLACE LOCK=NONE;
ALTER TABLE nowo_chat_message DROP INDEX idx_nowo_chat_message_broadcast,
  ADD INDEX idx_nowo_chat_message_broadcast (conversation_id, thread_broadcast, sort_key, id), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE nowo_chat_message DROP INDEX idx_nowo_chat_message_unread,
  ADD INDEX idx_nowo_chat_message_unread (conversation_id, thread_root_id, id, author_id, deleted_at, history), ALGORITHM=INPLACE, LOCK=NONE;

-- PostgreSQL (11+: the columns are metadata only; build the indexes outside a transaction on a large table)
ALTER TABLE nowo_chat_message ADD sort_key BIGINT DEFAULT 0 NOT NULL, ADD history BOOLEAN DEFAULT false NOT NULL;
ALTER TABLE nowo_chat_conversation ADD last_sort_key BIGINT DEFAULT 0 NOT NULL;
ALTER TABLE nowo_chat_channel ADD shadow_of_id INT DEFAULT NULL, ADD shadow_kind VARCHAR(8) DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_shadow ON nowo_chat_channel (shadow_of_id);
CREATE INDEX CONCURRENTLY idx_nowo_chat_import_ref_container ON nowo_chat_import_ref (kind, container_id, external_id);
ALTER TABLE nowo_chat_import_channel ADD native_mode VARCHAR(8) DEFAULT NULL, ADD phase VARCHAR(12) DEFAULT NULL,
  ADD checkpoint_id BIGINT DEFAULT NULL, ADD shadow_channel_id INT DEFAULT NULL;
CREATE INDEX CONCURRENTLY idx_nowo_chat_message_timeline ON nowo_chat_message (conversation_id, thread_root_id, sort_key, id);
CREATE INDEX CONCURRENTLY idx_nowo_chat_message_broadcast_2 ON nowo_chat_message (conversation_id, thread_broadcast, sort_key, id);
DROP INDEX CONCURRENTLY idx_nowo_chat_message_broadcast;
ALTER INDEX idx_nowo_chat_message_broadcast_2 RENAME TO idx_nowo_chat_message_broadcast;
CREATE INDEX CONCURRENTLY idx_nowo_chat_message_unread_2 ON nowo_chat_message (conversation_id, thread_root_id, id, author_id, deleted_at, history);
DROP INDEX CONCURRENTLY idx_nowo_chat_message_unread;
ALTER INDEX idx_nowo_chat_message_unread_2 RENAME TO idx_nowo_chat_message_unread;

-- SQLite
ALTER TABLE nowo_chat_message ADD COLUMN sort_key BIGINT DEFAULT 0 NOT NULL;
ALTER TABLE nowo_chat_message ADD COLUMN history BOOLEAN DEFAULT 0 NOT NULL;
ALTER TABLE nowo_chat_conversation ADD COLUMN last_sort_key BIGINT DEFAULT 0 NOT NULL;
ALTER TABLE nowo_chat_channel ADD COLUMN shadow_of_id INTEGER DEFAULT NULL;
ALTER TABLE nowo_chat_channel ADD COLUMN shadow_kind VARCHAR(8) DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_shadow ON nowo_chat_channel (shadow_of_id);
CREATE INDEX idx_nowo_chat_import_ref_container ON nowo_chat_import_ref (kind, container_id, external_id);
ALTER TABLE nowo_chat_import_channel ADD COLUMN native_mode VARCHAR(8) DEFAULT NULL;
ALTER TABLE nowo_chat_import_channel ADD COLUMN phase VARCHAR(12) DEFAULT NULL;
ALTER TABLE nowo_chat_import_channel ADD COLUMN checkpoint_id BIGINT DEFAULT NULL;
ALTER TABLE nowo_chat_import_channel ADD COLUMN shadow_channel_id INTEGER DEFAULT NULL;
CREATE INDEX idx_nowo_chat_message_timeline ON nowo_chat_message (conversation_id, thread_root_id, sort_key, id);
DROP INDEX idx_nowo_chat_message_broadcast;
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, sort_key, id);
DROP INDEX idx_nowo_chat_message_unread;
CREATE INDEX idx_nowo_chat_message_unread ON nowo_chat_message (conversation_id, thread_root_id, id, author_id, deleted_at, history);
```

**Cost on big tables:** two `BIGINT` and one boolean per message (about 17 bytes) plus one new and two rebuilt indexes
(about 4 to 5 GB of index data on 50 million messages), and one new index on the import mappings (about the size of
their unique index). The online builds hold metadata locks briefly but take I/O for
minutes to hours; plan a quiet window.

**2. Backfill** (after the 2.45 code is deployed): `php bin/console nowo:chat:sort-key-backfill [--batch=5000]
[--after-conversation=<id>]` fills the timeline position of the rows written before 2.45, one conversation at a time
under its row lock, newest first, so every conversation keeps exactly its current (id) order. It is idempotent and
resumable (it prints the conversation to resume after when it stops on a transient failure, exit code 75). Rows that
2.44 code still writes during a rolling deploy (after the first run) are filled too, each between its neighbours by id:
above the newest filled row with a smaller id and below the oldest filled row with a larger id (or now), so a late
row lands where it arrived, never at the conversation's start, and its unread state stays right. Until a conversation
is filled, its reads already show the id order (a row without a position sorts first, by id, which is the order it
had) and a `merge` or `replace` import into that channel is refused `import_disabled` (Q-MG-17). Run it once more after the last 2.44 worker is gone.

**3. What changes for everyone:**

- Message payloads (web and client API `/chat/v1`, additive) gain `sortKey` (a JSON integer: microseconds) and
  `history` (bool). `?before=<id>` pages by the anchor's `(sortKey, id)`; `?after=<id>` stays arrival order and never
  returns a `history` row. Clients without the 2.45 dock should sort by `sortKey` when present, by `id` otherwise.
- New realtime event `chat.history_reloaded` (`{conversation: <uuid>}`) after a merge or replace seal and after a
  history restore: open windows load their page again (no notification).
- Editing a history row is refused `409 history_immutable`; "Mark unread from here" on one `409 history_not_markable`
  (web and client API). React, pin, save, reply and delete stay allowed.
- **No public interface changes** (Q-MG-20): `ChatChannelsInterface` and `ChatImportInterface` keep their 2.44
  methods. The history snapshots are on the new `ChatChannelHistoryInterface` (`restoreHistory()`,
  `historySnapshots()`, implemented by the same `ChatChannels` facade, its own public alias) and the steps of a merge /
  replace on the new `ChatImportChannelAdvanceInterface` (implemented by the same import facade). Value objects and
  events only gain appended constructor arguments with defaults.
- **Locks during a merge seal.** Each bounded move step (`import.merge_batch` rows) takes the target channel row
  `FOR SHARE` (`LOCK IN SHARE MODE` on MariaDB) and, on MySQL / MariaDB only, the target conversation row shared, for
  that one step. A native send in the channel locks the conversation row exclusive (`FOR UPDATE` on MySQL / MariaDB,
  `FOR NO KEY UPDATE` on PostgreSQL), so on MySQL / MariaDB it may wait for the step in progress: a bounded wait (one
  step, about `merge_batch` row updates), never a whole seal, never a merge chunk (chunks write into the staging
  channel), and no deadlock (every writer takes the channel row first, then the conversation). On PostgreSQL the move
  step takes no explicit lock on the target conversation; its foreign-key checks take `FOR KEY SHARE` on that row,
  which a send's `FOR NO KEY UPDATE` does not wait for. The seal's last unit (thread counters, the pin cap, the import
  line, deleting the staging channel) locks the target channel and conversation exclusive on every engine, for that one
  short unit.
- `ChatChannelTrash` takes an optional `ChatImportHistory` and `ChatImporter` optional `ChatImportHistory`,
  `$stepBudgetMs` and `ChatPublisher` arguments (appended; autowired).

**4. To use `merge` / `replace`** (host code): pass `nativeMode: ChatImportNativeMode::Merge` (or `Replace`) to the
`ChatImportChannel` of a kept channel. A merge's `sealChannel()` answers `state: sealing` while rows remain; call
`ChatImportChannelAdvanceInterface::advanceChannel()` until `sealed`. A replace starts in `phase: clearing`; call
`advanceChannel()` until `phase: importing`, then import and seal as usual; `discardChannel()` moves the old history back
(`phase: restoring`, then `discarded`). `replace` needs `import.replace_policy` (a service implementing
`ChatHistoryReplacePolicyInterface`); without it every replace is refused `replace_forbidden`. New options:
`import.replace_policy`, `import.merge_batch` (500) and `import.step_budget_ms` (20000, capped at half of
`import.lease_seconds`). The history snapshots of a channel (`GET /chat/api/channels/{uuid}/history`) can be restored
by its admins and the scope's moderators until `channels.trash_days` (`POST
/chat/api/channels/{uuid}/history/{snapshotUuid}/restore`, answering `{restored, skipped}`: a snapshot row whose
source message the newer import brought again is not restored, the channel keeps the newer row); `nowo:chat:purge`
purges them afterwards unless `holdsPurge()` holds the channel.

## To 2.44.0 (unreleased)

From **2.43.x**. A minor release with no schema change, no configuration change and nothing required.

- **Code in your own bubble changes colour.** Inline code and code blocks in your own messages now use
  `--nowo-chat-code-mine-bg` / `-text` / `-block-text` / `-border` (a mix of the accent and the inverse of the text on
  it) instead of the neutral `--nowo-chat-code-*` panel; the chip naming the viewer has `--nowo-chat-mention-me-mine-bg` /
  `-text`. To keep the 2.43 look, set `--nowo-chat-code-mine-bg: var(--nowo-chat-code-bg)`,
  `--nowo-chat-code-mine-border: var(--nowo-chat-code-border)`,
  `--nowo-chat-code-mine-text: var(--nowo-chat-code-inline-text)` (inline code) and
  `--nowo-chat-code-mine-block-text: var(--nowo-chat-code-text)` (code blocks), and the chip tokens to
  `--nowo-chat-mention-me-bg` / `-me-text` values (or leave them unset in a browser without relative colours).
- **Condition for the defaults.** They read at 4.5:1 or more when the text on the accent (`--nowo-chat-on-accent`)
  is near white or near black, whatever the page text colour (the defaults use the inverse of the text on the accent, not
  `--nowo-chat-text`; the viewer chip text is opaque white or black, chosen on the relative luminance (0.179) of the chip colour itself (a translucent `-me-bg` is judged without what lies behind it, so set an opaque `--nowo-chat-mention-me-mine-bg`), so a host that
  sets only `--nowo-chat-mention-me-bg` still gets a readable chip, and `--nowo-chat-mention-me-text` /
  `-mine-text` always win). Browsers without relative colour syntax keep the neutral panel and chip of 2.43. A host that sets
  an accent with a low-contrast text on it should set the `-mine` tokens too; check them again with your palette.
- **Close and Reopen buttons on the full-page list are icon-only.** The visible text is replaced by an icon (the server renders
  the SVG of your UX Icons in `<span data-icon="close">` / `data-icon="unarchive"`, or the dock fills the empty slot with the
  built-in SVG; the page context has a new `row_icons` variable for it, a host template that overrides the buttons can ignore it); `aria-label` and `title` are unchanged. Hosts that override
  `page.html.twig` keep their own markup. A style that targeted the text of `.nowo-chat-page__row-archive` no longer has any.
- A bubble is at most as wide as the message column and a wide code line scrolls inside the code block. If a host
  stylesheet relied on the bubble growing with a long `<pre>`, set `max-inline-size: none` on `.nowo-chat-bubble`.

## To 2.43.0 (unreleased)

From **2.42.x**. A minor release with no schema change and nothing to do: for host callers of
`ChatChannelsInterface::channelsFor()` (for example the host application or MCP channel lists), the list now asks the delete policy once instead of once per channel when the policy supports it. ChatKit's own
sidebar, page and client API lists never ask the delete policy (they carry no permissions).

- **Optional: answer a channel list in one call.** If your `channels.policy` service implements
  `ChatChannelDeletePolicyInterface`, implement `ChatChannelBatchDeletePolicyInterface` instead (it extends it) and add
  `undeletableUuids()`. It is called at most once per `ChatChannelsInterface::channelsFor()` list, and only when the list first needs a
  `permissions.delete` (a viewer who manages nothing causes no call). It gets the channels of that list whose name is
  not in `channels.undeletable_names`, as
  `Nowo\ChatKitBundle\Contract\ChatChannelDeleteRef` values, and answers the uuids among them that may never be deleted:

  ```php
  use Nowo\ChatKitBundle\Contract\ChatChannelBatchDeletePolicyInterface;
  use Nowo\ChatKitBundle\Contract\ChatChannelDeleteRef;

  public function undeletableUuids(array $channels): array
  {
      $uuids = array_map(static fn (ChatChannelDeleteRef $channel): string => $channel->channelUuid, $channels);

      return $this->protectedChannels->undeletableAmong($uuids); // one query; a list of uuid strings
  }
  ```

  Keep `isUndeletable()` with the same answer: single reads (one channel, a delete under the channel lock) still call
  it. Answer a list of strings only: an exception or any other answer marks every channel of the list undeletable
  (fail closed); uuids that were not asked are ignored. Never memoise the answer across requests. Answer the uuids
  byte for byte as given (`channelUuid`); any other string is ignored. Do not call back into ChatKit (`isUndeletable()`, the channel voter,
  a channel list) from `undeletableUuids()`: while it runs, every channel of the list answers undeletable.
- **Decorators.** A decorator or proxy of `channels.policy` must implement and forward
  `ChatChannelBatchDeletePolicyInterface` too; without it the list falls back to one `isUndeletable()` per channel.
- Without the new interface nothing changes (the 2.42 behaviour).

## To 2.42.0 (unreleased)

From **2.41.x**. A minor release (spec 027: "Also send to #channel" and files in the thread pane). The schema gains
**one column and one index** on `nowo_chat_message`; apply them **before** deploying the 2.42 code (with a
`doctrine.table_name_prefix` the names change like every other ChatKit name; Doctrine's schema tool and
`doctrine:migrations:diff` produce the same DDL without the algorithm clauses). **No backfill**: every existing row is
correctly `false`, and 2.41 code still running during a rolling deploy inserts `false` too.

```sql
-- MySQL / MariaDB, table that NEVER had the 1.37 search FULLTEXT index: instant column, online index
ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INSTANT;
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;
-- INSTANT fails (ERROR 1845) if the table ever had the search index, even after it was dropped (InnoDB keeps the
-- hidden FTS_DOC_ID column): use ALGORITHM=INPLACE, LOCK=NONE there (an online rebuild; writes continue).

-- MySQL, WITH the search FULLTEXT index (choose (a), (b) or (c) below)
ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL;   -- COPY: rebuild, writes wait
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;

-- MariaDB, WITH the search FULLTEXT index (choose (a), (b) or (c) below)
ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INPLACE, LOCK=SHARED;   -- rebuild, writes wait
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;

-- PostgreSQL: the column is metadata only (11+); build the index outside a transaction on a large table
ALTER TABLE nowo_chat_message ADD thread_broadcast BOOLEAN DEFAULT false NOT NULL;
CREATE INDEX CONCURRENTLY idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id);

-- SQLite
ALTER TABLE nowo_chat_message ADD COLUMN thread_broadcast BOOLEAN DEFAULT 0 NOT NULL;
CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id);
```

**MySQL / MariaDB hosts with message search** (the FULLTEXT index on `search_text`, 1.37). Measured on 2026-12-24
(MySQL 8.0.46 and 8.4, MariaDB 11.4.14), for a table created with that index and for one that got it later through
`nowo:chat:search-index --force`:

| Statement | MySQL 8.0 / 8.4 | MariaDB 11.4 |
| --- | --- | --- |
| `ADD … ALGORITHM=INSTANT`, FULLTEXT index present | refused (`ERROR 1846`) | refused (`ERROR 1845`) |
| `ADD … ALGORITHM=INPLACE, LOCK=NONE`, FULLTEXT index present | refused (COPY only) | refused (`LOCK=SHARED` at best) |
| `ADD … ALGORITHM=INSTANT` after `DROP INDEX` of the FULLTEXT index | **refused (`ERROR 1845`)**: the hidden `FTS_DOC_ID` column stays | **refused (`ERROR 1845`)** |
| `ADD … ALGORITHM=INPLACE, LOCK=NONE` after `DROP INDEX` of the FULLTEXT index | works (online rebuild, writes continue) | works |
| `CREATE INDEX idx_nowo_chat_message_broadcast … ALGORITHM=INPLACE LOCK=NONE` | works | works |
| `CREATE FULLTEXT INDEX …` (rebuilding search) | writes wait (`LOCK=SHARED`) | writes wait (`LOCK=SHARED`) |

With the search index in place, adding the column rebuilds the table and **writes wait** for it. Choose one:

- **(a) A maintenance window** (small or medium tables): the statements above.
- **(b) Short write block, search off meanwhile** (large tables):
  1. drop the search FULLTEXT index (`bin/console nowo:chat:search-index` prints its name and DDL);
  2. `ALTER TABLE nowo_chat_message ADD thread_broadcast TINYINT(1) DEFAULT 0 NOT NULL, ALGORITHM=INPLACE, LOCK=NONE;`
     (an online rebuild: writes continue);
  3. `CREATE INDEX idx_nowo_chat_message_broadcast ON nowo_chat_message (conversation_id, thread_broadcast, id) ALGORITHM=INPLACE LOCK=NONE;`
  4. `bin/console nowo:chat:search-index --force` to rebuild search. **Writes wait while the FULLTEXT index builds**
     (both engines allow only `LOCK=SHARED` for it), and search answers without matches until it finishes.
- **(c) An online schema tool** (gh-ost, pt-online-schema-change): the only way that **never** blocks writes. Run the
  column **and** the broadcast index as one migration on the shadow table, so the FULLTEXT index is copied (not
  dropped) and search keeps working throughout. Check on staging that the tool version you use handles a table with a
  FULLTEXT index.

**Choosing between (b) and (c).** There is no fixed threshold: what matters is how long writes wait during step 4 of
(b). Measure it on a restored copy of production, on staging hardware like production, by timing
`bin/console nowo:chat:search-index --force`. As a rough guide: below about 1M messages (about 1 GB for the table), (b)
fits a short window; above about 5M messages or several GB, use (c); in between, measure first.

Then:

- **New configuration** `nowo_chat_kit.message_menu.threads.broadcast` (default `true`): offers "Also send to #channel"
  in the thread pane. Set it to `false` to keep 2.41's behaviour (a reply asking for it is refused with
  `422 broadcast_not_allowed`). Plain configuration (not a runtime setting).
- **API (web and client API v1)**: `POST …/messages/{root}/thread` accepts `broadcast: true` and (web route, 2.42)
  `attachments: [uuid…]`; `GET …/thread` answers `canBroadcast`; a broadcast reply carries `threadBroadcast: true` and
  `threadContext` wherever messages are listed; new error codes `broadcast_not_allowed` and `invalid_broadcast` (422).
  Client API: the feature `threadBroadcast` (needs `threadReply`); a client that does not know it sees nothing new
  except that a broadcast reply also appears in conversation pages (it carries `threadRootUuid`; render it as a
  message or skip it).
- **Realtime**: the ids payload of a broadcast reply carries `threadBroadcast: true` and goes to every member (not only
  the thread's followers).
- **Personal-data export**: a broadcast reply gets `thread_broadcast: 'true'`.
- **Slack import**: `ChatImportMessage::$broadcast` (new, last constructor argument, default `false`); a re-import
  marks an already-imported reply (false to true only, never a duplicate) and counts `broadcastCreated` /
  `broadcastMarked`.
- **Optional ports**: `ChatMessageActionsWithBroadcastInterface` (extends `ChatMessageActionsWithOriginInterface`,
  served by the same `ChatMessageMenu`) and `ChatChannelThreadReplyPolicyInterface` (a host channel companion may let
  members who cannot post reply in threads; text replies only in 2.42). Neither changes an existing signature.
- **Voter / messaging**: new attribute `ChatVoter::THREAD_BROADCAST` (`ChatMessagingInterface::THREAD_BROADCAST`).
- **Twig `menuConfig()`** gains `threadBroadcast`; `ChatMessageView` gains `threadBroadcast` and `threadContext`
  (new trailing constructor arguments with defaults).
- **Front end**: the committed `js/nowo-chat.js` and `css/nowo-chat.css` change (run `assets:install` as usual). The
  pane composer gets the files button and tray (`thread-attach-file`, `thread-attachtray`) and the checkbox
  `[data-part="thread-broadcast"]`; a broadcast reply in the timeline has a context row
  `[data-part="thread-broadcast-context"]`. New translation keys `chat.thread_broadcast`, `thread_broadcast_hint`,
  `thread_broadcast_sent`, `thread_broadcast_context`, `thread_broadcast_root_deleted`, `thread_broadcast_root_missing`
  and `thread_broadcast_refused` (seven languages shipped).

## To 2.41.0 (unreleased)

From **2.40.x**. A minor release (spec 026: the thread pane); no schema, configuration, API or template change. The
committed `js/nowo-chat.js` and `css/nowo-chat.css` change (run `assets:install` as usual):

- **The thread is no longer a modal `<dialog>`.** It was `body > dialog.nowo-chat-thread-panel` (opened with
  `showModal()`, with a `::backdrop`). It is now `aside.nowo-chat-thread-panel` inside the conversation window
  (`.nowo-chat-window`, which gets `has-thread-pane`): docked next to the conversation in the full-page chat, over the
  window in the floating dock and on narrow screens. Host CSS that targeted it as a dialog — `dialog.nowo-chat-thread-panel`,
  `.nowo-chat-thread-panel[open]`, `.nowo-chat-thread-panel::backdrop`, or its width / max-height / margin as a centred
  box — no longer applies: remove it and use the `--nowo-chat-thread-pane-*` tokens (see USAGE, *Thread pane (2.41)*).
  A host script or test that looked for `role="dialog"` named "Thread" should look for the complementary landmark
  named "Thread in #channel" (`chat.thread_in`) or `[data-part="thread-panel"]`.
- **Its lines are the channel's.** Replies are `li[data-part="thread-reply"]` holding the usual
  `article.nowo-chat-msg` (`data-thread-role="reply"`); the root is an `article.nowo-chat-msg.nowo-chat-msg--thread-root`.
  The old `.nowo-chat-thread-panel__author` line and the bare `textarea` + "Send" pill are gone from the pane: a
  redefined `nowo_chat_template_messages` or `nowo_chat_template_window` block now shapes the pane too.
- **Its reply box is a copy of the composer** of the `window` template; its `input`, `send`, `emoji-toggle`, `counter`
  and `counter-announce` parts are renamed `thread-input`, `thread-send` … (so a script that selects the conversation's
  composer by `data-part` keeps finding only that one). Extra fields an application adds to the composer form are left
  out of it.
- **The conversation window handles its Escape first**: inside the pane Escape closes the pane only (the window is not
  minimised).
- New translation keys `chat.thread_in`, `thread_close`, `thread_back`, `thread_resize`, `thread_show_in` and
  `thread_reply_placeholder` (seven languages shipped); a new `localStorage` key `nowo-chat-thread-pane-width`.

## To 2.40.0 (unreleased)

From **2.39.x**. A minor release (spec 025: delete a channel into a restorable trash). The schema gains **two nullable
columns and one index** on `nowo_chat_channel`; apply them before deploying (Doctrine's schema tool or
`doctrine:migrations:diff` produce the same DDL; with a `doctrine.table_name_prefix` the names change like every other
ChatKit name):

```sql
-- MySQL
ALTER TABLE nowo_chat_channel ADD deleted_at DATETIME DEFAULT NULL, ADD purge_started_at DATETIME DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_deleted ON nowo_chat_channel (deleted_at);

-- MariaDB
ALTER TABLE nowo_chat_channel ADD deleted_at DATETIME DEFAULT NULL, ADD purge_started_at DATETIME DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_deleted ON nowo_chat_channel (deleted_at);

-- PostgreSQL
ALTER TABLE nowo_chat_channel ADD deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
ALTER TABLE nowo_chat_channel ADD purge_started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_deleted ON nowo_chat_channel (deleted_at);

-- SQLite
ALTER TABLE nowo_chat_channel ADD COLUMN deleted_at DATETIME DEFAULT NULL;
ALTER TABLE nowo_chat_channel ADD COLUMN purge_started_at DATETIME DEFAULT NULL;
CREATE INDEX idx_nowo_chat_channel_deleted ON nowo_chat_channel (deleted_at);
```

Existing rows keep `NULL` (not deleted). `purge_started_at` is set by the purge's first unit for a channel: from
then on it is never restorable, even if `channels.trash_days` is raised later. Nothing else changes until someone deletes a channel.

What changes for hosts:

- **Who may delete.** The channel's admins and the moderators of its scope (`ChatChannelPolicyInterface::isModerator()`;
  for a private channel only moderators who are members of it)
  see **Delete channel** in *Channel settings*; nobody else. Review your moderator rule if it is wider than the people
  who may archive a channel for everyone: the same people may now delete it (restorable for `channels.trash_days`).
- **Mark the channels that must stay.** List names in `channels.undeletable_names` (every scope, compared as
  look-alikes), or implement the new `ChatChannelDeletePolicyInterface` on the `channels.policy` service for channels
  your own rules pick (the host application: the general channel and the project alert channels). A delete then answers
  `409 channel_undeletable`. A decorator or proxy of the policy must implement and forward the interface.
- **The purge.** `nowo:chat:purge` (schedule it daily, as before) now deletes the channels in the trash for longer than
  `channels.trash_days` first, with their messages and files, bounded by `--max-batches`. A host that never runs it
  keeps deleted channels hidden but stored.
- **New enum cases.** `ChatChannelChange::Deleted`, `Restored` and `Purged`, `ChatChannelOrigin::System` (the purge,
  with `ChatChannelCapacity::System` and a `null` actor). A listener of `ChatChannelChangedEvent` with an exhaustive
  `match` on these enums must handle the new cases.
- **`ChatChannelsInterface`** gains `deleteChannel()`, `restoreChannel()` and `trashedChannels()` (the interface may
  grow in minors, as documented); a test double that implements it must add them.
- **Hidden channels.** A channel in the trash is hidden like an importing one (`ChatChannel::isHidden()`): host code
  that reads `nowo_chat_channel` directly should leave out rows with `deleted_at` set.
- **Writes into a channel conversation** (messages, thread replies, buzzes) now take a shared lock on the channel row
  before the conversation's row lock, as a forward does since 2.33. A host transaction that writes into ChatKit's
  conversations through its own manager is not affected.

What changes for clients and templates:

- The channel view adds `permissions.delete` (web and client API). The client API has no delete route yet; a deleted
  channel answers `404 not_found` everywhere and leaves every list.
- New realtime event `channel_deleted` `{conversationUuid, channelUuid}` (ids only, in both `realtime_events` modes),
  followed by `list`: drop the conversation. Clients that reject unknown event types should ignore it instead.
- The dock configuration adds `channels.trashDays` and the endpoints `trash` and `restore`. New translation keys
  `chat.channel_delete*`, `chat.channel_trash*`, `chat.channel_restore*`, `chat.channel_restored*`,
  `chat.channel_error_channel_undeletable`, `chat.channel_error_channel_busy`, `chat.channel_error_name_mismatch`,
  `chat.channel_error_not_found` and `chat.channel_line.restored` / `restored_moderator` (seven languages shipped).
- `confirmDialog()` (the house modal) takes an optional `typeToConfirm: {label, expected}`; the field has
  `data-part="confirm-type"`.
## To 2.39.1 (unreleased)

From **2.39.0**. A patch release; no schema, configuration or template change. Only `css/nowo-chat.css` changes:

- **Code in your own messages is no longer tinted.** Inline code and code blocks sit on a neutral panel with a 1px edge
  in every bubble (the old `rgba(255, 255, 255, .16)` overlay on the accent bubble is gone), with their own text
  colours; code blocks use `0.875em`, line-height `1.5` and scroll sideways. A host rule that targeted
  `.nowo-chat-msg--mine .nowo-chat-bubble code` / `pre` can go: set the new `--nowo-chat-code-*` tokens instead.
- **Mention chips are opaque and look the same in every bubble.** `--nowo-chat-mention-bg` and
  `--nowo-chat-mention-me-bg` now mix with `--nowo-chat-surface` instead of `transparent`. They, `--nowo-chat-mention`
  and `--nowo-chat-mentioned-*` are no longer declared on `:root`: each use falls back to the mix of the accent / warn /
  surface in effect on the element, so a host that maps the base tokens on a subtree gets matching chips (a host that
  set them keeps its values, wherever it set them). In your own messages the chip
  uses `--nowo-chat-mention-mine-bg` / `-mine-text`, which default to the normal chip (2.33–2.39 drew an on-accent
  tint). The chip naming the viewer uses `--nowo-chat-mention-me-text` (the text colour) on its warn tint everywhere.
- **Plain links** in other people's messages use `--nowo-chat-link-text` / `--nowo-chat-link-bg` (accent text on a faint
  accent tint); in your own messages `--nowo-chat-link-mine-text` (the on-accent colour, as before). References and
  link cards are unchanged.
- New tokens, with light, dark and `prefers-contrast: more` defaults: `--nowo-chat-code-bg`, `--nowo-chat-code-border`,
  `--nowo-chat-code-text`, `--nowo-chat-code-inline-text`, `--nowo-chat-code-font-size`, `--nowo-chat-code-line-height`,
  `--nowo-chat-mention-text`, `--nowo-chat-mention-mine-bg`, `--nowo-chat-mention-mine-text`,
  `--nowo-chat-mention-me-text`, `--nowo-chat-link-text`, `--nowo-chat-link-bg`, `--nowo-chat-link-mine-text`, and the
  tint strengths `--nowo-chat-mention-tint`, `--nowo-chat-mention-me-tint`, `--nowo-chat-link-tint`. Table
  and values: USAGE, "Code, mentions and links in messages". A host that overrode `--nowo-chat-mention` keeps its chip
  text colour.

## To 2.39.0 (unreleased)

From **2.38.x**. A minor release (spec 024). The schema gains **one nullable column**; apply it before deploying
(Doctrine's schema tool or `doctrine:migrations:diff` produce the same DDL; with a `doctrine.table_name_prefix` the
name changes like every other ChatKit name):

```sql
-- MySQL / MariaDB / PostgreSQL / SQLite
ALTER TABLE nowo_chat_import_channel ADD target VARCHAR(8) DEFAULT NULL;
```

Rows written before 2.39 keep `NULL` and read as `created`.

What changes for hosts of the import facade (`ChatImportInterface`, see USAGE, "Importing into an existing channel"):

- **A name clash is refused.** `upsertChannel()` without a target now throws `channel_conflict` when another channel
  of the scope holds the source name (archived ones too) instead of creating `name-2`. Offer the holder as the target
  (`ChatImportException::$channelUuid`, set when the run's actor may choose it) or pass `allowSuffix: true` to get the
  suffix as before. A public channel is never created next to a private channel of the same name.
- **A re-run can now refuse.** A later run of a key whose source channel was renamed to a name another channel of the
  scope holds throws `channel_conflict` (`name_taken`) where 2.38 renamed the channel to `name-2`; pass
  `allowSuffix: true` to keep the old behaviour.
- **Hidden while importing.** A channel being imported, a kept existing channel included, is hidden from its members
  (lists, Explore, search, client API, writes) from the run's first `upsertChannel()` until `sealChannel()` or
  `discardChannel()`. An abandoned run keeps it hidden: finish or discard every run you start (`status()` lists a run's
  importing channels). A discard deletes only the rows that run wrote.
- **Private by default.** `ChatImportChannel::$visibility` defaults to `private`. Pass the source's visibility
  explicitly (`ChatChannelVisibility::Public` for a public source channel).
- **New refusals** to handle: `target_forbidden` and `channel_conflict` (`ChatImportException::TARGET_FORBIDDEN`,
  `CHANNEL_CONFLICT`). A console run (no actor) cannot use a target. A `channel_conflict` always has
  `$conflictReason`: `name_taken`, `key_in_use` or `key_importing` (`CONFLICT_*` constants); `name_taken` adds
  `$archived` (and `$channelUuid`) only for a holder the actor can see (choose). `details()` returns them as an array
  for your own API.
- **Channel lines are not native messages**: a channel holding only its "created the channel" line, a rename or a
  visibility change now accepts an import instead of `channel_has_native_messages`.
- New optional fields: `ChatImportChannel::$targetChannelUuid`, `$addMembers`, `$allowSuffix`;
  `ChatImportChannelView::$target`, count `membersAdded`; `ChatImportChunkView::$duplicatesElsewhere`. They are
  appended constructor arguments; named arguments keep working. If you implement `ChatImportInterface` yourself (a test
  double), accept the new fields.

What changes for clients and templates:

- **Client API v1: `author.name` is now nullable.** It is `null` on channel and system lines (`kind: system`), as is
  `authorName` of a message in the web API and realtime payloads; show no author for them. Native clients that decode
  it as a non-null string must accept `null` (the OpenAPI document says `[string, 'null']`). Conversation rows' `lastMessage` adds `system` (true for
  those lines) and `authorName: null`. A template that prints `message.authorName` should skip `null`.
- The channel error `name_taken` adds `archived` (with `similarTo`, only when the actor can see that channel).
- *Channel settings* asks "Archive for everyone" and "Leave channel" in a modal `<dialog>` (`data-part="confirm-dialog"`,
  `confirm-accept`, `dialog-cancel`); end-to-end tests that accepted `window.confirm()` must click `confirm-accept`.
  New translation key `chat.channel_error_name_taken_archived` (seven languages shipped).

## To 2.38.1

From **2.38.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.38.0

From **2.37.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **2.37.x**. A minor release: **no schema change, no migration**, nothing required. One new optional host interface,
one new option and one new error code; without the option every client API route answers as before.

- **Client feature policy** ([API.md](API.md#client-feature-policy-238)). `client_api.feature_policy` names a service
  implementing `ChatClientFeaturePolicyInterface::featuresFor(ChatClientPrincipal $principal, ?string $contextKey):
  ChatClientFeatures`: the client API features (the `me.features` names) and the conversation kinds a person may use in
  a context. Without it (`AllowAllChatClientFeaturePolicy`) everything is allowed. It is asked once per request and only
  narrows. A refused route answers `403 feature_unavailable` (with `feature`); a conversation of a kind it leaves out is
  missing from every list and answers `403 feature_unavailable` by uuid; a policy that throws refuses the request.
  `ChatClientFeatures::supportOnly()` is the support only mode (the person's own tickets: list, conversation, messages,
  send and the support routes). A feature you add on top of `supportOnly()` (for example `attachments` or `readMarks`:
  `new ChatClientFeatures([...ChatClientFeatures::SUPPORT_ONLY, 'attachments'], ['support'])`) stays limited to the
  support kind, because the kinds are still `[support]`: `attachments` never opens uploads or downloads in a direct or
  channel conversation (`403 feature_unavailable`; a signed download answers the empty `404`). An inline card token
  in `text` (`#[label](type:id)`) needs `cards` like the `cards` field. With `realtime_events: full`, realtime is off
  while the policy restricts anything (narrowed kinds or any feature denied, such as `supportInbox`); use
  `realtime_events: ids` to keep it.
- **`GET me`** gains `conversationKinds` and the flags `features.readMarks` and `features.threads`. Clients that compare
  the whole `features` object need the two new keys.
- **Clients**: treat `403 feature_unavailable` as "not offered here" (hide the action), not as a sign-out or a missing
  scope; read `me.features` and `me.conversationKinds` after every context switch.
- **Host sidebar sections and the client API.** `GET person` now answers `options.sidebarKeys`
  (`ChatSidebar::foldableKeys()` for the person: `recent`, `conversations` and your collapsible sections), so your
  `ChatSidebarSectionProviderInterface` runs on client API requests. **Do not call `isGranted()` with the request's
  token in a section provider**: the client API has no session and the security token is null there, so the check sees
  an anonymous user. Decide from the viewer you receive (`ChatUserInterface`) with a user-based check (your permission
  service, or an access decision for a token built for that user). A provider that depends on the context reads the
  request's `ChatClientCall` (`ChatClientCall::ATTRIBUTE`) on the client API.
- **Folds of hidden sections are kept.** `ChatUserSettingsRepository::mergeSidebarState()` (the dock's
  `PATCH sidebar/state` and the client API's `PATCH person/sidebar`) keeps the stored folds of sections the person does
  not see now, after the visible ones; at 20 keys the hidden ones are dropped first. Before, a fold of a section hidden
  in the current context was dropped as soon as the person folded another section. Nothing to change.
- `ChatClientCall` has a third constructor argument `features` (internal; default: everything).

## To 2.37.0 (unreleased)

From **2.36.x**. A minor release: **no schema change, no migration**, no new host interface and nothing required. One new
option and one new token scope, both unused until you turn them on. Clear the cache (new routes in the client API import).

- **Client API: the support agents' inbox** ([API.md](API.md#agents-inbox-237)). Native clients list the inbox with the
  web's filters, counters and search, read one ticket with the requester's other tickets, list the agents, and set a
  ticket's status, assign it and change its topic, with the web's rules, lines, events and realtime updates. Only for a
  support agent (`ChatAccessPolicyInterface::isSupportAgent()`), only for tickets your context policy shows in the
  request's context.
- **`client_api.support_agents`** (new, `false` by default; needs `client_api.support`, the build fails otherwise): turns
  those routes on.
- **New token scope `chat:support`** (`ChatClientPrincipal::SCOPE_SUPPORT`). Every inbox route needs it besides
  `chat:read` (and `chat:write` for a change). ChatKit grants no scope: your principal resolver returns it only for tokens
  the person approved for answering support (an "agent device"). A token without it gets `403 insufficient_scope` on
  these routes. **`chat:support` gates only these inbox routes.** It does not narrow the general routes: a support
  agent's token with `chat:read` lists, reads and searches every ticket and every intake draft holding a message through
  `GET conversations` and its message routes (since 2.4), and with `chat:write` posts in them (since 2.5), as the agent
  does on the web.
- **`client_api.agent_tickets_need_support`** (new, `false` in 2.x; **it becomes `true` by default in 3.0**). On, other
  people's support conversations (tickets and intake drafts) need `chat:support` on every client API route: a support
  agent's token without it lists, opens and writes only the person's own tickets, as a requester's token (other
  people's are left out of lists and counts, their uuids answer the audited `404`). Turn it on once every client that
  answers support holds a `chat:support` token (the desktop client's tickets list included); until then treat every token
  of a support agent as a support credential. **It needs `realtime_events: ids`**: with `full` the container build
  fails, because `GET realtime` hands any `chat:read` token the person's topic, and with `full` an agent's chat token
  would receive the bodies of new ticket messages there. Set `realtime_events: ids` whenever support agents use the
  client API, with or without the switch (the web dock works with both).
- **Context policies and the inbox.** In a context, one `GET support/inbox` may call `includes()` up to about 3,000
  times (list and two counters, up to 1,000 threads each). Answer it for `kind: support` from request-local or cached
  data.
- **Your context policy** decides per ticket (`includes()` with `kind: support` and the ticket's uuid). The web's inbox
  shows every ticket to every agent; through the client API a ticket your policy leaves out of a context is neither
  listed nor counted there. If you run one support desk per organisation, answer `includes()` per ticket uuid (the
  reference carries no requester). If support belongs to every context, nothing to do.
- **Ticket events carry `scope`.** `SupportTicketCreatedEvent`, `SupportTicketAssignedEvent`,
  `SupportTicketStatusChangedEvent`, `SupportTicketReopenedEvent` and `ChatSupportStatusChangedEvent` have a new optional
  constructor argument and property `scope` (`?ChatSupportScope`: `api` and `contextKey`): `api: true` for a change made
  through the client API (2.36's routes too); null for any other change (a web request, but also a PHP port, a console
  command or a Messenger worker: null does not mean a web session exists). A listener that reads the organisation open
  in the web session should check it. Code that builds these events keeps working (the argument is optional).
- **`ChatSupportTickets::assign()`** takes optional `$before` / `$after` (an `Idempotency-Key`'s claim and completion)
  and `$scope`; `chooseTopic()`, `resume()` and `changeStatus()` take an optional `$scope` last. Existing calls are
  unchanged. `ChatClientApiGuard::authenticate()` takes optional extra scopes (internal). `changeStatus()` takes an
  optional `$onlyFrom` last (the statuses the locked row must have).
- **The dock's assign is stricter.** `POST support/{uuid}/assign` answers `422 assignee` for a non-string or empty
  `assignee` (it unassigned before) and for an agent who is not reachable; only `null` or no `assignee` unassigns.
  `ChatSupportTickets::assign()` (and so `ChatSupportInboxInterface::assign()`) refuses an unreachable assignee with
  `InvalidArgumentException('assignee')`. A script that sent `""` to unassign sends `null`.
- **The dock's resolve and reopen buttons** now post the status line and dispatch the ticket events
  (`SupportTicketStatusChangedEvent`, `SupportTicketReopenedEvent`, `ChatSupportStatusChangedEvent`) for a ticket, as the
  status menu does. Resolve leaves a resolved or closed ticket as it is, reopen anything but a resolved one (no event).
- **Inbox list `capped`.** `GET support/inbox` (client API) answers `capped` next to `tickets`; in a context the threads
  are read in batches until the page is full (up to 1,000 per request).

## To 2.36.0 (unreleased)

From **2.35.x**. A minor release: **no schema change, no migration**, no new host interface and nothing required. One new
option, off by default. Clear the cache (new routes in the client API import).

- **Client API: own support tickets** ([API.md](API.md#own-tickets-236)). Native clients open support (the active ticket
  or the intake draft), list the topics and the person's own tickets, choose the draft's topic, continue an earlier ticket
  and reopen a ticket, with the dock's rules, lines, events and realtime updates. Only the token's person's own tickets,
  in the request's context; an agent's token is a requester like any other (the agents' inbox is a later release). Writes
  need `client_api.writes` and a token holding `chat:write` (`404` with writes off, `403 insufficient_scope` without the
  scope).
- **`client_api.support`** (new, `false` by default): turns those routes on. Before turning it on, check that your
  `ChatSupportTopicProviderInterface`, the directory that resolves a topic's default assignee
  (`ChatDirectoryInterface::findByPublicId()`) and your listeners of `SupportTicketCreatedEvent`,
  `SupportTicketAssignedEvent`, `SupportTicketStatusChangedEvent`, `SupportTicketReopenedEvent` and
  `ChatSupportStatusChangedEvent` work without the web session (no organisation open in a browser): through the client
  API they run in a stateless token request. Your context policy's `includes()` is asked about support conversations
  (`kind: support`), as for the list since 2.4: answer `true` where support belongs to the context.
- **The dock's support writes** now decide on the ticket's row read again under its lock: two topic choices of one draft at
  once open it once (the second answers the ticket with no new lines; before, it posted a second "ticket opened" line
  and automatic reply, dispatched `SupportTicketCreatedEvent` and `SupportTicketAssignedEvent` again and overwrote the
  topic and assignee), a requester's reopen or "continue" of a ticket an agent closed a moment before answers
  `422 read_only`, "continue" moves the draft's messages only while it is still a draft, and a status or assignee
  already set meanwhile writes nothing. Nothing to change.
- **No web session for the support ports.** Through the client API, `ChatSupportTopicProviderInterface::topics()`,
  `ChatDirectoryInterface::findByPublicId()` (a topic's default assignee) and your ticket event listeners get no API
  marker and no request context: a provider that reads "the current organisation" from the session sees none. Make
  them answer without it before turning `client_api.support` on.

## To 2.35.0 (unreleased)

From **2.34.x**. A minor release: **no schema change, no migration**, no new host interface and nothing required. Two new
options, off by default. Clear the cache (new routes in the client API import).

- **Client API: links and composer** ([API.md](API.md#links-and-composer-235)). Native clients read and change the
  pinned links of a conversation (the dock's rules, limit, events and `links` signal), ask the host's link previews for
  the links of a draft, and (with the new switch) list the host's composer actions and message menu entries. Pinned link
  writes need `client_api.writes` and a token holding `chat:write` (`404` with writes off, `403 insufficient_scope`
  without the scope). ChatKit fetches no remote URL for any of them.
- **`client_api.host_entries`** (new, `false` by default): turns on `GET conversations/{uuid}/host-entries`. Before
  turning it on, check that every `ChatComposerActionProviderInterface` and `ChatMessageMenuSlotProviderInterface`
  answers without the web session: through the client API `ChatComposerScope::$api` is `true` and `$contextKey` names
  the request's context (`null` without a context policy and a token not bound to one: a tenant-scoped provider must then
  offer nothing). The 2.6 `composerActions` of `GET conversations/{uuid}` are unchanged and now asked with `$api: true`.
- **`client_api.link_previews`** (new, `false` by default): turns on `GET link-previews` of the client API. Before
  turning it on, check that your `ChatLinkPreviewProviderInterface` answers without the web session: it gets the person
  and the URLs only (no context, no organisation open in a browser). A provider that throws there answers no previews
  (logged with its class name).
- The URLs passed to your link preview provider (dock and client API) now follow one shared, stricter rule
  (`ChatLinkPreviewUrls::accepts()`). Nothing to change.
- The dock's pinned link change and removal now answer `404` when the link was removed meanwhile (they read it again under
  the conversation's lock), instead of answering `200`.
- `ChatComposerScope` has a new optional constructor argument `$api` (last, default `false`) and
  `ChatCards::composerScope()` a new optional `$api`. Code that builds a scope keeps working.
- `ChatLinks::add()`, `update()` and `remove()` take two new optional closures (an `Idempotency-Key`'s claim and
  completion); callers are unchanged.
- Code that listens to `ChatClientApiWriteEvent` sees new actions: `pinned_link_add`, `pinned_link_edit`,
  `pinned_link_remove` (`messageUuid` is null).
- **Hosts:** keep the query string of `GET <prefix>/chat/v1/link-previews` out of access logs (it carries the links of a
  draft), as for `links/resolve`.

## To 2.34.0

From **2.33.x**. A minor release: **no schema change, no migration**, no new option, no new host interface and nothing
required. Clear the cache (new routes in the client API import).

- **Client API: the person** ([API.md](API.md#the-person-234)). Native clients read and change the person's status,
  automatic reply, chat settings, quick replies and (with `web_ui.sidebar.state_storage: person`) the sidebar state, and
  run "Close all read", typing and buzz, with the dock's rules. Every write needs `client_api.writes` and a token holding
  `chat:write`; with writes off the routes answer `404` and the `me.features` flags are `false`; a token without
  `chat:write` gets `403 insufficient_scope`.
- **One state per person.** These settings are stored once per person, as in the dock: a change in one context is a
  change in every context. "Close all read", typing and buzz act only on conversations visible in the request's context.
- **Budgets shared with the dock.** Typing spends the person's typing budget (`limits.typing_per_minute`, same key as
  the dock) instead of the action and write budgets; buzz spends the dock's buzz budgets.
- Code that listens to `ChatClientApiWriteEvent` sees new actions: `status`, `auto_reply`, `settings`, `sidebar`,
  `quick_reply_add`, `quick_reply_edit`, `quick_reply_remove`, `close_read` (`conversationUuid` is `""` for these), and
  `buzz`.
- A subclass of `ChatUserSettingsRepository` that overrides `mergeSidebarState()` must accept its two new optional
  parameters.
- A person's first settings write (the client API's, and the dock's sidebar state) now writes the defaults row in its
  own short unit before the locked one. A write that is refused afterwards leaves that defaults row, which reads as the
  defaults; nothing else changes.

## To 2.33.0

From **2.32.x**. A minor release: **no schema change, no migration**, no new option, no new host interface and nothing
required. Clear the cache (new routes in the client API import).

- **Client API: forward** ([API.md](API.md#forward-233)). Native clients list forward targets and forward a message,
  following the web item: `message_menu.forward` stays off by default, and with it off the routes answer `404` and
  `me.features.forward` is `false`. Forward also needs `client_api.writes` and a token holding `chat:write`.
- **Both sides in the request's context.** The source and every target must be visible to the person in the request's
  context; a person as a target must be one `POST direct` would accept there (your `ChatContextDirectoryInterface` in a
  context). Your `ChatMessageForwardingEvent` listeners and `ChatForwardPolicyInterface` are asked as for a web forward;
  they cannot tell a client forward from a web one (both sides are already in one context).
- **Files and typed cards are still never forwarded** (`422 has_attachments`, `card_not_allowed`), so a forward never
  gives a target's members access to the source's files.
- **Forward races fixed for the dock too.** A forward now reads its source again under a shared row lock and refuses one deleted
  meanwhile (`404`), and refuses a ChatKit-owned target channel archived meanwhile (`403 forward_forbidden`). Rights your
  application decides (channel membership, blocks, ticket status) are still checked before the write, as for a send.
- **Send budget.** A client forward spends the person's send budget once per target, as the dock's route. A forward to
  more targets than `limits.send_per_minute` now answers `429 rate_limited` on both paths (it answered `500` on the
  dock before).
- Code that listens to `ChatClientApiWriteEvent` sees a new action, `forward` (one event per copy: the target
  conversation and the copy's uuid).

## To 2.32.0

From **2.31.x**. A minor release: **no schema change, no migration**, no new option, no new host interface and nothing
required. Clear the cache (new routes in the client API import).

- **Client API: message tools** ([API.md](API.md#message-tools-232)). Native clients get message info, edit history,
  save and the Saved list, pins, a message's link and the resolution of a chat link. Each follows the web item it mirrors:
  `message_menu.message_info`, `message_menu.edit_history` and `message_menu.save` stay off by default, and with them
  off the routes answer `404` and `me.features` says `false`. Save and pin also need `client_api.writes` and a token
  holding `chat:write`. Pins in channels need your `ChatPinPolicyInterface`, as on the web.
- **Saved list and lost access.** Clients list only saved messages of conversations the person may see now, in the
  request's context. Rows of a conversation the person left or lost stay in the database, hidden, and come back with the
  access, as on the web. Nothing to migrate.
- **Pin race fixed for the dock too.** A pin or unpin now reads the message again under the conversation's row lock; a
  second pin at the same moment no longer posts a second "pinned a message" line. Nothing to change.
- **`GET links/resolve` resolves only links that hold the message uuid**: the `webUrl` your `ChatWebUrlResolverInterface`
  gives for that message (compared exactly), or ChatKit's page path with `?message=`. If your `webUrl` of a message does
  not contain its uuid, clients fall back to opening the link in the browser.
- Code that listens to `ChatClientApiWriteEvent` sees four new actions: `save`, `unsave`, `pin`, `unpin`.

## To 2.31.0

From **2.30.x**. A minor release: no schema change, no migration, no new option and nothing required. Clear the cache (a
new route in the client API import).

- **Client API: message search follows `search.enabled`.** With web search on, native clients can now search too
  (`GET search/messages`, `me.features.search: true`): the web's search, narrowed to the request's context, never more
  than the person finds on the web ([API.md](API.md#search-231)). There is no separate switch: keep `search.enabled` off
  if you want no search in clients. The index, the backfill and the engine notes of 1.37 apply unchanged.
- **One search budget per person.** Client searches spend `limits.searches_per_minute` under the same key as the web
  search page and its JSON endpoint (default 30 per minute for all of them together), instead of the read budget. If your
  people search a lot from several devices, raise it.
- `GET conversations?q=` filters the list by title and subtitle (`me.features.conversationSearch`).
- Code calling the internal `ChatMessageSearch` sees a new public method, `searchWithin()`; `search()` is unchanged.
- Keep the query string of `GET …/search/messages` (and of the web's `/chat/api/search`) out of your access logs,
  proxies and Symfony's request log: `q` is the text people search for.
- A client searches the person's newest 2,000 direct conversations and tickets in the context
  (`ChatMessageSearch::MAX_OWN_CONVERSATIONS`); older ones are found on the web.

## To 2.30.0

From **2.29.x**. A minor release: no schema change, no migration and nothing required. Clear the cache (new routes in the
client API import).

- **Client API: card actions are off after the upgrade.** The new `client_api.card_actions` (default `false`) opens
  `POST …/cards/{type}/{id}/actions/{action}` and `GET …/actions/{action}/options` to native clients
  ([API.md](API.md#card-actions-and-read-markers-230)). Before turning it on, check every `ChatCardActionHandlerInterface`:
  through the client API there is no web session and no organization open in it. The handler receives the dock's
  `ChatCardScope` (viewer, conversation, kind, channel) with `$api = true` and `$contextKey` set to the request's context;
  it must decide from that scope (and may check the permission again in `handle()`). `$contextKey` is `null` when the host
  has no context policy and the token is not bound to a context: a tenant-scoped handler must refuse when
  `$api && $contextKey === null` instead of falling back to a session's organization. Turning it on also needs
  `client_api.writes: true`, and only tokens holding `chat:write` may act.
- **Client API: `post` and `select` actions are listed only to tokens that may run them.** Until `me.features.cardActions`
  is `true` for a token (the switch, a handler, writes and `chat:write`), no card in a client API answer lists a `post` or
  `select` action; links stay. A client that showed them read-only sees fewer buttons; nothing to change on the host.
- **Client API, no setting:** `GET …/messages/{messageUuid}/cards/{type}/{id}` (one card's current state),
  `POST …/messages/{messageUuid}/unread` (`message_menu.mark_unread`, on by default) and
  `POST …/messages/{messageUuid}/thread/read` (threads on). Both markers need `chat:read` only, as `POST …/read`.
- A listener of `ChatClientApiWriteEvent` may see the new action `card_action`.
- Card actions, web dock and client API: a card the reader can't see now answers like one the message doesn't hold
  (`404 not_found`); `403 card_action_forbidden` stays for a visible card that does not offer the action or that the host
  refuses. A replay no longer calls `ChatCardUpdatesInterface::changed()` again.
- Code that reads `ChatApiException::$details` gets any JSON value there (`card` is an object or `null`).

## To 2.29.0

From **2.28.x**. A minor release: no schema change, no configuration change and nothing required.

- **Link previews in the dock.** Only links typed by the author are previewed. The actions of typed cards, `#reference` chips
  and `mailto:` links no longer are. Remove any CSS you added to hide the second preview under a card. If you relied on a
  preview under a `#reference` chip, put that information in the chip (`ChatReference` title, subtitle and badge).
- **Optional: a generic line per secret card type.** Implement `ChatCardPreviewLineInterface` on the card provider
  ([USAGE.md](USAGE.md#the-generic-line-of-a-secret-card-type-chatcardpreviewlineinterface-229)) to replace "🔑 Shared a
  secret" in lists, push, digest, search and previews. Pass `$locale` to your translator, and never answer a card's title or
  data. A decorator of a card provider must implement the interface too, or the line is not found.
- **"Close all read" next to the filter select.** With `web_ui.list.filter_control: select`, the button is now in the select's row,
  sized and bordered like the select. Rules of your own that place it there (on `.nowo-chat-filters--select` and
  `.nowo-chat-filters__archive-read`) keep working and can be deleted. The container is now a wrapping flex row, not a column:
  check any control of your own you added to it.
- Publish the assets again (`assets:install`): the dock's script and stylesheet changed.

## To 2.28.0

From **2.27.x**. A minor release: no schema change and no required configuration. The client API gains `GET contacts` (search
people) and `POST direct` (open a direct conversation), see
[API.md](API.md#contacts-and-direct-conversations-228). **Both are off after the upgrade**: no existing token can search people
until you decide so.

- **Without a `client_api.context_policy`**, set `client_api.contacts: true` to offer them. `contacts` then answers tokens with
  `chat:read` the people of the web picker (`ChatDirectoryInterface::contactsFor()`); `direct` also needs
  `client_api.writes: true` and `chat:write`.
- **With a context policy**, alias `ChatContextDirectoryInterface` ([USAGE.md](USAGE.md#chatcontextdirectoryinterface-optional-228));
  there is nothing else to set. Your `includes()` must accept, in the same context, the direct conversations of the people that
  port offers.
- `contactsFor()` may now be asked for up to 101 contacts (the web picker asks for less). Honour `$limit`. A search has its own
  budget per person, `client_api.limits.contacts_per_person_per_minute` (60).
- `GET <prefix>/chat/v1/conversations` no longer lists direct conversations without a message, and `subtitle` of such a
  conversation is `""` on every client API route (it was the other person's e-mail). From the first message on nothing changes.
- `me` adds `features.contacts`, `features.openDirect` and `limits.contactsMax`: clients that read it with a strict schema must
  accept them. An exhaustive `match` on `ChatClientApiWriteEvent::$action` needs `open_direct`.
- `ChatClientApiController` and `ChatClientApiGuard` take a new optional last constructor argument, `$people` and
  `$contactsLimiter` (the container wires them).

## To 2.27.0

From **2.26.x**. A minor release: no schema change and no configuration change. **Without a
`client_api.web_context_resolver`** (or when it answers `null`) nothing changes: the session API answers, the dock and
the page are those of 2.26.

With a web context:

- `GET …/api/conversations` adds `hiddenUnreadMessages` (`int`) and `hiddenUnreadContexts`
  (`list<{key, name, unread}>`); `GET …/api/conversations/{uuid}` adds `outsideContext` (`{key, name}` or `null`).
  Clients that read these answers with a strict schema must accept the new fields. Only the contexts your
  `ChatClientContextPolicyInterface::contextsFor()` returns for the person are counted or named, so check that it
  returns only the contexts the person may use now.
- The launcher and edge badges now include the unread messages of the person's other contexts, and the list and the
  window header show a line with a **Show** button. To make the button switch the context, listen to the bubbling DOM
  event `nowo-chat:web-context-switch` (`detail: {context}`, the key or `null`) and run your header's own switch. Without
  a listener the button does nothing.
- New translation keys `chat.web_context_hidden_unread`, `chat.web_context_hidden_unread_named`,
  `chat.web_context_switch` and `chat.web_context_outside`: override them to change the wording. A host that overrides
  the `window` template keeps working (the notice is inserted after the `context` part every window has).
- `ChatWebContext` gains `elsewhere()` and `outsideContext()` (internal).

## To 2.26.1

From **2.26.0**. A patch release: no schema change and no action is needed. With a `client_api.web_context_resolver`,
the dock's *Create channel* entry and `GET …/api/channels/scopes` now list only the scopes of the current web context
(creating still asks your channel policy per scope). `ChatDockExtension` takes a new optional last constructor
argument, `$webContext` (the container wires it). The Explore checkbox label `chat.channel_explore_archived` reads
"Include my archived channels": override the key if you need the old wording.

## To 2.26.0

From **2.25.x**. A minor release (CK-SLACK-SIDEBAR, grouped sidebar hooks). **Nothing changes until you set the new
options**; the defaults keep the 2.25 sidebar, list and *Explore channels*. The schema gains **one nullable column**
(the person's folded sidebar sections, used with `web_ui.sidebar.state_storage: person`). Apply it before deploying
(Doctrine's schema tool or `doctrine:migrations:diff` produce the same DDL; with a `doctrine.table_name_prefix` the
name changes like every other ChatKit name):

```sql
-- MySQL / MariaDB
ALTER TABLE nowo_chat_user_settings ADD sidebar_state JSON DEFAULT NULL;
-- PostgreSQL
ALTER TABLE nowo_chat_user_settings ADD sidebar_state JSON DEFAULT NULL;
-- SQLite
ALTER TABLE nowo_chat_user_settings ADD sidebar_state CLOB DEFAULT NULL;
```

New options (all under `profiles.<name>.web_ui`, see [CONFIGURATION](CONFIGURATION.md)):
`list.header_channel_actions`, `list.filter_control`, `list.filter_label`, `list.filter_icon`, `list.clear_icon`,
`sidebar.state_storage`, `sidebar.section_counts`, `sidebar.conversations_actions`, `page.empty_state.*` and
`explore.filter_bar`.

New route: `PATCH {prefix}/api/sidebar/state` (`nowo_chat_api_sidebar_state`, CSRF, the action rate limiter; a 404
unless `state_storage: person`). It comes with the routes import you already have.

New public API, all optional and backwards compatible:

- `ChatSidebarAction::builtIn($kind, ?$label, ?$icon, ?$key)` and the last constructor argument `?string $builtIn`;
- `Nowo\ChatKitBundle\Contract\ChatChannelScopeLabelInterface`, a separate interface your channel policy may
  implement;
- `GET …/api/channels` takes `scope`, `archived` and `facets`, and answers `scopes` only with `facets=1`;
- the sidebar answer has `counts` and `state` only with their options;
- the client API's `me` has `preferences.sidebar` only with `state_storage: person`;
- the conversation list rows have `mentions` only with `filter_control: select` or `section_counts`.

New optional constructor arguments (with defaults, the container wires them):

- `ChatSidebar`: `$builtIns`, `$settings`, `$stateStorage`, `$sectionCounts`;
- `ChatSidebarController`: `$actionLimiter`, `$settings`;
- `ChatDockExtension`: `$listOptions`, `$sidebarOptions`, `$emptyState`, `$exploreFilterBar`, `$builtIns`;
- `ChatChannelExplorer`: `$logger`;
- `ChatClientApiController`: `$sidebar`;
- `ChatApiController`: `$mentions`, `$listMentions`.

The personal data export lists `settings.sidebar_state`. The erasure already deletes the settings row.

## To 2.25.0

From **2.24.x**. A minor release (spec 011, import of external chat history). **Nothing changes until you
set `import.enabled: true`**, except one fix for every MySQL / MariaDB host (the reaction emoji collation, below). The
schema gains **four tables and three nullable columns**: apply them before
deploying (Doctrine's schema tool or `doctrine:migrations:diff` produce the same DDL; with a `doctrine.table_name_prefix`
the names change like every other ChatKit name).

MySQL 8 (`<user>` is your user table; MariaDB gets `utf8mb4_nopad_bin`, MySQL 5.7 `utf8mb4_bin` on the collated columns,
as `ChannelKeyCollationListener` does for the channel keys):

```sql
CREATE TABLE nowo_chat_import (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, state VARCHAR(16) NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, lease_owner VARCHAR(64) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, counts JSON DEFAULT NULL, version INT DEFAULT 1 NOT NULL, scope_key VARCHAR(120) NOT NULL COLLATE `utf8mb4_0900_bin`, source VARCHAR(32) NOT NULL, run_key VARCHAR(120) NOT NULL COLLATE `utf8mb4_0900_bin`, label VARCHAR(120) DEFAULT NULL, started_by_id INT DEFAULT NULL, UNIQUE INDEX uniq_nowo_chat_import_uuid (uuid), UNIQUE INDEX uniq_nowo_chat_import_run (scope_key, source, run_key), INDEX IDX_9A152D449740C9D5 (started_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
CREATE TABLE nowo_chat_guest_author (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, display_name VARCHAR(80) NOT NULL, erased_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, scope_key VARCHAR(120) NOT NULL COLLATE `utf8mb4_0900_bin`, source VARCHAR(32) NOT NULL, external_id VARCHAR(191) NOT NULL COLLATE `utf8mb4_0900_bin`, UNIQUE INDEX uniq_nowo_chat_guest_author_uuid (uuid), UNIQUE INDEX uniq_nowo_chat_guest_author_ext (scope_key, source, external_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
CREATE TABLE nowo_chat_import_ref (id BIGINT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, scope_key VARCHAR(120) NOT NULL COLLATE `utf8mb4_0900_bin`, kind VARCHAR(16) NOT NULL, container_id INT DEFAULT 0 NOT NULL, external_id VARCHAR(191) NOT NULL COLLATE `utf8mb4_0900_bin`, target_id BIGINT NOT NULL, import_id INT DEFAULT NULL, INDEX idx_nowo_chat_import_ref_target (kind, target_id), UNIQUE INDEX uniq_nowo_chat_import_ref (scope_key, kind, container_id, external_id), INDEX IDX_5A88A1CEB6A263D9 (import_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
CREATE TABLE nowo_chat_import_channel (id INT AUTO_INCREMENT NOT NULL, state VARCHAR(16) NOT NULL, counts JSON DEFAULT NULL, last_external_id VARCHAR(191) DEFAULT NULL COLLATE `utf8mb4_0900_bin`, newest_created_at DATETIME DEFAULT NULL, sealed_at DATETIME DEFAULT NULL, import_id INT NOT NULL, channel_id INT NOT NULL, INDEX idx_nowo_chat_import_chan_channel (channel_id), UNIQUE INDEX uniq_nowo_chat_import_channel (import_id, channel_id), INDEX IDX_1DA157E8B6A263D9 (import_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_import ADD CONSTRAINT FK_9A152D449740C9D5 FOREIGN KEY (started_by_id) REFERENCES <user> (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_import_ref ADD CONSTRAINT FK_5A88A1CEB6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_import_channel ADD CONSTRAINT FK_1DA157E8B6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_import_channel ADD CONSTRAINT FK_1DA157E872F5A1AA FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_message ADD guest_author_id INT DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CC36B0B57E FOREIGN KEY (guest_author_id) REFERENCES nowo_chat_guest_author (id) ON DELETE SET NULL;
CREATE INDEX idx_nowo_chat_message_guest ON nowo_chat_message (guest_author_id);
ALTER TABLE nowo_chat_channel ADD import_state VARCHAR(16) DEFAULT NULL;
ALTER TABLE nowo_chat_conversation ADD import_floor_message_id INT DEFAULT NULL;
```

**MySQL / MariaDB, every host (import on or off):** the reaction emoji now gets the exact collation, so one person's
different emoji on a message are different reactions (with `utf8mb4_unicode_ci` or `utf8mb4_general_ci` every emoji
compared equal: a second emoji removed the first). Rows that are unique under the old collation stay unique, so the
ALTER cannot fail on duplicates. Until you run it, ChatKit never removes the other emoji and an import drops and
counts the second one (`reactionsDropped`).

```sql
-- MySQL 8
ALTER TABLE nowo_chat_reaction MODIFY emoji VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
-- MariaDB
ALTER TABLE nowo_chat_reaction MODIFY emoji VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL;
-- MySQL 5.7
ALTER TABLE nowo_chat_reaction MODIFY emoji VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
```

PostgreSQL and SQLite need nothing for the reactions.

PostgreSQL (byte-exact comparisons already, no collation):

```sql
CREATE TABLE nowo_chat_import (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, uuid VARCHAR(36) NOT NULL, state VARCHAR(16) NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, lease_owner VARCHAR(64) DEFAULT NULL, lease_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, counts JSON DEFAULT NULL, version INT DEFAULT 1 NOT NULL, scope_key VARCHAR(120) NOT NULL, source VARCHAR(32) NOT NULL, run_key VARCHAR(120) NOT NULL, label VARCHAR(120) DEFAULT NULL, started_by_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX uniq_nowo_chat_import_uuid ON nowo_chat_import (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_import_run ON nowo_chat_import (scope_key, source, run_key);
CREATE INDEX IDX_9A152D449740C9D5 ON nowo_chat_import (started_by_id);
CREATE TABLE nowo_chat_guest_author (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, uuid VARCHAR(36) NOT NULL, display_name VARCHAR(80) NOT NULL, erased_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, scope_key VARCHAR(120) NOT NULL, source VARCHAR(32) NOT NULL, external_id VARCHAR(191) NOT NULL, PRIMARY KEY (id));
CREATE UNIQUE INDEX uniq_nowo_chat_guest_author_uuid ON nowo_chat_guest_author (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_guest_author_ext ON nowo_chat_guest_author (scope_key, source, external_id);
CREATE TABLE nowo_chat_import_ref (id BIGINT GENERATED BY DEFAULT AS IDENTITY NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, scope_key VARCHAR(120) NOT NULL, kind VARCHAR(16) NOT NULL, container_id INT DEFAULT 0 NOT NULL, external_id VARCHAR(191) NOT NULL, target_id BIGINT NOT NULL, import_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX idx_nowo_chat_import_ref_target ON nowo_chat_import_ref (kind, target_id);
CREATE UNIQUE INDEX uniq_nowo_chat_import_ref ON nowo_chat_import_ref (scope_key, kind, container_id, external_id);
CREATE INDEX IDX_5A88A1CEB6A263D9 ON nowo_chat_import_ref (import_id);
CREATE TABLE nowo_chat_import_channel (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, state VARCHAR(16) NOT NULL, counts JSON DEFAULT NULL, last_external_id VARCHAR(191) DEFAULT NULL, newest_created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, sealed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, import_id INT NOT NULL, channel_id INT NOT NULL, PRIMARY KEY (id));
CREATE INDEX idx_nowo_chat_import_chan_channel ON nowo_chat_import_channel (channel_id);
CREATE UNIQUE INDEX uniq_nowo_chat_import_channel ON nowo_chat_import_channel (import_id, channel_id);
CREATE INDEX IDX_1DA157E8B6A263D9 ON nowo_chat_import_channel (import_id);
ALTER TABLE nowo_chat_import ADD CONSTRAINT FK_9A152D449740C9D5 FOREIGN KEY (started_by_id) REFERENCES <user> (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE nowo_chat_import_ref ADD CONSTRAINT FK_5A88A1CEB6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE nowo_chat_import_channel ADD CONSTRAINT FK_1DA157E8B6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE nowo_chat_import_channel ADD CONSTRAINT FK_1DA157E872F5A1AA FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE nowo_chat_message ADD guest_author_id INT DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CC36B0B57E FOREIGN KEY (guest_author_id) REFERENCES nowo_chat_guest_author (id) ON DELETE SET NULL NOT DEFERRABLE;
CREATE INDEX idx_nowo_chat_message_guest ON nowo_chat_message (guest_author_id);
ALTER TABLE nowo_chat_channel ADD import_state VARCHAR(16) DEFAULT NULL;
ALTER TABLE nowo_chat_conversation ADD import_floor_message_id INT DEFAULT NULL;
```

SQLite (the schema tool rebuilds `nowo_chat_message` to add the foreign key; this shorter form is equivalent):

```sql
CREATE TABLE nowo_chat_import (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, state VARCHAR(16) NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, lease_owner VARCHAR(64) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, counts CLOB DEFAULT NULL, version INTEGER DEFAULT 1 NOT NULL, scope_key VARCHAR(120) NOT NULL, source VARCHAR(32) NOT NULL, run_key VARCHAR(120) NOT NULL, label VARCHAR(120) DEFAULT NULL, started_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_9A152D449740C9D5 FOREIGN KEY (started_by_id) REFERENCES <user> (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE UNIQUE INDEX uniq_nowo_chat_import_uuid ON nowo_chat_import (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_import_run ON nowo_chat_import (scope_key, source, run_key);
CREATE INDEX IDX_9A152D449740C9D5 ON nowo_chat_import (started_by_id);
CREATE TABLE nowo_chat_guest_author (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, display_name VARCHAR(80) NOT NULL, erased_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, scope_key VARCHAR(120) NOT NULL, source VARCHAR(32) NOT NULL, external_id VARCHAR(191) NOT NULL);
CREATE UNIQUE INDEX uniq_nowo_chat_guest_author_uuid ON nowo_chat_guest_author (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_guest_author_ext ON nowo_chat_guest_author (scope_key, source, external_id);
CREATE TABLE nowo_chat_import_ref (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, created_at DATETIME NOT NULL, scope_key VARCHAR(120) NOT NULL, kind VARCHAR(16) NOT NULL, container_id INTEGER DEFAULT 0 NOT NULL, external_id VARCHAR(191) NOT NULL, target_id BIGINT NOT NULL, import_id INTEGER DEFAULT NULL, CONSTRAINT FK_5A88A1CEB6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_nowo_chat_import_ref_target ON nowo_chat_import_ref (kind, target_id);
CREATE UNIQUE INDEX uniq_nowo_chat_import_ref ON nowo_chat_import_ref (scope_key, kind, container_id, external_id);
CREATE INDEX IDX_5A88A1CEB6A263D9 ON nowo_chat_import_ref (import_id);
CREATE TABLE nowo_chat_import_channel (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, state VARCHAR(16) NOT NULL, counts CLOB DEFAULT NULL, last_external_id VARCHAR(191) DEFAULT NULL, newest_created_at DATETIME DEFAULT NULL, sealed_at DATETIME DEFAULT NULL, import_id INTEGER NOT NULL, channel_id INTEGER NOT NULL, CONSTRAINT FK_1DA157E8B6A263D9 FOREIGN KEY (import_id) REFERENCES nowo_chat_import (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_1DA157E872F5A1AA FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
CREATE INDEX idx_nowo_chat_import_chan_channel ON nowo_chat_import_channel (channel_id);
CREATE UNIQUE INDEX uniq_nowo_chat_import_channel ON nowo_chat_import_channel (import_id, channel_id);
CREATE INDEX IDX_1DA157E8B6A263D9 ON nowo_chat_import_channel (import_id);
ALTER TABLE nowo_chat_message ADD COLUMN guest_author_id INTEGER DEFAULT NULL REFERENCES nowo_chat_guest_author (id) ON DELETE SET NULL;
CREATE INDEX idx_nowo_chat_message_guest ON nowo_chat_message (guest_author_id);
ALTER TABLE nowo_chat_channel ADD COLUMN import_state VARCHAR(16) DEFAULT NULL;
ALTER TABLE nowo_chat_conversation ADD COLUMN import_floor_message_id INTEGER DEFAULT NULL;
```

With `doctrine.user_reference: id` or `string`, `nowo_chat_import.started_by_id` is a `string` reference
(`VARCHAR(64)`) without a foreign key and its index is `idx_nowo_chat_import_started_by`, as in the other ChatKit
tables.

To turn the import on:

1. Have `channels.enabled: true` (the import writes ChatKit-owned channels only).
2. Implement `Nowo\ChatKitBundle\Contract\ChatImportPolicyInterface` and set `import.enabled: true` and
   `import.policy` (the build fails without either). See USAGE, "Importing chat history".
3. If you listen to `ChatChannelChangedEvent`, expect the change `imported` (origin `import`, capacity `system`).
4. Clients: the web message JSON of imported rows gains `imported`, `importPlaceholder` and `authorGuest`; the client
   API (`/api/chat/v1`) gains only `placeholder: true` on a thread root whose original was not imported (empty `body`,
   no author: show your own text). Nothing changes for other rows. Group messages by author with care: imported
   guests have no uuid (compare `author.name` when it is null). `readUpTo` is never below the imported history.
   Translations: new keys `chat.import.*` (all 7 bundled languages).
5. If you implement `ChatImportInterface` or `ChatGuestAuthorsInterface` yourself, follow the contracts: ChatKit may add
   methods to them in minor versions (decorate ChatKit's services instead).

## To 2.24.0

From **2.23.x**. A minor release (spec 305). **No schema change.** Nothing changes until you configure the new port.

- New optional host port `Nowo\ChatKitBundle\Contract\ChatWebContextResolverInterface` and option
  `client_api.web_context_resolver` (service id; needs `client_api.context_policy`, which needs
  `client_api.principal_resolver` and `realtime_events: ids`). Answer the context the person chose in your header, or
  `null` for no filter. See [USAGE.md](USAGE.md#chatwebcontextresolverinterface-optional-224).
- With a context, the web lists are placed by your `ChatClientContextPolicyInterface::includes()` (ChatKit-owned
  channels by `ChatChannelPolicyInterface::contextOf()`). `includes()` then also receives web principals: token id
  `web`, scope `chat:read`, no bound context. If your policy reads the token id, accept `web`.
- `GET …/api/conversations` and `GET …/api/sidebar` gain `hiddenUnread` (`int`, or `null` without a context). Clients
  that read these answers strictly should accept the new key. With a context, `unreadTotal` counts only the listed
  conversations.
- `ChatChannelsInterface::channelRefsFor()` follows the person's web context while a main request is current; outside a
  request (console, Messenger) it is unchanged.
- `ChatSidebar::answer()` returns the sidebar together with `hiddenUnread`; `view()` is unchanged.

## To 2.23.0

From **2.22.x**. A minor release (spec 010). **No schema change** and no new configuration.

- `ChatChannelsInterface` gains `channelRefsFor(ChatUserInterface $user): list<ChatChannelRef>`. If you implement the
  interface yourself (instead of using ChatKit's service through it), add the method — better, decorate ChatKit's
  service: the interface is implemented by ChatKit and may gain methods in minor versions.
- `channelRefsFor()` and `channelsFor()` are for host code: they list every scope of the person, with no client
  context filter.
- Optional: a sidebar that lists the person's channels on every page load can switch from `channelsFor()` to
  `channelRefsFor()` (same channels, constant query count, no member count or permissions).

## To 2.22.0

From **2.21.x**. A minor release (host request CK-EXPLORE-SCOPES). **No schema change**, no new configuration key and
nothing changes until your channel policy implements one of the two new optional interfaces.

- **Explorable scopes (optional):** implement `ChatChannelExplorePolicyInterface::explorableScopesOf()` on your
  `channels.policy` service. Public channels outside these scopes are no longer listed in *Explore*, joined or opened by
  non-members (`404`); members keep them, because `scopesOf()` still decides membership.
- **Where channels may be public (optional):** implement `ChatChannelVisibilityPolicyInterface::allowsPublic()`. Creating
  a public channel or making one public where it says no answers `403 visibility_forbidden`; the import makes such
  channels private (`$actor` is `null` there) and prints "N made private". Channels that are already public stay public
  until someone changes them.
- **Clients:** `GET channels/scopes` gains `canCreatePublic`, the `channel` object gains `permissions.makePublic`; new
  error `403 visibility_forbidden`. The dock already honours both. `ChatChannelImporter::page()` rows gain
  `madePrivate`.
- **Unarchive:** a public channel of a scope where `allowsPublic()` now says no for the person comes back private when
  they unarchive it (a system line and a `visibility_changed` change). Other existing public channels stay public:
  make them private yourself if needed.
- **A failing port denies:** if `explorableScopesOf()` throws, nothing public is explorable; if `allowsPublic()` throws,
  only private channels are allowed (the import makes such channels private and goes on). Only the class names are
  logged. `allowsPublic()` must accept a `null` actor (the import).
- **Decorators / proxies** of your `channels.policy` service must implement and forward both optional interfaces;
  otherwise ChatKit does not see them and keeps the 2.21 behaviour.
- `ChatChannelsInterface::channelsOf($scope)` has no viewer and ignores explorable scopes: use it in host code only,
  never in a person-facing tool (use `explore()`).
- `ChatChannelExplorer`'s constructor no longer takes the voter (it is a service; only code that builds it by hand is
  affected).
- If you implement `ChatChannelsInterface` yourself, nothing changes (no new method).

## To 2.21.0

From **2.20.x**. A minor release (spec 010, *Explore channels* and join). **No schema change** (the 2.19 index
`(scope_key, visibility, archived_at)` serves Explore) and no new required configuration.

- With `channels.enabled`, the dock shows *Explore channels* next to *New message* (`?browse=channels` opens it), and
  the client API offers `GET channels` and `POST channels/{key|uuid}/join` (`me.features.channelExplore`, offered with
  `channelManagement`). Nothing changes while channels are off.
- `ChatChannelsInterface` gains `explore()` and `join()`. If you implement the interface yourself (instead of using
  ChatKit's service through it), add both methods.
- `nowo_chat.channel.join` now also asks `ChatAccessPolicyInterface::isReachable()`: a person you made unreachable can
  no longer join.
- **Hosts cannot veto a self-join.** Anyone whose `ChatChannelPolicyInterface::scopesOf()` holds a public channel's
  scope and who is reachable may join it; there is no per-channel host decision. If some people must not enter, make
  the channel private or narrow `scopesOf()`.
- `ChatChannelDiscoveryInterface::discoverable()` receives your own `nextCursor` back from the client: validate it,
  never read a scope, user or tenant from it, and put no secret in it.
- Optional: list your own channels in *Explore* with `ChatChannelDiscoveryInterface` and `channels.discovery_source`
  (read only; people join them in your application).
- Audit: a join dispatches `ChatChannelChangedEvent` (`joined`, with the origin) and, on the client API,
  `ChatClientApiWriteEvent` with the action `channel_join`. Map them if your audit log lists channel changes.

## To 2.20.1

From **2.20.0**. A patch release: no action is needed. `ChatAttachmentDownloadedEvent` and `ChatAttachmentScanOverdueEvent`
now implement `ChatImmediateEventInterface` (never held for the application's commit); listeners are unchanged.

## To 2.20.0

From **2.19.x**. A minor release (host application request CK-MCP-ORIGIN). **A schema change** (two nullable columns); nothing
else changes until you pass an origin, a conversation list, or turn `defer_side_effects_to_commit` on.

### Schema: `origin` and `edited_origin`

Run `php bin/console doctrine:migrations:diff` (or `doctrine:schema:update --dump-sql`) and apply it. The DDL it
produces, if you write the migration by hand (table name: yours if you renamed `nowo_chat_message`):

```sql
-- MySQL / MariaDB
ALTER TABLE nowo_chat_message ADD origin VARCHAR(32) DEFAULT NULL, ADD edited_origin VARCHAR(32) DEFAULT NULL;
-- PostgreSQL
ALTER TABLE nowo_chat_message ADD origin VARCHAR(32) DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD edited_origin VARCHAR(32) DEFAULT NULL;
-- SQLite
ALTER TABLE nowo_chat_message ADD COLUMN origin VARCHAR(32) DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD COLUMN edited_origin VARCHAR(32) DEFAULT NULL;
```

Both are nullable without a backfill: existing messages have no origin (typed by a person), and no index is needed.

### Writing through an agent (optional)

Type-hint the new interfaces where you want to pass an origin; the old ones are unchanged:

| Old (unchanged) | New in 2.20 (extends it) | Methods with `?string $origin = null` |
|---|---|---|
| `ChatServiceInterface` | `ChatServiceWithOriginInterface` | `send()`, `edit()` |
| `ChatMessagingInterface` | `ChatMessagingWithOriginInterface` | `send()`, `edit()` |
| `ChatMessageActionsInterface` | `ChatMessageActionsWithOriginInterface` | `replyInThread()` |

In 3.0 the argument moves into the parent interfaces and the `WithOrigin` interfaces become deprecated aliases. If you
**decorate** `ChatServiceInterface`, implement `ChatServiceWithOriginInterface` too and forward the origin:
`ChatMessaging` refuses (`LogicException`) an origin it cannot pass on rather than lose it. An origin outside
`^[a-z][a-z0-9_-]{0,31}$` is refused with `InvalidArgumentException('invalid_origin')` before any write. Never use it
for authorisation: it is whatever your code passed.

Labels: `nowo_chat_kit.profiles.<name>.origins.labels: { mcp: 'app.chat.via_assistant' }` (domain
`NowoChatKitBundle`); an origin without a label shows `chat.origin.agent`. If you override `page.html.twig` or
`_search_results.html.twig`, include `@NowoChatKitBundle/_origin_badge.html.twig` (`{origin: ...}`) where you want the
badge.

### Search narrowed to conversations (optional)

`ChatMessageSearch::query($text, ..., cursor: $cursor, conversationUuids: $allowed)`: `null` = every conversation the
reader may read (as before), `[]` = none, a list = only those (never more than the reader may read). Pass the same list
with the cursor of the next page. More than 1,000 uuids is refused (`too_many_conversations`).

### `defer_side_effects_to_commit` (optional, DBAL 4)

```yaml
nowo_chat_kit:
    profiles:
        default:
            defer_side_effects_to_commit: true
```

With it on, ChatKit's report events, realtime publishes and push / notification dispatch caused by a write inside
**your** open transaction wait for the outermost commit and are dropped on rollback. Check:

- Listeners of `Nowo\ChatKitBundle\Event\*` report events (sent, edited, mention, …) run **after** your commit, outside
  your transaction, when ChatKit wrote inside it. A listener that wrote rows in the same transaction now writes them in
  its own; make it idempotent. `ChatChannelOpeningEvent` and `ChatMessageForwardingEvent` (decisions) still run at once.
- A failing held listener is logged (`warning`, exception class only) and does not fail the request that already
  committed.
- Outside a transaction nothing changes. Effects run at the next safe point: the next ChatKit effect outside a
  transaction, the main request's `kernel.response`, `console.terminate`, or a handled / failed Messenger message. A
  long-running loop of your own that commits and never reaches one of these can call
  `Nowo\ChatKitBundle\Transaction\ChatAfterCommit::flush()` (internal service; public API in 3.0).
- Enabling it on DBAL 3 fails at container build (`AFTER_COMMIT_NEEDS_DBAL4`).

If you wrapped ChatKit's realtime or push ports in your own after-commit decorators (as the host application did), remove them when
you turn this on, or effects are held twice (harmless, but redundant).

## To 2.19.1

From **2.19.0**. A patch release: no configuration, schema or dependency change. Three answers of ChatKit-owned
channels change (audit ZKF); check them only if you call the channel routes or the `ChatChannelsInterface` facade:

- **A create replay can be `404`.** Replaying `POST channels` (web, client API v1) or `ChatChannelsInterface::create()`
  with the same `Idempotency-Key` answers `404 not_found` once the creator can no longer see the channel (removed from a
  private channel), instead of returning the channel.
- **`422 scope_required` on the client API names the context's scopes only, or becomes `403 create_forbidden`.** A
  bound token that sends no `scope` gets `scopes` of its own context; when none of them allows a create the answer is
  `403 create_forbidden`.
- **Settings of an archived channel are `409 archived`.** `PATCH channels/{uuid}` (and the web / MCP update) refuses an
  archived channel; unarchive it first.

A replayed `POST channels/{uuid}/members` now writes nothing and lists the rules there now as `unchanged`, and the
full page's conversations carry the `channel` block (it was null).

## To 2.19.0

From **2.18.x**. A minor release. **Nothing changes until you set `channels.enabled: true`**: no new required
configuration, no new dependency. **Two new tables** (create them before turning the feature on; Doctrine's schema
tool or `doctrine:migrations:diff` produce the same DDL).

MySQL 8 (`<user>` is your user table; MariaDB gets `utf8mb4_nopad_bin`, MySQL 5.7 `utf8mb4_bin` on the same four
columns, as `ChannelKeyCollationListener` does for `channel_key`):

```sql
CREATE TABLE nowo_chat_channel (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, name VARCHAR(60) NOT NULL, name_key VARCHAR(240) NOT NULL COLLATE `utf8mb4_0900_bin`, description VARCHAR(250) DEFAULT NULL, visibility VARCHAR(16) NOT NULL, archived_at DATETIME DEFAULT NULL, archived_by_moderator TINYINT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, version INT DEFAULT 1 NOT NULL, scope_key VARCHAR(120) NOT NULL COLLATE `utf8mb4_0900_bin`, conversation_id INT NOT NULL, archived_by_id INT DEFAULT NULL, created_by_id INT DEFAULT NULL, INDEX idx_nowo_chat_channel_explore (scope_key, visibility, archived_at), UNIQUE INDEX uniq_nowo_chat_channel_uuid (uuid), UNIQUE INDEX uniq_nowo_chat_channel_conversation (conversation_id), UNIQUE INDEX uniq_nowo_chat_channel_name (scope_key, name_key), INDEX IDX_B0493CF477BE2925 (archived_by_id), INDEX IDX_B0493CF4B03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
CREATE TABLE nowo_chat_channel_rule (id INT AUTO_INCREMENT NOT NULL, uuid VARCHAR(36) NOT NULL, kind VARCHAR(16) NOT NULL, group_type VARCHAR(32) DEFAULT NULL COLLATE `utf8mb4_0900_bin`, group_id VARCHAR(120) DEFAULT NULL COLLATE `utf8mb4_0900_bin`, role VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, channel_id INT NOT NULL, user_id INT DEFAULT NULL, added_by_id INT DEFAULT NULL, INDEX idx_nowo_chat_channel_rule_member (user_id), INDEX idx_nowo_chat_channel_rule_group (group_type, group_id), UNIQUE INDEX uniq_nowo_chat_channel_rule_uuid (uuid), UNIQUE INDEX uniq_nowo_chat_channel_rule_user (channel_id, user_id), UNIQUE INDEX uniq_nowo_chat_channel_rule_group (channel_id, group_type, group_id), INDEX IDX_873A75A472F5A1AA (channel_id), INDEX IDX_873A75A455B127A4 (added_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF49AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF477BE2925 FOREIGN KEY (archived_by_id) REFERENCES <user> (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF4B03A8386 FOREIGN KEY (created_by_id) REFERENCES <user> (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A472F5A1AA FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A4A76ED395 FOREIGN KEY (user_id) REFERENCES <user> (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A455B127A4 FOREIGN KEY (added_by_id) REFERENCES <user> (id) ON DELETE SET NULL;
```

PostgreSQL (byte-exact comparisons already, no collation):

```sql
CREATE TABLE nowo_chat_channel (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, uuid VARCHAR(36) NOT NULL, name VARCHAR(60) NOT NULL, name_key VARCHAR(240) NOT NULL, description VARCHAR(250) DEFAULT NULL, visibility VARCHAR(16) NOT NULL, archived_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, archived_by_moderator BOOLEAN DEFAULT false NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, version INT DEFAULT 1 NOT NULL, scope_key VARCHAR(120) NOT NULL, conversation_id INT NOT NULL, archived_by_id INT DEFAULT NULL, created_by_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX idx_nowo_chat_channel_explore ON nowo_chat_channel (scope_key, visibility, archived_at);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_uuid ON nowo_chat_channel (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_conversation ON nowo_chat_channel (conversation_id);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_name ON nowo_chat_channel (scope_key, name_key);
CREATE INDEX IDX_B0493CF477BE2925 ON nowo_chat_channel (archived_by_id);
CREATE INDEX IDX_B0493CF4B03A8386 ON nowo_chat_channel (created_by_id);
CREATE TABLE nowo_chat_channel_rule (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, uuid VARCHAR(36) NOT NULL, kind VARCHAR(16) NOT NULL, group_type VARCHAR(32) DEFAULT NULL, group_id VARCHAR(120) DEFAULT NULL, role VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, channel_id INT NOT NULL, user_id INT DEFAULT NULL, added_by_id INT DEFAULT NULL, PRIMARY KEY (id));
CREATE INDEX idx_nowo_chat_channel_rule_member ON nowo_chat_channel_rule (user_id);
CREATE INDEX idx_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (group_type, group_id);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_uuid ON nowo_chat_channel_rule (uuid);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_user ON nowo_chat_channel_rule (channel_id, user_id);
CREATE UNIQUE INDEX uniq_nowo_chat_channel_rule_group ON nowo_chat_channel_rule (channel_id, group_type, group_id);
CREATE INDEX IDX_873A75A472F5A1AA ON nowo_chat_channel_rule (channel_id);
CREATE INDEX IDX_873A75A455B127A4 ON nowo_chat_channel_rule (added_by_id);
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF49AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF477BE2925 FOREIGN KEY (archived_by_id) REFERENCES <user> (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE nowo_chat_channel ADD CONSTRAINT FK_B0493CF4B03A8386 FOREIGN KEY (created_by_id) REFERENCES <user> (id) ON DELETE SET NULL NOT DEFERRABLE;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A472F5A1AA FOREIGN KEY (channel_id) REFERENCES nowo_chat_channel (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A4A76ED395 FOREIGN KEY (user_id) REFERENCES <user> (id) ON DELETE CASCADE NOT DEFERRABLE;
ALTER TABLE nowo_chat_channel_rule ADD CONSTRAINT FK_873A75A455B127A4 FOREIGN KEY (added_by_id) REFERENCES <user> (id) ON DELETE SET NULL NOT DEFERRABLE;
```

With `doctrine.user_reference: id` or `string` the four user columns (`archived_by_id`, `created_by_id`, `user_id`,
`added_by_id`) are `string` references (`VARCHAR(64)`) without foreign keys, as in the other ChatKit tables (run the schema tool or
`doctrine:migrations:diff` to get them). With a `doctrine.table_name_prefix` the table names change like every other
ChatKit name.

To turn the feature on:

1. Implement `Nowo\ChatKitBundle\Contract\ChatChannelPolicyInterface` (and optionally `ChatGroupSourceInterface`),
   then set `channels.enabled: true`, `channels.policy` (required: the build fails without it) and
   `channels.group_source`. Pick `channels.key_prefix` once (the host application: `channel:`, to keep its keys on import); never
   let your `ChatChannelSourceInterface` answer keys with that prefix (ChatKit ignores and logs them).
2. Optionally move your own channels in: implement `ChatChannelImportSourceInterface`, set `channels.import_source`,
   run `bin/console nowo:chat:channels:import --dry-run`, then without `--dry-run` (idempotent; refused or taken names
   are imported with `-2`, `-3` … and listed as `renamed`).
3. If you listen to `ChatChannelOpeningEvent`, its `$origin` (2.18.1: `open`, `list`) gains `create` and `import`
   for ChatKit-owned channels: for example, do not count `import` (or `list`) against a creation quota.
4. Translations: new keys `chat.channel_line.*`, `chat.system_line_unknown` and the `chat.channel_*` dialog strings (all
   7 bundled languages). A system line whose key your application does not translate shows `chat.system_line_unknown`.

## To 2.18.1

From **2.18.0**. A patch release. **No migration**, no new dependency, no configuration.

- **Channels show before their first message.** The conversation lists (web page and dock, JSON API, client API `GET
  conversations`, `ChatQueryInterface::conversationsFor()`) now create the conversation row of every channel
  `channelsFor()` offers and `canUse()` allows, so lists (and tests of yours that count or index them) also hold the
  user's empty channels, with `unread` 0 and `lastMessage` null, ordered by creation time. **One-time effect after the
  upgrade:** the first list of each person backfills their existing empty channels "now", so those channels show at the
  top of that list once; they move down as soon as other conversations get newer messages. "Close all read" never
  closes a channel nobody has written in yet. `ChatChannelOpeningEvent` therefore also runs on a list, with the viewer as its
  user: a `deny()` there leaves the channel out of that list without an error, and the next list asks again. **For
  listeners:** the event now has `$origin` (`ChatChannelOpeningEvent::ORIGIN_OPEN` = `open`, someone opens the channel;
  `ORIGIN_LIST` = `list`, a list is read; `create` / `import` are reserved for 2.19). A listener that counts, charges or
  limits channels (a plan quota) **must check `$origin`**: on `list` nobody asked for the channel, the event may come
  for up to 100 channels in one list and again on every list for a channel you keep denying, so do not take locks or
  charge there (return early, or deny without side effects). Count conversation rows, not events.
- **Opt-out.** `channels.create_on_list: false` (env-only, per profile) restores the 2.18.0 behaviour: a list writes
  nothing, and a channel without a conversation row shows once someone opens it.
- **Client API `webUrl`.** A URL with a backslash, a Unicode control / format / separator character or a non-ASCII host
  is now dropped (`webUrl: null`): return internationalised hosts in punycode.
- **Card batch handlers.** `ChatCardActionBatchHandlerInterface::allowedActions()` is documented as
  `array<array-key, list<string>>` (decimal card ids are int keys, as PHP always made them): if PHPStan checks your
  implementation, widen its `@param` the same way.
- **Full-page chat.** `/chat/{uuid}?focus=composer` focuses the composer (e.g. redirect there after creating a channel).

## To 2.18.0

From **2.17.0**. A minor release (audit ZJS follow-ups and small client API v1 items for the desktop client). **No
migration**, no new dependency, no configuration. Everything new is optional.

- **Client API v1** responses gain fields; strict generated clients must accept them: `webUrl` on conversation rows,
  message rows, `thread` summaries and `GET …/thread`; `deletedReason` (`author` | `moderator` | `null`) on message rows
  and on `lastMessage`. `webUrl` stays `null` until you alias
  `Nowo\ChatKitBundle\Contract\ChatWebUrlResolverInterface` to your resolver (return an absolute `http(s)` URL or
  `null`; build it without a query, it runs once per item of a response).
- **Client API v1 close / reopen.** New write route `POST|DELETE conversations/{uuid}/close` (the web UI's per-viewer
  archive), `me.features.close`, `GET conversations?closed=1`. `ChatClientApiWriteEvent` listeners may now see the
  actions `close` and `reopen`.
- **Card handlers.** Nothing to do. To ask permissions once per batch instead of once per action, implement
  `ChatCardActionBatchHandlerInterface::allowedActions()` next to `isAllowed()` (both must agree: the routes still call
  `isAllowed()`).
- **Dock.** If you script the card "More" menu: the menu list now has `aria-labelledby` (the trigger gets an id
  `nowo-chat-card-more-N` when it has none) instead of `aria-label`, and a `select` opened from the menu is inserted
  after the menu (`[data-card-menu]`), not right after **More**. The thread panel takes an optional `cardActions` option
  (the dock passes it when card actions are on).

## To 2.17.0

From **2.16.1**. A minor release (host application spec 275 FR-017). **No migration**, no new dependency, no configuration.

- A card now keeps up to **5** actions (was 3). If your `render()` listed more than 3 and relied on the cut, the 4th
  and 5th now show (in the dock's **More** menu, and in client API `card.actions`): list only what each reader may use.
- `post` / `select` actions your `ChatCardActionHandlerInterface::isAllowed()` refuses for a reader are no longer
  rendered (before, they showed and the click answered `403`). `isAllowed()` now also runs while rendering, once per
  handled action, card and reader: keep it cheap and side-effect free.
- The card markup gained `data-card-slot` on each action, a **More** button (`data-card-more`) and its menu
  (`data-card-menu`). If you style or script card actions, target `.nowo-chat-card__actions > .nowo-chat-card__action`
  for the inline ones. Two new translation keys: `chat.card_more`, `chat.card_more_actions`.

## To 2.16.0

From **2.15.2**. A minor release (host application spec 275: bot cards, thread replies and card actions). **No migration**: a
bot card is a message row with the new `kind` value `card` (the column is a `varchar(16)`) and the bot snapshot and card
revision in the existing JSON `meta` column. No new dependency; nothing changes until you configure `bots` or register
a card action handler.

**New (opt-in):**

- `bots` profile node (see CONFIGURATION, *Bots*), `ChatBotCardsInterface` (post a card as a bot, optionally as a
  thread reply; update it in place), `ChatBotIdentityProviderInterface` (name the bot per conversation),
  `ChatCardActionHandlerInterface` with `ChatCardAction::post()` / `ChatCardAction::select()` (see USAGE, *Bot cards
  and card actions*).
- Two dock routes `…/cards/{type}/{id}/actions/{action}` (POST) and `…/actions/{action}/options` (GET) under the
  existing `/chat/api` prefix and firewall.

**Check if you rely on these:**

- `ChatCardActionKind` has two new cases, `Post` and `Select`. A `match` over the enum without a default arm needs
  them (only if you match on the kind yourself).
- `ChatMessageView` has two new trailing constructor arguments (`botKey`, `cardRevision`, with defaults) and the
  message JSON of the dock and the client API gains `authorBot` / `author.botKey` and `cardRevision` on bot cards only;
  `author.bot` is also true for bot cards. Clients that switch on `kind` should treat the new `card` like a text
  message without author.
- Card types listed in a bot's `card_types` are refused to people (`card_not_allowed`), even when `canShare()` allows
  them, and show as the neutral chip in people's messages stored earlier.
- **Automatic replies cannot hold typed cards any more** (`POST /chat/api/auto-reply` answers `422
  card_not_allowed`). A reply saved earlier with a card is skipped when the author may not share it in the
  conversation; ask such people to save their text again.
- Rebuilt dock assets (`public/js/nowo-chat.js`, `public/css/nowo-chat.css`): run `assets:install` if you copy them.

## To 2.15.0

From **2.14.1**. A minor release (REQ-RUNTIME-004 wave 1 completed, the desktop client requests for the unfurl client API,
reply files in the web thread panel). No schema change, no new dependency, no configuration change needed.

**Client API (behaviour changes, check your clients):**

- **`GET conversations/{uuid}/unfurls` with more than 50 message uuids answers `400 too_many_messages`.** Before, the
  uuids after the 50th were silently ignored. Split longer lists into calls of at most 50 distinct uuids (repeats count
  once). A non-member still gets the uniform 404 first.
- **`DELETE conversations/{uuid}/messages/{messageUuid}/unfurls` with the client API's writes off answers `403
  feature_disabled` to a member of the conversation** instead of 404 (the caller is identified with any read token).
  Anybody else, and an unknown conversation, still get 404. Read `me.features.unfurlRemove` (new) to show or hide
  *Remove preview* instead of probing.
- **The unfurls answer has a new `states` object** next to `unfurls`: per message, `{url, status}` for each link that
  may get a card, `status` `ready`, `pending` or `none` (terminal) with `reason` `refused` or `removed`. Stop polling a
  message once no link is `pending`. Clients that read only `unfurls` are not affected; a client that compared the
  whole body (`{"unfurls":{}}`) must accept the new key. Cards in `unfurls` now follow the text order of the links.

**Runtime settings (only if you use `runtime_settings.source: instance_settings` or your own provider):**

- **New Instance Settings fields** in the `chat_kit` section: `push_preview` (`on` / `off`), `push_payload` (`full` /
  `ids`) and 23 numbers (`presence_ttl`, `max_pins`, `auto_away_minutes`, `attachments_*`, `links_max_pinned`,
  `unfurls_max_per_message`, `search_*`, `message_menu_*`; full list in
  [CONFIGURATION](CONFIGURATION.md#settings-table)). They start empty, so the configuration keeps applying until an
  administrator saves a value; a saved value applies to the next use without a cache clear or a worker restart. Ranges
  are the configuration's; open-ended options are capped for stored values (`presence_ttl` ≤ 86400 s, `max_pins` ≤
  1000, `auto_away_minutes` ≤ 1440, `attachments_scan_alert_after_seconds` ≤ 86400, `message_menu_save_max_per_user`
  1..100000: a stored 0 would lift the cap, so "unlimited" stays configuration-only). The section's access is Instance Settings' own (see CONFIGURATION, "Who can edit the `chat_kit` section").
- **A host provider** (alias of `ChatKitConfigProviderInterface`) needs no change: a number, limit or push option it
  leaves out of its `ChatKitConfig` is now the **configured** value (the bundle's guard of the port overlays your answer
  on the configured settings, audit ZFV-M1), never the bundle default; this also applies to the 2.14 numbers
  (support windows, automatic reply, digest, draft TTL), which fell back to the bundle defaults before. Only the values
  you pass win. Building from `ConfiguredChatKitConfigProvider::current()->with(...)` stays the clearest way (see
  USAGE). Links (`pushUrl`, `pushIcon`, `channelsUrl`) keep their 2.14 rules.
- **`ChatKitSettings::SETTINGS`** lists the 25 settings as runtime keys (`env_only: false`), keyed by their Instance
  Settings field name (`attachments_max_bytes`, `search_page_size`, …) instead of the configuration path; the
  `runtime_planned` marker is gone. Update a settings screen or seed that read them by the old keys.
- **Env values that are not integers** (for example `%env(PRESENCE_TTL)%` without `int:` holding `"abc"`) give the
  documented default; a numeric string (sign and leading zeros allowed, `"07"` is 7) is used as its integer. Values outside the configuration's range given through
  `%env()%` (not validated at build time) are clamped at run time.
- **Code that builds the services itself:** every consumer takes a new optional last argument
  `?ChatKitConfigProviderInterface $runtimeSettings` (autowired by the bundle; without it the constructor values apply,
  as in 2.14): `ChatPresence`, `ChatService`, `ChatLinks`, `ChatLinkUnfurls`, `ChatReadTimes`, `ChatMessageActions`,
  `ChatMenuOptions`, `ChatMessageSearch`, `ChatAttachmentOptions` (read through the new `now()`). The public properties
  of `ChatAttachmentOptions` keep the configured values.

**Web UI:** the thread panel shows the files of the root and of each reply (a files-only reply no longer shows as an
empty bubble). The built `nowo-chat.js` changed: clear your asset cache if you copy it. While threads are off, reply
files stay in the Files tab (documented, audit ZFP-I4).

## To 2.14.1

From **2.14.0**. A patch release: no schema change, no configuration change.

- **Client API thread replies with `attachments`.** A thread reply's `attachments` used to be accepted and silently
  dropped (2.7.0 to 2.14.0). The files are now attached, with the same checks as on send, so a client that sent files on
  a reply now gets them in the reply, or a refusal it did not get before: `422 attachment_invalid` (someone else's,
  already sent, blocked or removed file, or a malformed list), `409 attachment_not_ready` (still scanning), `422
  too_many_attachments`, `403 attachments_not_allowed`. Nothing to change for clients that send no files on replies.
- **Idempotency.** A replayed reply with files must carry the same files; a reply without files keeps the 2.14.0 hash.
  A reply sent with files on 2.14.0 (files dropped) and retried with the same `Idempotency-Key` within 24 h now gets
  `422 idempotency_mismatch` instead of a replay: retry with a new key (audit ZFP-I3).
- **Web thread panel.** It does not show reply files yet, so a files-only reply (sent through the client API) shows as
  an empty bubble on the web; the files are in the Files tab. Planned for 2.15 (audit ZFP-I2).
- **Code building `ChatThreads` itself** may pass the new optional last constructor argument `?ChatAttachments`
  (autowired by the bundle); without it a reply with files is refused (`attachment_invalid`).

## To 2.14.0

From **2.13.0**. A minor release (REQ-RUNTIME-004 wave 1): nothing to do unless you want the new runtime settings. No
schema change, no new required dependency, every default unchanged.

- **Nothing configured: nothing changes.** `runtime_settings.source` defaults to `config`, the bundle configuration
  and env, as in 2.13.
- **Serve the settings from the database (optional).** `composer require nowo-tech/instance-settings-bundle:^1.25`,
  register `NowoInstanceSettingsBundle`, and set:

  ```yaml
  nowo_chat_kit:
      runtime_settings:
          source: instance_settings
          allowed_hosts: ['cdn.example.com']   # only if a stored push_icon / push_url is an https URL
  ```

  The `chat_kit` section then appears in the Instance Settings screen. Empty fields keep your configuration. Without the
  bundle registered the build fails with a message saying so. Or alias
  `Nowo\ChatKitBundle\Settings\ChatKitConfigProviderInterface` to your own provider.
- **Retention.** The default `RetentionPolicyProviderInterface` service is now
  `Nowo\ChatKitBundle\Settings\ChatKitConfigRetentionPolicyProvider` (it answers null unless a settings source sets
  `chat_kit.retention_days`). Your own alias of `RetentionPolicyProviderInterface` and `runtime.retention_days` keep
  working and keep priority. A test asserting the old default id (`NullRetentionPolicyProvider`) must be updated; the
  class still exists.
- **Behaviour change of a faulty retention provider.** A `RetentionPolicyProviderInterface` answering 0 or a negative
  number now stops `nowo:chat:purge` (exit 1, nothing deleted) and empties the message search, instead of falling back
  to `retention_days` with a warning. Make your provider return null for "use the configured value".
- **Constructors.** `ChatSupportPolicy`, `ChatAutoReplier`, `ChatDigestScheduler`, `ChatDigestDispatcher`,
  `ChatPushDispatcher`, `ChatDockExtension` and `ChatAttachmentsSweepCommand` take an optional last argument
  `?ChatKitConfigProviderInterface` (autowired by the bundle). Code that builds them itself keeps the 2.13 behaviour
  (the scalar arguments) when it does not pass it.
- **Client API links route.** `GET conversations/{uuid}/links` now follows `attachments.files_tab` also while
  attachments are off (before, it answered unless attachments were on with `files_tab: false`). With the default
  `files_tab: true` nothing changes. Native clients can read the new `me.features.links` instead of probing.
- **Rate limits** (`limits.*`, `client_api.limits.*`, `attachments.limits.*`) stay compile-time: change them in the
  configuration and rebuild. Attachment sizes, search sizes and the other numbers marked "runtime planned for 2.15" in
  the settings table also stay compile-time in 2.14.

## To 2.12.0

From **2.11.0**. Every addition is off or neutral by default; one schema change.

- **Schema.** A new table `nowo_chat_message_unfurl` (link cards, with `doctrine.table_prefix`). Generate and run a
  migration (or `doctrine:schema:update`) for ChatKit's manager even if you leave unfurls off.
- **Client API request id.** If you register nowo-tech/correlation-contract's
  `Nowo\CorrelationContract\CorrelationIdProviderInterface` service (`composer require nowo-tech/correlation-contract:^0.1`),
  `X-Request-Id` and `request_id` become your correlation id; a client's own `X-Request-Id` is then ignored.
- **Attachment downloads** now always answer `Cache-Control: private, no-store` and `Referrer-Policy: no-referrer`
  (previously StorageKit's private max-age). Nothing to change unless you cached downloads on purpose.
- **Your own storage (optional).** Implement `Nowo\ChatKitBundle\Contract\ChatAttachmentStorageInterface` and set
  `attachments.storage: <service id>`; with it StorageKit is not required. Files already stored through StorageKit keep
  their StorageKit uuid as storage key: switch storages only for a new installation or after moving the bytes and keys.
  The scope resolver's target is passed to `put()`. `deliver()` returns a `Model\ChatFileDelivery`
  (`redirect()`, `stream()` or `partial()`), never an HTTP response; `open()` builds its stream with
  `ChatFileStream::fromResource()`.
- **Previews.** On by default for images (`attachments.previews.builtin_images: true`): set it to `false` to keep 2.11's
  file cards. For PDF / text / office previews implement `ChatAttachmentPreviewProviderInterface` (its `render()` returns a
  `Model\ChatPreviewDocument`: `html()` or `image()`) and set `attachments.previews.provider`. If your firewall or CSP lists ChatKit's paths one by one, add
  `<prefix>/api/attachments/previews` and the `preview` variant of `<prefix>/files/{uuid}/{variant}`; your page CSP must
  allow same-origin frames (`frame-src 'self'`) for framed previews.
- **Files and links tab** (`attachments.files_tab: true`): new routes `<prefix>/api/conversations/{uuid}/files` and, on
  the client API, `conversations/{uuid}/files` and `/links`. Set `files_tab: false` to hide it.
- **Link unfurls** (`unfurls.enabled: false`): to turn them on implement `ChatLinkUnfurlFetcherInterface` over your
  outbound URL guard, set `unfurls.fetcher`, and route `Nowo\ChatKitBundle\Unfurl\Message\UnfurlChatMessageLinks` to an
  asynchronous Messenger transport. Image URLs must be root-relative paths of your image proxy.
- **Client API `me.features`** gains `previews`, `filesTab` and `unfurls`. Rebuild `nowo-chat.js` if you build your own
  copy.

## To 2.11.0

From **2.10.0**. Nothing to change: every addition is off or neutral by default.

- **Notification previews.** `GET <prefix>/chat/v1/notifications/preview/{messageUuid}` is a new client API route
  (scope `chat:read`); it comes with the existing `nowo_chat_kit_client_api` route import. To cap what a preview shows
  (for example per organization), alias `Nowo\ChatKitBundle\Contract\ChatNotificationPreviewPolicyInterface` to your
  implementation; the default has no maximum. Budget: `client_api.limits.previews_per_person_per_minute` (60).
- **Desktop heartbeat.** `POST <prefix>/chat/v1/presence/desktop` records, per person and context, whether a desktop
  client can show chat notifications. It is kept in `presence_cache_pool` (a PSR-6 pool service id; default your
  `cache_pool`): point it at a pool every worker, Messenger consumer and replica shares (Redis), or alias
  `Nowo\ChatKitBundle\Contract\ChatDesktopPresenceInterface` to your own store. Budget:
  `client_api.limits.presence_per_token_per_minute` (5; a `false` is never counted). If your firewall lists the client
  API paths one by one, add both new paths.
- **Web Push.** `push_desktop_dedupe: true` skips ChatKit's Web Push for a person whose desktop client shows
  notifications; with contexts, alias `Nowo\ChatKitBundle\Contract\ChatConversationContextInterface` so each
  conversation is asked with its own context (without it only a heartbeat without a context counts). `push_payload: ids`
  sends exactly `{v, kind, id, url, tag}`: your `ChatPushSenderInterface` then receives an integer `v` (the payload
  callback is documented as `array<string, int|string>`), and your service worker fetches the text (for example
  through `ChatNotificationPreviewsInterface::preview()`).
- **Client API errors** carry `request_id` and every client API answer an `X-Request-Id` header. A client that compares
  error bodies exactly ignores the new key.

## To 2.10.0

**Search modal.** The `search-dialog` template is gone from the dock markup: a host that overrides the block `nowo_chat_template_search_dialog`
overrides `_search_dialog.html.twig` instead (variable `form`, the FormKit `ChatMessageSearchType` view); a host that builds its own dock
config adds `endpoints.searchDialog` (`/chat/search/dialog`) next to `searchResults` and `searchPage`, or the header button opens the search page.
Rebuild `nowo-chat.js` if you build your own copy.

## To 2.9.0

From **2.8.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **2.8.x**, no code change is required: a resolver that never throws behaves as in 2.8 (a disabled or anonymised
account, `null` from the resolver or `ChatAccessPolicyInterface::isReachable()` false, still answers
`401 invalid_token`, and the client signs out).

New, optional: a **permission lost after pairing** (valid token, active account, but the person may not use the chat
now) can be answered `403 module_forbidden` instead of `401`. Throw
`Nowo\ChatKitBundle\ClientApi\ChatModuleForbiddenException` from `ChatClientPrincipalResolverInterface::resolve()`
(only after the token validated):

```php
use Nowo\ChatKitBundle\ClientApi\ChatModuleForbiddenException;

// The token id (never the token) keys ChatKit's per-token budget and the audit event; both arguments are optional.
throw new ChatModuleForbiddenException($tokenId, $user->getChatPublicId());
```

The client API then answers `403 {"ok": false, "error": "module_forbidden", "message": "Chat is not available for this
account.", "module": "chat"}` (no `WWW-Authenticate`, `Cache-Control: no-store, private`) on every route, realtime
included, and dispatches `ChatClientApiDeniedEvent` with reason `module_forbidden`. Clients must handle it: refresh
what the person may use, hide the chat, keep the token. `POST logout` still revokes such a token (204), so it does not work again when the chat reopens; pass the ids to get
the logout budget and `ChatClientLoggedOutEvent`.

**The host application (TimeTrack `ClientFamilyTokenAuthenticator` as the resolver, audit ZDF-I1):** map TimeTrack's
`module_forbidden` refusal for the `chat` family (`ClientFamilyAuthentication::$error === 'module_forbidden'`, the
capabilities provider denies `chat`) to this exception instead of returning `null`, as `rate_limited` is already mapped
to a 429. TimeTrack's refusal carries no principal, so throw it without ids (`new ChatModuleForbiddenException()`);
TimeTrack already spent its own per-token budget. Keep returning `null` for every other refusal (unknown, expired,
revoked, another family, inactive account). Add a functional test "chat token, provider says chat false → 403
`module_forbidden`, token kept".

The per-token budget now runs before the account check (audit ZDF-L1): a valid token refused as `account_inactive`
spends one request of `per_token_per_minute`.

## To 2.8.0

From **2.7.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target **2.8.0** (minor, nothing to change):

```bash
composer update nowo-tech/chat-kit-bundle
```

- No schema change, no configuration change, no API change.
- New: `Nowo\ChatKitBundle\Contract\ChatCardUpdatesInterface::changed(string $type, string $id, string
  $conversationUuid): int`. Call it **after your commit** when the item behind a typed card changes, so open clients
  render the card again (see [USAGE](USAGE.md#card-updates-28)). Stop calling the private `ChatNotifier` service or
  `ChatMessageRepository` for that: they carry no BC promise.
- **The host application (spec 260 T002 / T005):** after the call aggregate commits *Call ended*, call
  `changed('<call card type>', $callPublicId, $conversationUuid)`; the call card provider's `render()` answers the new
  state. the desktop client needs nothing new: it already re-reads a message on `message_updated`.

## To 2.7.0

From **2.6.x** (minor, nothing to change unless you opt in):

```bash
composer update nowo-tech/chat-kit-bundle
```

- **One new table, created even while attachments are off.** `nowo_chat_attachment` is part of the mapping: run
  `php bin/console doctrine:migrations:diff` (or `doctrine:schema:update --dump-sql`) and apply it; until then
  `doctrine:schema:validate` reports it. With `doctrine.table_name_prefix` / `table_prefix` the names follow your
  prefix. No existing table changes. The SQL (default names; the `uploader_id` type follows your user id, and in
  `doctrine.user_reference: id|string` it is a `VARCHAR(64)` with no foreign key):

  ```sql
  -- MySQL 8.4 / MariaDB 11.4
  CREATE TABLE nowo_chat_attachment (id INT AUTO_INCREMENT NOT NULL, conversation_uuid VARCHAR(36) NOT NULL, state VARCHAR(12) NOT NULL, state_token VARCHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, scan_attempts SMALLINT DEFAULT 0 NOT NULL, scan_engine VARCHAR(64) DEFAULT NULL, scan_signature VARCHAR(120) DEFAULT NULL, scanned_at DATETIME DEFAULT NULL, position SMALLINT DEFAULT 0 NOT NULL, attached_at DATETIME DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, objects_removed_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, storage_uuid VARCHAR(36) NOT NULL, name VARCHAR(255) NOT NULL, extension VARCHAR(16) NOT NULL, media_type VARCHAR(127) NOT NULL, kind VARCHAR(16) NOT NULL, size_bytes BIGINT NOT NULL, sha256 VARCHAR(64) NOT NULL, idempotency_key VARCHAR(80) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, uuid VARCHAR(36) NOT NULL, message_id INT DEFAULT NULL, conversation_id INT DEFAULT NULL, uploader_id INT DEFAULT NULL, INDEX idx_nowo_chat_attachment_msg (message_id, position), INDEX idx_nowo_chat_attachment_pending (state, lease_until), INDEX idx_nowo_chat_attachment_drafts (uploader_id, state, message_id), INDEX idx_nowo_chat_attachment_conv (conversation_id, state, id), INDEX idx_nowo_chat_attachment_created (created_at), UNIQUE INDEX uniq_nowo_chat_attachment_uuid (uuid), UNIQUE INDEX uniq_nowo_chat_attachment_idem (uploader_id, idempotency_key), INDEX IDX_A3D5E656537A1329 (message_id), INDEX IDX_A3D5E6569AC0396 (conversation_id), INDEX IDX_A3D5E65616678C77 (uploader_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E656537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE SET NULL;
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E6569AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE SET NULL;
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E65616678C77 FOREIGN KEY (uploader_id) REFERENCES <your user table> (id) ON DELETE SET NULL;

  -- PostgreSQL 16
  CREATE TABLE nowo_chat_attachment (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, conversation_uuid VARCHAR(36) NOT NULL, state VARCHAR(12) NOT NULL, state_token VARCHAR(32) DEFAULT NULL, lease_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, scan_attempts SMALLINT DEFAULT 0 NOT NULL, scan_engine VARCHAR(64) DEFAULT NULL, scan_signature VARCHAR(120) DEFAULT NULL, scanned_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, position SMALLINT DEFAULT 0 NOT NULL, attached_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, objects_removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, storage_uuid VARCHAR(36) NOT NULL, name VARCHAR(255) NOT NULL, extension VARCHAR(16) NOT NULL, media_type VARCHAR(127) NOT NULL, kind VARCHAR(16) NOT NULL, size_bytes BIGINT NOT NULL, sha256 VARCHAR(64) NOT NULL, idempotency_key VARCHAR(80) DEFAULT NULL, request_hash VARCHAR(64) DEFAULT NULL, uuid VARCHAR(36) NOT NULL, message_id INT DEFAULT NULL, conversation_id INT DEFAULT NULL, uploader_id INT DEFAULT NULL, PRIMARY KEY (id));
  CREATE INDEX idx_nowo_chat_attachment_msg ON nowo_chat_attachment (message_id, position);
  CREATE INDEX idx_nowo_chat_attachment_pending ON nowo_chat_attachment (state, lease_until);
  CREATE INDEX idx_nowo_chat_attachment_drafts ON nowo_chat_attachment (uploader_id, state, message_id);
  CREATE INDEX idx_nowo_chat_attachment_conv ON nowo_chat_attachment (conversation_id, state, id);
  CREATE INDEX idx_nowo_chat_attachment_created ON nowo_chat_attachment (created_at);
  CREATE UNIQUE INDEX uniq_nowo_chat_attachment_uuid ON nowo_chat_attachment (uuid);
  CREATE UNIQUE INDEX uniq_nowo_chat_attachment_idem ON nowo_chat_attachment (uploader_id, idempotency_key);
  CREATE INDEX IDX_A3D5E656537A1329 ON nowo_chat_attachment (message_id);
  CREATE INDEX IDX_A3D5E6569AC0396 ON nowo_chat_attachment (conversation_id);
  CREATE INDEX IDX_A3D5E65616678C77 ON nowo_chat_attachment (uploader_id);
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E656537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE SET NULL NOT DEFERRABLE;
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E6569AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE SET NULL NOT DEFERRABLE;
  ALTER TABLE nowo_chat_attachment ADD CONSTRAINT FK_A3D5E65616678C77 FOREIGN KEY (uploader_id) REFERENCES <your user table> (id) ON DELETE SET NULL NOT DEFERRABLE;
  ```

- **Attachments (optional, off by default).** To turn them on: `composer require nowo-tech/storage-kit-bundle:^2.2
  symfony/messenger`, register both bundles, implement `ChatAttachmentScannerInterface` and set
  `attachments.enabled: true` and `attachments.scanner: <service id>`. The build fails without a scanner, StorageKit
  2.2 or Messenger. Route `Nowo\ChatKitBundle\Attachment\Message\ScanChatAttachment` and
  `RemoveChatAttachmentObjects` to an **asynchronous** transport (a synchronous one scans in the upload request), run
  `messenger:consume` and `nowo:chat:attachments:sweep` from cron (every minute or two). Keep PHP
  `upload_max_filesize` / `post_max_size`, StorageKit `upload.files.max_bytes` and the web server's request body limit
  at or above `attachments.max_bytes` (25 MiB by default; the smallest wins). See
  [USAGE.md, "Attachments"](USAGE.md#attachments-27) and [CONFIGURATION.md](CONFIGURATION.md).
- **Dock assets.** Rebuild only if you bundle `nowo-chat.js` / `nowo-chat.css` yourself. An override of
  `_templates.html.twig` should add the `secret-warning` template (needed only with the secret hand-off).
- **Messages of files only.** A message may now have an empty text when it carries files; a host that reads
  `nowo_chat_message.body` directly must expect `''` for such a message (not deleted). Push, digest and the list read
  "📎 Attachment" (`chat.attachment.preview`).
- **Forward.** A message with files cannot be forwarded in v1 (`422 has_attachments`; the dock hides *Forward*).
- **Constructors.** A custom construction of `ChatService`, `ChatPresenter`, `ChatNotifier`, `ChatForwarder`,
  `ChatConversationPurger`, `ChatPersonalData`, `ChatPurgeCommand`, `ChatDigestDispatcher`, `ChatApiController`,
  `ChatPageController`, `ChatClientApiController` or `ChatDockExtension` gains optional last arguments.
- **Secret hand-off (optional).** `web_ui.dock.secret_handoff: true` plus a listener that answers
  `nowo-chat:secret-handoff-probe` with `preventDefault()`; see below.

### The host application adoption (spec 259 block B, after 2.7.0)

1. **Storage (T008, QB-259-3 = A).** Require StorageKit ^2.2 and register its bundle. Implement
   `ChatAttachmentScopeResolverInterface::targetFor()` to map a conversation (its `channelKey` / kind, and your own
   context lookup) to the tenant's bucket scope and usage owner; set `attachments.scope_resolver`. Who may read a file
   is never decided there: ChatKit checks membership on every download.
2. **Scanner (QB-259-2, fail-closed).** A `ChatAttachmentScannerInterface` adapter over `clamd` INSTREAM on the internal
   network (connect and read timeouts below `attachments.scan.timeout_seconds`): read `$subject->stream` in chunks,
   answer `Clean`, `Infected` (with the signature), `Unscannable` (encrypted archive or PDF: blocked by default) or
   `Retry` (clamd busy or unreachable). Throwing counts as `Retry`; after `scan.max_attempts` the file is `failed` and
   never served. Configure ClamAV's `MaxScanSize` / `MaxFileSize` / `MaxRecursion` at or above 25 MB.
3. **Alerting (QB-259-2, 5 minutes).** Listen to `ChatAttachmentScanOverdueEvent` (dispatched by the sweep when files
   wait longer than `scan.alert_after_seconds`, default 300 s, or ended `failed`) and route it to your alerting once a
   destination exists. Run `nowo:chat:attachments:sweep` every minute.
4. **Workers and limits (QB-259-6).** Route `ScanChatAttachment` and `RemoveChatAttachmentObjects` to an async
   transport; set PHP `upload_max_filesize` / `post_max_size` and Caddy/FrankenPHP `request_body max_size` to ≥ 25 MB;
   keep `max_input_time` and the Caddy write timeout above a 25 MB upload at your slowest supported link.
5. **Permissions (FR-010, deny by default; owner decision 2026-11-26).** Implement
   `ChatAttachmentPolicyInterface::mayAttach(ChatComposerScope)` over your permission catalogue ("attach files" per
   role) and set `attachments.policy: <service id>`. With it, attaching is **denied unless it allows**; it is asked on
   every upload and again on every send that carries files (a permission withdrawn after the upload refuses the send),
   with the client API context in `contextKey`, and a refusal is `403 attachments_not_allowed` on both, dock and client
   API alike. An exception counts as a refusal. Without the port, whoever may write may attach (2.7 default).
   Moderators have no per-file removal: they hide a file for everyone with `ChatAttachmentsInterface::block()` (owner
   decision 2026-11-26); a file of a sent message is otherwise removed only by its message's author (edit window).
6. **Push (QB-259-8, one `push_preview` switch).** A message of files only reads "📎 Attachment"; file names never go
   to push or digest in 2.7 (names in push are 2.8 material behind the same switch).
7. **Desktop (QB-259-4).** BD-3 is read-only: read `me.features.attachments`, show `message.attachments` with
   `urls.original` (signed for the token and context, 5 minutes; the download request **must** carry the Bearer token
   too — owner decision 2026-11-26: Desktop downloads with `fetch()` and a blob URL, never a bare `<img src>`) and
   ask `GET attachments/{uuid}` again when `expiresAt` has passed. Uploads come with BD-4 (`POST
   conversations/{uuid}/attachments`, `chat:write`, `Idempotency-Key`).
8. **CSP.** Downloads are `attachment` (`nosniff`, `default-src 'none'; sandbox`); with a redirect-delivered StorageKit
   profile the browser follows a 302 to the bucket: allow the bucket origin where your CSP restricts navigations or
   downloads.
9. **"Send as a secret" (D-20261126-11).** Set `web_ui.dock.secret_handoff: true`; on pages that hold the Yopass
   "new secret" dialog, answer `nowo-chat:secret-handoff-probe` with `event.preventDefault()`. In your before-send
   detector call `detail.warn()` (the dock's warning with *Send as a secret*, *Send anyway*, *Cancel*) or offer your
   own button that calls `detail.handOff()`. Listen to `nowo-chat:secret-handoff` (`detail: {text, conversation,
   kind}`), open the prefilled dialog, and after sealing insert the `one_time_secret` card with `nowo-chat:insert-card`.
   Never send `detail.text` to the server, a URL, logs or analytics; `preventDefault()` on the hand-off keeps the
   draft (the dock then does not clear it).

## To 2.6.0

From **2.5.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

To **2.6.0** from **2.5.x** (minor, nothing to change unless you opt in):

```bash
composer update nowo-tech/chat-kit-bundle
```

- **No schema change.** Cards are reference tokens in the existing `nowo_chat_message.body`; there is no migration and no
  SQL for MySQL, MariaDB, PostgreSQL or SQLite. Rebuild the dock assets only if you bundle `nowo-chat.js` yourself.
- **Typed cards, composer actions and message menu slots (optional).** Nothing appears until you register a provider.
  Implement and register (autoconfigured by interface) any of:
  - `Nowo\ChatKitBundle\Contract\ChatCardProviderInterface` (tag `nowo_chat_kit.card_provider`);
  - `Nowo\ChatKitBundle\Contract\ChatComposerActionProviderInterface` (tag `nowo_chat_kit.composer_action`);
  - `Nowo\ChatKitBundle\Contract\ChatMessageMenuSlotProviderInterface` (tag `nowo_chat_kit.message_menu_slot`).

  A card type key must not be a reference type key (the container fails loudly). See
  [USAGE.md, "Typed cards and host slots"](USAGE.md#typed-cards-and-host-slots-26).
- **Dialog runtime.** Composer actions, menu slots and dialog card actions open in a UiKit remote dialog rendered in
  `dock.html.twig` (block `nowo_chat_slot_dialog`). Load UiKit's `js/nowo-ui-dialog.js` in your layout, or set
  `web_ui.dock.dialog_runtime: true`. A host that overrides `dock.html.twig` must keep the block.
- **Message menu order.** To place a slot, add `slot:<key>` to `message_menu.order`; slots not listed come last.
- **Template overrides.** An override of `_templates.html.twig` that redefines `nowo_chat_message_menu` should render the
  `slot` items (`data-part="menu-slot"`, `data-slot-key`); without them the dock shows no slot. An override of the
  window template without `data-part="composer-tools"` gets the action buttons at the top of the composer.
- **Constructors.** A custom construction (not the container's) of `ChatReferences`, `ChatApiController`,
  `ChatClientApiController`, `ChatDockExtension` or `ChatMessageTokens` gains optional last arguments.
- **Deliberate v1 limits of cards.** An edit changes the text only: the message keeps its cards as sent and
  `canShare()` is not asked again (cards are fixed at send). A message that holds cards cannot be forwarded
  (`422 card_not_allowed`; the dock hides *Forward*). Both are the safer option and match Q-259 (no forward of messages
  with attachments in v1); a host that needs another card in a message sends a new message.
- **One generic line for secret cards.** Push, digest, previews and search read "🔑 Shared a secret"
  (`chat.card_secret`) for every `isSecret()` card type; there is no per-type line such as "Shared a vault item".
- **Idempotency keys (audit ZCG-v-I1).** The dock and the DDD facade (`ChatMessageMenu::forward()`,
  `replyInThread()`) now refuse keys starting with `client:` in any letter case (`CLIENT:…`). Host code that generated
  such keys must use another prefix.

### The host application adoption (spec 259 block A, v1.180/181)

1. **Card providers.** `vault_item` and `one_time_secret`, both with `isSecret(): true`.
   - `canShare($authorScope, $id)`: the author may share this vault item (VaultBundle grant) or owns this one-time
     secret in this conversation. Answer `false` by default; a refused card refuses the whole send (`card_not_allowed`).
   - `render($readerScope, $ids)`: one query for all ids (at most 50). `Open` for a reader with a grant or a share not
     yet burnt, `Locked` with a *Request access* action (`ChatCardActionKind::RequestAccess`, `dialog: true`, spec
     185), and leave out what the reader may not know about. `render()` must never burn a share or release a key.
   - The scope is scalars only: `viewerPublicId` (resolve it in your directory), `conversationUuid`,
     `conversationKind`, `channelKey`, `contextKey` (client API context) and `api` (Desktop). Resolve membership live.
   - Card ids are opaque (`[A-Za-z0-9_-]{1,64}`): the Yopass share id, never the `#decrypt_key=` link.
2. **One-time secret key (QB-259-1 = A, D-20261126-04).** The Yopass key stays server-side, encrypted with
   DoctrineEncrypt and bound to the conversation; the *Reveal* page checks live membership and releases the key once per
   allowed read. YopassBundle 2.2 `create()` is enough; ChatKit never sees the secret or the key.
3. **Composer actions.** `secret` (`/secret`, the one-time secret dialog) and `vault` (share a vault item). The dialog
   page gets `?conversation=<uuid>`; when the person confirms, the page dispatches
   `el.dispatchEvent(new CustomEvent('nowo-chat:insert-card', {detail: {type: 'one_time_secret', id}, bubbles: true}))`
   from inside the dialog, then closes it. It must never receive or read the draft.
4. **Message menu slot** *Save to vault*: `ChatMenuSlotTarget::Selection` (and a `Card` slot for `vault_item` if
   wanted). Read the selection in the dialog with
   `dialog.addEventListener('nowo-chat:slot-payload', (e) => e.detail.selection)`; the dialog URL only has
   `?conversation=&message=(&card=type:id)`.
5. **Secret detector.** Listen to `nowo-chat:before-send` on the dock root (or `document`): call `preventDefault()` to
   warn, then `event.detail.sendAnyway()` when the person confirms (warn, never block). It runs for sends, thread
   replies and edits (`event.detail.kind`: `send`, `thread`, `edit`).
6. **Push and digest.** Secret cards always read "🔑 Shared a secret", whatever `push_preview` and the organisation's
   "hide text" setting (QB-259-8: one switch through `push_preview`).
7. **Audit.** Listen to `ChatCardSharedEvent` (ids only) for the vault and secret audit trails.
8. **Scopes and Desktop (QB-259-4).** No new scope: `cards` in a write body needs `chat:write` like the text.
   `me.features.cards` turns `true` with the providers; BD-3 shows cards read-only from the `card` object of reference
   tokens and lists `composerActions` for later; BD-4 adds the native secret flows.
9. **CSP.** Nothing new beyond the UiKit dialog runtime (no new script, no external origin).
10. **Do not remove a card provider while messages hold its cards** (audit ZCI-I6). Without the provider, its card
    tokens are ordinary references: the forward and edit guards for cards do not apply to them, and a message forwarded
    meanwhile keeps the tokens without `canShare()` in the target. Retire a card type by keeping a provider whose
    `canShare()` answers `false` and whose `render()` returns nothing.
11. **`render()` and unshared ids** (audit ZCI-I4). `render()` may be asked for ids no message holds (the composer
    chip). Decide from the item's own access rules or its binding to the conversation, never from membership alone.

## To 2.5.0

From **2.4.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

To **2.5.0** from **2.4.x** (minor, nothing to change unless you opt in):

```bash
composer update nowo-tech/chat-kit-bundle
```

- **Client API writes (optional).** Off by default. To let native clients write (the desktop client BD-3), set `client_api.writes: true` and make your `ChatClientPrincipalResolverInterface` return the `chat:write` scope (next to `chat:read`) only for tokens the person approved for writing:

  ```yaml
  nowo_chat_kit:
      profiles:
          default:
              client_api:
                  principal_resolver: App\Chat\ClientTokens
                  writes: true
                  limits: { writes_per_token_per_minute: 30 }
  ```

  No migration: the `Idempotency-Key`s use the existing `nowo_chat_idempotency` table (purged by `nowo:chat:purge`). Your stateless firewall on `^%nowo_chat_kit.client_api.v1_path_prefix%/` covers the new routes. Listen to `ChatClientApiWriteEvent` to audit client writes. See [API.md, "Writes"](API.md#writes-25).
- **Clients.** `me.features.send` is now `true` when writes are on; `me` gains `features.threadReply`, `reactions`, `editOwn`, `deleteOwn`, `cards`, `limits.textMaxLength`, `editWindowSeconds`, `idempotencyKeyMaxLength` and `reactions`. A client that compared `me.features` exactly must accept the new keys.
- A custom `ChatClientApiGuard` or `ChatClientApiController` construction (not the container's) gains optional last arguments.
- **Dock `Idempotency-Key`.** The dock's API now refuses keys starting with `client:` (400 `idempotency_key_invalid`): that prefix is the client API's namespace. The bundled dock never sends one.

## To 2.4.1

From **2.4.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **2.4.0** (patch, nothing to change unless you opt in):

```bash
composer update nowo-tech/chat-kit-bundle
```

- **Logout (optional, recommended).** `POST <prefix>/chat/v1/logout` exists as soon as the client API is on. To revoke tokens on the server, implement `ChatClientTokenRevokerInterface` and set `client_api.token_revoker`:

  ```yaml
  nowo_chat_kit:
      profiles:
          default:
              client_api:
                  principal_resolver: App\Chat\ClientTokens
                  token_revoker: App\Chat\ClientTokenRevoker
  ```

  The revoker revokes the presented token only, is idempotent, commits in its own write unit and lets failures propagate. Without it, logout answers `204` but the token stays valid until it expires (`me.features.serverLogout: false`). Listen to `ChatClientLoggedOutEvent` to audit sign-outs (deduplicate on `tokenId`: two racing logouts can dispatch it twice). Your resolver should refuse only for reasons of the token (unknown, expired, revoked, another family); a token it refuses for an account, IP or context reason is not revoked by logout, so revoke a person's client tokens when you disable the account. In your integration test, assert `me.features.serverLogout: true`. The route uses the per-token and per-IP limiters you already have; your stateless firewall on `^%nowo_chat_kit.client_api.v1_path_prefix%/` covers it.
- **Clients.** `me.features` gains `serverLogout`; `unreadTotalCapped` is `false` at exactly 200 conversations.
- A custom `ChatClientApiGuard` construction (not the container's) gains an optional last argument `$revoker`.

## To 2.4.0

From **2.3.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

### To 2.4.0

From **2.3.x**, nothing changes unless you opt in:

```bash
composer update nowo-tech/chat-kit-bundle
```

- **Client API v1 (optional).** To serve native clients:
  1. Implement `ChatClientPrincipalResolverInterface` and, for tenants chosen per request, `ChatClientContextPolicyInterface`.
  2. Set `client_api.principal_resolver` (and `context_policy`).
  3. Import the routes (`resource: .`, `type: nowo_chat_kit_client_api`).
  4. Add a stateless firewall on `^%nowo_chat_kit.client_api.v1_path_prefix%/`.

  See [API.md](API.md). The API is new, so it has no unversioned alias.
- **A context policy needs `realtime_events: ids`.** With `client_api.context_policy` set, `full` fails the build. A token bound to a context needs the policy, otherwise it is refused.
- **`realtime_events: ids` (optional).** Turn it on once every client of your hub handles ids-only events. The bundled dock does from 2.4.0. A custom client that reads `event.message` must fetch `GET …/messages/{messageUuid}` instead. `read` / `typing` events then come without `userName`, and `status` without `text` / `emoji`.
- **Rate limiters.** Two new limiters are prepended: `nowo_chat_client_ip` and `nowo_chat_client_token`. If you define `framework.rate_limiter` limiters with these names yourself, rename yours.

## To 2.3.1

From **2.3.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.3.0

From **2.2.2**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.2.2

From **2.2.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.2.1

From **2.2.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.2.0

From **2.1.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **2.1.0** (minor, no BC break):

```bash
composer update nowo-tech/chat-kit-bundle
```

Nothing to change. New, optional: the host query ports `ChatQueryInterface`, `ChatAccessInterface` and
`ChatSupportInboxInterface` (USAGE "Host query ports"). A host that injects `ChatConversationRepository`,
`ChatMessageRepository`, `ChatParticipantRepository`, `Security\ChatAccess` or `Service\ChatSupportInbox`, or writes DQL over
`ChatConversation` / `ChatMessage` (lists, unread counts, usage counts for billing, ticket lookups), can move to them:

| Before | Now |
| --- | --- |
| `ChatConversationRepository::findListForUser()` + `countUnreadByConversation()` | `ChatQueryInterface::conversationsFor()` |
| `ChatConversationRepository::findOneByUuid()` + a voter / `ChatAccess::canView()` | `ChatQueryInterface::conversation()`, `ChatAccessInterface::canView()` |
| `ChatMessageRepository::findPage()` | `ChatQueryInterface::messages()` |
| `findBy(['channelKey' => $keys])` | `ChatQueryInterface::channelConversations()` |
| DQL `COUNT(c.id)` / `SUM(LENGTH(m.body))` for billing | `countChannelConversations()`, `channelBodyLength()`, `directBodyLengthByAuthors()` |
| `ChatAccess::canPin()` / `canManageLinks()` with an entity | `ChatAccessInterface::canPin()` / `canManageLinks()` by uuid |
| `ChatSupportInbox::list()` / `countOpen()` / `countByTopic()` | `ChatSupportInboxInterface::tickets()` / `countOpen()` / `countByTopic()` |
| `ChatSupportTickets::assign()` / `changeStatus()` with entities | `ChatSupportInboxInterface::assign()` / `changeStatus()` by uuid |

The repositories and the concrete services keep working. The new methods take the user (or the agent) as a
`ChatUserInterface` or its public id, and answer for that user only.

## To 2.1.0

From **2.0.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.0.1

From **2.0.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 2.0.0

From **1.40.2**:

```bash
composer update nowo-tech/chat-kit-bundle
```

```bash
composer require nowo-tech/chat-kit-bundle:^2.0 -W
```

2.0 contains only changes that 1.x announced through deprecation notices: an application that runs the last 1.x minor
without deprecation notices from this bundle upgrades without code changes. After 2.0.0 is released, the 1.x line
receives security fixes for 6 months: fixes rated Moderate and above are backported to the last 1.x minor; Low ones are
fixed in 2.x only.

### Before you upgrade

Run your application (or its test suite) on the last 1.x (1.40) and clear every deprecation from
`nowo-tech/chat-kit-bundle` in your log (the profiler, `var/log/*.deprecations.log`, the container's build log):

- > Not setting "nowo_chat_kit.profiles.default.doctrine.private_entity_manager" is deprecated: chat writes then flush
  > the application's entity manager, including its pending changes. In 2.0 the private entity manager is the only
  > mode (as if true). [...]

  and

  > "nowo_chat_kit ... doctrine.private_entity_manager: false" is deprecated: chat writes then flush the application's
  > entity manager, including its pending changes; the private entity manager becomes the only mode in 2.0. Set it to
  > true (see UPGRADING.md).

  Set `private_entity_manager: true` on 1.x first (it is accepted in 2.x too) and check the list under "Private manager
  only" below.
- > Your pending changes to App\Entity\Order were flushed by NowoChatKitBundle; 2.0 no longer does.

  Every entry is your migration list: a place where your code changed or persisted that class and relied on a chat
  write to save it. Add your own `flush()` after that change. The entries stop once `private_entity_manager: true` is
  on (see [To 1.39.0](#to-1390)).
- > App\Chat\ProjectChannels implements the deprecated Nowo\ChatKitBundle\Contract\ChatChannelProviderInterface,
  > which is removed in 2.0. Implement Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface instead [...]

  (the same for `ChatRealtimeInterface` and `CurrentChatUserResolverInterface`): move the service to the twin, see
  "Port interfaces" below.
- > The "nowo_chat_kit.profiles.default.page_layout" option is deprecated and removed in 2.0 [...]

  Use `web_ui.layout_template` (a layout rendering the UiKit canonical blocks; `null` = `nowo_ui_kit.layouts.admin`).
- `ChatMessageSearchProvider::MAX_PAGE` has no notice (a constant): search your code for it.

### Default flip: the private entity manager is the only mode

| | 1.x default (option unset) | 2.0 |
|---|---|---|
| Entity manager of the chat rows | your default manager (`doctrine.entity_manager`) | ChatKit's private manager, created on the connection, mapping and events of `doctrine.entity_manager` |
| A chat write flushes your pending changes | yes (with the 1.39 probe notice) | never |
| A failed chat write closes your manager | yes (replaced at the next request boundary) | never (only the private manager, replaced on the next call) |
| `private_entity_manager: true` | opt-in | accepted, no effect, deprecated (removed in 3.0) |
| `private_entity_manager: false` | deprecated | container build error naming the profile |

There is no option to keep the 1.x behaviour. No schema change; the tables stay where they are.

### Removed

| Removed | Deprecated since | Replacement |
|---|---|---|
| `profiles.<name>.doctrine.private_entity_manager: false` (and the unset 1.x behaviour) | 1.27 (`false`), 1.39 (unset) | nothing to set: the private manager is the only mode (`true` stays valid until 3.0, with a deprecation) |
| The host-flush probe (`Doctrine\ChatHostFlushProbe`, internal) and its notices | 1.39 (deprecation layer) | your own `flush()` |
| `ChatKitTransactionRunner::beforeHostFlush()` (now a no-op) and the `$hostFlushProbe` argument of `ChatKitTransactionRunner` / `ChatMentions` (ignored) | 2.0 (deprecated, removed in 3.0) | nothing |
| `Contract\ChatChannelProviderInterface` | 1.27 | `Contract\ChatChannelSourceInterface` |
| `Contract\ChatRealtimeInterface` | 1.27 | `Contract\ChatRealtimeTransportInterface` |
| `Contract\CurrentChatUserResolverInterface` | 1.27 | `Contract\ChatParticipantResolverInterface` |
| `profiles.<name>.page_layout` (build error) | 1.5 | `profiles.<name>.web_ui.layout_template` |
| `page_legacy.html.twig`, `page_layout.html.twig` | 1.5 | `page.html.twig` (override one block through `web_ui.templates.page`) |
| Twig global `nowo_chat_kit_page_layout` | 1.5 | `web_ui.layout_template` |
| `Configuration::LEGACY_PAGE_LAYOUT`, `ChatPageController::LEGACY_TEMPLATE` | 1.5 | none |
| The `$layout` / `$pageLayout` arguments of `ChatPageController`, `ChatSearchController`, `ChatDockExtension` (ignored) | 2.0 (deprecated, removed in 3.0) | none |
| `SearchKit\ChatMessageSearchProvider::MAX_PAGE` | 1.38 | `search_kit.messages.max_candidates` |
| `Doctrine\ChannelKeyCollationListener::postGenerateSchemaTable()` | 1.40.1 | none (the listener works on `postGenerateSchema`) |

### Port interfaces

The three ports typed with Symfony classes keep only their 1.27 twins:

| Removed | Implement and alias instead | Change |
|---|---|---|
| `ChatChannelProviderInterface` | `ChatChannelSourceInterface` | `contextChannel(ChatUserInterface $user, ChatRequestContext $page)`: read `$page->path`, `$page->route`, `$page->routeParam('slug')`, `$page->query` instead of the `Request` |
| `ChatRealtimeInterface` | `ChatRealtimeTransportInterface` | `browserHubUrl(ChatRequestContext $request)`: `$request->origin()` is `Request::getSchemeAndHttpHost()` |
| `CurrentChatUserResolverInterface` | `ChatParticipantResolverInterface` | `resolve(?ChatSecurityUser $user)`: map `$user->identifier` (or `$user->id`) to the participant; the security user object is not passed |

```yaml
# config/services.yaml
Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface: '@App\Chat\ProjectChannels'
```

Keep the write and mention policies (`ChatChannelWritePolicyInterface`, `ChatChannelMentionPolicyInterface`) on the
same class. The container build fails, naming the service and the interface to implement, when a service still uses a
removed interface: an alias or a service under the removed id (`#[AsAlias]` included), a decorator of the removed id
(`#[AsDecorator]`, `decorates:`, also with `onInvalid: ignore`), or a class that implements it (autodiscovered, or behind
a twin's alias). Symfony would otherwise drop such a service silently, and the chat would fall back to its default (no
channels, no realtime transport of yours, no participant mapping). **A decorator of a removed id has no replacement
hook of that id:** decorate your own twin service instead (or the twin's id, which you alias). The bundle's defaults
(`NullChannelProvider`, `MercureChatRealtime`, `NullChatRealtime`, `SecurityChatUserResolver`) are no longer instances
of the removed interfaces; decorate your twin rather than them.

A host service that injects a removed interface to call it (for example a nullable parameter with a `null` default,
which silently receives `null` once the interface is gone) must switch to the new port interface, or it quietly stops
calling it.

### Configuration, templates and the Twig global

- `profiles.<name>.page_layout` fails the container build. Move the layout to `profiles.<name>.web_ui.layout_template`
  (a layout rendering the UiKit canonical blocks); the 1.x template `page_legacy.html.twig` and its default document
  `page_layout.html.twig` are gone, and so is the Twig global `nowo_chat_kit_page_layout`. A host override of
  `templates/bundles/NowoChatKitBundle/page_legacy.html.twig` is no longer rendered: port it to a one-block override of
  `page.html.twig` ([TEMPLATES](TEMPLATES.md)).

### Private manager only

The 1.27 "Check after enabling it" list, now unconditional:

- **Your pending changes are no longer flushed by ChatKit.** A change of yours that was only stored because a ChatKit
  write flushed your manager is no longer stored: typically in a listener of a ChatKit event, a port of yours (a channel
  source, a directory, a policy that writes), or code that changes an entity and then calls a ChatKit service. Flush it
  yourself. The 1.39 probe entries are the list.
- **The reverse is not saved either.** Host code that loads a chat row through a ChatKit repository service (it uses
  the private manager), changes it and flushes its own manager saves nothing: the private manager drops the change at
  the next boundary with only a warning in the log. Change chat rows through the ChatKit services
  (`ChatServiceInterface`, `ChatMessagingInterface`, …). That includes `ChatServiceInterface::participant()`: the row it
  returns is persisted in ChatKit's private manager, so flushing your own manager does not save it.
- **Chat rows you load through your own manager** (a route value resolver, your own query) are loaded again by id when
  you hand them to ChatKit, never inserted again; a row deleted meanwhile throws `ChatNotFoundException`. Your copy is
  not updated by the chat write.
- **Users read from chat rows are the private manager's instances**: compare users by id (`getId()`), never with
  `===`. Events that take a user from your call (`ChatMessageDeletedEvent::$by`, …) still hand you your own instance.
- **Your user on a chat row** (the security user, a user your code loaded, an uninitialised proxy) is written as the
  private manager's reference to the id your manager knows; your instance is never written. A user you persisted but
  did not flush yet, or never persisted, fails with a `LogicException` ("… is not saved yet … Flush your own entity
  manager first") before anything is written: flush your user first. With a single-table-inheritance `user_class`, a
  user whose row ChatKit cannot see (deleted, filtered or of another subclass) fails clearly too.
- **Listeners: use the id getters, then `getReference()` with a private manager.** A listener that takes a user or a chat
  row from an event (`$event->by`, `$event->message`, `$event->conversation`, …) and stores it in an entity of yours
  fails with "A new entity was found through the relationship", because those objects belong to ChatKit's private
  manager. Every event now has scalar getters: read `byReference()` / `userReference()` / `actorReference()` /
  `requesterReference()` / `assigneeReference()` / `mentionedReferences()` (the host user id as a string) and
  `messageId()`, `conversationId()`, `ticketId()`, `linkId()` (or the `*Uuid()` twins), then
  `$entityManager->getReference(User::class, (int) $event->byReference())` on your own manager and flush it. The
  entity and user properties of the events are deprecated since 2.0 (docblock only) and removed in 3.0 (table:
  [USAGE: Events](USAGE.md#events)).
- **Your entities pointing at chat rows** (a ManyToOne to `ChatConversation`, …): use
  `$entityManager->getReference(ChatConversation::class, $id)` (or a row your manager loaded) and flush your manager.
- **Ports of yours that wrote through the shared manager** must commit their own change: a custom
  `ChatDirectoryInterface`, policy or listener that only changed a managed entity of yours and relied on the chat's
  flush now has to flush (or run its own unit of work).
- Inside your own transaction the chat rows are part of it (shared connection); the bundle's own writes run in
  savepoints.

`doctrine.entity_manager` keeps its meaning: the manager that maps the chat entities, the source of the private one.

### Host patterns under the private EM

Two things a host used to do on chat rows through its own entity manager now have public methods that write through
ChatKit's private manager ([USAGE](USAGE.md#host-patterns-under-the-private-em)):

- **Deleting a conversation** (e.g. purging deleted rooms after N days): call
  `ChatMessagingInterface::deleteConversation($conversationUuid)` or `purgeChannel($channelKey)` instead of
  `remove()`-ing the `ChatConversation` (with your manager, or ChatKit's fetched by service id). It deletes every row
  that hangs on the conversation, returns `false` when nothing matched, never throws on a concurrent repeat and
  dispatches `ChatConversationDeletedEvent` (ids only) after ChatKit's unit of work (inside a transaction of yours, durable only when yours commits).
- **Marking mentions read**: call `ChatMentionInboxInterface::markMentionRead($user, $mentionId)` /
  `markMentionsRead($user, $ids)` instead of `ChatMessageMentionRepository::findOneForUser()` + `markRead()` inside a
  runner. List them with `ChatMentionInboxInterface::mentions()` / `countMentions()` (read-only `ChatMentionView`s)
  instead of the repository, which is not public API.

Do not autowire `ChatKitEntityManager` / `ChatKitManagerRegistry` (internal), and do not wrap chat entities in your
transaction runner or in `nowo_chat_kit.transaction_runner` to write them yourself: the methods above run their own unit
of work. If you decorate or implement `ChatMessagingInterface`, add the two new methods.

### Unchanged

Retention and the purge, GDPR export and erasure, search visibility (page, API, SearchKit palette), Web Push, the
Mercure topics, the realtime resync, the conflict answers (409 + `Retry-After`, `CONFLICT_001` / `CONFLICT_002`), the
tables and their names.

## To 1.40.2

From **1.40.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.40.1

From **1.40.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.40.1

From **1.40.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From 1.26.4 to 1.40.0, on MySQL and MariaDB with `doctrine/orm` 3.7 or 3.8 and `doctrine/dbal` 4.5 or later, the schema
the bundle generated (`doctrine:schema:create`, `doctrine:schema:update`, `doctrine:migrations:diff`) missed the foreign
keys, and their indexes, of the tables whose key columns get the exact-match collation. A migration generated then may
have dropped them. Without them, deleting a user or a conversation leaves chat rows (personal data) behind that no purge
reaches. PostgreSQL and SQLite were not affected, nor was `doctrine.user_reference: id`.

1.40.1 generates the keys again, so your next `doctrine:migrations:diff` adds them, and `doctrine:schema:validate`
reports the mapping and the database out of sync until they are there. They cannot be added while orphaned rows exist.
The statements below use the default table names (`doctrine.table_name_prefix: nowo_chat_`, no `table_prefix`); with a
prefix the table, index and key names differ, take them from `doctrine:migrations:diff` or `doctrine:schema:update
--dump-sql`. They are the same on MySQL 8.4 and MariaDB 11.4. Skip the statements whose index or key already exists
(`SHOW CREATE TABLE …`). Afterwards `doctrine:schema:validate` reports the database in sync.

**`doctrine.user_reference: relation`** (the default), from 1.26.4: the user foreign keys of `nowo_chat_conversation`.
`app_user` stands for your user table (the table of `user_class`). Find the orphans:

```sql
SELECT c.id, c.support_owner_id, c.resolved_by_id, c.assignee_id
FROM nowo_chat_conversation c
LEFT JOIN app_user so ON so.id = c.support_owner_id
LEFT JOIN app_user rb ON rb.id = c.resolved_by_id
LEFT JOIN app_user a ON a.id = c.assignee_id
WHERE (c.support_owner_id IS NOT NULL AND so.id IS NULL)
   OR (c.resolved_by_id IS NOT NULL AND rb.id IS NULL)
   OR (c.assignee_id IS NOT NULL AND a.id IS NULL);
```

Then do what the keys would have done: delete the support conversations of deleted owners (ON DELETE CASCADE; their
messages, participants and the rest go with them through their own keys) and unset the deleted resolvers and assignees
(ON DELETE SET NULL); then add the indexes and the keys:

```sql
DELETE c FROM nowo_chat_conversation c LEFT JOIN app_user u ON u.id = c.support_owner_id WHERE c.support_owner_id IS NOT NULL AND u.id IS NULL;
UPDATE nowo_chat_conversation c LEFT JOIN app_user u ON u.id = c.resolved_by_id SET c.resolved_by_id = NULL WHERE c.resolved_by_id IS NOT NULL AND u.id IS NULL;
UPDATE nowo_chat_conversation c LEFT JOIN app_user u ON u.id = c.assignee_id SET c.assignee_id = NULL WHERE c.assignee_id IS NOT NULL AND u.id IS NULL;
CREATE INDEX IDX_D7385CFFCA8AEAC6 ON nowo_chat_conversation (support_owner_id);
CREATE INDEX IDX_D7385CFF6713A32B ON nowo_chat_conversation (resolved_by_id);
ALTER TABLE nowo_chat_conversation ADD CONSTRAINT FK_D7385CFFCA8AEAC6 FOREIGN KEY (support_owner_id) REFERENCES app_user (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_conversation ADD CONSTRAINT FK_D7385CFF6713A32B FOREIGN KEY (resolved_by_id) REFERENCES app_user (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_conversation ADD CONSTRAINT FK_D7385CFF59EC7D60 FOREIGN KEY (assignee_id) REFERENCES app_user (id) ON DELETE SET NULL;
```

**`doctrine.user_reference: string`**, from 1.27.0: the foreign keys of the message, mention, reaction, saved message,
thread read, participant and conversation link tables (`nowo_chat_conversation` has no other foreign key in that mode).
Find the orphans, for example:

```sql
SELECT 'nowo_chat_message' AS t, COUNT(*) FROM nowo_chat_message x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL
UNION ALL SELECT 'nowo_chat_participant', COUNT(*) FROM nowo_chat_participant x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL
UNION ALL SELECT 'nowo_chat_conversation_link', COUNT(*) FROM nowo_chat_conversation_link x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL
UNION ALL SELECT 'nowo_chat_message (thread)', COUNT(*) FROM nowo_chat_message x LEFT JOIN nowo_chat_message r ON r.id = x.thread_root_id WHERE x.thread_root_id IS NOT NULL AND r.id IS NULL
UNION ALL SELECT 'nowo_chat_message_mention', COUNT(*) FROM nowo_chat_message_mention x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL
UNION ALL SELECT 'nowo_chat_reaction', COUNT(*) FROM nowo_chat_reaction x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL
UNION ALL SELECT 'nowo_chat_saved_message', COUNT(*) FROM nowo_chat_saved_message x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL
UNION ALL SELECT 'nowo_chat_thread_read', COUNT(*) FROM nowo_chat_thread_read x LEFT JOIN nowo_chat_message m ON m.id = x.root_message_id WHERE m.id IS NULL;
```

Delete them (ON DELETE CASCADE) and unset the forwarded-from references to deleted rows (ON DELETE SET NULL), in this
order (messages first, so the rows of the messages they take are orphaned next):

```sql
DELETE x FROM nowo_chat_participant x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL;
DELETE x FROM nowo_chat_conversation_link x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL;
DELETE x FROM nowo_chat_message x LEFT JOIN nowo_chat_conversation c ON c.id = x.conversation_id WHERE c.id IS NULL;
DELETE x FROM nowo_chat_message x LEFT JOIN nowo_chat_message r ON r.id = x.thread_root_id WHERE x.thread_root_id IS NOT NULL AND r.id IS NULL;
UPDATE nowo_chat_message x LEFT JOIN nowo_chat_message f ON f.id = x.forwarded_from_message_id SET x.forwarded_from_message_id = NULL WHERE x.forwarded_from_message_id IS NOT NULL AND f.id IS NULL;
UPDATE nowo_chat_message x LEFT JOIN nowo_chat_conversation c ON c.id = x.forwarded_from_conversation_id SET x.forwarded_from_conversation_id = NULL WHERE x.forwarded_from_conversation_id IS NOT NULL AND c.id IS NULL;
DELETE x FROM nowo_chat_message_mention x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL;
DELETE x FROM nowo_chat_reaction x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL;
DELETE x FROM nowo_chat_saved_message x LEFT JOIN nowo_chat_message m ON m.id = x.message_id WHERE m.id IS NULL;
DELETE x FROM nowo_chat_thread_read x LEFT JOIN nowo_chat_message m ON m.id = x.root_message_id WHERE m.id IS NULL;
```

Then add the indexes and the keys:

```sql
CREATE INDEX IDX_A40D82CC9AC0396 ON nowo_chat_message (conversation_id);
CREATE INDEX IDX_A40D82CCC8BC80CF ON nowo_chat_message (thread_root_id);
CREATE INDEX IDX_A40D82CC4645CC3E ON nowo_chat_message (forwarded_from_message_id);
CREATE INDEX IDX_A40D82CCBDD9A572 ON nowo_chat_message (forwarded_from_conversation_id);
CREATE INDEX IDX_9DF33B9B537A1329 ON nowo_chat_message_mention (message_id);
CREATE INDEX IDX_9FE7FEB9AC0396 ON nowo_chat_participant (conversation_id);
CREATE INDEX IDX_F6AD5573537A1329 ON nowo_chat_reaction (message_id);
CREATE INDEX IDX_C835FCC3537A1329 ON nowo_chat_saved_message (message_id);
CREATE INDEX IDX_C2874913F639B458 ON nowo_chat_thread_read (root_message_id);
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CC9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CCC8BC80CF FOREIGN KEY (thread_root_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CC4645CC3E FOREIGN KEY (forwarded_from_message_id) REFERENCES nowo_chat_message (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_A40D82CCBDD9A572 FOREIGN KEY (forwarded_from_conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_message_mention ADD CONSTRAINT FK_9DF33B9B537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_participant ADD CONSTRAINT FK_9FE7FEB9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_reaction ADD CONSTRAINT FK_F6AD5573537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_saved_message ADD CONSTRAINT FK_C835FCC3537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_thread_read ADD CONSTRAINT FK_C2874913F639B458 FOREIGN KEY (root_message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
ALTER TABLE nowo_chat_conversation_link ADD CONSTRAINT FK_C437798C9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE;
```

If you call the collation listener yourself: it now listens to `postGenerateSchema`;
`ChannelKeyCollationListener::postGenerateSchemaTable()` is a deprecated no-op and its registry argument is unused.

## To 1.40.0

From **1.39.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

**1.40.0** — the conversation header gets a message search button that opens a modal, whenever `search.enabled` is on
(`search.conversation_entry`, default **true**). To keep the 1.39 header, turn it off:

```yaml
nowo_chat_kit:
    profiles:
        default:
            search:
                conversation_entry: false
```

- Hosts that override `_templates.html.twig`: the `window` template gets an `<a data-part="message-search">` before
  the resolve button, and a new `search-dialog` template (block `nowo_chat_template_search_dialog`) renders after the
  others. An override of the `window` block without the button simply has no search button; an override without the
  `search-dialog` template makes the button open `/chat/search` instead.
- Hosts that bundle the dock's TypeScript themselves: rebuild (new module `search-dialog.ts`).
- The modal uses UiKit's `confirm_dialog` anatomy and dialog CSS (UiKit ≥ 2.29; the bundle already requires ^2.58.1).
- Nothing changes in who can search what: the modal's fragment endpoint calls the same search as the page.

## To 1.39.1

From **1.39.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Message search page (`/chat/search`): nothing to do unless you restyled or overrode it.

- The page's `<section>` class is now `nowo-chat-search-page` (it was `nowo-chat-search`, the dock's search-field
  class). Move host CSS that targeted the page through `.nowo-chat-search` to `.nowo-chat-search-page`; the
  `.nowo-chat-search__*` element classes are unchanged.
- Overrides of `nowo_chat_search_form` and `nowo_chat_search_results` keep working (same names and places). A form
  block override that renders every field still works; to keep the new layout, start from the bundle's block, which
  renders the text and the button first, then `nowo_chat_search_filters`.
- New translation keys under `chat_search.*`: `back`, `filters`, `results`, `start_title`, `start`, `empty_title`,
  `empty_hint`.

## Preparing for 2.0

ChatKit 2.0 contains only the deprecations announced in 1.x; every one of them triggers a runtime deprecation in
1.39.0, so a 1.39 application with an empty deprecation log for `nowo-tech/chat-kit-bundle` and no
"flushed by NowoChatKitBundle" entry upgrades without changes. What 2.0 removes:

| 1.x | 2.0 | Notice in 1.39 |
|---|---|---|
| `doctrine.private_entity_manager` unset or `false` (chat writes flush your entity manager) | the private entity manager is the only mode; the option goes | at the container build (unset: 1.39, `false`: 1.27) |
| your pending changes flushed by a chat write | no longer written by ChatKit: flush them yourself | host-flush probe, one per entity class and request |
| `ChatChannelProviderInterface`, `ChatRealtimeInterface`, `CurrentChatUserResolverInterface` | `ChatChannelSourceInterface`, `ChatRealtimeTransportInterface`, `ChatParticipantResolverInterface` | at the container build (or when a factory service is created) |
| `profiles.<name>.page_layout`, `page_legacy.html.twig`, Twig global `nowo_chat_kit_page_layout` | `profiles.<name>.web_ui.layout_template` (or `nowo_ui_kit.layouts.admin`) | when the key is set (since 1.5) |
| `ChatMessageSearchProvider::MAX_PAGE` (unused since 1.38) | `search_kit.messages.max_candidates` | none (a constant) |

**1.x security support.** After 2.0.0 is tagged, the 1.x line gets security fixes for 6 months: Moderate and higher
are backported to the last 1.x minor; Low ones are fixed in 2.x only, with the advice to upgrade. Advisories name both
lines.

## To 1.39.0

From **1.38.x**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Requires `nowo-tech/transaction-doctrine` ^1.9 (Composer updates it). Nothing breaks: with the same configuration the
bundle behaves as 1.38, and no migration is needed. What is new is what you see in your deprecation log (the profiler,
`var/log/*.deprecations.log`, or the container's build log):

**Unset `private_entity_manager`.** Without `doctrine.private_entity_manager` you now get, once per container build:

> Not setting "nowo_chat_kit.profiles.default.doctrine.private_entity_manager" is deprecated: chat writes then flush the
> application's entity manager, including its pending changes. In 2.0 the private entity manager is the only mode (as
> if true). [...]

Opt in now; it needs no schema change and the tables stay where they are (see "Private entity manager" under
[To 1.27.0](#private-entity-manager-req-arch-001-rule-6-opt-in) for what to check):

```yaml
nowo_chat_kit:
    profiles:
        default:
            doctrine:
                private_entity_manager: true
```

**The host-flush probe: your migration list.** Until you opt in, a chat write (sending, editing, deleting, reacting,
pinning, links, auto-replies, support status, settings, GDPR erasure...) flushes your entity manager. Right before each
of those flushes ChatKit now lists the entity classes **outside ChatKit** with pending changes in your unit of work
and triggers, once per class and request (or message, or command):

> Your pending changes to App\Entity\Order were flushed by NowoChatKitBundle; 2.0 no longer does.

Each entry is a place where your code changed or persisted an `App\Entity\Order` and relied on the chat write to save
it. In 2.0 (and in 1.39 with `private_entity_manager: true`) ChatKit writes only its own rows, so that change would
be lost. To migrate:

1. Run the application (or its test suite) on 1.39 for a while and collect the "flushed by NowoChatKitBundle" entries:
   that is the exact list of classes.
2. For each class, find the code that changes it before a chat call and add your own `$entityManager->flush()` (or
   your usual unit of work) after the change.
3. Turn `private_entity_manager: true` on and check that no new entries appear (with the private manager the probe is
   off: the entries stop because ChatKit no longer flushes your manager).

The probe only reads: it never flushes, clears, detaches or resets anything, and it costs nothing for ChatKit's own
classes. It is reset at every request, message and command boundary, also in FrankenPHP worker mode with kernel reset
off.

**Deprecated port interfaces.** An application service on `ChatChannelProviderInterface`, `ChatRealtimeInterface` or
`CurrentChatUserResolverInterface` (deprecated since 1.27) now triggers, once per container build:

> App\Chat\ProjectChannels implements the deprecated Nowo\ChatKitBundle\Contract\ChatChannelProviderInterface, which is
> removed in 2.0. Implement Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface instead [...]

Move it to the twin as described in [Framework-free port twins](#framework-free-port-twins-req-arch-001-rule-3).

## To 1.38.1

From **1.38.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.38.0

From **1.37.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **1.37.0**: nothing to change unless you use the SearchKit palette (`search_kit.enabled: true`).

**SearchKit ^1.10.** The chat groups now run on SearchKit's provider base (SearchKit 1.9.0) and its batch display hook `prepareItems()` (1.10.0):

```bash
composer require nowo-tech/search-kit-bundle:^1.10
```

ChatKit declares a conflict with SearchKit below 1.10, so Composer will not install this version next to an older
SearchKit (the palette groups would otherwise silently disappear). SearchKit 1.10 needs PHP 8.3, like ChatKit.

**New group: Conversations (`chat_channels`).** With `search_kit.enabled: true` a second group is registered by
default: the direct conversations, channels and support tickets the viewer can open, found by their name (the other
person, `#label`, `SUP-000123 · Topic`). Turn it off with `search_kit.channels.enabled: false` (or SearchKit's
`nowo_search_kit.groups.chat_channels.enabled: false`). Like the Messages group it is registered only while SearchKit's
recents are revalidated or off. See [USAGE.md](USAGE.md#searchkit-palette-137).

```yaml
nowo_chat_kit:
    profiles:
        default:
            search_kit:
                enabled: true
                messages:
                    enabled: true        # 1.38: the Messages group (key `messages`)
                    max_candidates: 100  # messages read and checked per search
                channels:
                    enabled: true        # 1.38: the Conversations group (key `chat_channels`)
                    priority: 35
                    max_candidates: 100
                    direct_scan: 200     # newest direct conversations matched by the other person's name
```

**Messages group: what changes for viewers.** The rows a viewer may see are the same (same permission filter, same
per-row checks, same excerpts). What follows SearchKit's shared flow now:

- The group shows the **visible total** within its candidate window (it showed none), and SearchKit's own "see all"
  label (`search.see_all`) instead of ChatKit's `chat_search.see_all` (the link is unchanged: `/chat/search?q=…`).
- The palette and SearchKit's results page go as deep as `search_kit.messages.max_candidates` (100) messages instead of
  3 pages; older matches are on ChatKit's own search page (`/chat/search`, "See all").
- One limiter token per palette call, whatever the results page (it cost one per page replayed).
- Host listeners of `SearchKitEvents::ITEM_VISIBILITY` now receive the group's candidates (subject type
  `chat_message`, id = the message id) and can deny them; a deny wins.

**For integrators calling the provider directly.** `ChatMessageSearchProvider` is now a thin wrapper of SearchKit's
`EntitySearchProvider` (constructor: a `ChatMessageSearchDefinition` and SearchKit's optional services);
`ChatMessageSearchProvider::MAX_PAGE` is deprecated and unused. The service ids (the class names) and the group key
(`messages`) are unchanged.

## To 1.37.0

From **1.36.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

**Target 1.37.0 (message search, opt-in).** From **1.36.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

**Schema (every host).** One nullable column on `nowo_chat_message`: `search_text`, the viewer-neutral plain text
message search matches (audit VA2-1: `#reference` titles, link URLs and mention ids are not in it). From 1.37 every
send, edit, deletion and GDPR erasure writes it in the same unit of work; rows written before stay NULL until the
backfill fills them, and a NULL row is never found. Generate and run the migration:

```bash
php bin/console doctrine:migrations:diff   # then review and run the migration
```

It is equivalent to (default names):

```sql
-- MySQL 8.4 / MariaDB 11.4
ALTER TABLE nowo_chat_message ADD search_text LONGTEXT DEFAULT NULL;
-- PostgreSQL 16
ALTER TABLE nowo_chat_message ADD search_text TEXT DEFAULT NULL;
```

Adding a nullable column without a default value is a metadata change on PostgreSQL 16, and `ALGORITHM=INSTANT` on
MySQL 8.4 / MariaDB 11.4 **as long as the table has no FULLTEXT index**. With one (a pre-release 1.37 build), MySQL
rebuilds the table (`ALGORITHM=COPY`, writes blocked for the whole copy) and MariaDB takes `LOCK=SHARED`: drop that
index first (`nowo:chat:search-index --drop --force` on such a build, or plan a window). Every server still needs a
short exclusive lock on the table for the change, which waits behind long transactions and blocks the writes queued
behind it: run the migration with a lock wait limit (`SET SESSION lock_wait_timeout = 5;` on MySQL / MariaDB,
`SET lock_timeout = '5s';` on PostgreSQL) and retry if it gives up. Nothing else changes until you set
`search.enabled: true`: no route is added and no index is built.

**1. Fill the search text of the existing messages.**

```bash
php bin/console nowo:chat:search-backfill            # --batch=500 (at most 2000), --after-id=<id> to resume
```

It walks the rows with a NULL search text by id; each batch is one short transaction (DBAL only: it never flushes,
clears or resets an entity manager) that reads its rows with a row lock (`SELECT … FOR UPDATE`) and writes a row only
while its search text is still NULL, so a send or an edit made meanwhile wins. **Run it once every node runs 1.37**,
and **run it again after the last old node has stopped**: a node still on 1.36 writes messages without a search text
(never found until filled). Safe while the chat is in use and safe to run again. A lock conflict stops it with `CONFLICT_001`
and exit code 75: the batches before it are kept, and the message says which `--after-id` resumes it
(REQ-RUNTIME-003 rule 6). Expect roughly the time of reading and updating every message once; on a busy table use a
smaller `--batch`.

**2. Build the index.** `php bin/console nowo:chat:search-index` prints the index state and the statement for your
database (it follows `doctrine.table_prefix` / `doctrine.table_name_prefix`); `--force` runs it, `--drop` removes the
index. Build it after the backfill (a FULLTEXT index on MySQL / MariaDB is cheaper to build once than to maintain row
by row during the backfill).

- **MySQL 8.4 / MariaDB 11.4.** With `search.enabled` and `search.fulltext` on, the index is part of the mapping, so
  `doctrine:migrations:diff` adds it; with either off it stays mapped while it exists, so a diff never drops it:

  ```sql
  CREATE FULLTEXT INDEX idx_nowo_chat_message_search_fts ON nowo_chat_message (search_text);
  ```

- **PostgreSQL 16.** Doctrine cannot describe an expression index, so a diff neither creates nor drops it. Put the
  statement in a migration that is **not transactional** (`public function isTransactional(): bool { return false; }`;
  `CONCURRENTLY` refuses to run inside a transaction), or run the command:

  ```sql
  CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_nowo_chat_message_search_fts ON nowo_chat_message
    USING GIN (to_tsvector('simple'::regconfig, search_text));
  ```

- **Other platforms** (SQLite …) have no index: the search uses `LIKE` (fine for small tables only).

**Build time and locks on big tables.** Plan it like any index build on the largest chat table:

- **MySQL / MariaDB (InnoDB).** The first FULLTEXT index of a table rebuilds the whole table (InnoDB adds its hidden
  `FTS_DOC_ID` column): count on roughly the time of a full table copy plus tokenising every message, and on extra disk
  space of about the table's size while it runs. Writes to `nowo_chat_message` are blocked for the duration (sending a
  message waits; `ALGORITHM=INPLACE, LOCK=NONE` is not available for a first FULLTEXT index). Run it in a maintenance
  window, or build it with an online schema-change tool. Measure on a copy first: a
  table of ten million short messages typically takes tens of minutes. `innodb_ft_min_token_size` (default 3) and the
  server's stop-word list decide which words the index knows; shorter words are matched with `LIKE` (set
  `search.mysql_min_token_length` to the server's value).
- **PostgreSQL.** `CREATE INDEX CONCURRENTLY` keeps the table writable; it scans the table twice and waits for
  transactions that were writing to it when it started, so it takes longer than a plain build (several minutes per ten
  million rows is common; a GIN build is CPU-bound — raise `maintenance_work_mem` for the session to speed it up). If it
  fails or is cancelled, PostgreSQL keeps an **INVALID** index: the command reports `invalid`, and `--force` drops it
  and builds it again.
- **A lock conflict** (a lock wait timeout, a deadlock, `lock_timeout`) stops the command with `CONFLICT_001` and exit
  code 75 (REQ-RUNTIME-003 rule 6): no usable index was built; on PostgreSQL an INVALID index may remain until
  `--force` runs again. That run drops the INVALID index before building, so if it fails as well no index is left
  (PostgreSQL search still answers, through slower plans; MySQL / MariaDB search needs the index: keep `search.enabled` off until it is built). Run it again when the table is quieter.
- `search.postgresql_config` (default `simple`: no stemming, no stop words, any language) is part of the index
  expression: changing it means dropping and building the index again.

**Pre-release builds on PostgreSQL.** A 1.37 development build created `idx_nowo_chat_message_body_fts` (on `body`),
which no schema diff sees. `nowo:chat:search-index --force` (or `--drop --force`) drops it (`CONCURRENTLY`) when it is
there. On MySQL / MariaDB it is no longer mapped, so the next diff drops it.

**3. Turn it on.**

```yaml
nowo_chat_kit:
    profiles:
        default:
            search:
                enabled: true          # page /chat/search, GET /chat/api/search, dock header link
            # Optional: a "Messages" group in the SearchKit palette (composer require nowo-tech/search-kit-bundle:^1.8)
            search_kit:
                enabled: true
```

**SearchKit palette.** `search_kit.enabled` needs SearchKit's recents revalidated:

```yaml
nowo_search_kit:
    recent:
        revalidate: true   # or enabled: false
```

Without it the provider is not registered (otherwise message excerpts picked in the palette would stay in the
browser's localStorage after a delete, an erasure or a lost access). Palette searches share
`limits.searches_per_minute` with the page and the API.

**Turning search off later (MySQL / MariaDB).** The FULLTEXT index stays in the mapped schema while it exists, so a diff
made with search off keeps it. Drop it on purpose with `nowo:chat:search-index --drop --force`.

**Accepted loss.** `#reference` titles are not searchable (not even for readers who may open the item): the search text
holds a neutral `#…` in their place, so a message can never be found through a title a viewer cannot see.

**Words the index can use.** On MySQL / MariaDB / PostgreSQL a search made only of short or punctuated words answers no
rows (no full table scan).

The search obeys the purge's retention window (`retention_days` / `RetentionPolicyProviderInterface`): messages older
than it are never found, even before `nowo:chat:purge` deletes them. A new rate limiter `nowo_chat_search`
(`limits.searches_per_minute`, default 30) is added. See [USAGE.md](USAGE.md#message-search-137) and
[CONFIGURATION.md](CONFIGURATION.md).

## To 1.36.1

From **1.36.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.36.0

From **1.35.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

**1.36 (forward, threads, edit history).** From **1.35.0**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console doctrine:migrations:diff   # then review and run the migration
```

**Schema.** Three new tables (`nowo_chat_message_revision`, `nowo_chat_thread_read`, `nowo_chat_idempotency`) and six
columns on `nowo_chat_message`, all with defaults: `thread_root_id`, `thread_reply_count` (0), `thread_last_reply_at`,
`forwarded_from_message_id`, `forwarded_from_conversation_id` and `forwarded` (false). The unread index
`idx_nowo_chat_message_unread` gains `thread_root_id` and is rebuilt (Q-B14). On large tables, run that step in a
maintenance window, or online: `ALGORITHM=INPLACE, LOCK=NONE` on MySQL / MariaDB, `CREATE INDEX CONCURRENTLY` (then
`DROP INDEX CONCURRENTLY` of the old one) on PostgreSQL. On MySQL / MariaDB (default names, `relation` mode) the
migration is equivalent to:

```sql
ALTER TABLE nowo_chat_message ADD thread_root_id INT DEFAULT NULL, ADD thread_reply_count INT DEFAULT 0 NOT NULL,
  ADD thread_last_reply_at DATETIME DEFAULT NULL, ADD forwarded_from_message_id INT DEFAULT NULL,
  ADD forwarded_from_conversation_id INT DEFAULT NULL, ADD forwarded TINYINT(1) DEFAULT 0 NOT NULL;
DROP INDEX idx_nowo_chat_message_unread ON nowo_chat_message;
CREATE INDEX idx_nowo_chat_message_unread ON nowo_chat_message (conversation_id, thread_root_id, id, author_id, deleted_at);
CREATE TABLE nowo_chat_message_revision (id INT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, edited_at DATETIME NOT NULL,
  message_id INT NOT NULL, INDEX idx_nowo_chat_revision_message (message_id, id), PRIMARY KEY (id));
CREATE TABLE nowo_chat_thread_read (id INT AUTO_INCREMENT NOT NULL, last_read_reply_id INT DEFAULT NULL,
  following TINYINT(1) DEFAULT 1 NOT NULL, updated_at DATETIME NOT NULL, root_message_id INT NOT NULL, user_id INT NOT NULL,
  UNIQUE INDEX uniq_nowo_chat_thread_read (root_message_id, user_id), PRIMARY KEY (id));
CREATE TABLE nowo_chat_idempotency (id INT AUTO_INCREMENT NOT NULL, result JSON DEFAULT NULL, created_at DATETIME NOT NULL,
  idempotency_key VARCHAR(80) NOT NULL, request_hash VARCHAR(64) NOT NULL, user_id INT NOT NULL,
  INDEX idx_nowo_chat_idempotency_at (created_at), UNIQUE INDEX uniq_nowo_chat_idempotency (user_id, idempotency_key), PRIMARY KEY (id));
-- plus the foreign keys Doctrine generates: thread_root_id and the revision / thread tables ON DELETE CASCADE,
-- the forward columns ON DELETE SET NULL
```

**Nothing changes until you enable the items:**

```yaml
nowo_chat_kit:
    profiles:
        default:
            message_menu:
                forward: { enabled: true }        # max_targets: 5, from_support: false
                threads: { enabled: true }
                edit_history: { enabled: true }   # max_revisions: 20
```

- A host whose `message_menu.order` lists the items keeps its order: add `thread` and `forward` to show them.
- A host that overrides `nowo_chat_message_menu` renders the new items with `data-part="menu-thread"` and
  `data-part="menu-forward"`.
- Implementations of `ChatMessageActionsInterface` (introduced in 1.35) add `forward()`, `thread()`,
  `replyInThread()` and `revisions()`.
- `ChatService::edit()` with the same text as stored is no longer an edit (no "edited" mark, no event).
- Messages of the main timeline, the unread counts, the list previews and `findLatest()` leave thread replies out.
  Queries of your own on `nowo_chat_message` should add `thread_root_id IS NULL` where they mean the main timeline.
- **Privacy:** previous texts and thread read state are personal data. Document them in your privacy notice;
  `ChatPersonalData` exports and erases them.

## To 1.35.0

From **1.34.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **1.34.1**:

```bash
composer update nowo-tech/chat-kit-bundle nowo-tech/ui-kit-bundle nowo-tech/transaction-doctrine   # ui-kit ^2.58.1, transaction-doctrine ^1.6
php bin/console doctrine:migrations:diff   # then review and run the migration
```

**Schema (additive).** The richer message menu adds:

- two tables: `nowo_chat_saved_message` and `nowo_chat_read_mark`;
- three columns with defaults, so there is no data migration: `nowo_chat_participant.receipt_message_id` (nullable;
  null means "same as `last_read_message_id`"), `nowo_chat_user_settings.share_read_times` (default true) and
  `nowo_chat_user_settings.read_times_shared_since` (nullable).

The names follow `doctrine.table_name_prefix` / `table_prefix`, and the user columns follow `doctrine.user_reference`,
as every other chat table. On MySQL / MariaDB (default names, `relation` mode) the migration is equivalent to:

```sql
ALTER TABLE nowo_chat_participant ADD receipt_message_id INT DEFAULT NULL;
ALTER TABLE nowo_chat_user_settings ADD share_read_times TINYINT(1) DEFAULT 1 NOT NULL, ADD read_times_shared_since DATETIME DEFAULT NULL;
CREATE TABLE nowo_chat_saved_message (id INT AUTO_INCREMENT NOT NULL, saved_at DATETIME NOT NULL, message_id INT NOT NULL,
  user_id INT NOT NULL, INDEX idx_nowo_chat_saved_message_list (user_id, saved_at, id),
  UNIQUE INDEX uniq_nowo_chat_saved_message (user_id, message_id), PRIMARY KEY (id));
CREATE TABLE nowo_chat_read_mark (id INT AUTO_INCREMENT NOT NULL, started_at DATETIME NOT NULL, up_to_message_id INT NOT NULL, read_at DATETIME NOT NULL,
  participant_id INT NOT NULL, INDEX idx_nowo_chat_read_mark_upto (participant_id, up_to_message_id),
  INDEX idx_nowo_chat_read_mark_at (read_at), PRIMARY KEY (id));
-- plus the foreign keys (ON DELETE CASCADE) Doctrine generates
```

**What appears without configuration.** The message menu now shows the quick reactions row (with **More…**), Quote,
Copy text and Mark unread from here, with separators between groups. Save for later and Message info stay off until
you enable them:

```yaml
nowo_chat_kit:
    profiles:
        default:
            message_menu:
                save: { enabled: true }          # Saved list: GET /chat/saved, dock entry
                message_info: { enabled: true }  # who read it (and when: reciprocal preference)
```

- With `quick_reactions.picker` (default on), the reaction endpoint also accepts the picker's emoji. Set it to `false`
  to keep only `reactions`. A `quick_reactions.emojis` entry outside the accepted set fails the container build.
- **Conflict answers** carry `code` (`CONFLICT_001` | `CONFLICT_002`) in the JSON body and the `X-Conflict-Code`
  header. Retry on `CONFLICT_001` (with `Retry-After`), read again on `CONFLICT_002`.
- **Privacy:** read times are personal data. Message info stores them only with `message_info.read_times` (default
  true once `message_info` is enabled), and only for people who keep **Share read times** on. Document the purpose in
  your privacy notice. Your GDPR export and erasure through `ChatPersonalData` cover the new rows.
- A host that overrides the `nowo_chat_message_menu` block keeps its markup. To get the new items, render them with
  their `data-part="menu-<name>"` (see [USAGE](USAGE.md#message-menu-135)).

## To 1.34.0

From **1.33.0**:

```bash
composer update nowo-tech/chat-kit-bundle nowo-tech/transaction-doctrine
```

**409 (was 503).** A transient storage failure on a ChatKit route (deadlock, lock wait timeout, `TransientStorageFailure`)
now answers **409 Conflict + `Retry-After`**, the status of the shared `ConflictResponsePolicy` of
nowo-tech/transaction-doctrine 1.3 (required `^1.3`). The API body (`{"ok": false, "error": "unavailable"}`) and the
unique-key 409 (`"conflict"`) are unchanged. `conflict_response.status: 503` keeps the old status:

```yaml
# config/packages/nowo_transaction_doctrine.yaml
nowo_transaction_doctrine:
    conflict_response:
        status: 503   # 409 (default) or 503
        retry_after: 1
```

- **Hosts that never register `Nowo\TransactionDoctrine\Symfony\NowoTransactionDoctrineBundle` move to 409 too** (the
  listener falls back to `new ConflictResponsePolicy()`: 409, 1 s). The only way back to 503 is to register that bundle
  in `config/bundles.php` and set `conflict_response.status: 503`.
- Clients that retry on 503 + `Retry-After` must also retry on 409 + `Retry-After`; tell `error: "unavailable"` (retry the
  same request) from `error: "conflict"` (another request won).
- A write that already committed part of its work (`ConcurrencyConflict` with `committed: true`) is answered with the same
  status but **without** `Retry-After` and with `message` asking to reload: never retry it blindly.
- Chat pages now throw `HttpException(409|503)` with the storage error as previous, instead of
  `ServiceUnavailableHttpException`; match on the status, not the class, in a custom error page.
- New `ChatConflictResponseFormatter` (tag `nowo_transaction_doctrine.conflict_response_formatter`): if you list ChatKit
  routes in `nowo_transaction_doctrine.controller_routes`, the responder's answer for `nowo_chat_api_*` routes uses
  ChatKit's JSON shape.

## To 1.33.0

From **1.32.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Requires `nowo-tech/ui-kit-bundle` **^2.54** (`composer update nowo-tech/ui-kit-bundle nowo-tech/chat-kit-bundle`). No BC break
in behaviour, but the markup changes: hosts with snapshot (golden-file) tests of the dock or message markup, or of the dock
configuration (`endpoints.messageLink`), will see a diff and must update them.

- Every message now has a **More actions** kebab (UiKit kebab, Reply / Edit / Copy link / Pin / Delete) and is focusable
  (`tabindex="0"`, `data-nowo-ui-context-menu-scope`). A host that overrides the `message` template (block
  `nowo_chat_template_messages`) keeps its markup and gets no kebab; to add it, copy the block `nowo_chat_message_menu`
  (keep its `data-part` attributes). To restyle it use the `.nowo-chat-msg__menu` rules.
- The **context menu** is off unless you opt in: set UiKit's `nowo_ui_kit.theme.context_menus: true` (your layout's
  UiKit `scripts` partial loads the runtime) or `nowo_chat_kit.profiles.<name>.web_ui.message_context_menu: true` (the
  dock loads UiKit's runtime itself). `false` keeps the browser's menu on messages even under the theme flag.
- New endpoint `POST /api/conversations/{uuid}/messages/{messageUuid}/link` → `{path}` (in the bundle's routes; nothing
  to import). It answers a root-relative path; the dock prefixes the page's own origin, so the `Host` header is never
  used. Same-origin check: the browser's `Sec-Fetch-Site` decides when it is sent (`same-origin` only); without it the
  `Origin` header is compared with the scheme and host Symfony sees. Behind a reverse proxy that terminates TLS, set
  `framework.trusted_proxies` (and the forwarded headers) so that scheme and host are the browser's, and
  `framework.trusted_hosts` to your domains; otherwise a browser that sends `Origin` without `Sec-Fetch-Site` gets
  `403 cross_origin` on Copy link. A client sending neither header still needs the CSRF header.
- If your application stores or renders its own message HTML, note that the presenter now strips
  `data-nowo-ui-context-menu*` and `data-nowo-ui-card` from it.

## To 1.32.0

From **1.31.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.32.0, from **1.31.x**. Nothing to change: without `runtime.retention_days` the bundle behaves exactly as in
1.31.1.

Optional: read the purge retention from a runtime setting (`.env` or database, changed live):

```bash
composer require nowo-tech/runtime-setting-contract:^1.0
```

```yaml
# config/bundles.php: Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle::class => ['all' => true]
# Source and writer: InstanceSettingsBundle >= 1.20 (runtime_setting.enabled: true binds them), RuntimeEnvBundle >= 1.6,
# or your own (nowo_runtime_setting: { source: <service id>, writer: <service id> }).
nowo_chat_kit:
    profiles:
        default:
            retention_days: '%env(int:CHAT_RETENTION_DAYS)%'   # stays the env fallback
            runtime:
                retention_days: chat.retention_days           # = { source: db_then_env, key: chat.retention_days }
```

- If you aliased `RetentionPolicyProviderInterface` to your own provider (1.31), remove the alias: the build refuses both
  (two sources for one value).
- If your application already registers its own runtime-setting definition for the chat retention (for example id
  `ops.chat_retention_days`), remove that definition and set ChatKit's `key` to the same id:
  `runtime: { retention_days: { key: ops.chat_retention_days, source: db_then_env } }`. Keeping both fails with a
  duplicate-definition error at runtime; keeping yours with ChatKit's default key makes ChatKit read
  `chat.retention_days` and ignore your stored value.
- Prefer `source: db_then_env` (the short form's default): unset means the configured `retention_days`. With
  `source: db` an unset value makes the purge fail and delete nothing (there is no bundle default).
- Values are bounded to 30..36500 days for every source: `nowo:runtime-setting:set` refuses anything else, and a value
  outside the bounds found in the source (a hand-edited row) makes the purge fail without deleting anything. Unlike the
  1.31 provider, a value below 30 is refused, not raised to 30.
- `on_error: fallback` is not accepted for this setting: the purge deletes data, so it fails closed.

## To 1.31.1

From **1.31.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.31.1. Hosts whose `retention_days` resolves to 0 or a negative number (for example `%env(int:CHAT_RETENTION_DAYS)%`
with a value such as `'1e100'`, which the `int:` processor turns into 0, or `'-5'`) will now see `nowo:chat:purge` log an
error ("Chat purge aborted") and exit with a failure instead of purging with a 30-day window. A non-numeric or empty
variable (`'abc'`, `''`) was never coerced: the `int:` processor throws when the command is built, so the command already
failed closed, without that log line. Fix the variable. Valid values (also 1 to 29, still raised to 30) and a
`RetentionPolicyProviderInterface` answering a usable value are unaffected.

## To 1.31.0

From **1.30.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Nothing to change: without a provider `retention_days` applies exactly as before.

Optional: read the retention from your own storage. Implement `Nowo\ChatKitBundle\Contract\RetentionPolicyProviderInterface`
and alias it (see [USAGE](USAGE.md#retentionpolicyproviderinterface-optional)). `nowo:chat:purge` asks it on every run;
null falls back to `retention_days`; the minimum of 30 days stays. The provider is not cached by the bundle: do not
memoize the answer in the service either, or a worker keeps the old value.

## To 1.30.0

From **1.29.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.30.0 (host application spec 239, load readiness).

- **New requires:** `nowo-tech/transaction-contract` ^1.0 and `nowo-tech/transaction-doctrine` ^1.1 (doctrine/dbal
  `^3.8.2 || ^4`, as before).
- **DBAL 3 only:** turn savepoints on (`doctrine.dbal.use_savepoints: true`; DBAL 4 always uses them). ChatKit's units
  of work nest inside your transactions and its race handling rolls back to savepoints; without them a refused or lost
  insert inside your transaction marks it rollback-only.
- **Schema:** one new table, `nowo_chat_ticket_counter` (with your `doctrine.table_name_prefix` / `table_prefix`).
  Generate a migration (`doctrine:migrations:diff`) or update the schema. Seeding it in the migration is optional:

  ```sql
  INSERT INTO nowo_chat_ticket_counter (counter_key, last_number)
  SELECT 'nowo_chat_conversation', COALESCE(MAX(ticket_number), 0) FROM nowo_chat_conversation;
  ```

  (both table names with your prefixes). Without it, the first ticket opened after the upgrade starts the counter after
  the highest existing number, without locking the conversation table.
- **Transaction runner:** ChatKit runs its writes on its own runner (`nowo_chat_kit.transaction_runner`) and never on a
  runner your application binds to `Nowo\TransactionContract\TransactionRunnerInterface` (DoctrineDeadlockRetryBundle's
  adapter, your own): such a runner drives your application's entity manager, so it would flush and commit your pending
  work with a chat write, and reset your manager after a chat failure. ChatKit defines no `TransactionRunnerInterface`
  service for your application. Transient failures are not retried by ChatKit: they answer 503 + `Retry-After`.
- **Ticket numbers:** still sequential and gap-free (a failed opening hands no number out); new guarantee: a number is
  never given again, even after the ticket was purged or erased. Numbers written outside ChatKit are skipped (the
  counter catches up).
- **Failures:** a deadlock, lock wait timeout or serialization failure on a ChatKit route answers 503 with
  `Retry-After` (was 500); a lost unique key race that cannot be resolved by reading the winner's row answers 409. The
  dock shows its usual error for a failed request (the person sends again); custom clients of the JSON API should retry
  a 503 after `Retry-After`.
- **Your entity manager after a failed ChatKit write** (`doctrine.private_entity_manager` off, ChatKit shares it): it is
  never reset or cleared by ChatKit, and your entities stay managed. Your pending changes are flushed on their own before
  the chat unit of work, so a chat failure never rolls them back. Refusals (look-alike users, limits, validation) come
  before any write, or roll the chat rows back. Only the ChatKit rows the failed unit added or changed are detached;
  ChatKit loads them again on its next call. A deadlock or lock wait inside the chat flush closes the manager (the ORM
  does, as in 1.29): your next flush in that request fails loudly, and ChatKit replaces the closed manager at the next
  request, message or command boundary, so a long-running worker never serves a later request with it. With the private
  entity manager on, your manager is never involved at all.
- **Workers:** for Messenger consumers and custom loops, see USAGE "High load"; DoctrineDeadlockRetryBundle's
  `worker_guard` is the recommended companion for your own writes.

## To 1.29.0

From **1.28.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.29.0, from **1.28.0**: additive, no migration, no configuration change.

```bash
composer update nowo-tech/chat-kit-bundle
```

- **Nothing changes until you alias the new port.** Without a `ChatAuthorBadgeProviderInterface` alias the page, the
  dock markup, the message API and the realtime payloads are byte for byte those of 1.28.0 (golden tests).
- **Author badges (optional).** Implement `Nowo\ChatKitBundle\Contract\ChatAuthorBadgeProviderInterface` and alias it
  ([USAGE — Author badges](USAGE.md#author-badges)). Answer by `ChatAuthorRef::$reference` exactly as given, in one
  query for the whole batch; keep no state between requests.
- **JSON consumers.** Messages may carry a new `authorBadges` array (`{label, variant, title}`); it is absent when the
  author has none. Render `label` / `title` as text only.
- **Template overrides.** If you override `page.html.twig` / `page_legacy.html.twig` (`nowo_chat_page_thread`) or the
  dock's `nowo_chat_template_messages` block, your copies keep working without badges; to show them, include
  `@NowoChatKitBundle/_author_badges.html.twig` after the author's name (page) or keep the
  `nowo_chat_template_author_badge` block (dock; without it the script draws a plain `span`). Restyle with the
  `.nowo-chat-author-badge` classes.
- **Assets.** Rebuild or re-install `nowo-chat.js` / `nowo-chat.css` (`assets:install`) if you bundle them yourself.

## To 1.28.0

From **1.27.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.28.0, from **1.27.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Only `doctrine.user_reference: string`, and only on a database whose user columns fold although the schema check
passed (a column altered, or a migration rolled back, after the check of the request, or a connection switched to
another database inside the request; since 1.27.1 the check runs once per request and connection).

A read by user that comes back with a look-alike's row still ignores it and degrades — unsaved defaults from
`ChatUserSettingsRepository::forUser()`, null from the `findOneFor()` of the participant and reaction repositories —
and now logs a PSR-3 **warning** naming the column and a keyed hash of the asked user's reference (never the
reference itself; see SECURITY.md "Logging"), once per column and user key and request. New: the write into that same
column that would follow such a read throws `ChatUserLookAlikeException` (a `LogicException`) before `persist()`
(`ChatService::participant()` and the methods that go through it, `ChatService::toggleReaction()`,
`ChatUserSettingsRepository::save()`), because that insert would hit the look-alike's unique key inside the flush and
close the host entity manager. `ChatAutoReplier` catches it and skips the automatic reply, so sending a message never
fails for this. Writes to other tables are not affected.

Two writes that have no read before them are protected too: `ChatService::openDirect()` between two references that a
folding column could take for one (`bob` / `Bob`) throws `ChatUserLookAlikeException` and writes nothing when the
participant column folds (inside one transaction, so nothing is left behind), and `ChatMentions::sync()` writes the
second of two such mention rows only after a read shows the column keeps them apart: on a folding column the message
keeps one row and the second person is notified once. On exact columns nothing visible changes: both participant
rows and both mention rows are written, and everyone is notified once.

`ChatPersonalData::export()` now filters every list byte for byte, so on a folding column the export never contains a
look-alike's messages, pins, quick replies or links (it did in 1.27.0 and 1.27.1). Nothing to change in the host.

If those warnings appear, run the `ALTER TABLE` of ["String user references"](#to-1270) again: the chat is reading
and writing on columns that treat `bob`, `Bob` and `bob ` as one person.

## To 1.27.1

From **1.27.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

No configuration, schema or contract change. Four notes:

1. **Rebuilt browser assets.** `src/Resources/public/js/nowo-chat.js` carries the dock fix, so a host that copies or
   bundles the asset itself (`bin/console assets:install`, an importmap, its own asset build) must pick up the new
   file. Hosts whose page scroller is an inner element — a fixed header above a scrolling main column — and that mark
   a static footer with `data-nowo-chat-avoid` now get the dock resting on top of that footer instead of covering it.
   Nothing to configure.
2. **`doctrine.user_reference: string` on MySQL 8 / MariaDB: check the collation of your user columns.**
   `utf8mb4_bin` is a binary but **PAD SPACE** collation there (`'bob '` equals `'bob'`), so it no longer counts as
   exact and the schema guard refuses it, naming the columns and the collations it does accept. Use
   `utf8mb4_0900_bin` on MySQL 8 and later, `utf8mb4_nopad_bin` on MariaDB; `utf8mb4_bin` stays accepted on MySQL 5.7,
   which has no NO PAD collation and where the reference format rule (no leading or trailing whitespace) keeps the
   comparison exact. If you ran the `ALTER TABLE` of "String user references" with `utf8mb4_bin` on MySQL 8 or
   MariaDB, run it again with the right collation before deploying. PostgreSQL and SQLite are unaffected.
3. **`doctrine.user_reference: string`: the schema check now runs once per request**, not once per process, because
   `ChatRequestBoundaryListener` clears it at every request, command and message boundary. That is one
   `information_schema` read per request that touches the chat (and none in a request that does not), and a database
   switched between two requests of the same worker is checked again instead of trusting the earlier pass. The pass is
   held per `Connection` object: it does not distinguish the same database name on a different server, nor a
   `USE other_db` issued on that connection inside one request.
4. **`doctrine.user_reference: id` / `string` with integer ids of 19 digits.** `ChatUserReferences::isCanonicalId()`
   now accepts up to 19 digits bounded by `ChatUserReferences::MAX_ID` (`9223372036854775807`), so snowflake-style
   bigint ids (>= 10^18) are resolved through `ChatDirectoryInterface::findByIds()` again instead of being dropped.
   Note the type change that follows: for such a key `ChatUserReferences::idOrKey()` returns an **`int`** where 1.27.0
   returned a `string`, and that value reaches the Mercure payloads, `SendChatDigestMessage` and `ChatMentions`. A
   host that compares those values loosely is unaffected; one that compares them with `===` against a string, or
   serialises them and expects a quoted JSON value, must accept the integer form. Anything above `PHP_INT_MAX` stays
   a string reference.

## To 1.27.0

From **1.26.4**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target 1.27.0, from **1.26.4**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Nothing to change: with the same configuration and the same services the bundle behaves as 1.26.4, and no migration is
needed in any of the existing modes (`relation`, `id`). A migration is needed only when you opt in to the new
`doctrine.user_reference: string` (two columns, the binary collation; see "String user references" below). The opt-in
private entity manager needs no schema change.

### Framework-free port twins (REQ-ARCH-001 rule 3)

`ChatChannelProviderInterface`, `ChatRealtimeInterface` and `CurrentChatUserResolverInterface` are deprecated (removed
in 2.0) and keep working unchanged. To move a service, implement the twin and alias either id to it:

| Deprecated | Implement instead | Change |
|---|---|---|
| `ChatChannelProviderInterface` | `ChatChannelSourceInterface` | `contextChannel(ChatUserInterface $user, ChatRequestContext $page)`: read `$page->path`, `$page->route`, `$page->routeParam('slug')`, `$page->query` instead of the `Request` |
| `ChatRealtimeInterface` | `ChatRealtimeTransportInterface` | `browserHubUrl(ChatRequestContext $request)`: `$request->origin()` is `Request::getSchemeAndHttpHost()` |
| `CurrentChatUserResolverInterface` | `ChatParticipantResolverInterface` | `resolve(?ChatSecurityUser $user)`: map `$user->identifier` (or `$user->id`) to the participant; the security user object is not passed |

```yaml
# config/services.yaml — either line works
Nowo\ChatKitBundle\Contract\ChatChannelProviderInterface: '@App\Chat\ProjectChannels'
Nowo\ChatKitBundle\Contract\ChatChannelSourceInterface: '@App\Chat\ProjectChannels'
```

Keep the write and mention policies (`ChatChannelWritePolicyInterface`, `ChatChannelMentionPolicyInterface`) on the
same class. A class implementing both the old interface and the twin is asked through the old one until 2.0. A port
service that implements neither now fails the container build (it failed at the first call before).

### Private entity manager (REQ-ARCH-001 rule 6, opt-in)

```yaml
nowo_chat_kit:
    profiles:
        default:
            doctrine:
                private_entity_manager: true
                # entity_manager: default   # the manager that maps the chat entities
```

Recommended. Up to 1.26 every chat write flushed your default entity manager (your pending changes included). With the
option, the chat writes through its own manager on the same connection; your manager is never flushed, cleared or
closed by the bundle. No schema change. Check after enabling it:

- code that relied on a chat call flushing **your** pending changes must call `flush()` itself;
- users read from chat rows are the private manager's instances: compare users by id (`getId()`), never with `===`;
- chat entities you load through **your** manager are not the ones the bundle writes: change chat rows through the
  ChatKit services only;
- inside your own transaction the chat rows are part of it (shared connection); the bundle's own writes run in
  savepoints.

Setting it to `false` explicitly is deprecated (it becomes the only mode in 2.0); leaving it unset keeps 1.26 behaviour.

### String user references (REQ-ARCH-001 rule 2, opt-in `doctrine.user_reference: string`)

Nothing changes for integer ids, in `relation` or `id` mode (no new column, no collation change). To key chat users by a
string (UUID, ULID, IdP subject) instead of an integer surrogate:

1. Set `doctrine.user_reference: string` (the `id` mode with string references).
2. Every chat user class implements `ChatUserReferenceInterface::getChatUserReference(): string` (1–64 characters, no
   whitespace at either end, no control or format characters; `getId()` may return null). Users of both kinds never mix
   (audit OJ-L1: a reference `"42"` must not meet the integer id 42): in `string` mode a user without the interface is
   unreachable and refused when a chat row is written, in `id` mode a user with it is refused the same way, and a
   configured `user_class` of the wrong kind fails the container build.
3. Your `ChatDirectoryInterface` also implements `ChatUserReferenceDirectoryInterface::findByReferences(list<string>)`,
   returning users whose reference is **exactly** one of those asked (no case, accent, padding or Unicode-normalisation
   folding; the bundle drops any other answer).
4. Migrate: `nowo_chat_conversation` gains two nullable columns, `direct_user_low` and `direct_user_high`
   (`VARCHAR(64)`), and on MySQL / MariaDB every user reference column gets the binary NO PAD collation. **This is
   enforced (audit OJ-M1):** on MySQL / MariaDB the bundle checks once per request (`information_schema`) that the
   columns exist and compare byte for byte, and until then every chat query or write by user throws a `LogicException`
   naming the columns (fail closed: a folding column would let look-alikes read each other's rows, and a unique-key
   clash between them would close the entity manager). Existing `id`-mode stored values (integer ids) must be rewritten
   to your references by your own migration when you switch.

**Before the `ALTER` (MySQL / MariaDB): look for references that the old collation folds together.** Integer ids cannot
collide; run these only if string references were already written (e.g. by a custom import). `TRIM`, `DISTINCT`,
`LOWER` and `COLLATE …_ai_ci` fold too, so compare the bytes:

```sql
-- Participant rows: references equal under the column's collation but different bytes.
SELECT a.user_id, HEX(a.user_id), b.user_id, HEX(b.user_id)
  FROM nowo_chat_participant a JOIN nowo_chat_participant b
    ON a.user_id = b.user_id AND CAST(a.user_id AS BINARY) <> CAST(b.user_id AS BINARY)
 GROUP BY a.user_id, b.user_id;
-- The same check for the other user columns: nowo_chat_message.author_id / deleted_by_id / pinned_by_id,
-- nowo_chat_reaction.user_id, nowo_chat_message_mention.user_id, nowo_chat_user_settings.user_id,
-- nowo_chat_quick_reply.user_id, nowo_chat_conversation.support_owner_id / assignee_id / resolved_by_id,
-- nowo_chat_conversation_link.created_by_id.
```

Then (adapt the table names to `doctrine.table_name_prefix` / `table_prefix`). The collation to use is
`utf8mb4_0900_bin` on MySQL 8 and later and `utf8mb4_nopad_bin` on MariaDB. **`utf8mb4_bin` is accepted on MySQL 5.7
only** (1.27.1): it is a binary but PAD SPACE collation, so on MySQL 8 and on MariaDB `'bob '` still equals `'bob'`
and the guard refuses it; 5.7 has no NO PAD collation at all, and there the reference format rule — no leading or
trailing whitespace — is what keeps the comparison exact:

```sql
ALTER TABLE nowo_chat_conversation
    ADD direct_user_low VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    ADD direct_user_high VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY support_owner_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY assignee_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY resolved_by_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
ALTER TABLE nowo_chat_participant MODIFY user_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE nowo_chat_message
    MODIFY author_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY deleted_by_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL,
    MODIFY pinned_by_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
ALTER TABLE nowo_chat_reaction MODIFY user_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE nowo_chat_message_mention MODIFY user_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE nowo_chat_user_settings MODIFY user_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE nowo_chat_quick_reply MODIFY user_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL;
ALTER TABLE nowo_chat_conversation_link MODIFY created_by_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
```

`doctrine:migrations:diff` generates the same in `string` mode (the collation comes from the bundle's schema listener).
Until the `ALTER` the chat refuses to work (see step 4). On top of the collation, every lookup by user is re-checked
byte for byte in PHP (participant rows, settings, quick replies, mentions and their counts, reactions, support threads,
direct peers, push recipients, the erasure), lists read on until a page holds only exact rows, and the unread counts
compare the user columns as binary in SQL.

Also: `ChatAccess::usersByIds()` now returns users keyed by `ChatUserReferences::key()` (the integer id stays an
integer array key), `ChatConversation::directUserKeys()` / `peerKeyOf()` work for both kinds of pairs, and
`ChatPersonalData::eraseFormerAccount()` takes the string reference of a gone account.

### Calling the chat by id

New `ChatMessagingInterface` (autowire it): the same operations as `ChatServiceInterface` by public uuid, answering
with `ChatConversationView` / `ChatMessageView` / `ChatParticipantView`. `edit()`, `delete()`, `toggleReaction()` and
`pin()` take the conversation uuid and the message uuid; `edit()` takes the actor first. Every method with an actor
authorizes it like the JSON API does; an unknown uuid and a forbidden one both throw `ChatNotFoundException` (`$what`,
`$uuid`). Use `can($actor, $conversationUuid, ChatMessagingInterface::SEND)` (VIEW, SEND, MODERATE, RESOLVE, PIN, EDIT,
DELETE, REACT) to authorize by uuid. `ChatServiceInterface` is not deprecated (it still leaves authorization to you).

## To 1.26.4

From **1.26.3**:

```bash
composer update nowo-tech/chat-kit-bundle
```

### Exact channel keys (house rule LQ)

**Who is affected:** hosts on MySQL or MariaDB. PostgreSQL and SQLite need nothing.

1. **Channel keys must follow the `ChatChannelKey` rule**: 1–120 bytes of UTF-8, no whitespace at either end and no
   control or format characters (zero-width spaces and joiners, bidirectional overrides, the BOM). `project:<uuid>`
   and any printable key pass. A key that breaks the rule is now an unknown channel: the API answers 404 and
   `ChatService::openChannel()` throws a `LogicException`. Keys are compared byte for byte, so `project:Acme` and
   `project:acme` are two channels; make `ChatChannelProviderInterface::find()` return the canonical key.
2. **Give `channel_key` the binary collation.** New schemas get it from `ChannelKeyCollationListener`;
   `doctrine:migrations:diff` (or `doctrine:schema:update --dump-sql`) shows the change for an existing table. By hand
   (default table name; use yours when `doctrine.table_prefix` / `table_name_prefix` are set):

   ```sql
   -- MySQL 8.0 / 8.4
   ALTER TABLE nowo_chat_conversation MODIFY channel_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin DEFAULT NULL;
   -- MariaDB
   ALTER TABLE nowo_chat_conversation MODIFY channel_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin DEFAULT NULL;
   -- MySQL 5.7
   ALTER TABLE nowo_chat_conversation MODIFY channel_key VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL;
   ```

   The change only makes comparisons stricter, so it never fails on existing rows: any two keys the old unique key
   accepted are also distinct under the binary collation. Until it runs, the PHP re-check already keeps every channel to its
   exact key, and a look-alike of a channel that is already open fails with a unique-key error instead of opening it.
3. **Check existing rows before or after the `ALTER`.** A channel whose provider key differed only in case, accents or
   trailing spaces from an older one was attached to the older conversation; that conversation keeps its stored key
   and stays with the channel that created it. Find rows whose stored key the provider no longer returns exactly, and
   rows with padded keys (they no longer open and are no longer listed):

   ```sql
   SELECT id, uuid, HEX(channel_key) FROM nowo_chat_conversation
   WHERE channel_key IS NOT NULL
     AND (CAST(channel_key AS BINARY) <> CAST(TRIM(channel_key) AS BINARY) OR channel_key REGEXP '[[:cntrl:]]');
   ```

   The comparison is done on bytes because a PAD SPACE collation (MariaDB's default `utf8mb4_uca1400_ai_ci`,
   `utf8mb4_unicode_ci`, `utf8mb4_general_ci`) calls `team:ops ` and `team:ops` equal, so a plain
   `channel_key <> TRIM(channel_key)` misses every key with trailing spaces there.

   Participant rows that members of the other channel received in it grant nothing (`ChatAccess::canView()` checks
   the provider for the stored key); remove them if you want their unread counters gone:
   `DELETE FROM nowo_chat_participant WHERE conversation_id = ? AND user_id IN (...)`. For a padded key, either fix
   the provider key and update the row to the exact key, or leave the row: its channel is simply no longer reachable.

## To 1.26.3

From **1.26.2**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.26.2

From **1.26.1**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install   # nowo-chat.js changed
```

No PHP, schema, configuration, template or API change. Client-side fixes only:

- **After a realtime reconnection**, each open window (and the full-page thread) sends one more `GET …/messages`
  request (plus one `?before=` request per older page it shows, up to 10 requests in all) to refresh edits, deletions
  and reactions made while the connection was down. Rate limits sized for 1.26.1 keep working: it happens on a
  reconnection only, at most once every 30 s per window, never on the 60 s tick. If your end-to-end tests reopened a window after a reconnection to see an edit or a deletion, that
  workaround can go.
- **Cache paint:** the server's newest page replaces the cached lines unless its first message is already cached.
  Nothing to change.

## To 1.26.1

From **1.26.0**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install   # nowo-chat.js changed
```

No schema, configuration or template change. Everything is backward compatible:

- **Open windows catch up after a dropped realtime connection.** Nothing to configure. If your end-to-end tests worked
  around the stale window (reopening it after a reconnection), the workaround can go.
- **`lastMessageId`** is a new key of the conversation summary JSON (after `lastMessageAt`; set on list rows, `null`
  without a message or where `lastMessage` is `null`). Clients that compare the summary keys exactly must allow it.
- **Bundlers that import the TypeScript:** `ChatRealtime`'s constructor takes an optional fourth argument `onResumed`;
  `ThreadView` gains `resync()` and `syncedId()`; `ChatApiError` gains `retryAfter` (optional fourth constructor
  argument). Rebuild as usual.
- **CSRF token ids (docs).** If `framework.csrf_protection.stateless_token_ids` lists `nowo_chat` (or `nowo_chat_page`),
  remove it: with a stateless id every chat request after sign-in is refused. See
  [CONFIGURATION — CSRF token ids](CONFIGURATION.md#csrf-token-ids).

## To 1.26.0

From **1.25.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **1.25.1**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install   # nowo-chat.css and nowo-chat.js changed
```

No schema change. Everything is backward compatible:

- **Sidebar rows.** The `sidebar-item` template (block `nowo_chat_template_sidebar`) gained the `status`, `preview` and
  `close` hooks. A host that overrides it may add them (see `_templates.html.twig`); an override without them keeps the
  1.25 look (no custom status, preview or Close button). Bundlers that import the TypeScript rebuild as usual.
- **Phone layout.** `.nowo-chat-pagemode.has-sidebar { grid-template-columns: … }` now sits inside
  `@media (min-width: 769px)`. A host workaround that forced one column on phones (e.g.
  `@media (max-width: 768px) { .nowo-chat-pagemode.has-sidebar { grid-template-columns: minmax(0, 1fr); } }`) can go.
- **Dialog runtime (opt-in).** To have the sidebar actions open as dialogs on every page without adding UiKit's
  `js/nowo-ui-dialog.js` to your layout, set `web_ui.dock.dialog_runtime: true`. Pages that already load it are
  untouched (the dock never loads a second copy).
- **CSRF refresh.** The new route `nowo_chat_api_csrf` (`GET {prefix}/api/csrf`) sits under the bundle's route
  import like the rest of the API. If your `security.yaml` lists the chat API paths one by one, or your application
  allows chat routes by name (e.g. an access catalogue of `nowo_chat_api_*` names), add it with the same access as
  `/api/conversations`; without it the refresh fails closed into the 1.22.1 reload notice. It returns the session's CSRF
  token: never enable credentialed CORS (`Access-Control-Allow-Credentials`) on the chat prefix. The 1.22.1
  `chat.session_stale` notice now shows only when the token cannot be refreshed. The settings screen's
  `saveChatPreference()` and the full-page `markPageRead()` still post with the token they were given (one-shot, no
  refresh).

## To 1.25.1

From **1.25.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

No schema change, no migration, no configuration change.

- **Section providers:** `ChatSidebarSection` throws `InvalidArgumentException` when an item is not a
  `ChatSidebarItem` or an action is not a `ChatSidebarAction`. A provider yielding something that is not a
  `ChatSidebarSection` is refused too. Either way, the bundle logs the error and leaves that provider's sections out;
  the other sections still show. If your logs show `Chat sidebar provider … failed`, fix the provider: it was already
  breaking the whole sidebar endpoint in 1.25.0.
- **`web_ui.page.open_recent`:** focus alone no longer marks the opened conversation read. A pointer, touch, wheel or
  key inside it, or a Tab into it, still does. A host script that moves focus into the chat thread on load no longer
  sends the read receipt for the viewer. Nothing to change.

## To 1.25.0

From **1.24.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

### Target 1.25.0: sidebar sections

From **1.24.x**: `composer update nowo-tech/chat-kit-bundle`. Additive; no schema change, no migration.

- **Requirement:** `nowo-tech/ui-kit-bundle` **^2.33.1** (was ^2.2). The sidebar's action dialogs are UiKit remote form
  dialogs (`remote_form_dialog` partial, multi-step answers and the shared fragment filter of 2.33.1). A host on an
  older UiKit gets a Composer conflict and must upgrade UiKit too; read UiKit's UPGRADING from your version, in
  particular **2.28** (every dialog announces `nowo:overlay-open` / `-close`, and drawers make the shell `inert`).
- **Behaviour unchanged by default.** Without a `ChatSidebarSectionProviderInterface` service and with
  `web_ui.dock.sidebar_sections` and `web_ui.page.open_recent` off (their defaults), the dock configuration keys and the
  behaviour are the 1.24 ones: no `sidebar` / `openRecent` keys, no dialogs, the flat list with its filters. The markup
  is not byte-identical: `_templates.html.twig` always prints the three new inert `<template>`s (block
  `nowo_chat_template_sidebar`), and the `i18n` strings of the dock configuration carry the 8 new `chat.sidebar_*`
  keys.
- **Deliberate layout change once a section provider exists:** the full-page chat (page mode) shows the grouped,
  collapsible sidebar instead of the flat list under **All** without a search: **Recent** (toggle **Unread**), your
  sections, **Direct messages and groups** (every listed conversation none of your sections shows), compact Slack-style
  rows (icon or avatar, name, muted, `@`, unread count) instead of the two-line rows with preview and time, and a wider
  list column (`minmax(280px, 380px)` instead of `minmax(260px, 340px)`). The other filters (Unread, Projects, Support,
  Closed) and the search still list flat, exactly as before. The floating dock keeps the 1.24 list unless you set
  `web_ui.dock.sidebar_sections: true`.
- **Templates:** `_templates.html.twig` gains the block `nowo_chat_template_sidebar` (templates `sidebar-section`,
  `sidebar-item`, `sidebar-action`) and `dock.html.twig` the block `nowo_chat_sidebar_dialogs` (the two dialogs). A
  host that copied `_templates.html.twig` whole keeps the flat list (the script needs `sidebar-section`); one that
  extends it and overrides blocks gets them.
- **Icons:** `nowo_chat_kit.icons` gains `lock` (`tabler:lock`) and `plus` (`tabler:plus`). With `icon_set: ux_icon`
  and a local icon set, add them (or the built-in SVG is used).
- **Browser storage:** folded sections and the Recent / Unread choice are kept per viewer in `localStorage`
  (`nowo-chat-sidebar:<public id>`), cleared with the other chat keys on logout; unavailable storage only means they
  are not remembered.
- **The host application:** register your Channels section as a provider (see [USAGE](USAGE.md#sidebar-sections-125)); the
  temporary `/dashboard/chat/channels` tabs (`chat/layout.html.twig`) can then go. "Browse channels" and "Create
  channel" are two `ChatSidebarAction`s with a `dialogUrl` served by your `RemoteDialogResponder` controllers.

## To 1.24.0

From **1.23.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

Target **1.24.0** (from **1.23.x**): `composer update nowo-tech/chat-kit-bundle`.

### Chat room channels (host application spec 184)

No schema change: system lines use the existing nullable `author_id` and the `kind` column, the mute uses the existing
`muted_until` column. Nothing changes until you use the new options, except:

- **New route** `nowo_chat_api_mute` (`POST` / `DELETE /api/conversations/{uuid}/mute`), loaded by the bundle's
  `routes.php` import like the others; the dock configuration's `endpoints` gains `mute`.
- **A bell button in each conversation's header** (`data-part="mute"`, class `nowo-chat-window__mute`). A host that
  copied `nowo_chat_template_window` keeps working without it (the script skips a missing bell); add the button from the
  bundle's block to offer muting. With `icon_set: ux_icon` the icons are `tabler:bell` / `tabler:bell-off`: make sure
  your UX Icons setup can serve them (or map `icons.bell` / `icons.bellOff`).
- **JSON**: list rows and `GET /api/conversations/{uuid}` gain `mutedUntil` (null unless the person muted it); a message
  gains `mentionAll` only when it has one. Clients that compare key lists exactly must allow them.
- **Muted conversations** (rows whose `muted_until` lies in the future, e.g. set by your own code before 1.24) no
  longer count in `unreadTotal` / the launcher badge and ring no sound.
- **New limiter** `nowo_chat_mention_all` (`limits.mention_all_per_hour`), prepended like the others.

Optional, to adopt spec 184:

- Replace a `ChatVoter` decorator that blocks writes in archived rooms with `new ChatChannel(..., readOnly: true)` or
  `ChatChannelWritePolicyInterface` on your channel provider (both enforced server side by the bundle).
- Replace system lines posted as `ChatMessage::bot()` (shown as the support assistant) with
  `ChatService::postSystemLine()`.
- Implement `ChatChannelMentionPolicyInterface` on your channel provider to offer `@channel` / `@here`.
- Set `web_ui.channels_url` for the **Browse or create channels** link; put your own buttons in the
  `nowo_chat_dock_header_actions` / `nowo_chat_window_header_actions` blocks.
- Templates: a copy of `nowo_chat_template_dock` / `nowo_chat_template_window` / the picker misses the new blocks;
  re-copy them from the bundle if you want the hooks.

### DDD / hexagonal ports

Additive; nothing to change unless you adopt them:

- **`ChatServiceInterface`** (alias of `ChatService`): the bundle's controllers and `ChatSupportTickets` now depend on
  the interface. Type-hint it in your code; decorate it to audit or project chat activity. A decorator of the concrete
  `ChatService` service id keeps working but no longer reaches the bundle's controllers — decorate the interface.
- **`CurrentChatUserResolverInterface`** (default `SecurityChatUserResolver`: the security user when it implements
  `ChatUserInterface`, as before). Alias it to your own to map a security user that is a DTO / wrapper to its chat
  participant; the voter, the dock and every chat controller use it.
- **Event DTOs**: every event keeps its entity properties and gains read-only views — `messageView()`
  (`ChatMessageView`), `conversationView()` / `ticketView()` (`ChatConversationView`), `linkView()` (`ChatLinkView`)
  and public-id accessors (`byPublicId()`, `mentionedPublicIds()`, `requesterPublicId()`, `assigneePublicId()`).
- New private `*Ref` properties on the entities (unmapped in the default mode; no schema change) and the getters
  `get<Relation>Reference()`.

### Optional: `doctrine.user_reference: id`

The chat tables stop pointing at your user table: no `resolve_target_entities`, no foreign keys; each user column holds
the user id as text, and users come from your `ChatDirectoryInterface`. Steps:

1. Set `nowo_chat_kit.profiles.<default>.doctrine.user_reference: id` (`user_class` may go).
2. Generate the migration: `bin/console doctrine:migrations:diff`. It drops the foreign keys from the chat tables to
   your user table, changes the eight user columns (`author_id`, `deleted_by_id`, `pinned_by_id` on messages;
   `support_owner_id`, `resolved_by_id`, `assignee_id` on conversations; `created_by_id` on pinned links; `user_id` on
   participants, reactions, mentions, quick replies and user settings) to `VARCHAR(64)` and adds the six indexes listed
   in [CONFIGURATION](CONFIGURATION.md#user-references-124). The values stay the same ids, now as text. Review it:
   on PostgreSQL the type change may need `USING <column>::varchar`; on MySQL the foreign keys must be dropped before
   the columns change (the generated order does that).
3. Call `ChatPersonalData::erase($user)` from your account deletion, **before** the account goes (nothing cascades any
   more). It is mandatory, not only for privacy: without foreign keys, a user id reused later (a manual import, an
   auto-increment reset) would inherit the old account's direct threads, tickets, settings and quick replies. For an
   account that is already gone, call `ChatPersonalData::eraseFormerAccount($userId, $publicId, $displayName)`: the
   id removes its rows, the former chat public id scrubs `@[Name](publicId)` tokens in other people's messages, the
   former display name scrubs bot and system lines. Run it server side only (a cleanup job, a console command), never
   from request input; it refuses an id the directory still returns, and it does not exist in `relation` mode. An
   object that only returns the id (such as `UnresolvedChatUser`)
   leaves the mention tokens and the names behind.
   User ids must be integers (`ChatUserInterface::getId(): ?int`); UUID-keyed users are not supported yet.
4. Code that queried the chat entities with DQL on `author`, `user`, `supportOwner`, … must use the reference fields
   (`authorRef`, `userRef`, …) in this mode, or the bundle's repositories.

Back to `relation`: the reverse migration (integer columns, foreign keys) only works if every stored id still exists
in your user table; erase or delete the orphaned rows first. On MySQL 9.7, run the check query of
[To 2.49.0](#to-2490-unreleased) (step 3) after the migration: every foreign key it adds must say `checked`.

## To 1.23.0

From **1.22.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **1.22.x**: `composer update nowo-tech/chat-kit-bundle`. No schema, route, configuration or template change.
Phone layout changes (below 768px, and row layout on touch screens); desktop is unchanged:

- **Folded phone launcher (MUX-02).** One round 48px button (`--nowo-chat-fab-size`, never under 44px); the user's own
  status button no longer sits beside it (it is in the open sheet's header). It was ~96 × 59px. CSS that targeted the
  folded `.nowo-chat-me` or relied on the 40px icon / 8px launcher padding should be checked.
- **Reserve the dock's space (MUX-02).** While the floating dock is shown, `<body>` has the class
  `nowo-chat-dock-shown` and `<html>` the token `--nowo-chat-dock-reserve` (measured height of the folded dock + 8px).
  Nothing changes until you use it: add `padding-bottom: var(--nowo-chat-dock-reserve, 0px)` to the element that
  scrolls, or put `data-nowo-chat-dock-reserve` on it. Remove any fixed bottom padding you added for the dock.
- **Open phone sheet above the host (MUX-91).** While the list or a conversation is open on a phone the root has
  `is-sheet-open` and `z-index: var(--nowo-chat-sheet-z-index, 1000)`, so a fixed host header no longer covers its title
  and close button. Hosts with a fixed header above 1000 should lower it or raise the token.
- **Reconnecting notice (MUX-08).** On phones, with the dock folded, the notice is a pill at the top of the screen
  (`--nowo-chat-status-top`) instead of under the launcher; the root gets `is-reconnecting` while the live connection is
  down and the launcher shows a warning ring. It keeps `role="status"`.
- **List rows (MUX-25).** On phones and touch screens (`(max-width: 768px), (hover: none)`) each row `<li>` is a two-column
  grid: the Close / Reopen button has its own column instead of covering the time and badge; tag and time are 12px.
  Host CSS that positioned `.nowo-chat-row__archive` on phones should be removed.
- A demo e2e or visual test that measured the folded phone launcher should expect 48px.

## To 1.22.1

From **1.22.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

No configuration or schema change. A host that overrides the bundle's strings may translate the new key `chat.session_stale` (domain `NowoChatKitBundle`): the notice the dock keeps after the server refused its CSRF token (403 `invalid_csrf`), asking for a reload. After that refusal the dock sends no heartbeat and no write until the page is reloaded.

## To 1.22.0

From **1.21.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

The close now waits for its fade: the `hidden` state, `dialog.close()` or removal comes up to 150 ms later than before, and a test should wait for the closed state or set the durations to `0ms`. With no transition (`0ms`, or a page without the bundle's CSS) it all happens at once, as before. Durations come from UiKit's `--nowo-ui-motion-*` tokens with fallbacks here, so no UiKit release is needed.

## To 1.21.0

From **1.20.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

From **1.20.x**: `composer update nowo-tech/chat-kit-bundle`. No schema or route change. A host that sets nothing gets
the same pages. A new channel's row is now written through DBAL in a transaction, so a Doctrine listener on
`ChatConversation` no longer fires for it. Optional, to delete host code:

- A `web_ui.templates.page` override that only emptied `nowo_ui_styles` / `nowo_chat_page_script`: remove it and set
  `web_ui.assets: false`. Keep passing `nowo_chat_assets: false` to the dock on your other pages.
- A route or `kernel.controller` listener that limited `nowo_chat_api_open_channel`: move it to
  `ChatChannelOpeningEvent` and call `deny($reason)`. Anything that read the old 403 body now gets `error: channel_denied`.
  For an exact limit, lock your plan row with `SELECT … FOR UPDATE` before counting.
- Deep imports of `src/prefs`, `src/sounds` or `src/types`: import `src/public`.
- Host CSS that stretched `.nowo-chat-page`: remove it and set `web_ui.page.full_height: true`, then check the page in
  your shell, since it needs a bounded content area.

## To 1.20.0

From **1.19.x**: `composer update nowo-tech/chat-kit-bundle`. No schema, route or configuration change. **Visual change
(dialog rule v2):**

- **Link dialog** (pinned links, attach a link): medium width `var(--nowo-dialog-width-md, min(40rem, 100vw − 2rem))`
  (was 440px; on phones the screen width minus 2rem, was minus 16px), height = content, capped at
  `min(var(--nowo-dialog-height-md, 36rem), 100dvh − 2rem)`. Declare UiKit's `--nowo-dialog-width-md|wide` /
  `--nowo-dialog-height-md|wide` on `:root` to size it with your other dialogs. CSS that set the width or `max-height`
  of `.nowo-chat-linkdialog` should be removed (the sizes live on `.nowo-chat-dialog` / `.nowo-chat-dialog--md`).
- **Status menu template** (`nowo_chat_template_status_menu`): the footer has a Cancel button
  (`<button type="button" class="nowo-chat-status-form__cancel" data-part="status-cancel">`) between Clear and Save. An
  overridden block without it keeps working (the button is looked up only when present); copy it to follow the
  anatomy. Header and footer are tinted from `--nowo-chat-mist`.

## To 1.19.0

From **1.18.x**: `composer update nowo-tech/chat-kit-bundle`, then **create the two new tables** and
index the existing messages.

1. Schema: generate a migration (`bin/console doctrine:migrations:diff`) or apply the SQL below. Names shown with the
   default `doctrine.table_name_prefix` / `table_prefix`; with custom prefixes, generate the migration instead. Replace
   `app_user` with your user table (`user_class`).

   MySQL / MariaDB:

   ```sql
   CREATE TABLE nowo_chat_conversation_link (id INT AUTO_INCREMENT NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, uuid VARCHAR(36) NOT NULL, conversation_id INT NOT NULL, created_by_id INT DEFAULT NULL, INDEX idx_nowo_chat_conv_link_conv (conversation_id), UNIQUE INDEX uniq_nowo_chat_conv_link_uuid (uuid), INDEX IDX_C437798CB03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   CREATE TABLE nowo_chat_message_link (id INT AUTO_INCREMENT NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, kind VARCHAR(8) NOT NULL, provider VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, message_id INT NOT NULL, INDEX idx_nowo_chat_message_link_msg (message_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4;
   ALTER TABLE nowo_chat_conversation_link ADD CONSTRAINT FK_C437798C9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE;
   ALTER TABLE nowo_chat_conversation_link ADD CONSTRAINT FK_C437798CB03A8386 FOREIGN KEY (created_by_id) REFERENCES app_user (id) ON DELETE SET NULL;
   ALTER TABLE nowo_chat_message_link ADD CONSTRAINT FK_C28F783E537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE;
   ```

   PostgreSQL:

   ```sql
   CREATE TABLE nowo_chat_conversation_link (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, uuid VARCHAR(36) NOT NULL, conversation_id INT NOT NULL, created_by_id INT DEFAULT NULL, PRIMARY KEY (id));
   CREATE INDEX idx_nowo_chat_conv_link_conv ON nowo_chat_conversation_link (conversation_id);
   CREATE UNIQUE INDEX uniq_nowo_chat_conv_link_uuid ON nowo_chat_conversation_link (uuid);
   CREATE INDEX IDX_C437798CB03A8386 ON nowo_chat_conversation_link (created_by_id);
   CREATE TABLE nowo_chat_message_link (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, kind VARCHAR(8) NOT NULL, provider VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, message_id INT NOT NULL, PRIMARY KEY (id));
   CREATE INDEX idx_nowo_chat_message_link_msg ON nowo_chat_message_link (message_id);
   ALTER TABLE nowo_chat_conversation_link ADD CONSTRAINT FK_C437798C9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE NOT DEFERRABLE;
   ALTER TABLE nowo_chat_conversation_link ADD CONSTRAINT FK_C437798CB03A8386 FOREIGN KEY (created_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE;
   ALTER TABLE nowo_chat_message_link ADD CONSTRAINT FK_C28F783E537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE NOT DEFERRABLE;
   ```

   SQLite:

   ```sql
   CREATE TABLE nowo_chat_conversation_link (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, uuid VARCHAR(36) NOT NULL, conversation_id INTEGER NOT NULL, created_by_id INTEGER DEFAULT NULL, CONSTRAINT FK_C437798C9AC0396 FOREIGN KEY (conversation_id) REFERENCES nowo_chat_conversation (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_C437798CB03A8386 FOREIGN KEY (created_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE);
   CREATE INDEX idx_nowo_chat_conv_link_conv ON nowo_chat_conversation_link (conversation_id);
   CREATE UNIQUE INDEX uniq_nowo_chat_conv_link_uuid ON nowo_chat_conversation_link (uuid);
   CREATE INDEX IDX_C437798CB03A8386 ON nowo_chat_conversation_link (created_by_id);
   CREATE TABLE nowo_chat_message_link (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, url VARCHAR(2048) NOT NULL, host VARCHAR(255) NOT NULL, title VARCHAR(120) DEFAULT NULL, kind VARCHAR(8) NOT NULL, provider VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, message_id INTEGER NOT NULL, CONSTRAINT FK_C28F783E537A1329 FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE);
   CREATE INDEX idx_nowo_chat_message_link_msg ON nowo_chat_message_link (message_id);
   ```

   The new table keys `conversation_link` and `message_link` are published in `nowo_chat_kit.doctrine.tables` (and
   `nowo_chat_kit.doctrine.table.<key>`) for host SQL.

2. Index the links of the existing messages once (safe to run again; `--after-id` resumes, `--batch` sets the batch
   size): `bin/console nowo:chat:links:backfill`. Run it again after you change `links.providers` (the provider of each
   indexed link is stored when it is indexed).

3. Nothing else is required: the feature is on by default (`links.enabled`). New: `links.max_pinned` (20),
   `links.allow_http` (false), `links.channel_managers` (`members`), `links.providers`; the dock icons `links`, `video`
   and `provider_<key>` (UX Icons, built-in fallbacks). A host that overrides `_templates.html.twig` needs no change: the
   links bar, the header **Links** button and the composer **Attach link** button are added by the script.

4. Privacy and retention: `ChatPersonalData::erase()` **deletes the pinned links the user created** in every
   conversation (dispatching `ChatLinkRemovedEvent` with `by` = the erased user, and the `links` broadcast) — they may
   carry personal data such as a 1:1 room or a meeting password. `nowo:chat:purge` now also deletes pinned links whose
   last change (else their creation) is older than `retention_days` (no event; open bars refresh on their next load).
   Markdown links and autolinks gain `noreferrer` in their `rel` (the stored HTML of older messages keeps the old value
   until it is edited).

5. Behaviour to know: `!link[Title](https://…)` in a message body is now a link card (a token whose link is not
   accepted makes the send / edit fail with `422 invalid_link`); the message HTML gains `a.nowo-chat-linkcard`, which
   your own copies of message HTML (search index, e-mail) can keep or reduce to the title (`ChatMarkdownRenderer::plainText()`
   does).

## To 1.18.0

From **1.17.x**: `composer update nowo-tech/chat-kit-bundle`. No schema change, no route change, no configuration change.

- **Status menu template** (`nowo_chat_template_status_menu`, UiKit 2.29 dialog anatomy): the Clear and Save buttons
  moved out of the form into `<footer class="nowo-chat-status-menu__footer">` (Save keeps `type="submit"` with
  `form="nowo-chat-status-form"`; the form gets that id), the options and the form sit in
  `.nowo-chat-status-menu__body`, the title is an `<h2>` in `.nowo-chat-status-menu__header` with a close button
  (`data-part="status-close"`, optional). A host that overrides the block keeps working as before (the close button is
  looked up only when present); to follow the anatomy, copy the new block. CSS that styled the menu's padding or scroll
  on `.nowo-chat-status-menu` itself now applies to `.nowo-chat-status-menu__body`.
- The automatic reply's save button is `.nowo-chat-status-form__secondary` (was `.nowo-chat-status-form__save`); the
  delete confirmation renders Cancel before Delete. Selectors on `data-part` are unchanged.
- **Erasure:** `ChatPersonalData::erase()` now runs in one transaction (nested in yours, if any), flushes the entity
  manager when it rewrote a mention (pending changes of yours are written with it) and dispatches
  `ChatMentionsErasedEvent` (before the `message_updated` broadcast, which now only logs a failure). It returns the
  `ChatMentionErasure` instead of `void`. Listen to the event to re-index the rewritten messages and to report
  `skippedMessageIds` (text that could not be scanned; fix or delete those messages, then call `eraseMentions()` again);
  do not log its `publicId`. Call it on a fresh (or flushed and cleared) entity manager, and clear it after a call that
  threw. To scrub accounts erased before 1.15.2, call `eraseMentions($user)`.
- **Host drawers:** replace hand-written `nowo:overlay-*` events with `window.NowoChat.acquireOverlay(drawer)` /
  `handle.release()` (or UiKit's `window.NowoUiOverlay.acquire()`), so a UiKit dialog opened over the drawer does not
  bring the dock back early ([USAGE](USAGE.md#stacking-with-drawers-and-modals)).

## To 1.17.0

From **1.16.x**:

```bash
composer update nowo-tech/chat-kit-bundle
```

- No schema change, no route change, no PHP signature change.
- **New default behaviour, only with overlays that announce themselves:** while a modal overlay is open the floating
  dock hides (`dock.overlay: hide`). It reacts to the `nowo:overlay-open` / `nowo:overlay-close` events and to
  `html[data-nowo-overlay]`, which UiKit 2.28 (dialogs, overlay side panels, `window.NowoUiOverlay`) and any host script
  can emit. Nothing emitted them before, so a page without such overlays behaves exactly as 1.16.
- Hosts that hid the dock with their own CSS (e.g. `html:has(.my-drawer.is-open) .nowo-chat { visibility: hidden; }` or
  a lower `--nowo-chat-z-index`) may keep it or drop it once their drawers emit the events (or call
  `NowoUiOverlay.acquire()`); both give the same result.
- To keep 1.16 behaviour: `dock: { overlay: none }` in the profile. To keep the dock painted but out of reach:
  `overlay: inert`. For overlays that emit nothing: `watch_aria_modal: true`.

```yaml
nowo_chat_kit:
    profiles:
        default:
            dock:
                overlay: hide            # hide | inert | none
                watch_aria_modal: false
```

## To 1.16.1

From **1.16.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.16.0 (profile pictures)

From **1.15.3**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install public
```

- Nothing changes until you alias `Nowo\ChatKitBundle\Contract\ChatAvatarUrlResolverInterface` (see
  [USAGE.md](USAGE.md#profile-pictures)). With the default resolver every payload gains `null` fields (`avatarUrl`,
  `authorAvatarUrl`, `me.avatarUrl`) and nothing else changes.
- Return stable, access-checked URLs (`https:` or a same-origin `/path`). A pre-signed URL travels in Mercure events
  and stays in the page, so it is not supported. Allow the picture origins in your `img-src` CSP.
- Rejected values (`http:`, `data:`, relative paths without a leading `/`, protocol-relative `//cdn…` URLs from an asset
  package, IPv6-literal hosts, quotes, more than 2048 bytes …) silently fall back to the initials.
- A resolver must not run a query per user: `urlsFor()` gets every person of a response at once.
- Overridden templates need no change. The pictures are added by `nowo-chat.js` inside the existing avatar slots.
  Custom CSS on `.nowo-chat-avatar` should keep `position: relative` (the picture is absolutely positioned).

## To 1.15.3

From **1.15.2**:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install public
```

- No schema change and no configuration change. Re-publish the assets (`nowo-chat.css`) if you copy them instead of
  symlinking them.
- **Launcher on phones:** hosts that worked around the missing accessible name of the folded launcher (an override
  that keeps `.nowo-chat-launcher__label` in the accessibility tree, or an `aria-label` on the button) can drop it.
  If you override the template, keep the `.nowo-chat-launcher__label` text and add `aria-hidden="true"` to
  `.nowo-chat-launcher__icon`.
- **Moderated removals:** `ChatMessage::getMeta()` can now hold `moderated: true` on a deleted message of any kind (it
  was only filled for bot and pin lines). Code that treats a non-null `meta` as "bot message" should check
  `isBot()` instead. Removals made before this release keep their state only while the moderator's `deletedBy`
  pointer exists; `ChatPersonalData::erase()` stores the flag for them before nulling it, but deleting the moderator's
  user row directly (`onDelete: SET NULL`) does not. Run `erase()` for a moderator before deleting the row.
- The conversation payload's `lastMessage` has a new `moderated` boolean (additive).

## To 1.15.2

From **1.15.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.15.1

From **1.15.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

- **symfony/mercure 0.8+ (0.9 included):** subscriber tokens work again. The bundle's JS client still uses the Legacy
  hub protocol (`?topic=` / `?authorization=`). With the V1 protocol, the default since symfony/mercure 0.8, the token
  factory requires `iss`, `aud`, `sub` and `client_id`; if they are not configured, `/realtime` answers 500. Keep the
  hub on the Legacy protocol, or configure those claims.

## To 1.15.0

From **1.14.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

New option `profiles.<name>.doctrine.table_name_prefix` (default `nowo_chat_`): it **replaces** the `nowo_chat_` part
of every table, index and unique-constraint name. With the default nothing changes: every table, index, unique and
foreign-key name stays byte-identical, so no migration is needed. The existing `doctrine.table_prefix` keeps its
meaning and is prepended to the result (`table_name_prefix: chat_` + `table_prefix: app_` gives `app_chat_message`,
`app_idx_chat_message_created`).

**Validation (both options):** a prefix must match `/^[a-z][a-z0-9_]*\z/` (lowercase letter first, then lowercase
letters, digits and `_`; `table_prefix` may stay empty), and `table_prefix` + `table_name_prefix` may not make any
table, index, unique or PostgreSQL sequence name longer than 63 characters (at most 38 characters together). The
container build fails otherwise, and also on a `%env()%` value (not supported: the names are part of the schema). `doctrine` options are
global: a non-default profile that sets a different `doctrine.*` value now fails the container build instead of being
silently ignored (repeating the default profile's value is allowed).

**Switching an existing database to another `table_name_prefix`** renames the tables, the named indexes and unique
constraints, and the Doctrine-generated `IDX_*` / `FK_*` names (Doctrine derives them from the table name). Run the
statements below in a migration (they were checked against MySQL 8.0 and PostgreSQL 17: the renamed schema matches a
fresh schema created with the new prefix). They switch from `nowo_chat_` to `chat_` with no `table_prefix`; `user` is
your user table. For another prefix, replace `chat_` and take the new `IDX_*` / `FK_*` names from
`php bin/console doctrine:schema:update --dump-sql` on an empty database.

Before you run it:

- **Check that no table of the host already uses one of the new names** (`chat_message`, …): `RENAME TABLE` fails on a
  clash, and a later `doctrine:schema:update` would otherwise mix both.
- **Take a backup and plan downtime.** On MySQL / MariaDB DDL is **not transactional**: every statement commits on its
  own, so a failure half-way leaves a partly renamed schema. Put the application in maintenance mode and stop the
  Messenger workers (digest, push) for the window; keep `FOREIGN_KEY_CHECKS=1`. In a Doctrine migration declare
  `isTransactional(): false` on MySQL. Deploy the `table_name_prefix` change **together with** the migration: the
  old code reads the old names, the new code the new ones.
- On **PostgreSQL** DDL is transactional: run the whole block in one transaction (a Doctrine migration does that by
  default), so it applies completely or not at all.

MySQL 8 / MariaDB ≥ 10.5.2 (foreign keys cannot be renamed, so they are dropped and re-created):

```sql
RENAME TABLE
    nowo_chat_conversation TO chat_conversation,
    nowo_chat_message TO chat_message,
    nowo_chat_message_mention TO chat_message_mention,
    nowo_chat_participant TO chat_participant,
    nowo_chat_quick_reply TO chat_quick_reply,
    nowo_chat_reaction TO chat_reaction,
    nowo_chat_user_settings TO chat_user_settings;
ALTER TABLE chat_conversation
    DROP FOREIGN KEY FK_D7385CFF59EC7D60,
    DROP FOREIGN KEY FK_D7385CFF6713A32B,
    DROP FOREIGN KEY FK_D7385CFFCA8AEAC6;
ALTER TABLE chat_message
    DROP FOREIGN KEY FK_A40D82CC59662AC1,
    DROP FOREIGN KEY FK_A40D82CC9AC0396,
    DROP FOREIGN KEY FK_A40D82CCC76F1F52,
    DROP FOREIGN KEY FK_A40D82CCF675F31B;
ALTER TABLE chat_message_mention
    DROP FOREIGN KEY FK_9DF33B9B537A1329,
    DROP FOREIGN KEY FK_9DF33B9BA76ED395;
ALTER TABLE chat_participant
    DROP FOREIGN KEY FK_9FE7FEB9AC0396,
    DROP FOREIGN KEY FK_9FE7FEBA76ED395;
ALTER TABLE chat_quick_reply
    DROP FOREIGN KEY FK_7B6D659EA76ED395;
ALTER TABLE chat_reaction
    DROP FOREIGN KEY FK_F6AD5573537A1329,
    DROP FOREIGN KEY FK_F6AD5573A76ED395;
ALTER TABLE chat_user_settings
    DROP FOREIGN KEY FK_F14147EEA76ED395;
ALTER TABLE chat_conversation
    RENAME INDEX IDX_D7385CFF6713A32B TO IDX_74654F686713A32B,
    RENAME INDEX IDX_D7385CFFCA8AEAC6 TO IDX_74654F68CA8AEAC6,
    RENAME INDEX idx_nowo_chat_conversation_activity TO idx_chat_conversation_activity,
    RENAME INDEX idx_nowo_chat_conversation_assignee TO idx_chat_conversation_assignee,
    RENAME INDEX idx_nowo_chat_conversation_support TO idx_chat_conversation_support,
    RENAME INDEX uniq_nowo_chat_conversation_channel TO uniq_chat_conversation_channel,
    RENAME INDEX uniq_nowo_chat_conversation_direct TO uniq_chat_conversation_direct,
    RENAME INDEX uniq_nowo_chat_conversation_ticket TO uniq_chat_conversation_ticket,
    RENAME INDEX uniq_nowo_chat_conversation_uuid TO uniq_chat_conversation_uuid;
ALTER TABLE chat_message
    RENAME INDEX IDX_A40D82CC59662AC1 TO IDX_FAB3FC1659662AC1,
    RENAME INDEX IDX_A40D82CC9AC0396 TO IDX_FAB3FC169AC0396,
    RENAME INDEX IDX_A40D82CCC76F1F52 TO IDX_FAB3FC16C76F1F52,
    RENAME INDEX IDX_A40D82CCF675F31B TO IDX_FAB3FC16F675F31B,
    RENAME INDEX idx_nowo_chat_message_created TO idx_chat_message_created,
    RENAME INDEX idx_nowo_chat_message_unread TO idx_chat_message_unread,
    RENAME INDEX uniq_nowo_chat_message_uuid TO uniq_chat_message_uuid;
ALTER TABLE chat_message_mention
    RENAME INDEX IDX_9DF33B9B537A1329 TO IDX_119AF996537A1329,
    RENAME INDEX IDX_9DF33B9BA76ED395 TO IDX_119AF996A76ED395,
    RENAME INDEX idx_nowo_chat_mention_user TO idx_chat_mention_user,
    RENAME INDEX uniq_nowo_chat_mention TO uniq_chat_mention;
ALTER TABLE chat_participant
    RENAME INDEX IDX_9FE7FEB9AC0396 TO IDX_E8ED9C899AC0396,
    RENAME INDEX idx_nowo_chat_participant_user TO idx_chat_participant_user,
    RENAME INDEX uniq_nowo_chat_participant TO uniq_chat_participant;
ALTER TABLE chat_quick_reply
    RENAME INDEX idx_nowo_chat_quick_reply_user TO idx_chat_quick_reply_user;
ALTER TABLE chat_reaction
    RENAME INDEX IDX_F6AD5573537A1329 TO IDX_90F5D0C7537A1329,
    RENAME INDEX IDX_F6AD5573A76ED395 TO IDX_90F5D0C7A76ED395,
    RENAME INDEX uniq_nowo_chat_reaction TO uniq_chat_reaction;
ALTER TABLE chat_user_settings
    RENAME INDEX uniq_nowo_chat_user_settings_user TO uniq_chat_user_settings_user;
ALTER TABLE chat_conversation
    ADD CONSTRAINT FK_74654F6859EC7D60 FOREIGN KEY (assignee_id) REFERENCES user (id) ON DELETE SET NULL,
    ADD CONSTRAINT FK_74654F686713A32B FOREIGN KEY (resolved_by_id) REFERENCES user (id) ON DELETE SET NULL,
    ADD CONSTRAINT FK_74654F68CA8AEAC6 FOREIGN KEY (support_owner_id) REFERENCES user (id) ON DELETE CASCADE;
ALTER TABLE chat_message
    ADD CONSTRAINT FK_FAB3FC1659662AC1 FOREIGN KEY (pinned_by_id) REFERENCES user (id) ON DELETE SET NULL,
    ADD CONSTRAINT FK_FAB3FC169AC0396 FOREIGN KEY (conversation_id) REFERENCES chat_conversation (id) ON DELETE CASCADE,
    ADD CONSTRAINT FK_FAB3FC16C76F1F52 FOREIGN KEY (deleted_by_id) REFERENCES user (id) ON DELETE SET NULL,
    ADD CONSTRAINT FK_FAB3FC16F675F31B FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE SET NULL;
ALTER TABLE chat_message_mention
    ADD CONSTRAINT FK_119AF996537A1329 FOREIGN KEY (message_id) REFERENCES chat_message (id) ON DELETE CASCADE,
    ADD CONSTRAINT FK_119AF996A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
ALTER TABLE chat_participant
    ADD CONSTRAINT FK_E8ED9C899AC0396 FOREIGN KEY (conversation_id) REFERENCES chat_conversation (id) ON DELETE CASCADE,
    ADD CONSTRAINT FK_E8ED9C89A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
ALTER TABLE chat_quick_reply
    ADD CONSTRAINT FK_9A7E86FCA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
ALTER TABLE chat_reaction
    ADD CONSTRAINT FK_90F5D0C7537A1329 FOREIGN KEY (message_id) REFERENCES chat_message (id) ON DELETE CASCADE,
    ADD CONSTRAINT FK_90F5D0C7A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
ALTER TABLE chat_user_settings
    ADD CONSTRAINT FK_9F891C1AA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
```

PostgreSQL (the identity sequences and primary keys are renamed too so the names match a fresh install):

```sql
ALTER TABLE nowo_chat_conversation RENAME TO chat_conversation;
ALTER SEQUENCE nowo_chat_conversation_id_seq RENAME TO chat_conversation_id_seq;
ALTER INDEX nowo_chat_conversation_pkey RENAME TO chat_conversation_pkey;
ALTER TABLE nowo_chat_message RENAME TO chat_message;
ALTER SEQUENCE nowo_chat_message_id_seq RENAME TO chat_message_id_seq;
ALTER INDEX nowo_chat_message_pkey RENAME TO chat_message_pkey;
ALTER TABLE nowo_chat_message_mention RENAME TO chat_message_mention;
ALTER SEQUENCE nowo_chat_message_mention_id_seq RENAME TO chat_message_mention_id_seq;
ALTER INDEX nowo_chat_message_mention_pkey RENAME TO chat_message_mention_pkey;
ALTER TABLE nowo_chat_participant RENAME TO chat_participant;
ALTER SEQUENCE nowo_chat_participant_id_seq RENAME TO chat_participant_id_seq;
ALTER INDEX nowo_chat_participant_pkey RENAME TO chat_participant_pkey;
ALTER TABLE nowo_chat_quick_reply RENAME TO chat_quick_reply;
ALTER SEQUENCE nowo_chat_quick_reply_id_seq RENAME TO chat_quick_reply_id_seq;
ALTER INDEX nowo_chat_quick_reply_pkey RENAME TO chat_quick_reply_pkey;
ALTER TABLE nowo_chat_reaction RENAME TO chat_reaction;
ALTER SEQUENCE nowo_chat_reaction_id_seq RENAME TO chat_reaction_id_seq;
ALTER INDEX nowo_chat_reaction_pkey RENAME TO chat_reaction_pkey;
ALTER TABLE nowo_chat_user_settings RENAME TO chat_user_settings;
ALTER SEQUENCE nowo_chat_user_settings_id_seq RENAME TO chat_user_settings_id_seq;
ALTER INDEX nowo_chat_user_settings_pkey RENAME TO chat_user_settings_pkey;
ALTER INDEX IDX_D7385CFF6713A32B RENAME TO IDX_74654F686713A32B;
ALTER INDEX IDX_D7385CFFCA8AEAC6 RENAME TO IDX_74654F68CA8AEAC6;
ALTER INDEX idx_nowo_chat_conversation_activity RENAME TO idx_chat_conversation_activity;
ALTER INDEX idx_nowo_chat_conversation_assignee RENAME TO idx_chat_conversation_assignee;
ALTER INDEX idx_nowo_chat_conversation_support RENAME TO idx_chat_conversation_support;
ALTER INDEX uniq_nowo_chat_conversation_channel RENAME TO uniq_chat_conversation_channel;
ALTER INDEX uniq_nowo_chat_conversation_direct RENAME TO uniq_chat_conversation_direct;
ALTER INDEX uniq_nowo_chat_conversation_ticket RENAME TO uniq_chat_conversation_ticket;
ALTER INDEX uniq_nowo_chat_conversation_uuid RENAME TO uniq_chat_conversation_uuid;
ALTER INDEX IDX_A40D82CC59662AC1 RENAME TO IDX_FAB3FC1659662AC1;
ALTER INDEX IDX_A40D82CC9AC0396 RENAME TO IDX_FAB3FC169AC0396;
ALTER INDEX IDX_A40D82CCC76F1F52 RENAME TO IDX_FAB3FC16C76F1F52;
ALTER INDEX IDX_A40D82CCF675F31B RENAME TO IDX_FAB3FC16F675F31B;
ALTER INDEX idx_nowo_chat_message_created RENAME TO idx_chat_message_created;
ALTER INDEX idx_nowo_chat_message_unread RENAME TO idx_chat_message_unread;
ALTER INDEX uniq_nowo_chat_message_uuid RENAME TO uniq_chat_message_uuid;
ALTER INDEX IDX_9DF33B9B537A1329 RENAME TO IDX_119AF996537A1329;
ALTER INDEX IDX_9DF33B9BA76ED395 RENAME TO IDX_119AF996A76ED395;
ALTER INDEX idx_nowo_chat_mention_user RENAME TO idx_chat_mention_user;
ALTER INDEX uniq_nowo_chat_mention RENAME TO uniq_chat_mention;
ALTER INDEX IDX_9FE7FEB9AC0396 RENAME TO IDX_E8ED9C899AC0396;
ALTER INDEX idx_nowo_chat_participant_user RENAME TO idx_chat_participant_user;
ALTER INDEX uniq_nowo_chat_participant RENAME TO uniq_chat_participant;
ALTER INDEX idx_nowo_chat_quick_reply_user RENAME TO idx_chat_quick_reply_user;
ALTER INDEX IDX_F6AD5573537A1329 RENAME TO IDX_90F5D0C7537A1329;
ALTER INDEX IDX_F6AD5573A76ED395 RENAME TO IDX_90F5D0C7A76ED395;
ALTER INDEX uniq_nowo_chat_reaction RENAME TO uniq_chat_reaction;
ALTER INDEX uniq_nowo_chat_user_settings_user RENAME TO uniq_chat_user_settings_user;
ALTER TABLE chat_conversation RENAME CONSTRAINT FK_D7385CFF59EC7D60 TO FK_74654F6859EC7D60;
ALTER TABLE chat_conversation RENAME CONSTRAINT FK_D7385CFF6713A32B TO FK_74654F686713A32B;
ALTER TABLE chat_conversation RENAME CONSTRAINT FK_D7385CFFCA8AEAC6 TO FK_74654F68CA8AEAC6;
ALTER TABLE chat_message RENAME CONSTRAINT FK_A40D82CC59662AC1 TO FK_FAB3FC1659662AC1;
ALTER TABLE chat_message RENAME CONSTRAINT FK_A40D82CC9AC0396 TO FK_FAB3FC169AC0396;
ALTER TABLE chat_message RENAME CONSTRAINT FK_A40D82CCC76F1F52 TO FK_FAB3FC16C76F1F52;
ALTER TABLE chat_message RENAME CONSTRAINT FK_A40D82CCF675F31B TO FK_FAB3FC16F675F31B;
ALTER TABLE chat_message_mention RENAME CONSTRAINT FK_9DF33B9B537A1329 TO FK_119AF996537A1329;
ALTER TABLE chat_message_mention RENAME CONSTRAINT FK_9DF33B9BA76ED395 TO FK_119AF996A76ED395;
ALTER TABLE chat_participant RENAME CONSTRAINT FK_9FE7FEB9AC0396 TO FK_E8ED9C899AC0396;
ALTER TABLE chat_participant RENAME CONSTRAINT FK_9FE7FEBA76ED395 TO FK_E8ED9C89A76ED395;
ALTER TABLE chat_quick_reply RENAME CONSTRAINT FK_7B6D659EA76ED395 TO FK_9A7E86FCA76ED395;
ALTER TABLE chat_reaction RENAME CONSTRAINT FK_F6AD5573537A1329 TO FK_90F5D0C7537A1329;
ALTER TABLE chat_reaction RENAME CONSTRAINT FK_F6AD5573A76ED395 TO FK_90F5D0C7A76ED395;
ALTER TABLE chat_user_settings RENAME CONSTRAINT FK_F14147EEA76ED395 TO FK_9F891C1AA76ED395;
```

## To 1.14.1

From **1.14.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

`nowo-tech/form-kit-bundle` is now required at `^2.17` (was `^2.16`); update both packages together:

```bash
composer update nowo-tech/chat-kit-bundle nowo-tech/form-kit-bundle
```

No configuration or template change: the rendered forms are the same. `FormKitFieldTrait` (an internal helper of the bundle form types) is removed; it was never part of the public API.

## To 1.14.0

From **1.13.2**:

```bash
composer update nowo-tech/chat-kit-bundle
```

- **New required dependency `nowo-tech/form-kit-bundle` (`^2.16`, REQ-TWIG-005 rule 11):** register `Nowo\FormKitBundle\NowoFormKitBundle::class => ['all' => true]` in `config/bundles.php` (Symfony Flex does it on `composer update`). The chat form types get their field options from FormKit; without the FormKit bundle registered they fail with an uninitialized `FormOptionsMerger`.
- **Form theme through the FormKit profile:** field classes and translation domain of the chat forms come from `nowo_form_kit.profiles.chat_kit` (prepended by the bundle; see [CONFIGURATION](CONFIGURATION.md#formkit-profile)). The rendered markup is unchanged; to add field classes or change the domain, define the `chat_kit` profile in `config/packages/nowo_form_kit.yaml` instead of overriding the types.

## To 1.13.2

From **1.13.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

The chat routes are only registered by the documented import of `@NowoChatKitBundle/Resources/config/routes.php`
(with your prefix, e.g. `/chat`). On Symfony >= 7.3 a host without that import got them through
`routing.controllers`, unprefixed; add the import if you relied on it.

## To 1.13.0

From **1.12.0**: `composer update nowo-tech/chat-kit-bundle`, then `php bin/console assets:install` (new script and
stylesheet). No configuration or schema change.

The full-page chat now runs in **page mode**: the dock's list panel and one conversation, inline in the page, with every
option of the dock. What a host has to check:

- **The dock must be on the chat page.** Page mode is the dock script mounted on the dock root (`dock.html.twig`, which
  carries the configuration and the `<template>` markup). Include the dock in the layout the page renders in, as for
  every signed-in page; without it the page stays the server-rendered one (it keeps working, without the dock options).
- **IIFE hosts** (the bundle's `nowo-chat.js`): nothing to do; the automatic start finds the page and mounts in page mode.
- **Hosts that mount the dock themselves** (`data-nowo-chat-manual`, a Stimulus controller importing the TypeScript
  source): `mount(root)` starts page mode by itself when the document holds `[data-nowo-chat-page-mode]`, so an existing
  `connect() { mount(this.element) }` / `disconnect() { unmount(this.element) }` keeps working. To be explicit, call
  `mountPage(root, page)` or `mount(root, { page })` (page = `findChatPage()` or your own element); pass
  `{ page: null }` to keep the floating dock on that page. `markPageRead()` can stay: page mode marks the conversation
  read itself, and the page's read attributes are consumed once.
- **Overrides of `page.html.twig`** (`web_ui.templates.page` extending `@!NowoChatKitBundle/page.html.twig`): keep the
  element that carries `data-nowo-chat-page-mode` (and its `data-nowo-chat-current` / `data-nowo-chat-archived`), i.e.
  do not redefine `nowo_ui_content` without `{{ parent() }}`. Overrides of `nowo_chat_page_list` / `nowo_chat_page_thread`
  only change the page without JavaScript now (page mode hides them); restyle the page mode through the dock templates
  (`_templates.html.twig`) and the `--nowo-chat-*` tokens instead. A wrapper around `parent()` (e.g. one that attached a
  Markdown toolbar to `.nowo-chat-page__composer textarea`) is harmless but only affects the no-JS form; the dock
  composer has its own formatting toolbar.
- **Styles**: the page-mode height is `--nowo-chat-page-height` (default `max(28rem, 100dvh - 14rem)`); set it on
  `.nowo-chat-pagemode` to fit your layout's header and footer.
- **End-to-end tests** that clicked `.nowo-chat-page__row` or read `.nowo-chat-page__header` / the composer form with
  JavaScript on: use the page-mode markup (`[data-testid="nowo-chat-page-mode"]`, `.nowo-chat-pagemode .nowo-chat-row`,
  `.nowo-chat-window[role="region"]`), or run them with JavaScript disabled to test the fallback. The floating dock is
  hidden on the chat page (`.nowo-chat-dock` is not visible there).

## To 1.12.0

From **1.11.3**: `composer update nowo-tech/chat-kit-bundle`, then `php bin/console assets:install` (new script and
stylesheet). No schema change.

- The status menu has a **More statuses** drop-down and the suggestions come from the new `status_presets` option (see
  [CONFIGURATION](CONFIGURATION.md)). To change them, set `quick` and / or `more` in your profile (a list you set
  replaces the default one; `more: []` hides the drop-down); labels are translation keys of the `NowoChatKitBundle`
  domain (add your own keys to that domain) or plain texts.
- If you redefined `nowo_chat_template_status_menu`, render the suggestion buttons from
  `nowo_chat_status_form.vars.status_presets` (`emoji`, `text`, `clear_after`) and add the drop-down
  (`{{ form_label(nowo_chat_status_form.moreStatus) }}{{ form_widget(nowo_chat_status_form.moreStatus) }}` when
  `nowo_chat_status_form.moreStatus is defined`); otherwise the unrendered field ends up at the end of the form.
- `clearAfter` accepts `2h` (2 hours) too; a host that validates the API payload itself should allow it.
- Tests that counted the children of `ChatDockStatusType` get `moreStatus` first.

## To 1.11.3

From **1.11.2**: `composer update nowo-tech/chat-kit-bundle`, then `php bin/console assets:install`. No configuration or
schema change.

## To 1.11.2

From **1.11.1** — no schema change. Run `assets:install`. The `/` `#` reference list no longer has the
`.nowo-chat-mention-list` class: style or select it with `.nowo-chat-ref-list`. Tests that read `aria-expanded` on the
composer box should check that the list is visible (or `aria-controls` is set) instead.

## To 1.11.1

From **1.11.0** — no schema change. Run `assets:install` (or rebuild your bundle of the TS sources). Tests that found
the status button by its old name ("Your status: …") should match "<initials> — Your status: …".

## To 1.11.0

From **1.10.1** — **schema change**. MySQL / MariaDB (prefix the names with a `doctrine.table_prefix`; take the `IDX_` /
`FK_` names from `doctrine:migrations:diff` if you validate the schema; `user` is your user table):

```sql
ALTER TABLE nowo_chat_user_settings
  ADD auto_reply_enabled TINYINT(1) DEFAULT 0 NOT NULL,
  ADD auto_reply_text LONGTEXT DEFAULT NULL,
  ADD auto_reply_when VARCHAR(16) DEFAULT 'status' NOT NULL,
  ADD auto_reply_from DATETIME DEFAULT NULL,
  ADD auto_reply_until DATETIME DEFAULT NULL,
  ADD auto_reply_mentions TINYINT(1) DEFAULT 0 NOT NULL;
ALTER TABLE nowo_chat_participant ADD last_auto_reply_at DATETIME DEFAULT NULL;
CREATE TABLE nowo_chat_quick_reply (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(80) NOT NULL, body LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL, user_id INT NOT NULL, INDEX idx_nowo_chat_quick_reply_user (user_id), PRIMARY KEY (id));
ALTER TABLE nowo_chat_quick_reply ADD CONSTRAINT FK_nowo_chat_quick_reply_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE;
```

Then `assets:install` (or rebuild your bundle of the TS sources). The window template has a composer tools row
(`data-part="composer-tools"`, `format-toggle`, `quick-replies`, `format-toolbar`) and the status menu an *Automatic
reply* `<details>`; templates redefined from 1.10 keep working without them. With `icon_set: ux_icon`, import
`tabler:typography`, `message-bolt`, `bold`, `italic`, `strikethrough`, `code`, `quote`, `list`, `help`, `clock-play`.
Message actions are now absolutely positioned over the message (restyle `.nowo-chat-msg__actions` if you themed them).

## To 1.10.1

From **1.10.0** — no schema change. Run `php bin/console assets:install public` (or rebuild your bundle of the TS
sources). Cards alone in a paragraph get `nowo-chat-ref--block` (restyle that class if you themed the cards); inline
chips hide their type and subtitle (both stay in the `title` attribute). The status menu template block gained the
suggestions (`data-preset-*`) and the emoji button (`data-part="status-emoji-pick"`, `data-part="status-emoji-panel"`);
a block redefined from 1.10.0 keeps working without them.

## To 1.10.0

From **1.9.2** — **schema change** (chat preferences and chat status on `nowo_chat_user_settings`). After
`composer update nowo-tech/chat-kit-bundle`:

```bash
php bin/console assets:install public          # nowo-chat.js / nowo-chat.css (or rebuild your bundle of the TS sources)
php bin/console doctrine:migrations:diff       # or write the migration by hand from the SQL below
php bin/console doctrine:migrations:migrate
```

MySQL / MariaDB (with a `doctrine.table_prefix`, prefix the table name):

```sql
ALTER TABLE nowo_chat_user_settings
  ADD sound_mention VARCHAR(16) DEFAULT 'chime' NOT NULL,
  ADD sound_buzz VARCHAR(16) DEFAULT 'buzz' NOT NULL,
  ADD sound_support VARCHAR(16) DEFAULT 'ding' NOT NULL,
  ADD volume SMALLINT DEFAULT 80 NOT NULL,
  ADD sound_background_only TINYINT(1) DEFAULT 0 NOT NULL,
  ADD buzz_open_window TINYINT(1) DEFAULT 1 NOT NULL,
  ADD open_on_message TINYINT(1) DEFAULT 0 NOT NULL,
  ADD send_key VARCHAR(16) DEFAULT 'enter' NOT NULL,
  ADD push_preview TINYINT(1) DEFAULT 1 NOT NULL,
  ADD status VARCHAR(16) DEFAULT 'available' NOT NULL,
  ADD status_text VARCHAR(80) DEFAULT NULL,
  ADD status_emoji VARCHAR(32) DEFAULT NULL,
  ADD status_expires_at DATETIME DEFAULT NULL;
-- The 1.x single sound was the sound of every message: keep it for @mentions and support replies too.
UPDATE nowo_chat_user_settings SET sound_mention = sound, sound_support = sound;
-- Closing conversations in one's own list, pinned messages.
ALTER TABLE nowo_chat_participant ADD archived_at DATETIME DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD pinned_at DATETIME DEFAULT NULL, ADD pinned_by_id INT DEFAULT NULL;
ALTER TABLE nowo_chat_message ADD CONSTRAINT FK_nowo_chat_message_pinned_by FOREIGN KEY (pinned_by_id) REFERENCES user (id) ON DELETE SET NULL;
CREATE INDEX IDX_nowo_chat_message_pinned_by ON nowo_chat_message (pinned_by_id);
```

PostgreSQL: `BOOLEAN DEFAULT false / true` for the four flags and `TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL` for
`status_expires_at`. Without a row a user has the defaults (nothing to back-fill).

Then:

- **Templates**: if you override `_templates.html.twig` by extending it, nothing to do — the new block
  `nowo_chat_template_status_menu` and the `me` button in `nowo_chat_template_dock` come with it. If you redefined
  `nowo_chat_template_dock`, add the button (`data-part="me"` with `data-part="me-avatar"` and `data-part="me-dot"`
  inside, `hidden`) before the launcher to offer the status menu; without it the dock works as before.
  `nowo_chat_dock_forms()` returns a fourth view, `status`.
- **Full-page chat**: `page.html.twig` has a new block `nowo_chat_page_status` (the user's status button) inside
  `nowo_chat_page_list`, and the header of a direct conversation shows the other person's status.
- **Your settings screen** may offer the new preferences (see [USAGE: User settings](USAGE.md#user-settings)): the
  form type `ChatPreferencesType`, `POST /api/settings` / `saveChatPreference()` for one control at a time, or your own
  fields on the same getters and setters. `getSound()` / `setSound()` keep meaning the new-message sound.
- **Presence answers**: `ChatPresence::statusOf()` entries carry `status`, `text`, `emoji`; `online` is false for an
  invisible user. `POST /api/presence` answers `{online, statuses, me}` (was `{online}`); `ChatApi.presence()` resolves
  to that object (was the `online` list). `playSound()` / `playOnce()` take an optional volume.
- **Auto-away**: `auto_away_minutes` (default 10; `0` turns it off).
- **Closing conversations**: the row template (`nowo_chat_template_row`) has a `data-part="row-archive"` button and
  the filters a `data-filter="archived"` chip and a `data-part="archive-read"` button; a host template without them
  keeps working without those actions. `ChatApi.conversations()` takes an optional `archived` flag.
- **Pinned messages**: the message template has a `data-part="pin"` action. To let people pin in channels, implement
  `ChatPinPolicyInterface` on your access policy (nobody pins in channels otherwise). New `max_pins` (default 20). With
  `icon_set: ux_icon`, import `tabler:archive`, `tabler:arrow-back-up` and `tabler:pin` in your icon set (or the dock
  keeps its built-in SVG).
## To 1.9.2

From **1.9.1** — no schema change. Run `php bin/console assets:install public` (or rebuild your bundle of the TS
sources). If your stylesheet styled the support emojis through `.nowo-chat-emoji`, use `.nowo-chat-deco` (the former is
the emoji picker). `ThreadCache` takes an optional second argument, the locale.

## To 1.9.1

From **1.9.0** — no schema change. Run `php bin/console assets:install public` (or rebuild your bundle of the TS
sources). Support lines show decorative emojis by default: set `support.emojis: false` to keep text only, or an `emoji`
per topic (`""` for none). `ChatSupportTopic` takes an optional last argument `$emoji`. If your stylesheet restyled
`.nowo-chat-ref__type` / `__subtitle` with `opacity`, the card now sets colours instead (`--nowo-chat-ref-fg`,
`--nowo-chat-ref-fg-soft`).

## To 1.9.0

From **1.8.0** — no schema change. Run `php bin/console assets:install public` (or rebuild your bundle of the TS
sources). To offer `/` commands and `#` references, implement `ChatReferenceProviderInterface` (autoconfigured) for each
kind of item — see [USAGE: References](USAGE.md#references). Without a provider nothing changes. New optional rate limit
`limits.references_per_minute` (default 120). Two providers with the same key, or an invalid key, now fail loudly.

## To 1.8.0

From **1.7.0** — **schema change** (support tickets). After `composer update nowo-tech/chat-kit-bundle`:

```bash
php bin/console assets:install public          # nowo-chat.js / nowo-chat.css (or rebuild your bundle of the TS sources)
php bin/console doctrine:migrations:diff       # or write the migration by hand from the SQL below
php bin/console doctrine:migrations:migrate
```

MySQL / MariaDB (with a `doctrine.table_prefix`, prefix the table, index and constraint names; `user` is your user
table; take the generated `IDX_` / `FK_` names from `doctrine:migrations:diff` if you validate the schema):

```sql
ALTER TABLE nowo_chat_conversation
  ADD ticket_number INT DEFAULT NULL,
  ADD ticket_topic VARCHAR(64) DEFAULT NULL,
  ADD assignee_id INT DEFAULT NULL,
  ADD closed_at DATETIME DEFAULT NULL;
-- The new index first: the support_owner_id foreign key needs an index once the unique key is gone.
CREATE INDEX idx_nowo_chat_conversation_support ON nowo_chat_conversation (support_owner_id, last_message_at);
DROP INDEX uniq_nowo_chat_conversation_support ON nowo_chat_conversation;
CREATE UNIQUE INDEX uniq_nowo_chat_conversation_ticket ON nowo_chat_conversation (ticket_number);
CREATE INDEX idx_nowo_chat_conversation_assignee ON nowo_chat_conversation (assignee_id);
ALTER TABLE nowo_chat_conversation
  ADD CONSTRAINT FK_nowo_chat_conversation_assignee FOREIGN KEY (assignee_id) REFERENCES `user` (id) ON DELETE SET NULL;
ALTER TABLE nowo_chat_message ADD meta JSON DEFAULT NULL;
-- Existing support threads that hold a message become tickets SUP-000001, SUP-000002 … (oldest first, no topic).
SET @n := 0;
UPDATE nowo_chat_conversation c
   SET c.ticket_number = (@n := @n + 1)
 WHERE c.kind = 'support' AND EXISTS (SELECT 1 FROM nowo_chat_message m WHERE m.conversation_id = c.id)
 ORDER BY c.id;
```

Behaviour changes to check:

- `ChatSupportInbox::FILTERS` gains `waiting`, `closed` and `unassigned`; **`mine` now means assigned to the agent**
  (it meant "threads the agent wrote in"). A host form listing the filters gets the new choices (translate them).
- `ChatConversationRepository::findSupportFor()` returns the user's **latest** support conversation; open support with
  `ChatSupportTickets::open()` (the API and the dock already do).
- A ticket resolved more than `support.close_after_days` (30) ago, or closed, is read-only: `ChatVoter::SEND` is
  denied. Set `close_after_days: 0` to keep resolved tickets writable.
- An agent's reply turns an open ticket to `waiting`; count both `open` and `waiting` if your menu counter means
  "active tickets" (`countOpen()` still counts `open` only).
- New strings (`chat.support_*`, `support.topic.*`, `support.topic_reply.*`, `support.bot.*`): override them in your
  translations, or point `support.translation_domain` and the topics' `label` / `reply` at your own keys.

Optional:

- Notify people: listen to `SupportTicketCreatedEvent` / `SupportTicketReopenedEvent` (agents),
  `SupportTicketStatusChangedEvent` (the requester) and `SupportTicketAssignedEvent` (the assignee).
- Manage topics as data: alias `ChatSupportTopicProviderInterface` (USAGE, *Support tickets*).

## To 1.7.0

From **1.6.0** — **schema change** (new table `nowo_chat_message_mention`). After `composer update nowo-tech/chat-kit-bundle`:

```bash
php bin/console assets:install public          # nowo-chat.js / nowo-chat.css (or rebuild your bundle of the TS sources)
php bin/console doctrine:migrations:diff       # or write the migration by hand from the SQL below
php bin/console doctrine:migrations:migrate
```

MySQL / MariaDB (with a `doctrine.table_prefix`, prefix the table, index and constraint names; `user` is your user
table):

```sql
CREATE TABLE nowo_chat_message_mention (
  id INT AUTO_INCREMENT NOT NULL,
  message_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL,
  read_at DATETIME DEFAULT NULL,
  UNIQUE INDEX uniq_nowo_chat_mention (message_id, user_id),
  INDEX idx_nowo_chat_mention_user (user_id, read_at, created_at),
  PRIMARY KEY (id)
);
ALTER TABLE nowo_chat_message_mention
  ADD CONSTRAINT FK_nowo_chat_mention_message FOREIGN KEY (message_id) REFERENCES nowo_chat_message (id) ON DELETE CASCADE,
  ADD CONSTRAINT FK_nowo_chat_mention_user FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE;
```

Optional:

- Notify mentioned people: listen to `ChatMentionEvent` (see USAGE, *Mentions*). The bundle itself only highlights
  the message in the conversation.
- Theme: the mention chip and the highlighted message use `--nowo-chat-mention*` / `--nowo-chat-mentioned-*`, derived
  from `--nowo-chat-accent` and `--nowo-chat-warn`; override them to match your palette.
- Hosts that construct `ChatService` by hand can pass `ChatMentions` and `ChatMessageMentionRepository` (new optional
  last arguments); without them tokens are stored as written and no mention rows are kept.

## To 1.6.0

From **1.5.5**: `composer update nowo-tech/chat-kit-bundle`. Optional: an override of `dock.html.twig` that only empties
`nowo_chat_assets` and adds attributes to the root can go — pass `nowo_chat_assets: false` and `nowo_chat_root_attr` to
the include instead (see USAGE, *Bundler hosts*).

## To 1.5.5

From **1.5.4** — no configuration, template or schema change; the published `nowo-chat.js` and `nowo-chat.css` change:

```bash
composer update nowo-tech/chat-kit-bundle
php bin/console assets:install public
```

Hosts that import the TypeScript sources (`src/Resources/assets/src`) pick the thread fix up on their next front-end build. Hosts that
override the folded phone launcher badge (`.nowo-chat.is-mobile .nowo-chat-panel:not(.is-open) .nowo-chat-badge`) can delete
the override.

## To 1.5.4

From **1.5.3**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.5.2

From **1.5.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

No action needed. If your layout mounts its own dock (own bundler or Stimulus controller calling `mount()`), mark
its root `data-nowo-chat-manual` (`{{ include('@NowoChatKitBundle/dock.html.twig', {nowo_chat_manual: true}) }}`) so
the `nowo-chat.js` loaded by the chat page no longer mounts a second dock; optionally empty the new
`nowo_chat_page_script` block in your `web_ui.templates.page` override. See
[USAGE — Front end](USAGE.md#front-end-iife-or-your-bundler).

## To 1.5.1

From **1.5.0**:

```bash
composer update nowo-tech/chat-kit-bundle
```

## To 1.5.0

From **1.4.1**:

```bash
composer update nowo-tech/chat-kit-bundle
```

### Template contract (1.5)

The full-page chat follows the **UiKit 2.x page contract** (REQ-UI-003) and the bundle requires
**`nowo-tech/ui-kit-bundle` ^2.2** (`composer update nowo-tech/chat-kit-bundle -W`; register
`Nowo\UiKitBundle\NowoUiKitBundle` in `config/bundles.php` if Flex did not).

| Template | Contract | Blocks |
| --- | --- | --- |
| `page.html.twig` | unique page, extends `layout ?? nowo_ui_layout.admin`; context `header` (`PageHeader`), `bundle` + the 1.x variables | canonical `nowo_ui_*` blocks; `nowo_chat_page_list`, `nowo_chat_page_thread` |
| `dock.html.twig`, `_templates.html.twig` | widget (unchanged blocks), `--nowo-chat-*` tokens | unchanged |

**What hosts may notice**

1. **Layout.** Without configuration the chat page now renders in `nowo_ui_kit.layouts.admin` (default
   `@NowoUiKit/layout/admin.html.twig`, which loads `nowo-ui.css` but no CSS framework). Point
   `nowo_ui_kit.layouts.admin` (or `profiles.<name>.web_ui.layout_template`) at a layout that renders the UiKit
   canonical blocks (`nowo_ui_document_title`, `nowo_ui_head`, `nowo_ui_styles`, `nowo_ui_navigation`,
   `nowo_ui_page_header`, `nowo_ui_flashes`, `nowo_ui_content`, `nowo_ui_modals`, `nowo_ui_scripts`; UiKit
   `docs/PAGE_CONTRACT.md#example-host-integration` has a one-file bridge) and include the dock in it (e.g. in
   `nowo_ui_modals`).
2. **`page_layout` keeps working until 2.0.** A host that set `page_layout` to its own 1.x layout (`title`,
   `stylesheets`, `javascripts`, `body` blocks) and not `web_ui.layout_template` still gets the 1.x page
   (`page_legacy.html.twig`) in that layout, with a deprecation. Migrate by pointing `web_ui.layout_template` (or
   `nowo_ui_kit.layouts.admin`) at a layout with the canonical blocks and removing `page_layout`. The 1.x default value
   `@NowoChatKitBundle/page_layout.html.twig` now means "the UiKit layout".
3. **Page markup.** The "Messages" heading moved from the list (`.nowo-chat-page__heading`) to the UiKit page header
   (`[data-nowo-ui-region="header"] h1`). The root `[data-testid="chat-page"]`, the list / thread / composer classes
   and the blocks `nowo_chat_page_list` / `nowo_chat_page_thread` are unchanged; elements also carry theme slot
   classes (`section`, `empty`, `muted`, `flash_error`, `btn_link`, `btn_primary`, `form`; with
   `css_framework: bootstrap5` e.g. `btn btn-primary` on the send button).
4. **Colours.** The `--nowo-chat-*` defaults read the UiKit tokens first: with `nowo-ui.css` (or
   `nowo_ui_kit.theme.tokens`) on the page, the dock and the page take the host's primary / surface / text / border /
   radius. Hosts that set `--nowo-chat-*` themselves keep their values.
5. **Overrides.** A `templates/bundles/NowoChatKitBundle/page.html.twig` that extends `@!NowoChatKitBundle/page.html.twig`
   and overrides `title` / `stylesheets` / `javascripts` / `body` must move to the `nowo_ui_*` blocks (or keep the 1.x
   page with `page_layout`, deprecated). Overrides of `nowo_chat_page_list` / `nowo_chat_page_thread` keep working;
   prefer wiring them through `profiles.<name>.web_ui.templates.page`.

**Deprecated configuration** (still read in 1.x, removed in 2.0)

| Key | Replacement |
| --- | --- |
| `profiles.<name>.page_layout` | `profiles.<name>.web_ui.layout_template` (a layout with the UiKit canonical blocks; null = `nowo_ui_kit.layouts.admin`) |
| Twig global `nowo_chat_kit_page_layout` | `nowo_ui_layout.admin` (UiKit) |

## 1.4.1 (2026-10-18)

No changes required. If you redefine `_templates.html.twig` blocks and pass an already translated `placeholder` (or
`title`) to `form_widget`, add `translation_domain: false` as the bundle template now does.

## 1.4.0 (2026-10-16)

- **Deleting is author-only now:** support agents can no longer delete someone else's message (channels and support
  threads); `DELETE /api/conversations/{uuid}/messages/{messageUuid}` answers 404 for them, like any message the caller
  may not delete. If your application relied on agent moderation, remove the offending content another way (for
  example an admin tool over `ChatService::delete()`); `ChatMessageDeletedEvent::$moderated` stays for old tombstones.
- **Overridden `_templates.html.twig`:** the `edit-form` template has a new `.nowo-chat-edit__hint` span (copy it if you
  override the block; optional). Overridden translations: add `chat.just_now`, `chat.edit_hint` and
  `chat.deleted_message_mine` (`chat.deleted_message` now reads "This message was deleted").
- With `icon_set: ux_icon`, make sure `tabler:ban` is available (local icons: `bin/console ux:icons:import tabler:ban`).

## 1.3.1 (2026-10-16)

No breaking change (Spec Kit baseline and docs only).

## 1.3.0 (2026-10-16)

- **Custom `page_layout`:** the full-page chat now adds its CSS and JS through the layout's `stylesheets` and
  `javascripts` blocks. If you set `page_layout` to your own template, make sure it defines `{% block stylesheets %}` and
  `{% block javascripts %}` (inside `<head>` / before `</body>`) besides `title` and `body`.
- **Overridden `_templates.html.twig`:** the search boxes, composer and inline editor are now Form views from
  `nowo_chat_dock_forms()`. If you copied the whole file, re-copy those blocks (`form_start` / `form_widget` /
  `form_end`) instead of raw `<form>` / `<input>` / `<textarea>`; the `data-part` hooks are unchanged.
- **Read state:** `GET /chat/{uuid}` no longer marks the conversation read; the bundle page script does it with a
  CSRF-protected POST. If you render the page with your own script instead of `nowo-chat.js`, call
  `POST /api/conversations/{uuid}/read` with the `X-CSRF-TOKEN` header.
- `symfony/asset` is now required (Composer installs it; full-stack applications already have it).

## 1.2.0 (2026-10-16)

No breaking change. With `icon_set: ux_icon`, import the new icon: `php bin/console ux:icons:import
tabler:arrow-bar-to-right`. If you override `_templates.html.twig` without extending the bundle's, add the `tuck` button
and the `edge` template (see the `nowo_chat_template_edge` block).

## 1.1.1 (2026-10-16)

No breaking change (CSS fix only).

## 1.1.0 (2026-10-16)

No breaking change. If you set `--nowo-chat-bottom-offset` only to clear a footer, mark the footer with
`data-nowo-chat-avoid` instead (the dock then follows it when it scrolls into view); the Symfony toolbar is now
measured, so overrides of the old `body:has(.sf-toolbar-opened) .nowo-chat` rule can go.

## 1.0.0 (2026-10-16)

First release — nothing to upgrade from. Follow [INSTALLATION.md](INSTALLATION.md). The configuration shape
(`default_profile` + `profiles`), the contracts in `Nowo\ChatKitBundle\Contract`, the template `data-part` hooks and the
`--nowo-chat-*` tokens are the public API and stay stable for 1.x.
