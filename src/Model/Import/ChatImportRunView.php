<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Model\Import;

/**
 * 2.25 (spec 011): a run as begin() answers it.
 */
final readonly class ChatImportRunView
{
    public const string RUNNING  = 'running';
    public const string FINISHED = 'finished';

    /**
     * @param string $uuid The run's id (every later call takes it)
     * @param string $state `running` or `finished`
     * @param bool $resumed Whether begin() returned a run that existed already
     */
    public function __construct(
        public string $uuid,
        public string $state,
        public bool $resumed = false,
    ) {
    }
}
