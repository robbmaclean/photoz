/**
 * TypeScript mirror of contracts/event-list.schema.json and contracts/session.schema.json.
 * event.model.spec.ts fails if these drift apart.
 */
export interface PhotoEvent {
  /** Incrementing id; used in /events/{id}. */
  id: number;
  /** Empty unless an admin named the event (the UI then shows e.g. "Fall 2026"). */
  name: string;
  start: string;
  end: string;
  photoCount: number;
  firstPhotoAt: string | null;
  lastPhotoAt: string | null;
  /** True when this browser may view the event's photos (always true for open events). */
  unlocked: boolean;
  /** True when the event has no PIN: anyone with the link can view it. */
  open: boolean;
  /** Event PIN (empty = open event); only present for admin sessions. */
  pin?: string;
}

export interface EventListResponse {
  activeEventId: number | null;
  admin: boolean;
  /** When admin mode ends (the browser then falls back to its guest unlocks); null when not admin. */
  adminExpiresAt: string | null;
  /** Events this browser signed in to with an event PIN (guest sign-ins; independent of admin mode). */
  unlockedEventIds: number[];
  unassignedPhotoCount: number;
  events: PhotoEvent[];
}

export interface SessionResponse {
  admin: boolean;
  unlockedEventIds: number[];
}
