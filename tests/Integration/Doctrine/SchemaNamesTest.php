<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Integration\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\ChatKitBundle\Doctrine\TablePrefixListener;
use Nowo\ChatKitBundle\Tests\Support\TestKernel;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_keys;
use function array_values;
use function assert;
use function implode;
use function ksort;
use function max;
use function str_repeat;
use function str_starts_with;
use function strlen;

/**
 * Golden schema names (REQ-ORM-002): with the default `doctrine.table_name_prefix` every table, index, unique and
 * foreign-key name must stay byte-identical to the 1.x names; a custom prefix must reach every derived name.
 */
final class SchemaNamesTest extends TestCase
{
    public function testDefaultNamesAreUnchanged(): void
    {
        self::assertSame(self::DEFAULT_NAMES, $this->schemaNames([]));
    }

    public function testExplicitDefaultsAreUnchanged(): void
    {
        self::assertSame(self::DEFAULT_NAMES, $this->schemaNames(['table_name_prefix' => 'nowo_chat_', 'table_prefix' => '']));
    }

    public function testTableNamePrefixReachesEveryDerivedName(): void
    {
        self::assertSame(self::CHAT_NAMES, $this->schemaNames(['table_name_prefix' => 'chat_']));
    }

    public function testTableMapMatchesTheMappedTables(): void
    {
        self::assertSame(array_keys(self::DEFAULT_NAMES), array_values(TablePrefixListener::TABLES));
    }

    public function testLongestAllowedPrefixKeepsEveryNameWithinTheIdentifierLimit(): void
    {
        $prefix = 'c' . str_repeat('x', 37);
        TablePrefixListener::validate('', $prefix);

        $longest = 0;
        foreach ($this->schemaNames(['table_name_prefix' => $prefix]) as $table => $names) {
            $longest = max($longest, strlen($table . '_id_seq'));
            foreach ([...array_keys($names['indexes']), ...array_keys($names['unique']), ...array_keys($names['fk'])] as $name) {
                $longest = max($longest, strlen($name));
            }
        }
        self::assertSame(TablePrefixListener::MAX_IDENTIFIER_LENGTH, $longest, 'the budget is exact: one more character would overflow');
    }

    public function testTablePrefixIsPrependedAfterTheNamePrefix(): void
    {
        $names = $this->schemaNames(['table_name_prefix' => 'chat_', 'table_prefix' => 'app_']);

        self::assertArrayHasKey('app_chat_message', $names);
        self::assertSame('created_at', $names['app_chat_message']['indexes']['app_idx_chat_message_created']);
        self::assertSame('uuid', $names['app_chat_message']['unique']['app_uniq_chat_message_uuid']);
    }

    /**
     * Builds the bundle part of the schema the way `doctrine:schema:update` does and lists its names.
     *
     * @param array<string, string> $doctrine `nowo_chat_kit.profiles.default.doctrine` options
     *
     * @return array<string, array{indexes: array<string, string>, unique: array<string, string>, fk: array<string, string>}>
     */
    private function schemaNames(array $doctrine): array
    {
        $kernel = new TestKernel($doctrine === [] ? [] : ['profiles' => ['default' => ['doctrine' => $doctrine]]]);
        $kernel->boot();
        $em = $kernel->getContainer()->get(TestKernel::ENTITY_MANAGER_ALIAS);
        assert($em instanceof EntityManagerInterface);
        $metadata = array_filter(
            $em->getMetadataFactory()->getAllMetadata(),
            static fn (ClassMetadata $class): bool => str_starts_with($class->getName(), 'Nowo\\ChatKitBundle\\Entity\\'),
        );
        $schema = (new SchemaTool($em))->getSchemaFromMetadata(array_values($metadata));
        $kernel->shutdown();

        $names = [];
        foreach ($schema->getTables() as $table) {
            if ($table->getName() === 'test_user') {
                continue;
            }
            $entry = ['indexes' => [], 'unique' => [], 'fk' => []];
            foreach ($table->getIndexes() as $index) {
                if (!$index->isPrimary()) {
                    $entry[$index->isUnique() ? 'unique' : 'indexes'][$index->getName()] = implode(',', $index->getColumns());
                }
            }
            foreach ($table->getForeignKeys() as $foreignKey) {
                $entry['fk'][$foreignKey->getName()] = implode(',', $foreignKey->getLocalColumns()) . ' -> ' . $foreignKey->getForeignTableName();
            }
            ksort($entry['indexes']);
            ksort($entry['unique']);
            ksort($entry['fk']);
            $names[$table->getName()] = $entry;
        }
        ksort($names);

        return $names;
    }

