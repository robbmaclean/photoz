import { Photo } from '../app/photos/photo.model';

/** Builds a Photo as returned by api/photos.php. */
export function makePhoto(id: string, takenAt = '2026-12-18T20:00:00Z', revision = 'r1', extra: Partial<Photo> = {}): Photo {
  return {
    id,
    filename: id,
    url: `api/image.php?photo=${encodeURIComponent(id)}&v=${revision}`,
    downloadUrl: `api/download.php?photo=${encodeURIComponent(id)}&v=${revision}`,
    thumbnailUrl: `api/thumbnail.php?photo=${encodeURIComponent(id)}&v=${revision}`,
    takenAt,
    size: 1000,
    width: 300,
    height: 200,
    contentType: 'image/jpeg',
    revision,
    originalIds: [],
    collageId: null,
    source: 'legacy',
    mediaType: null,
    revisionNumber: null,
    revisions: [],
    cameraOriginals: [],
    ...extra,
  };
}