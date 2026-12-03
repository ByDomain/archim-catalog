<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

use ArchIM\Catalog\Entry\Channel;
use Assert\Assertion;

/** Requirements by channel name; a channel not named requires nothing beyond being published in it. */
final readonly class ConfiguredCompletenessRules implements CompletenessRules
{
    /** @param array<string, ChannelRequirements> $byChannel */
    public function __construct(private array $byChannel = [])
    {
        foreach ($byChannel as $channel => $requirements) {
            Channel::of((string) $channel);
            Assertion::isInstanceOf($requirements, ChannelRequirements::class);
        }
    }

    public function requirementsOf(Channel $channel): ChannelRequirements
    {
        return $this->byChannel[(string) $channel] ?? ChannelRequirements::none();
    }
}
