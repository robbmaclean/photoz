import { Injectable, inject } from '@angular/core';
import { apiRequest } from '../events/event-api';
import { PHOTOZ_CONFIG } from '../photoz.config';

/** TypeScript mirror of contracts/share-open.schema.json. */
export interface ShareOpenResponse {
  type: 'photo' | 'event';
  eventId: number;
  /** The event's current canonical slug. */
  slug: string;
  /** Photo to open (photo links). */
  photoId: string | null;
  /** event = whole event, photo = only the shared photo(s), none = the event PIN is needed. */
  access: 'event' | 'photo' | 'none';
}

/** TypeScript mirror of contracts/share-issue.schema.json. */
export interface ShareIssueResponse {
  token: string;
  /** Site-relative canonical URL including ?token=. */
  url: string;
}

/** Client for api/share.php: opening, creating and revoking share links. */
@Injectable({ providedIn: 'root' })
export class ShareApi {
  private readonly url = `${inject(PHOTOZ_CONFIG).apiBaseUrl}/share.php`;

  /** Opens a share link: the server records the grant in the session cookie. */
  open(token: string): Promise<ShareOpenResponse> {
    return apiRequest(this.url, { token });
  }

  sharePhoto(photo: string): Promise<ShareIssueResponse> {
    return apiRequest(this.url, { action: 'issue', type: 'photo', photo });
  }

  shareEvent(eventId: number): Promise<ShareIssueResponse> {
    return apiRequest(this.url, { action: 'issue', type: 'event', eventId });
  }

  /** Admin emergency revocation; `pin` '' keeps the PIN. */
  revokeEvent(eventId: number, includePhotos: boolean, pin: string): Promise<{ id: number; pinChanged: boolean }> {
    return apiRequest(this.url, { action: 'revoke', scope: 'event', eventId, includePhotos, pin });
  }

  /** Admin: invalidates every share link and QR code of a photo (and the photos shown with it). */
  revokePhoto(photo: string): Promise<{ revokedTokens: number }> {
    return apiRequest(this.url, { action: 'revoke', scope: 'photo', photo });
  }
}

/** Absolute URL for a site-relative path, e.g. the url of a ShareIssueResponse. */
export function absoluteUrl(path: string, baseUri: string): string {
  return new URL(path, baseUri).href;
}