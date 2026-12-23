/**
 * TypeScript mirror of contracts/event-list.schema.json and contracts/session.schema.json.
 * event.model.spec.ts fails if these drift apart.
 */

/** admin | open (public event) | pin (event PIN) | share (event-wide share link) | photo (photo links only) | none */
export type EventAccess = 'admin' | 'open' | 'pin' | 'share' | 'photo' | 'none';

/**
 * Event access setting (admin):
 *   public   anyone with the link can browse the event
 *   pin      PIN protected: guests need the event PIN (QR codes/share links still open their photos)
 *   private  guests can't browse the event; QR codes/share links only show their own photos
 */
export type EventVisibility = 'public' | 'pin' | 'private';

export interface PhotoEvent {
  /** Immutable id; /events/{id} keeps working. */
  id: number;
  /** Empty unless an admin named the event (the UI then shows e.g. "Fall 2026"). */
  name: string;
  /** Current URL slug (/events/{slug}). */
  slug: string;
  /** Every slug the event ever had (permanent aliases, including the current one). Admins only. */
  slugs?: string[];
  start: string;
  end: string;
  photoCount: number;
  firstPhotoAt: string | null;
  lastPhotoAt: string | null;
  /** True when this browser may view all of the event's photos (always true for public events). */
  unlocked: boolean;
  visibility: EventVisibility;
  /** Event sharing policy of PIN-protected events: share links grant event-wide access; Share Event and the PIN are shown. */
  sharing: boolean;
  access: EventAccess;
  /** Event PIN (only used by PIN-protected events): admins, and guests with event-wide access while sharing is on. */
  pin?: string;
}

/** Share Event works for public events and PIN-protected events with sharing on (never for private events). */
export function eventSharing(event: Pick<PhotoEvent, 'visibility' | 'sharing'>): boolean {
  return event.visibility === 'public' || (event.visibility === 'pin' && event.sharing);
}

export interface EventListResponse {
  activeEventId: number | null;
  admin: boolean;
  /** When admin mode ends (the browser then falls back to its guest access); null when not admin. */
  adminExpiresAt: string | null;
  /** Events with event-wide guest access (event PIN or share link), independent of admin mode. */
  unlockedEventIds: number[];
  unassignedPhotoCount: number;
  events: PhotoEvent[];
}

export interface SessionResponse {
  admin: boolean;
  unlockedEventIds: number[];
}

/** GET api/event.php?ref= */
export interface EventRef {
  id: number;
  slug: string;
}

/** GET api/locate.php (contracts/locate.schema.json) */
export interface LocateResponse {
  eventId: number;
  slug: string;
  photoId: string;
}