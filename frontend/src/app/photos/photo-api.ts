import { Injectable, inject } from '@angular/core';
import { ApiErrorResponse, PhotoListResponse } from './photo.model';
import { PHOTOZ_CONFIG } from '../photoz.config';

export class PhotoApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    /** Server error code (e.g. `locked`, `private_event`), when the response had one. */
    readonly code?: string,
  ) {
    super(message);
  }
}

/**
 * Thin client for GET api/photos.php?event={id} using conditional requests.
 *
 * Native fetch is used (instead of HttpClient) so the If-None-Match header and
 * a 304 response are handled explicitly and never served from the browser cache.
 */
@Injectable({ providedIn: 'root' })
export class PhotoApi {
  private readonly config = inject(PHOTOZ_CONFIG);
  private etag: { eventId: number; value: string } | null = null;

  /**
   * Returns the event's photos (only the shared ones, `restricted`, for photo-only guests), or `null`
   * when they have not changed since the last call.
   * Throws PhotoApiError with status 401 when the event is locked (PIN required; code `private_event` for
   * private events), 404 when it does not exist.
   */
  async fetchPhotos(eventId: number): Promise<PhotoListResponse | null> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (this.etag?.eventId === eventId) {
      headers['If-None-Match'] = this.etag.value;
    }

    const response = await fetch(`${this.config.apiBaseUrl}/photos.php?event=${eventId}`, { headers, cache: 'no-store' });
    if (response.status === 304) {
      return null;
    }
    if (!response.ok) {
      // The caller clears its photos on errors such as 401 (locked), so the next
      // successful request must fetch the full list instead of getting a 304.
      this.etag = null;
      const body = (await response.json().catch(() => null)) as Partial<ApiErrorResponse> | null;
      throw new PhotoApiError(`Photo list request failed (${response.status})`, response.status, body?.error?.code);
    }

    const body = (await response.json()) as Partial<PhotoListResponse>;
    if (!Array.isArray(body.photos)) {
      throw new PhotoApiError('Unexpected photo list response', response.status);
    }
    const etag = response.headers.get('ETag');
    this.etag = etag ? { eventId, value: etag } : null;
    return { photos: body.photos, restricted: body.restricted === true };
  }
}
