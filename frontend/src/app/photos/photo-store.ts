import { DOCUMENT, DestroyRef, Injectable, inject, signal } from '@angular/core';
import { Photo } from './photo.model';
import { PhotoApi } from './photo-api';
import { mergePhotos } from './photo-list';
import { PHOTOZ_CONFIG } from '../photoz.config';

export type GalleryStatus = 'loading' | 'ready' | 'error';
export type ConnectionStatus = 'live' | 'reconnecting' | 'paused';

/**
 * Holds the gallery and keeps it current with lightweight HTTP polling
 * (shared hosting cannot run WebSockets or server-sent events).
 *
 * - One request at a time: the next poll is scheduled only after the previous one settles.
 * - Polling pauses while the tab is hidden and runs immediately when it becomes visible.
 * - Failures back off exponentially up to `maxRetryDelayMs`.
 */
@Injectable({ providedIn: 'root' })
export class PhotoStore {
  private readonly api = inject(PhotoApi);
  private readonly config = inject(PHOTOZ_CONFIG);
  private readonly document = inject(DOCUMENT);

  private readonly photosSignal = signal<readonly Photo[]>([]);
  private readonly statusSignal = signal<GalleryStatus>('loading');
  private readonly connectionSignal = signal<ConnectionStatus>('live');

  readonly photos = this.photosSignal.asReadonly();
  /** `error` only while no listing has ever loaded; afterwards stale data stays visible. */
  readonly status = this.statusSignal.asReadonly();
  readonly connection = this.connectionSignal.asReadonly();

  private started = false;
  private inFlight = false;
  private failures = 0;
  private timer: ReturnType<typeof setTimeout> | undefined;
  private readonly onVisibilityChange = () => (this.document.hidden ? this.pause() : void this.refresh());

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stop());
  }

  start(): void {
    if (this.started) {
      return;
    }
    this.started = true;
    this.document.addEventListener('visibilitychange', this.onVisibilityChange);
    void this.refresh();
  }

  stop(): void {
    this.started = false;
    this.clearTimer();
    this.document.removeEventListener('visibilitychange', this.onVisibilityChange);
  }

  /** Polls now unless a request is already running. Resolves when that poll settles. */
  async refresh(): Promise<void> {
    if (!this.started || this.inFlight) {
      return;
    }
    this.clearTimer();
    if (this.document.hidden) {
      this.pause();
      return;
    }

    this.inFlight = true;
    try {
      const photos = await this.api.fetchPhotos();
      if (photos) {
        this.photosSignal.update((current) => mergePhotos(current, photos));
      }
      this.failures = 0;
      this.statusSignal.set('ready');
      this.connectionSignal.set('live');
    } catch {
      this.failures++;
      if (this.statusSignal() !== 'ready') {
        this.statusSignal.set('error');
      }
      this.connectionSignal.set('reconnecting');
    } finally {
      this.inFlight = false;
      this.scheduleNext();
    }
  }

  /** Delay before the next poll: the normal interval, doubled per consecutive failure. */
  nextDelayMs(): number {
    const { pollIntervalMs, maxRetryDelayMs } = this.config;
    if (this.failures === 0) {
      return pollIntervalMs;
    }
    return Math.min(pollIntervalMs * 2 ** (this.failures - 1), maxRetryDelayMs);
  }

  private scheduleNext(): void {
    if (!this.started) {
      return;
    }
    if (this.document.hidden) {
      this.pause();
      return;
    }
    this.timer = setTimeout(() => void this.refresh(), this.nextDelayMs());
  }

  private pause(): void {
    this.clearTimer();
    this.connectionSignal.set('paused');
  }

  private clearTimer(): void {
    if (this.timer !== undefined) {
      clearTimeout(this.timer);
      this.timer = undefined;
    }
  }
}
