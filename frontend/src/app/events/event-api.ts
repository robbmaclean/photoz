import { Injectable, inject } from '@angular/core';
import { EventListResponse, SessionResponse } from './event.model';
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

/** Client for the event, session and locate endpoints. The session lives in an HttpOnly cookie. */
@Injectable({ providedIn: 'root' })
export class EventApi {
  private readonly base = inject(PHOTOZ_CONFIG).apiBaseUrl;

  fetchEvents(): Promise<EventListResponse> {
    return this.request<EventListResponse>('events.php');
  }

  /** Event id containing a photo, or null while it is not uploaded yet. */
  async locate(photo: string): Promise<number | null> {
    try {
      const body = await this.request<{ eventId: number }>(`locate.php?photo=${encodeURIComponent(photo)}`);
      return body.eventId;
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

  /** Guest sign-out of one event (admin mode, if any, stays). */
  forgetEvent(eventId: number): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { action: 'forget', eventId });
  }

  lockAdmin(): Promise<SessionResponse> {
    return this.request<SessionResponse>('session.php', { action: 'lock' });
  }

  /** `pin` undefined = unchanged, '' = remove the PIN (open event). */
  updateEvent(id: number, name: string, start: string, end: string, pin?: string): Promise<{ id: number }> {
    return this.request('event.php', { id, action: 'update', name, start, end, ...(pin !== undefined ? { pin } : {}) });
  }

  deleteEvent(id: number): Promise<{ deletedPhotos: number }> {
    return this.request('event.php', { id, action: 'delete' });
  }

  /** Deletes one photo; for a collage also its originals. */
  deletePhoto(photo: string): Promise<{ deletedPhotos: number }> {
    return this.request('photo.php', { photo, action: 'delete' });
  }

  private async request<T>(path: string, body?: unknown): Promise<T> {
    const response = await fetch(`${this.base}/${path}`, {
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
}
