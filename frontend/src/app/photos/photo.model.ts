/**
 * TypeScript mirror of contracts/photo-list.schema.json and contracts/error.schema.json.
 * photo.model.spec.ts fails if these drift apart.
 */
export interface Photo {
  /** Stable identifier: the filename for legacy (rclone) photos, the media UUID for GallerySync media. */
  id: string;
  filename: string;
  /** Site-relative URL of the full-size image (latest revision). */
  url: string;
  /** Site-relative URL that downloads the image as an attachment. */
  downloadUrl: string;
  /** Site-relative URL of a small gallery image. */
  thumbnailUrl: string;
  /** ISO 8601 UTC timestamp. */
  takenAt: string;
  size: number;
  width: number;
  height: number;
  contentType: 'image/jpeg' | 'image/png' | 'image/gif';
  /** Opaque; changes whenever the displayed file changes. */
  revision: string;
  /** For a collage: ids of the photos it was made from (oldest first / component order). Empty otherwise. */
  originalIds: string[];
  /** For an original photo: the collage it belongs to. The gallery hides originals. */
  collageId: string | null;
  /** legacy = rclone file (filename identity); gallerysync = uploaded with metadata. */
  source: 'legacy' | 'gallerysync';
  /** GallerySync media type (image, collage, …); null for legacy photos. */
  mediaType: string | null;
  /** Displayed (highest) processed revision; null for legacy photos. */
  revisionNumber: number | null;
  /** All processed revisions, newest first (GallerySync only). */
  revisions: PhotoFile[];
  /** Unprocessed camera originals (GallerySync only). */
  cameraOriginals: PhotoFile[];
}

/** One stored file of a GallerySync photo: a processed revision or a camera original. */
export interface PhotoFile {
  revision: number | null;
  role: 'processed' | 'original';
  filename: string;
  url: string;
  downloadUrl: string;
  thumbnailUrl: string;
  width: number;
  height: number;
  size: number;
  contentType: 'image/jpeg' | 'image/png' | 'image/gif';
}

export interface PhotoListResponse {
  photos: Photo[];
  /** Only photos shared through photo share links (the event itself needs the PIN). */
  restricted: boolean;
}

export interface ApiErrorResponse {
  error: {
    code:
      | 'invalid_photo'
      | 'photo_not_found'
      | 'invalid_request'
      | 'event_not_found'
      | 'locked'
      | 'wrong_pin'
      | 'too_many_attempts'
      | 'forbidden'
      | 'method_not_allowed'
      | 'media_unavailable'
      | 'internal_error'
      | 'token_not_found'
      | 'token_revoked'
      | 'sharing_disabled'
      | 'private_event'
      | 'device_not_found'
      | 'unauthorized'
      | 'rate_limited'
      | 'not_found'
      | 'unsupported_version'
      | 'invalid_metadata'
      | 'unsupported_media_type'
      | 'device_mismatch'
      | 'payload_too_large'
      | 'upload_incomplete'
      | 'integrity_mismatch'
      | 'invalid_image'
      | 'content_type_mismatch'
      | 'identifier_conflict'
      | 'revision_conflict'
      | 'deleted'
      | 'archive_unavailable'
      | 'media_not_found'
      | 'operation_conflict'
      | 'invalid_cursor';
    message: string;
    /** GallerySync v1 only. */
    retryable?: boolean;
  };
}