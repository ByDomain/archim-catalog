<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Completeness;

/**
 * Whether an entry is complete for a channel: a transformation of the channel's requirements and of what the entry
 * has then into its gaps, none when complete. Each gap names what is missing: `channel` (not offered in it),
 * `text:<locale>`, `metadata:<key>`, `category` (in none of the channel's categories), `category-gone:<id>` (placed in
 * a category that is no longer in the tree or not shown, whatever the requirements), `party:<role>`.
 */
final class Completeness
{
    /** @return list<string> */
    public static function gaps(ChannelRequirements $requirements, EntryInChannel $entry): array
    {
        $gaps = $entry->offeredInChannel ? [] : ['channel'];
        foreach ($requirements->locales as $locale) {
            if (!\in_array((string) $locale, $entry->locales, true)) {
                $gaps[] = 'text:' . $locale;
            }
        }
        foreach ($requirements->metadataKeys as $key) {
            if (!\in_array($key, $entry->metadataKeys, true)) {
                $gaps[] = 'metadata:' . $key;
            }
        }
        if ($requirements->inCategory && $entry->shownCategories === []) {
            $gaps[] = 'category';
        }
        foreach ($entry->missingCategories as $category) {
            $gaps[] = 'category-gone:' . $category;
        }
        foreach ($requirements->partyRoles as $role) {
            if (!\in_array($role, $entry->partyRoles, true)) {
                $gaps[] = 'party:' . $role;
            }
        }

        return $gaps;
    }
}
