<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Fixtures;

/**
 * A consumer of Catalog's public events in another deployment (Syndication, later): it knows only the public names and
 * the JSON payloads. It keeps what each channel offers, by entry, following versions rather than the order of delivery.
 */
final class SyndicationStandIn
{
    /** @var array<string, array{version: int, product: string, channels: list<string>, names: array<string, string>, categories: list<string>, withdrawn: bool}> */
    public array $entries = [];

    /** @var array<string, array{version: int, parents: array<string, ?string>}> category trees by channel */
    public array $trees = [];

    /** @param array<string, mixed> $payload */
    public function receive(string $publicName, array $payload): void
    {
        if ($publicName === 'public.catalog.category_tree_changed') {
            if (($this->trees[$payload['id']]['version'] ?? 0) < $payload['version']) {
                $this->trees[$payload['id']] = ['version' => $payload['version'], 'parents' => array_column($payload['categories'], 'parent', 'id')];
            }

            return;
        }
        $known = $this->entries[$payload['id']] ?? null;
        if ($known !== null && $known['version'] >= $payload['version']) {
            return;
        }
        $this->entries[$payload['id']] = match ($publicName) {
            'public.catalog.catalog_entry_published', 'public.catalog.catalog_entry_changed' => [
                'version' => $payload['version'],
                'product' => $payload['product'],
                'channels' => $payload['channels'],
                'names' => array_column($payload['texts'], 'name', 'locale'),
                'categories' => array_map(static fn(array $place): string => $place['channel'] . '/' . $place['category'], $payload['categories'] ?? []),
                'withdrawn' => false,
            ],
            'public.catalog.catalog_entry_withdrawn' => ['version' => $payload['version'], 'withdrawn' => true] + ($known ?? ['product' => $payload['product'], 'channels' => [], 'names' => [], 'categories' => []]),
            default => throw new \InvalidArgumentException('Not followed: ' . $publicName),
        };
    }

    /** @return array<string, string> entry => name in the locale, of the entries offered in the channel, in a category or below it */
    public function offeredIn(string $channel, string $locale, ?string $category = null): array
    {
        $offered = [];
        foreach ($this->entries as $entry => $known) {
            if (!$known['withdrawn'] && \in_array($channel, $known['channels'], true) && isset($known['names'][$locale])
                && ($category === null || array_any($known['categories'], fn(string $place): bool => $this->isUnder($channel, $place, $category)))) {
                $offered[$entry] = $known['names'][$locale];
            }
        }

        return $offered;
    }

    private function isUnder(string $channel, string $place, string $category): bool
    {
        [$placeChannel, $placed] = explode('/', $place);
        $parents = $this->trees[$channel]['parents'] ?? [];
        for ($current = $placed; $placeChannel === $channel && $current !== null && \array_key_exists($current, $parents); $current = $parents[$current]) {
            if ($current === $category) {
                return true;
            }
        }

        return false;
    }
}
