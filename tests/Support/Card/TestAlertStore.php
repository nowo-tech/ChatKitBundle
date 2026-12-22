<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Tests\Support\Card;

/**
 * 2.16 (Beacon spec 275): the host state behind the `alert` test cards: who may see / triage them, each alert's status
 * and assignee, the members that may be assigned, and switches that make the handler refuse or fail.
 */
final class TestAlertStore
{
    /** @var array<string, string> public id => `triage` or `view` (anyone else: the card is hidden) */
    public array $roles = [];

    /** @var array<string, string> alert id => status */
    public array $status = [];

    /** @var array<string, string> alert id => assignee value */
    public array $assignee = [];

    /** @var array<string, string> value => label of the assignable members */
    public array $assignees = ['m-ana' => 'Ana', 'm-luis' => 'Luis'];

    /** @var list<array{string, string, string|null}> handle() calls: id, action, value */
    public array $runs = [];

    /** isAllowed() answers false (the host's own refusal). */
    public bool $refuse = false;

    /** 2.17 (FR-017): the triager's card offers six actions (Resolve, Assign, Archive, Analyze, Open, Escalate). */
    public bool $wide = false;

    /** @var list<string> 2.17: action keys isAllowed() refuses (the others follow the role) */
    public array $refused = [];

    /** @var array<string, list<string>> 2.18: action keys isAllowed() refuses for one reader (public id => keys) */
    public array $refusedFor = [];

    /** @var list<array{viewer: string, conversation: string, kind: string, channel: string|null, context: string|null, api: bool}> 2.30: the scope of every handle() call */
    public array $scopes = [];

    /** 2.30: handle() asks isAllowed() again and refuses (throws) when it says no, as a host handler that checks twice. */
    public bool $recheck = false;

    /** @var list<string> 2.30: values options() offers a second time (with another label), after the assignees */
    public array $repeated = [];

    /** handle() throws. */
    public bool $fail = false;

    /** options() throws. */
    public bool $failOptions = false;

    /**
     * 2.29: the generic line per locale (`''` for the request's own); a locale left out answers an empty line.
     *
     * @var array<string, string>
     */
    public array $lines = [];

    /** 2.29: previewLine() throws. */
    public bool $failLine = false;

    /** The per-conversation bot name the identity provider answers (null: none). */
    public ?string $tenantName = null;
}
