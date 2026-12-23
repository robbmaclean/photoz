import { DOCUMENT, DestroyRef, Injectable, inject, signal } from '@angular/core';
import { Photo } from './photo.model';
import { PhotoApi, PhotoApiError } from './photo-api';
import { mergePhotos } from './photo-list';
import { PHOTOZ_CONFIG } from '../photoz.config';

/** locked: the event needs a PIN. private: a private event (guests only see their own share links). not-found: the event does not exist. */
export type GalleryStatus = 'loading' | 'ready' | 'error' | 'locked' | 'private' | 'not-found';
export type ConnectionStatus = 'live' | 'reconnecting' | 'paused';

/**
 * Holds one event's gallery and keeps it current with lightweight HTTP polling
 * (shared hosting cannot run WebSockets or server-sent events).
 *
 * - One request at a time: the next poll is scheduled only after the previous one settles.
 * - Polling pauses while the tab is hidden and runs immediately when it becomes visible.
 * - Failures back off exponentially up to `maxRetryDelayMs`.
 * - A locked (PIN), private or unknown event stops polling until `refresh()` is called again.
 */
@Injectable({ providedIn: 'root' })
export class PhotoStore {
  private readonly api = inject(PhotoApi);
  private readonly config = inject(PHOTOZ_CONFIG);
  private readonly document = inject(DOCUMENT);

  private readonly photosSignal = signal<readonly Photo[]>([]);
  private readonly statusSignal = signal<GalleryStatus>('loading');
  private readonly connectionSignal = signal<ConnectionStatus>('live');
  private readonly restrictedSignal = signal(false);

  readonly photos = this.photosSignal.asReadonly();
  /** `error` only while no listing has ever loaded; afterwards stale data stays visible. */
  readonly status = this.statusSignal.asReadonly();
  readonly connection = this.connectionSignal.asReadonly();
  /** Only photos shared with this browser through photo share links are loaded (the event needs the PIN). */
  readonly restricted = this.restrictedSignal.asReadonly();

  private started = false;
  private eventId: number | null = null;
  /** Increments when the event changes so late responses for the previous event are ignored. */
  private generation = 0;
  private inFlight = false;
  private failures = 0;
  private timer: ReturnType<typeof setTimeout> | undefined;
  private readonly onVisibilityChange = () => (this.document.hidden ? this.pause() : void this.refresh());

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stop());
  }

  /** Starts (or switches) polling for an event. */
  start(eventId: number): void {
    if (this.started && this.eventId === eventId) {
      return;
    }
    if (this.eventId !== eventId) {
      this.eventId = eventId;
      this.generation++;
      this.inFlight = false;
      this.failures = 0;
      this.photosSignal.set([]);
      this.restrictedSignal.set(false);
      this.statusSignal.set('loading');
      this.connectionSignal.set('live');
    }
    if (!this.started) {
      this.started = true;
      this.document.addEventListener('visibilitychange', this.onVisibilityChange);
    }
    void this.refresh();
  }

  stop(): void {
    this.started = false;
    this.clearTimer();
    this.document.removeEventListener('visibilitychange', this.onVisibilityChange);
  }

  /** Polls now unless a request is already running. Resolves when that poll settles. */
  async refresh(): Promise<void> {
    const eventId = this.eventId;
    if (!this.started || this.inFlight || eventId === null) {
      return;
    }
    this.clearTimer();
    // Only background polling pauses: the first load and the load right after a PIN
    // unlock always run (e.g. a link opened in a background tab).
    const status = this.statusSignal();
    if (this.document.hidden && (status === 'ready' || status === 'error')) {
      this.pause();
      return;
    }

    this.inFlight = true;
    const generation = this.generation;
    try {
      const list = await this.api.fetchPhotos(eventId);
      if (generation !== this.generation) {
        return;
      }
      if (list) {
        this.photosSignal.update((current) => mergePhotos(current, list.photos));
        this.restrictedSignal.set(list.restricted);
      }
      this.failures = 0;
      this.statusSignal.set('ready');
      this.connectionSignal.set('live');
    } catch (error) {
      if (generation !== this.generation) {
        return;
      }
      if (error instanceof PhotoApiError && (error.status === 401 || error.status === 404)) {
        this.photosSignal.set([]);
        this.restrictedSignal.set(false);
        this.statusSignal.set(error.status === 404 ? 'not-found' : error.code === 'private_event' ? 'private' : 'locked');
        this.connectionSignal.set('live');
        return;
      }
      this.failures++;
      if (this.statusSignal() !== 'ready') {
        this.statusSignal.set('error');
      }
      this.connectionSignal.set('reconnecting');
    } finally {
      if (generation === this.generation) {
        this.inFlight = false;
        this.scheduleNext();
      }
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
    const status = this.statusSignal();
    if (!this.started || status === 'locked' || status === 'private' || status === 'not-found') {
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
