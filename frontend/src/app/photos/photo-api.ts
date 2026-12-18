import { Injectable, inject } from '@angular/core';
import { Photo, PhotoListResponse } from './photo.model';
import { PHOTOZ_CONFIG } from '../photoz.config';

export class PhotoApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
  ) {
    super(message);
  }
}

/**
 * Thin client for GET api/photos.php using conditional requests.
 *
 * Native fetch is used (instead of HttpClient) so the If-None-Match header and
 * a 304 response are handled explicitly and never served from the browser cache.
 */
@Injectable({ providedIn: 'root' })
export class PhotoApi {
  private readonly config = inject(PHOTOZ_CONFIG);
  private etag: string | null = null;

  /** Returns the photo list, or `null` when it has not changed since the last call. */
  async fetchPhotos(): Promise<Photo[] | null> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (this.etag) {
      headers['If-None-Match'] = this.etag;
    }

    const response = await fetch(`${this.config.apiBaseUrl}/photos.php`, { headers, cache: 'no-store' });
    if (response.status === 304) {
      return null;
    }
    if (!response.ok) {
      throw new PhotoApiError(`Photo list request failed (${response.status})`, response.status);
    }

    const body = (await response.json()) as Partial<PhotoListResponse>;
    if (!Array.isArray(body.photos)) {
      throw new PhotoApiError('Unexpected photo list response', response.status);
    }
    this.etag = response.headers.get('ETag');
    return body.photos;
  }
}
