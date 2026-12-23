<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Import\ChatImportException;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannel;
use Nowo\ChatKitBundle\Model\Import\ChatImportChannelView;
use Nowo\ChatKitBundle\Model\Import\ChatImportChunkView;
use Nowo\ChatKitBundle\Model\Import\ChatImportGuest;
use Nowo\ChatKitBundle\Model\Import\ChatImportMessage;
use Nowo\ChatKitBundle\Model\Import\ChatImportReport;
use Nowo\ChatKitBundle\Model\Import\ChatImportRunView;
use Nowo\ChatKitBundle\Model\Import\ChatImportStart;

/**
 * 2.25 (spec 011): the host-side facade that imports external chat history into ChatKit-owned channels. No HTTP
 * route and no MCP tool: the host calls it from its own job, chunk by chunk. Every upsert is idempotent by external
 * id, so a crashed import resumes where it stopped; importing has no side effect (no notification, push, unread,
 * mention row, realtime event, digest, unfurl or message event). Every call asks ChatImportPolicyInterface first.
 *
 * Off (`import.enabled: false`) every call throws `import_disabled`.
 */
interface ChatImportInterface
{
    /**
     * Starts a run, or returns the open run with the same (scopeKey, source, runKey): the resume handle.
     *
     * @param ChatImportStart $start The scope, source, run key and actor
     *
     * @throws ChatImportException
     */
    public function begin(ChatImportStart $start): ChatImportRunView;

    /**
     * Creates or reuses the owned channel of an external key (within the run's scope); updates name, topic, visibility
     * and person rules (only added). The channel stays hidden until it is sealed.
     *
     * 2.39 (spec 024): `targetChannelUuid` imports into an existing channel of the scope, kept as it is (members only
     * with `addMembers`, as `member`); refused with `channel_not_found`, `channel_busy`, `target_forbidden` or
     * `channel_conflict`. Without a target a name clash is `channel_conflict` unless `allowSuffix`.
     *
     * @param string $runUuid The run
     * @param ChatImportChannel $channel The source's channel
     *
     * @throws ChatImportException
     */
    public function upsertChannel(string $runUuid, ChatImportChannel $channel): ChatImportChannelView;

    /**
     * Creates or renames guest authors by external id.
     *
     * @param string $runUuid The run
     * @param list<ChatImportGuest> $guests At most 500
     *
     * @throws ChatImportException
     *
     * @return array<string, string> externalId => guest uuid
     */
    public function upsertGuests(string $runUuid, array $guests): array;

    /**
     * Appends one chunk of messages (replies, reactions and pins included) to a channel of the run; idempotent.
     *
     * @param string $runUuid The run
     * @param string $channelKey The ChatKit channel key upsertChannel() answered (or the external key)
     * @param list<ChatImportMessage> $messages At most `import.chunk_size` (200)
     *
     * @throws ChatImportException
     */
    public function importMessages(string $runUuid, string $channelKey, array $messages): ChatImportChunkView;

    /**
     * Closes the channel's import: placeholders, thread counters, pins, read floor, system line, archive; visible.
     *
     * @param string $runUuid The run
     * @param string $channelKey The ChatKit channel key (or the external key)
     *
     * @throws ChatImportException
     */
    public function sealChannel(string $runUuid, string $channelKey): ChatImportChannelView;

    /**
     * Ends the run (every channel sealed or discarded) and dispatches ChatImportFinishedEvent.
     *
     * @param string $runUuid The run
     *
     * @throws ChatImportException `channels_not_sealed` while a channel is still importing
     */
    public function finish(string $runUuid): ChatImportReport;

    /**
     * Resume point and counts: per channel the last external id stored and the state.
     *
     * @param string $runUuid The run
     *
     * @throws ChatImportException
     */
    public function status(string $runUuid): ChatImportReport;

    /**
     * Drops what an unsealed channel of the run imported (the channel, its messages and mappings).
     *
     * @param string $runUuid The run
     * @param string $channelKey The ChatKit channel key (or the external key)
     *
     * @throws ChatImportException
     */
    public function discardChannel(string $runUuid, string $channelKey): void;
}
