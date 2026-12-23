import { Photo } from './photo.model';

/** Newest first; identical timestamps fall back to filename (descending), matching the API. */
export function comparePhotos(a: Photo, b: Photo): number {
  if (a.takenAt !== b.takenAt) {
    return a.takenAt < b.takenAt ? 1 : -1;
  }
  if (a.filename !== b.filename) {
    return a.filename < b.filename ? 1 : -1;
  }
  return 0;
}

/**
 * Merges a fresh listing into the current one.
 *
 * - Unchanged photos (same id and revision) keep their existing object, so
 *   Angular keeps their DOM nodes and images are not reloaded.
 * - Modified photos are replaced, removed photos dropped, duplicates ignored.
 * - Returns `current` itself when nothing changed, so signals do not notify.
 */
export function mergePhotos(current: readonly Photo[], incoming: readonly Photo[]): readonly Photo[] {
  const existing = new Map(current.map((photo) => [photo.id, photo]));
  const seen = new Set<string>();
  const merged: Photo[] = [];

  for (const photo of incoming) {
    if (seen.has(photo.id)) {
      continue;
    }
    seen.add(photo.id);
    const previous = existing.get(photo.id);
    merged.push(previous && samePhoto(previous, photo) ? previous : photo);
  }
  merged.sort(comparePhotos);

  const unchanged = merged.length === current.length && merged.every((photo, i) => photo === current[i]);
  return unchanged ? current : merged;
}

/**
 * Same file, same collage relationship and same stored revisions. Originals and older revisions can arrive later
 * without the displayed file (revision) changing.
 */
function samePhoto(a: Photo, b: Photo): boolean {
  return (
    a.revision === b.revision &&
    a.collageId === b.collageId &&
    a.originalIds.length === b.originalIds.length &&
    a.originalIds.every((id, i) => id === b.originalIds[i]) &&
    a.revisions.length === b.revisions.length &&
    a.cameraOriginals.length === b.cameraOriginals.length
  );
}

/**
 * Finds the photo named in a ?photo= link. Exact matches win; otherwise the
 * comparison ignores letter case and the file extension, in case the photo
 * booth's {filename} differs slightly from the uploaded name.
 */
export function findRequestedPhoto(photos: readonly Photo[], requested: string): Photo | undefined {
  const exact = photos.find((photo) => photo.id === requested);
  if (exact) {
    return exact;
  }
  const stem = (name: string) => name.toLowerCase().replace(/\.(jpe?g|png)$/, '');
  const wanted = stem(requested.trim());
  return wanted ? photos.find((photo) => stem(photo.id) === wanted) : undefined;
}
