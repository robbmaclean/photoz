import { Injectable, inject } from '@angular/core';
import { apiRequest } from '../events/event-api';
import { PHOTOZ_CONFIG } from '../photoz.config';

/** TypeScript mirror of contracts/device-list.schema.json. */
export interface BoothDevice {
  id: string;
  name: string;
  enabled: boolean;
  /** Unix time. */
  createdAt: number;
  rotatedAt: number;
}

export interface DeviceListResponse {
  devices: BoothDevice[];
  /** Only right after create/rotate: shown once, never stored in plain text. */
  credential?: { deviceId: string; token: string };
}

/** Client for api/devices.php (admin only): photo booths allowed to use the GallerySync API. */
@Injectable({ providedIn: 'root' })
export class DevicesApi {
  private readonly url = `${inject(PHOTOZ_CONFIG).apiBaseUrl}/devices.php`;

  list(): Promise<DeviceListResponse> {
    return apiRequest(this.url);
  }

  create(name: string, deviceId: string): Promise<DeviceListResponse> {
    return apiRequest(this.url, { action: 'create', name, ...(deviceId ? { deviceId } : {}) });
  }

  change(action: 'rotate' | 'enable' | 'disable' | 'delete', id: string): Promise<DeviceListResponse> {
    return apiRequest(this.url, { action, id });
  }
}