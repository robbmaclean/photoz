<?php

declare(strict_types=1);

namespace Photoz;

/**
 * Finds collages and the original photos they were made from.
 *
 * Photobooth-App uploads each single shot, then the collage built from them. A collage is
 * recognised generically (any layout or number of shots):
 *   - the event's "standard" size is the most common width x height among its photos
 *     (either orientation counts as the same size);
 *   - a photo with a different size is a collage when it is directly preceded (in time) by
 *     standard-size photos taken at most $windowSeconds before it — those are its originals.
 * Standard-size photos that are not followed by a collage stay ordinary photos.
 */
final class CollageGrouper
{
    /**
     * @param list<Photo> $photos one event's photos, any order
     * @return array<string, list<string>> collage filename => original filenames (oldest first)
     */
    public static function group(array $photos, int $windowSeconds): array
    {
        if (count($photos) < 2) {
            return [];
        }
        $sizeKey = static fn (Photo $p): string => min($p->width, $p->height) . 'x' . max($p->width, $p->height);

        $counts = [];
        $areas = [];
        foreach ($photos as $photo) {
            $key = $sizeKey($photo);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $areas[$key] = $photo->width * $photo->height;
        }
        // Most common size; ties go to the larger image (camera shots are usually the biggest).
        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $areas[$b]] <=> [$counts[$a], $areas[$a]]);
        $standard = array_key_first($counts);
        if ($counts[$standard] === count($photos)) {
            return [];
        }

        usort($photos, static fn (Photo $a, Photo $b): int => [$a->modifiedAt, $a->filename] <=> [$b->modifiedAt, $b->filename]);

        $groups = [];
        foreach ($photos as $index => $photo) {
            if ($sizeKey($photo) === $standard) {
                continue;
            }
            $originals = [];
            for ($i = $index - 1; $i >= 0; $i--) {
                $candidate = $photos[$i];
                $age = $photo->modifiedAt - $candidate->modifiedAt;
                if ($sizeKey($candidate) !== $standard || $age < 0 || $age > $windowSeconds) {
                    break;
                }
                array_unshift($originals, $candidate->filename);
            }
            if ($originals !== []) {
                $groups[$photo->filename] = $originals;
            }
        }

        return $groups;
    }
}
