import { Injectable, computed, inject, signal } from '@angular/core';
import { EventApi } from './event-api';
import { EventListResponse, EventRef, PhotoEvent } from './event.model';

/** Shared, app-wide view of the event list and the admin state. */
@Injectable({ providedIn: 'root' })
export class EventStore {
  private readonly api = inject(EventApi);
  private readonly listSignal = signal<EventListResponse | null>(null);
  private readonly errorSignal = signal(false);
  private requestCount = 0;

  /** Event shown in the gallery right now (set by the gallery page), for the header. */
  readonly currentEventId = signal<number | null>(null);

  readonly loaded = computed(() => this.listSignal() !== null);
  readonly error = this.errorSignal.asReadonly();
  readonly events = computed<readonly PhotoEvent[]>(() => this.listSignal()?.events ?? []);
  readonly activeEventId = computed(() => this.listSignal()?.activeEventId ?? null);
  readonly admin = computed(() => this.listSignal()?.admin ?? false);
  readonly adminExpiresAt = computed(() => this.listSignal()?.adminExpiresAt ?? null);
  /** Events this browser signed in to as a guest (independent of admin mode). */
  readonly unlockedEventIds = computed<readonly number[]>(() => this.listSignal()?.unlockedEventIds ?? []);
  readonly unassignedPhotoCount = computed(() => this.listSignal()?.unassignedPhotoCount ?? 0);
  readonly currentEvent = computed(() => {
    const id = this.currentEventId();
    return this.events().find((event) => event.id === id) ?? null;
  });

  /** Reloads the list. Every call fetches fresh data; only the newest response is applied. */
  async load(): Promise<void> {
    const request = ++this.requestCount;
    try {
      const list = await this.api.fetchEvents();
      if (request === this.requestCount) {
        this.listSignal.set(list);
        this.errorSignal.set(false);
      }
    } catch {
      if (request === this.requestCount) {
        this.errorSignal.set(true);
      }
    }
  }

  /**
   * Event id and current slug for a URL segment (/events/{id|slug|old slug}). Known events resolve
   * locally; others (e.g. a locked event bookmarked by slug) ask the server. Null when unknown.
   */
  async resolve(ref: string): Promise<EventRef | null> {
    const wanted = ref.trim().toLowerCase();
    const known = this.events().find((event) => String(event.id) === wanted || event.slug === wanted || (event.slugs ?? []).includes(wanted));
    if (known) {
      return { id: known.id, slug: known.slug };
    }
    return this.api.resolve(wanted);
  }
}
