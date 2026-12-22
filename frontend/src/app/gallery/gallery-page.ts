import {
  ChangeDetectionStrategy,
  Component,
  DOCUMENT,
  DestroyRef,
  ElementRef,
  afterNextRender,
  afterRenderEffect,
  computed,
  effect,
  inject,
  input,
  linkedSignal,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { Location } from '@angular/common';
import { Router, RouterLink } from '@angular/router';
import { Title } from '@angular/platform-browser';
import { Photo } from '../photos/photo.model';
import { PhotoStore } from '../photos/photo-store';
import { findRequestedPhoto } from '../photos/photo-list';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { Icon } from '../shared/icon';
import { PhotoViewer, ViewerView } from '../viewer/photo-viewer';
import { PinPrompt } from '../shared/pin-prompt';
import { EventStore } from '../events/event-store';
import { eventTitle } from '../events/event-format';

/** How far below the viewport the next batch of tiles starts rendering. */
const LOAD_MORE_MARGIN_PX = 1500;

@Component({
  selector: 'app-gallery-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, PhotoViewer, PinPrompt, RouterLink],
  templateUrl: './gallery-page.html',
  styleUrl: './gallery-page.css',
})
export class GalleryPage {
  /** Bound from the `/events/:id` route parameter. */
  readonly id = input<string>();
  /** Bound from the `?photo=` query parameter (deep links). */
  readonly photo = input<string>();

  protected readonly store = inject(PhotoStore);
  protected readonly events = inject(EventStore);
  private readonly title = inject(Title);
  protected readonly eventId = computed(() => {
    const id = Number(this.id());
    return Number.isInteger(id) && id > 0 ? id : null;
  });
  private readonly config = inject(PHOTOZ_CONFIG);
  private readonly router = inject(Router);
  private readonly location = inject(Location);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly sentinel = viewChild<ElementRef<HTMLElement>>('sentinel');
  private readonly grid = viewChild<ElementRef<HTMLElement>>('grid');

  private readonly visibleCount = signal(this.config.pageSize);
  protected readonly visiblePhotos = computed(() => this.store.photos().slice(0, this.visibleCount()));

  private readonly requestedId = computed(() => this.photo()?.trim() || null);
  /** Resets whenever a different photo is requested. */
  private readonly deepLinkTimedOut = linkedSignal({ source: this.requestedId, computation: () => false });
  private openedFromGallery = false;
  private scrollAnchor: { id: string; top: number } | null = null;

  protected readonly viewerView = computed<ViewerView | null>(() => {
    const id = this.requestedId();
    const status = this.store.status();
    if (!id || status === 'locked' || status === 'not-found') {
      return null;
    }
    const photos = this.store.photos();
    const match = findRequestedPhoto(photos, id);
    if (match) {
      const index = photos.indexOf(match);
      return { kind: 'photo', photo: match, hasPrevious: index > 0, hasNext: index < photos.length - 1 };
    }
    if (this.store.status() === 'loading') {
      return { kind: 'loading' };
    }
    // Not uploaded yet: keep polling and open it as soon as it appears.
    return this.deepLinkTimedOut() ? { kind: 'timeout' } : { kind: 'waiting' };
  });
  private readonly waitingForUpload = computed(() => this.viewerView()?.kind === 'waiting');

  constructor() {
    effect(() => {
      const eventId = this.eventId();
      untracked(() => {
        this.events.currentEventId.set(eventId);
        if (eventId === null) {
          void this.router.navigate(['/'], { replaceUrl: true });
          return;
        }
        this.visibleCount.set(this.config.pageSize);
        this.store.start(eventId);
        void this.events.load();
      });
    });
    effect(() => {
      const event = this.events.currentEvent();
      this.title.setTitle(event ? `${eventTitle(event, this.config.timeZone)} · ${this.config.appName}` : this.config.appName);
    });
    this.destroyRef.onDestroy(() => {
      this.store.stop();
      this.events.currentEventId.set(null);
    });

    // Depends only on the boolean, so gallery updates while waiting don't restart the timer.
    effect((onCleanup) => {
      if (!this.waitingForUpload()) {
        return;
      }
      const timer = setTimeout(() => this.deepLinkTimedOut.set(true), this.config.deepLinkTimeoutMs);
      onCleanup(() => clearTimeout(timer));
    });

    // Runs before the DOM is updated with new photos...
    effect(() => {
      this.visiblePhotos();
      untracked(() => this.captureScrollAnchor());
    });
    // ...and this after, so photos inserted above the viewport do not shift what the visitor is looking at.
    afterRenderEffect(() => {
      this.visiblePhotos();
      this.restoreScrollAnchor();
      this.loadMoreIfNeeded();
    });

    afterNextRender(() => {
      const sentinel = this.sentinel()?.nativeElement;
      if (!sentinel || typeof IntersectionObserver === 'undefined') {
        return;
      }
      const observer = new IntersectionObserver(() => this.loadMoreIfNeeded(), {
        rootMargin: `0px 0px ${LOAD_MORE_MARGIN_PX}px 0px`,
      });
      observer.observe(sentinel);
      this.destroyRef.onDestroy(() => observer.disconnect());
    });
  }

  protected open(photo: Photo): void {
    this.openedFromGallery = true;
    void this.router.navigate([], { queryParams: { photo: photo.id } });
  }

  protected close(): void {
    if (this.openedFromGallery) {
      // Return to the gallery history entry so the back button behaves naturally.
      this.openedFromGallery = false;
      this.location.back();
    } else {
      void this.router.navigate([], { queryParams: { photo: null }, replaceUrl: true });
    }
  }

  protected step(delta: 1 | -1): void {
    const view = this.viewerView();
    if (view?.kind !== 'photo') {
      return;
    }
    const photos = this.store.photos();
    const next = photos[photos.indexOf(view.photo) + delta];
    if (next) {
      void this.router.navigate([], { queryParams: { photo: next.id }, replaceUrl: true });
    }
  }

  protected onUnlocked(): void {
    void this.store.refresh();
    void this.events.load();
  }

  protected retryDeepLink(): void {
    this.deepLinkTimedOut.set(false);
    void this.store.refresh();
  }

  protected tileLabel(photo: Photo): string {
    const date = new Date(photo.takenAt);
    const when = Number.isNaN(date.getTime())
      ? photo.filename
      : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date);
    return `View photo from ${when}`;
  }

  private loadMoreIfNeeded(): void {
    const sentinel = this.sentinel()?.nativeElement;
    const view = this.document.defaultView;
    if (!sentinel || !view || this.visibleCount() >= this.store.photos().length) {
      return;
    }
    if (sentinel.getBoundingClientRect().top < view.innerHeight + LOAD_MORE_MARGIN_PX) {
      this.visibleCount.update((count) => count + this.config.pageSize);
    }
  }

  /**
   * Browsers with native scroll anchoring (Chrome, Firefox) keep the position by
   * themselves; for others (notably Safari) remember the first visible tile.
   */
  private captureScrollAnchor(): void {
    const view = this.document.defaultView;
    const grid = this.grid()?.nativeElement;
    this.scrollAnchor = null;
    if (!view || !grid || view.scrollY < 1 || view.CSS?.supports?.('overflow-anchor', 'auto')) {
      return;
    }
    for (const tile of Array.from(grid.children) as HTMLElement[]) {
      const rect = tile.getBoundingClientRect();
      if (tile.dataset['id'] && rect.bottom > 0) {
        this.scrollAnchor = { id: tile.dataset['id'], top: rect.top };
        return;
      }
    }
  }

  private restoreScrollAnchor(): void {
    const anchor = this.scrollAnchor;
    const grid = this.grid()?.nativeElement;
    this.scrollAnchor = null;
    if (!anchor || !grid) {
      return;
    }
    const tile = Array.from(grid.children).find((el) => (el as HTMLElement).dataset['id'] === anchor.id);
    const delta = tile ? tile.getBoundingClientRect().top - anchor.top : 0;
    if (Math.abs(delta) >= 1) {
      this.document.defaultView?.scrollBy(0, delta);
    }
  }
}
