import { Injectable, inject } from '@angular/core';
import { EventListResponse, EventRef, EventVisibility, LocateResponse, SessionResponse } from './event.model';
import { ApiErrorResponse } from '../photos/photo.model';
import { PHOTOZ_CONFIG } from '../photoz.config';

export class EventApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
  ) {
    super(message);
  }
}

/** Changes to an event (admin). Optional fields: undefined = unchanged. */
export interface EventUpdate {
  name: string;
  start: string;
  end: string;
  visibility?: EventVisibility;
  /** 4–12 digits (required by PIN-protected events). */
  pin?: string;
  /** New or previously used URL slug. */
  slug?: string;
  sharing?: boolean;
}

/** Client for the event, session and locate endpoints. The session lives in an HttpOnly cookie. */
@Injectable({ providedIn: 'root' })
export class EventApi {
  private readonly base = inject(PHOTOZ_CONFIG).apiBaseUrl;

  fetchEvents(): Promise<EventListResponse> {
    return this.request<EventListResponse>('events.php');
  }

  /** Event and gallery id of a photo (legacy QR links), or null while it is not uploaded yet. */
  async locate(photo: string): Promise<LocateResponse | null> {
    try {
      return await this.request<LocateResponse>(`locate.php?photo=${encodeURIComponent(photo)}`);
    } catch (error) {
      if (error instanceof EventApiError && (error.status === 404 || error.status === 400)) {
        return null;
      }
      throw error;
    }
  }

  /** Resolves /events/{id|slug|old slug} to the event id and its current slug; null when unknown. */
  async resolve(ref: string): Promise<EventRef | null> {
    try {
      return await this.request<EventRef>(`event.php?ref=${encodeURIComponent(ref)}`);
    } catch (error) {
      if (error instanceof EventApiError && (error.status === 404 || error.status === 400)) {
        return null;
      }
      throw error;
    }
  }

  /** Guest sign-in: only the event's own PIN works. */
  unlock(pin: string, eventId: number): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { pin, eventId });
  }

  /** Admin sign-in: only the admin PIN works. */
  unlockAdmin(pin: string): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { pin, admin: true });
  }

  /** Guest sign-out of one event: its PIN sign-in and share links (admin mode, if any, stays). */
  forgetEvent(eventId: number): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { action: 'forget', eventId });
  }

  lockAdmin(): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { action: 'lock' });
  }

  updateEvent(id: number, update: EventUpdate): Promise<EventRef> {
    const body: Record<string, unknown> = { id, action: 'update', name: update.name, start: update.start, end: update.end };
    for (const key of ['visibility', 'pin', 'slug', 'sharing'] as const) {
      if (update[key] !== undefined) {
        body[key] = update[key];
      }
    }
    return this.request('event.php', body);
  }

  deleteEvent(id: number): Promise<{ deletedPhotos: number }> {
    return this.request('event.php', { id, action: 'delete' });
  }

  /** Deletes one photo; for a collage also its originals (GallerySync: the whole capture job). */
  deletePhoto(photo: string): Promise<{ deletedPhotos: number }> {
    return this.request('photo.php', { photo, action: 'delete' });
  }

  private async request<T>(path: string, body?: unknown): Promise<T> {
    return apiRequest<T>(`${this.base}/${path}`, body);
  }
}

/** JSON request to the PHP API; throws EventApiError with the server's error code and message. */
export async function apiRequest<T>(url: string, body?: unknown): Promise<T> {
  const response = await fetch(url, {
    method: body === undefined ? 'GET' : 'POST',
    headers: body === undefined ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
    cache: 'no-store',
    credentials: 'same-origin',
  });
  const data = (await response.json().catch(() => null)) as (T & Partial<ApiErrorResponse>) | null;
  if (!response.ok || data === null) {
    throw new EventApiError(response.status, data?.error?.code ?? 'unknown', data?.error?.message ?? `Request failed (${response.status})`);
  }
  return data;
}