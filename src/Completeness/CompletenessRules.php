<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

use ArchIM\Catalog\Entry\Channel;

/** The customer's requirements per channel; the runtime configures them (`ConfiguredCompletenessRules`). */
interface CompletenessRules
{
    public function requirementsOf(Channel $channel): ChannelRequirements;
}
