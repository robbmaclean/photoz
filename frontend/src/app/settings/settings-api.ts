import { Injectable, inject } from '@angular/core';
import { EventApiError } from '../events/event-api';
import { ApiErrorResponse } from '../photos/photo.model';
import { PHOTOZ_CONFIG } from '../photoz.config';

/** TypeScript mirror of contracts/app-settings.schema.json. settings.model.spec.ts guards against drift. */
export interface AppSettings {
  adminSessionMinutes: number;
  eventSessionDays: number;
  eventEndHour: number;
  collageWindowSeconds: number;
  /** Empty = a random PIN per event. */
  newEventPin: string;
  /** True while the public default admin PIN is in use. */
  adminPinIsDefault: boolean;
  /** Installed photobooth-app major version (selects the GallerySync metadata adapter). */
  photoboothVersion: string;
  /** Supported versions for the dropdown (read-only). */
  photoboothVersions: { value: string; label: string }[];
}

/** What can be saved: any editable setting, plus a new admin PIN (write-only). */
export type AppSettingsUpdate = Partial<Omit<AppSettings, 'adminPinIsDefault' | 'photoboothVersions'>> & { adminPin?: string };

/** Client for api/settings.php (admin only). */
@Injectable({ providedIn: 'root' })
export class SettingsApi {
  private readonly url = `${inject(PHOTOZ_CONFIG).apiBaseUrl}/settings.php`;

  load(): Promise<AppSettings> {
    return this.request();
  }

  save(update: AppSettingsUpdate): Promise<AppSettings> {
    return this.request(update);
  }

  private async request(body?: AppSettingsUpdate): Promise<AppSettings> {
    const response = await fetch(this.url, {
      method: body ? 'POST' : 'GET',
      headers: body ? { Accept: 'application/json', 'Content-Type': 'application/json' } : { Accept: 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
      cache: 'no-store',
      credentials: 'same-origin',
    });
    const data = (await response.json().catch(() => null)) as (AppSettings & Partial<ApiErrorResponse>) | null;
    if (!response.ok || data === null) {
      throw new EventApiError(response.status, data?.error?.code ?? 'unknown', data?.error?.message ?? `Request failed (${response.status})`);
    }
    return data;
  }
}