    private const array DEFAULT_NAMES = [
        'nowo_chat_attachment' => [
            'indexes' => [
                'IDX_A3D5E656537A1329'              => 'message_id',
                'IDX_A3D5E6569AC0396'               => 'conversation_id',
                'idx_nowo_chat_attachment_conv'     => 'conversation_id,state,id',
                'idx_nowo_chat_attachment_created'  => 'created_at',
                'idx_nowo_chat_attachment_drafts'   => 'uploader_id,state,message_id',
                'idx_nowo_chat_attachment_msg'      => 'message_id,position',
                'idx_nowo_chat_attachment_pending'  => 'state,lease_until',
                'idx_nowo_chat_attachment_uploader' => 'uploader_id',
            ],
            'unique' => [
                'uniq_nowo_chat_attachment_idem' => 'idempotency_key,uploader_id',
                'uniq_nowo_chat_attachment_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_A3D5E65616678C77' => 'uploader_id -> test_user',
                'FK_A3D5E656537A1329' => 'message_id -> nowo_chat_message',
                'FK_A3D5E6569AC0396'  => 'conversation_id -> nowo_chat_conversation',
            ],
        ],
        'nowo_chat_channel' => [
            'indexes' => [
                'IDX_B0493CF477BE2925'          => 'archived_by_id',
                'IDX_B0493CF4B03A8386'          => 'created_by_id',
                'idx_nowo_chat_channel_deleted' => 'deleted_at',
                'idx_nowo_chat_channel_explore' => 'scope_key,visibility,archived_at',
                'idx_nowo_chat_channel_kind'    => 'scope_key,kind',
                'idx_nowo_chat_channel_shadow'  => 'shadow_of_id',
            ],
            'unique' => [
                'uniq_nowo_chat_channel_conversation' => 'conversation_id',
                'uniq_nowo_chat_channel_name'         => 'scope_key,name_key',
                'uniq_nowo_chat_channel_uuid'         => 'uuid',
            ],
            'fk' => [
                'FK_B0493CF477BE2925' => 'archived_by_id -> test_user',
                'FK_B0493CF49AC0396'  => 'conversation_id -> nowo_chat_conversation',
                'FK_B0493CF4B03A8386' => 'created_by_id -> test_user',
            ],
        ],
        'nowo_chat_channel_rule' => [
            'indexes' => [
                'IDX_873A75A455B127A4'              => 'added_by_id',
                'IDX_873A75A472F5A1AA'              => 'channel_id',
                'idx_nowo_chat_channel_rule_group'  => 'group_type,group_id',
                'idx_nowo_chat_channel_rule_member' => 'user_id',
            ],
            'unique' => [
                'uniq_nowo_chat_channel_rule_group' => 'group_type,group_id,channel_id',
                'uniq_nowo_chat_channel_rule_user'  => 'user_id,channel_id',
                'uniq_nowo_chat_channel_rule_uuid'  => 'uuid',
            ],
            'fk' => [
                'FK_873A75A455B127A4' => 'added_by_id -> test_user',
                'FK_873A75A472F5A1AA' => 'channel_id -> nowo_chat_channel',
                'FK_873A75A4A76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_conversation' => [
            'indexes' => [
                'IDX_D7385CFF6713A32B'                => 'resolved_by_id',
                'IDX_D7385CFFCA8AEAC6'                => 'support_owner_id',
                'idx_nowo_chat_conversation_activity' => 'kind,last_message_at',
                'idx_nowo_chat_conversation_assignee' => 'assignee_id',
                'idx_nowo_chat_conversation_support'  => 'support_owner_id,last_message_at',
            ],
            'unique' => [
                'uniq_nowo_chat_conversation_channel' => 'channel_key',
                'uniq_nowo_chat_conversation_direct'  => 'direct_key',
                'uniq_nowo_chat_conversation_ticket'  => 'ticket_number',
                'uniq_nowo_chat_conversation_uuid'    => 'uuid',
            ],
            'fk' => [
                'FK_D7385CFF59EC7D60' => 'assignee_id -> test_user',
                'FK_D7385CFF6713A32B' => 'resolved_by_id -> test_user',
                'FK_D7385CFFCA8AEAC6' => 'support_owner_id -> test_user',
            ],
        ],
        'nowo_chat_conversation_link' => [
            'indexes' => [
                'IDX_C437798CB03A8386'         => 'created_by_id',
                'idx_nowo_chat_conv_link_conv' => 'conversation_id',
            ],
            'unique' => [
                'uniq_nowo_chat_conv_link_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_C437798C9AC0396'  => 'conversation_id -> nowo_chat_conversation',
                'FK_C437798CB03A8386' => 'created_by_id -> test_user',
            ],
        ],
        'nowo_chat_guest_author' => [
            'indexes' => [
            ],
            'unique' => [
                'uniq_nowo_chat_guest_author_ext'  => 'scope_key,source,external_id',
                'uniq_nowo_chat_guest_author_uuid' => 'uuid',
            ],
            'fk' => [
            ],
        ],
        'nowo_chat_idempotency' => [
            'indexes' => [
                'IDX_2B49E36CA76ED395'         => 'user_id',
                'idx_nowo_chat_idempotency_at' => 'created_at',
            ],
            'unique' => [
                'uniq_nowo_chat_idempotency' => 'user_id,idempotency_key',
            ],
            'fk' => [
                'FK_2B49E36CA76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_import' => [
            'indexes' => [
                'IDX_9A152D449740C9D5' => 'started_by_id',
            ],
            'unique' => [
                'uniq_nowo_chat_import_run'  => 'scope_key,source,run_key',
                'uniq_nowo_chat_import_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_9A152D449740C9D5' => 'started_by_id -> test_user',
            ],
        ],
        'nowo_chat_import_channel' => [
            'indexes' => [
                'IDX_1DA157E8B6A263D9'              => 'import_id',
                'idx_nowo_chat_import_chan_channel' => 'channel_id',
            ],
            'unique' => [
                'uniq_nowo_chat_import_channel' => 'import_id,channel_id',
            ],
            'fk' => [
                'FK_1DA157E872F5A1AA' => 'channel_id -> nowo_chat_channel',
                'FK_1DA157E8B6A263D9' => 'import_id -> nowo_chat_import',
            ],
        ],
        'nowo_chat_import_ref' => [
            'indexes' => [
                'IDX_5A88A1CEB6A263D9'               => 'import_id',
                'idx_nowo_chat_import_ref_container' => 'kind,container_id,external_id',
                'idx_nowo_chat_import_ref_target'    => 'kind,target_id',
            ],
            'unique' => [
                'uniq_nowo_chat_import_ref' => 'scope_key,kind,container_id,external_id',
            ],
            'fk' => [
                'FK_5A88A1CEB6A263D9' => 'import_id -> nowo_chat_import',
            ],
        ],
        'nowo_chat_message' => [
            'indexes' => [
                'IDX_A40D82CC4645CC3E'            => 'forwarded_from_message_id',
                'IDX_A40D82CC59662AC1'            => 'pinned_by_id',
                'IDX_A40D82CCBDD9A572'            => 'forwarded_from_conversation_id',
                'IDX_A40D82CCC76F1F52'            => 'deleted_by_id',
                'IDX_A40D82CCC8BC80CF'            => 'thread_root_id',
                'IDX_A40D82CCF675F31B'            => 'author_id',
                'idx_nowo_chat_message_broadcast' => 'conversation_id,thread_broadcast,sort_key,id',
                'idx_nowo_chat_message_conv'      => 'conversation_id',
                'idx_nowo_chat_message_created'   => 'created_at',
                'idx_nowo_chat_message_guest'     => 'guest_author_id',
                'idx_nowo_chat_message_timeline'  => 'conversation_id,thread_root_id,sort_key,id',
                'idx_nowo_chat_message_unread'    => 'conversation_id,thread_root_id,id,author_id,deleted_at,history',
            ],
            'unique' => [
                'uniq_nowo_chat_message_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_A40D82CC36B0B57E' => 'guest_author_id -> nowo_chat_guest_author',
                'FK_A40D82CC4645CC3E' => 'forwarded_from_message_id -> nowo_chat_message',
                'FK_A40D82CC59662AC1' => 'pinned_by_id -> test_user',
                'FK_A40D82CC9AC0396'  => 'conversation_id -> nowo_chat_conversation',
                'FK_A40D82CCBDD9A572' => 'forwarded_from_conversation_id -> nowo_chat_conversation',
                'FK_A40D82CCC76F1F52' => 'deleted_by_id -> test_user',
                'FK_A40D82CCC8BC80CF' => 'thread_root_id -> nowo_chat_message',
                'FK_A40D82CCF675F31B' => 'author_id -> test_user',
            ],
        ],
        'nowo_chat_message_held' => [
            'indexes' => [
                'IDX_E67E691E537A1329'           => 'message_id',
                'idx_nowo_chat_message_held_by'  => 'author_key',
                'idx_nowo_chat_message_held_msg' => 'message_id,id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_E67E691E537A1329' => 'message_id -> nowo_chat_message',
            ],
        ],
        'nowo_chat_message_link' => [
            'indexes' => [
                'idx_nowo_chat_message_link_msg' => 'message_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_C28F783E537A1329' => 'message_id -> nowo_chat_message',
            ],
        ],
        'nowo_chat_message_mention' => [
            'indexes' => [
                'IDX_9DF33B9B537A1329'         => 'message_id',
                'idx_nowo_chat_mention_member' => 'user_id',
                'idx_nowo_chat_mention_user'   => 'user_id,read_at,created_at',
            ],
            'unique' => [
                'uniq_nowo_chat_mention' => 'message_id,user_id',
            ],
            'fk' => [
                'FK_9DF33B9B537A1329' => 'message_id -> nowo_chat_message',
                'FK_9DF33B9BA76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_message_revision' => [
            'indexes' => [
                'IDX_EF14106F537A1329'           => 'message_id',
                'idx_nowo_chat_revision_message' => 'message_id,id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_EF14106F537A1329' => 'message_id -> nowo_chat_message',
            ],
        ],
        'nowo_chat_message_unfurl' => [
            'indexes' => [
                'IDX_423A2DD2537A1329' => 'message_id',
            ],
            'unique' => [
                'uniq_nowo_chat_message_unfurl' => 'message_id,url_hash',
            ],
            'fk' => [
                'FK_423A2DD2537A1329' => 'message_id -> nowo_chat_message',
            ],
        ],
        'nowo_chat_participant' => [
            'indexes' => [
                'IDX_9FE7FEB9AC0396'             => 'conversation_id',
                'idx_nowo_chat_participant_user' => 'user_id',
            ],
            'unique' => [
                'uniq_nowo_chat_participant' => 'conversation_id,user_id',
            ],
            'fk' => [
                'FK_9FE7FEB9AC0396'  => 'conversation_id -> nowo_chat_conversation',
                'FK_9FE7FEBA76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_quick_reply' => [
            'indexes' => [
                'idx_nowo_chat_quick_reply_user' => 'user_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_7B6D659EA76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_reaction' => [
            'indexes' => [
                'IDX_F6AD5573537A1329' => 'message_id',
                'IDX_F6AD5573A76ED395' => 'user_id',
            ],
            'unique' => [
                'uniq_nowo_chat_reaction' => 'message_id,user_id,emoji',
            ],
            'fk' => [
                'FK_F6AD5573537A1329' => 'message_id -> nowo_chat_message',
                'FK_F6AD5573A76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_read_mark' => [
            'indexes' => [
                'IDX_90713239D1C3019'          => 'participant_id',
                'idx_nowo_chat_read_mark_at'   => 'read_at',
                'idx_nowo_chat_read_mark_upto' => 'participant_id,up_to_message_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_90713239D1C3019' => 'participant_id -> nowo_chat_participant',
            ],
        ],
        'nowo_chat_saved_message' => [
            'indexes' => [
                'IDX_C835FCC3537A1329'             => 'message_id',
                'IDX_C835FCC3A76ED395'             => 'user_id',
                'idx_nowo_chat_saved_message_list' => 'user_id,saved_at,id',
            ],
            'unique' => [
                'uniq_nowo_chat_saved_message' => 'user_id,message_id',
            ],
            'fk' => [
                'FK_C835FCC3537A1329' => 'message_id -> nowo_chat_message',
                'FK_C835FCC3A76ED395' => 'user_id -> test_user',
            ],
        ],
        'nowo_chat_thread_read' => [
            'indexes' => [
                'IDX_C2874913A76ED395' => 'user_id',
                'IDX_C2874913F639B458' => 'root_message_id',
            ],
            'unique' => [
                'uniq_nowo_chat_thread_read' => 'root_message_id,user_id',
            ],
            'fk' => [
                'FK_C2874913A76ED395' => 'user_id -> test_user',
                'FK_C2874913F639B458' => 'root_message_id -> nowo_chat_message',
            ],
        ],
        'nowo_chat_ticket_counter' => [
            'indexes' => [
            ],
            'unique' => [
            ],
            'fk' => [
            ],
        ],
        'nowo_chat_user_settings' => [
            'indexes' => [
            ],
            'unique' => [
                'uniq_nowo_chat_user_settings_user' => 'user_id',
            ],
            'fk' => [
                'FK_F14147EEA76ED395' => 'user_id -> test_user',
            ],
        ],
    ];

    private const array CHAT_NAMES = [
        'chat_attachment' => [
            'indexes' => [
                'IDX_BEAE9C1D537A1329'         => 'message_id',
                'IDX_BEAE9C1D9AC0396'          => 'conversation_id',
                'idx_chat_attachment_conv'     => 'conversation_id,state,id',
                'idx_chat_attachment_created'  => 'created_at',
                'idx_chat_attachment_drafts'   => 'uploader_id,state,message_id',
                'idx_chat_attachment_msg'      => 'message_id,position',
                'idx_chat_attachment_pending'  => 'state,lease_until',
                'idx_chat_attachment_uploader' => 'uploader_id',
            ],
            'unique' => [
                'uniq_chat_attachment_idem' => 'idempotency_key,uploader_id',
                'uniq_chat_attachment_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_BEAE9C1D16678C77' => 'uploader_id -> test_user',
                'FK_BEAE9C1D537A1329' => 'message_id -> chat_message',
                'FK_BEAE9C1D9AC0396'  => 'conversation_id -> chat_conversation',
            ],
        ],
        'chat_channel' => [
            'indexes' => [
                'IDX_EEF7422E77BE2925'     => 'archived_by_id',
                'IDX_EEF7422EB03A8386'     => 'created_by_id',
                'idx_chat_channel_deleted' => 'deleted_at',
                'idx_chat_channel_explore' => 'scope_key,visibility,archived_at',
                'idx_chat_channel_kind'    => 'scope_key,kind',
                'idx_chat_channel_shadow'  => 'shadow_of_id',
            ],
            'unique' => [
                'uniq_chat_channel_conversation' => 'conversation_id',
                'uniq_chat_channel_name'         => 'scope_key,name_key',
                'uniq_chat_channel_uuid'         => 'uuid',
            ],
            'fk' => [
                'FK_EEF7422E77BE2925' => 'archived_by_id -> test_user',
                'FK_EEF7422E9AC0396'  => 'conversation_id -> chat_conversation',
                'FK_EEF7422EB03A8386' => 'created_by_id -> test_user',
            ],
        ],
        'chat_channel_rule' => [
            'indexes' => [
                'IDX_2467663355B127A4'         => 'added_by_id',
                'IDX_2467663372F5A1AA'         => 'channel_id',
                'idx_chat_channel_rule_group'  => 'group_type,group_id',
                'idx_chat_channel_rule_member' => 'user_id',
            ],
            'unique' => [
                'uniq_chat_channel_rule_group' => 'group_type,group_id,channel_id',
                'uniq_chat_channel_rule_user'  => 'user_id,channel_id',
                'uniq_chat_channel_rule_uuid'  => 'uuid',
            ],
            'fk' => [
                'FK_2467663355B127A4' => 'added_by_id -> test_user',
                'FK_2467663372F5A1AA' => 'channel_id -> chat_channel',
                'FK_24676633A76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_conversation' => [
            'indexes' => [
                'IDX_74654F686713A32B'           => 'resolved_by_id',
                'IDX_74654F68CA8AEAC6'           => 'support_owner_id',
                'idx_chat_conversation_activity' => 'kind,last_message_at',
                'idx_chat_conversation_assignee' => 'assignee_id',
                'idx_chat_conversation_support'  => 'support_owner_id,last_message_at',
            ],
            'unique' => [
                'uniq_chat_conversation_channel' => 'channel_key',
                'uniq_chat_conversation_direct'  => 'direct_key',
                'uniq_chat_conversation_ticket'  => 'ticket_number',
                'uniq_chat_conversation_uuid'    => 'uuid',
            ],
            'fk' => [
                'FK_74654F6859EC7D60' => 'assignee_id -> test_user',
                'FK_74654F686713A32B' => 'resolved_by_id -> test_user',
                'FK_74654F68CA8AEAC6' => 'support_owner_id -> test_user',
            ],
        ],
        'chat_conversation_link' => [
            'indexes' => [
                'IDX_4F32834B03A8386'     => 'created_by_id',
                'idx_chat_conv_link_conv' => 'conversation_id',
            ],
            'unique' => [
                'uniq_chat_conv_link_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_4F328349AC0396'  => 'conversation_id -> chat_conversation',
                'FK_4F32834B03A8386' => 'created_by_id -> test_user',
            ],
        ],
        'chat_guest_author' => [
            'indexes' => [
            ],
            'unique' => [
                'uniq_chat_guest_author_ext'  => 'scope_key,source,external_id',
                'uniq_chat_guest_author_uuid' => 'uuid',
            ],
            'fk' => [
            ],
        ],
        'chat_idempotency' => [
            'indexes' => [
                'IDX_CA5A000EA76ED395'    => 'user_id',
                'idx_chat_idempotency_at' => 'created_at',
            ],
            'unique' => [
                'uniq_chat_idempotency' => 'user_id,idempotency_key',
            ],
            'fk' => [
                'FK_CA5A000EA76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_import' => [
            'indexes' => [
                'IDX_FA92F93C9740C9D5' => 'started_by_id',
            ],
            'unique' => [
                'uniq_chat_import_run'  => 'scope_key,source,run_key',
                'uniq_chat_import_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_FA92F93C9740C9D5' => 'started_by_id -> test_user',
            ],
        ],
        'chat_import_channel' => [
            'indexes' => [
                'IDX_A71FA9B6B6A263D9'         => 'import_id',
                'idx_chat_import_chan_channel' => 'channel_id',
            ],
            'unique' => [
                'uniq_chat_import_channel' => 'import_id,channel_id',
            ],
            'fk' => [
                'FK_A71FA9B672F5A1AA' => 'channel_id -> chat_channel',
                'FK_A71FA9B6B6A263D9' => 'import_id -> chat_import',
            ],
        ],
        'chat_import_ref' => [
            'indexes' => [
                'IDX_47F3DB85B6A263D9'          => 'import_id',
                'idx_chat_import_ref_container' => 'kind,container_id,external_id',
                'idx_chat_import_ref_target'    => 'kind,target_id',
            ],
            'unique' => [
                'uniq_chat_import_ref' => 'scope_key,kind,container_id,external_id',
            ],
            'fk' => [
                'FK_47F3DB85B6A263D9' => 'import_id -> chat_import',
            ],
        ],
        'chat_message' => [
            'indexes' => [
                'IDX_FAB3FC164645CC3E'       => 'forwarded_from_message_id',
                'IDX_FAB3FC1659662AC1'       => 'pinned_by_id',
                'IDX_FAB3FC16BDD9A572'       => 'forwarded_from_conversation_id',
                'IDX_FAB3FC16C76F1F52'       => 'deleted_by_id',
                'IDX_FAB3FC16C8BC80CF'       => 'thread_root_id',
                'IDX_FAB3FC16F675F31B'       => 'author_id',
                'idx_chat_message_broadcast' => 'conversation_id,thread_broadcast,sort_key,id',
                'idx_chat_message_conv'      => 'conversation_id',
                'idx_chat_message_created'   => 'created_at',
                'idx_chat_message_guest'     => 'guest_author_id',
                'idx_chat_message_timeline'  => 'conversation_id,thread_root_id,sort_key,id',
                'idx_chat_message_unread'    => 'conversation_id,thread_root_id,id,author_id,deleted_at,history',
            ],
            'unique' => [
                'uniq_chat_message_uuid' => 'uuid',
            ],
            'fk' => [
                'FK_FAB3FC1636B0B57E' => 'guest_author_id -> chat_guest_author',
                'FK_FAB3FC164645CC3E' => 'forwarded_from_message_id -> chat_message',
                'FK_FAB3FC1659662AC1' => 'pinned_by_id -> test_user',
                'FK_FAB3FC169AC0396'  => 'conversation_id -> chat_conversation',
                'FK_FAB3FC16BDD9A572' => 'forwarded_from_conversation_id -> chat_conversation',
                'FK_FAB3FC16C76F1F52' => 'deleted_by_id -> test_user',
                'FK_FAB3FC16C8BC80CF' => 'thread_root_id -> chat_message',
                'FK_FAB3FC16F675F31B' => 'author_id -> test_user',
            ],
        ],
        'chat_message_held' => [
            'indexes' => [
                'IDX_45237A89537A1329'      => 'message_id',
                'idx_chat_message_held_by'  => 'author_key',
                'idx_chat_message_held_msg' => 'message_id,id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_45237A89537A1329' => 'message_id -> chat_message',
            ],
        ],
        'chat_message_link' => [
            'indexes' => [
                'idx_chat_message_link_msg' => 'message_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_61D26BA9537A1329' => 'message_id -> chat_message',
            ],
        ],
        'chat_message_mention' => [
            'indexes' => [
                'IDX_119AF996537A1329'    => 'message_id',
                'idx_chat_mention_member' => 'user_id',
                'idx_chat_mention_user'   => 'user_id,read_at,created_at',
            ],
            'unique' => [
                'uniq_chat_mention' => 'message_id,user_id',
            ],
            'fk' => [
                'FK_119AF996537A1329' => 'message_id -> chat_message',
                'FK_119AF996A76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_message_revision' => [
            'indexes' => [
                'IDX_91290510537A1329'      => 'message_id',
                'idx_chat_revision_message' => 'message_id,id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_91290510537A1329' => 'message_id -> chat_message',
            ],
        ],
        'chat_message_unfurl' => [
            'indexes' => [
                'IDX_F884D38C537A1329' => 'message_id',
            ],
            'unique' => [
                'uniq_chat_message_unfurl' => 'message_id,url_hash',
            ],
            'fk' => [
                'FK_F884D38C537A1329' => 'message_id -> chat_message',
            ],
        ],
        'chat_participant' => [
            'indexes' => [
                'IDX_E8ED9C899AC0396'       => 'conversation_id',
                'idx_chat_participant_user' => 'user_id',
            ],
            'unique' => [
                'uniq_chat_participant' => 'conversation_id,user_id',
            ],
            'fk' => [
                'FK_E8ED9C899AC0396'  => 'conversation_id -> chat_conversation',
                'FK_E8ED9C89A76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_quick_reply' => [
            'indexes' => [
                'idx_chat_quick_reply_user' => 'user_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_9A7E86FCA76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_reaction' => [
            'indexes' => [
                'IDX_90F5D0C7537A1329' => 'message_id',
                'IDX_90F5D0C7A76ED395' => 'user_id',
            ],
            'unique' => [
                'uniq_chat_reaction' => 'message_id,user_id,emoji',
            ],
            'fk' => [
                'FK_90F5D0C7537A1329' => 'message_id -> chat_message',
                'FK_90F5D0C7A76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_read_mark' => [
            'indexes' => [
                'IDX_C56D3C339D1C3019'    => 'participant_id',
                'idx_chat_read_mark_at'   => 'read_at',
                'idx_chat_read_mark_upto' => 'participant_id,up_to_message_id',
            ],
            'unique' => [
            ],
            'fk' => [
                'FK_C56D3C339D1C3019' => 'participant_id -> chat_participant',
            ],
        ],
        'chat_saved_message' => [
            'indexes' => [
                'IDX_A6FDA737537A1329'        => 'message_id',
                'IDX_A6FDA737A76ED395'        => 'user_id',
                'idx_chat_saved_message_list' => 'user_id,saved_at,id',
            ],
            'unique' => [
                'uniq_chat_saved_message' => 'user_id,message_id',
            ],
            'fk' => [
                'FK_A6FDA737537A1329' => 'message_id -> chat_message',
                'FK_A6FDA737A76ED395' => 'user_id -> test_user',
            ],
        ],
        'chat_thread_read' => [
            'indexes' => [
                'IDX_2394AA71A76ED395' => 'user_id',
                'IDX_2394AA71F639B458' => 'root_message_id',
            ],
            'unique' => [
                'uniq_chat_thread_read' => 'root_message_id,user_id',
            ],
            'fk' => [
                'FK_2394AA71A76ED395' => 'user_id -> test_user',
                'FK_2394AA71F639B458' => 'root_message_id -> chat_message',
            ],
        ],
        'chat_ticket_counter' => [
            'indexes' => [
            ],
            'unique' => [
            ],
            'fk' => [
            ],
        ],
        'chat_user_settings' => [
            'indexes' => [
            ],
            'unique' => [
                'uniq_chat_user_settings_user' => 'user_id',
            ],
            'fk' => [
                'FK_9F891C1AA76ED395' => 'user_id -> test_user',
            ],
        ],
    ];
}
