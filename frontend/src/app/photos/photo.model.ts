/**
 * TypeScript mirror of contracts/photo-list.schema.json and contracts/error.schema.json.
 * photo.model.spec.ts fails if these drift apart.
 */
export interface Photo {
  /** Stable identifier (currently the filename); used in ?photo= deep links. */
  id: string;
  filename: string;
  /** Site-relative URL of the original image. */
  url: string;
  /** Site-relative URL that downloads the original as an attachment. */
  downloadUrl: string;
  /** Site-relative URL of a small gallery image. */
  thumbnailUrl: string;
  /** ISO 8601 UTC timestamp. */
  takenAt: string;
  size: number;
  width: number;
  height: number;
  contentType: 'image/jpeg' | 'image/png';
  /** Changes whenever the underlying file changes. */
  revision: string;
  /** For a collage: ids of the single photos it was made from (oldest first). Empty otherwise. */
  originalIds: string[];
  /** For an original photo: the collage it belongs to. The gallery hides originals. */
  collageId: string | null;
}

export interface PhotoListResponse {
  photos: Photo[];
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
      | 'internal_error';
    message: string;
  };
}
