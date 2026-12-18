import { InjectionToken } from '@angular/core';

/** Frontend settings. Change values here and rebuild. */
export interface PhotozConfig {
  /** Shown in the header and page title. */
  appName: string;
  /** Site-relative path of the PHP API. */
  apiBaseUrl: string;
  /** Gallery polling interval while the tab is visible. Polling pauses while hidden. */
  pollIntervalMs: number;
  /** Upper bound for the retry back-off after repeated failures. */
  maxRetryDelayMs: number;
  /** How long a QR deep link waits for a photo that has not finished uploading. */
  deepLinkTimeoutMs: number;
  /** Number of gallery tiles rendered at a time (more load while scrolling). */
  pageSize: number;
}

export const DEFAULT_PHOTOZ_CONFIG: PhotozConfig = {
  appName: 'Photoz',
  apiBaseUrl: 'api',
  pollIntervalMs: 3000,
  maxRetryDelayMs: 30000,
  deepLinkTimeoutMs: 2 * 60 * 1000,
  pageSize: 60,
};

export const PHOTOZ_CONFIG = new InjectionToken<PhotozConfig>('PhotozConfig', {
  providedIn: 'root',
  factory: () => DEFAULT_PHOTOZ_CONFIG,
});
