<?php

declare(strict_types=1);

namespace Nowo\ChatKitBundle\Contract;

use Nowo\ChatKitBundle\Model\ChatUserInterface;

/**
 * 2.25 (spec 011): the host's port that allows an import (required when `import.enabled`). ChatImportInterface asks it
 * on begin() and again on every later call of the run (never remembered), with the actor who began the run.
 */
interface ChatImportPolicyInterface
{
    /**
     * Whether the actor may import history of the source into the scope.
     *
     * @param ChatUserInterface|null $actor The host admin; null for a console job
     * @param string $scopeKey The scope the history goes into
     * @param string $source The source system (`other_chat`)
     */
    public function mayImport(?ChatUserInterface $actor, string $scopeKey, string $source): bool;
}
