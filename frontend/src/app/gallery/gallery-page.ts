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
import { EventApi, EventApiError } from '../events/event-api';
import { eventTitle } from '../events/event-format';
import { ShareApi } from '../share/share-api';
import { Toast } from '../shared/toast';

/** How far below the viewport the next batch of tiles starts rendering. */
const LOAD_MORE_MARGIN_PX = 1500;

type ResolveState = 'resolving' | 'ready' | 'not-found' | 'error';

/**
 * An event's gallery and its photo viewer. One instance serves both /events/{event} and
 * /events/{event}/photo/{id} (see app.routes.ts), so the grid stays rendered while the viewer is open.
 *
 * {event} may be the id, the current slug or any old slug: the URL is replaced by the canonical
 * /events/{slug}/… keeping the photo and query parameters. A ?token= share link signs in first
 * (and stays in the URL so the page can be bookmarked); a ?pin= is used once and removed.
 */
@Component({
  selector: 'app-gallery-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, PhotoViewer, PinPrompt, RouterLink],
  templateUrl: './gallery-page.html',
  styleUrl: './gallery-page.css',
})
export class GalleryPage {
  /** Route parameter: event id, slug or old slug. */
  readonly event = input<string>();
  /** Route parameter: photo shown in the viewer. */
  readonly photoId = input<string>();
  /** Legacy `?photo=` deep link (QR codes before slugs); converted to the photo route. */
  readonly photo = input<string>();
  /** `?pin=`: the event PIN in a link, so guests don't have to type it. Removed after use. */
  readonly pin = input<string>();
  /** `?token=`: a share link token. Kept in the URL so a bookmark signs in again. */
  readonly token = input<string>();
  /** `?revision=`: a specific processed revision number, or `original` for the camera original. */
  readonly revision = input<string>();

  protected readonly store = inject(PhotoStore);
  protected readonly events = inject(EventStore);
  private readonly eventApi = inject(EventApi);
  private readonly shareApi = inject(ShareApi);
  private readonly toast = inject(Toast);
  private readonly title = inject(Title);
  private readonly config = inject(PHOTOZ_CONFIG);
  private readonly router = inject(Router);
  private readonly location = inject(Location);
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly sentinel = viewChild<ElementRef<HTMLElement>>('sentinel');
  private readonly grid = viewChild<ElementRef<HTMLElement>>('grid');

  protected readonly resolveState = signal<ResolveState>('resolving');
  protected readonly eventId = signal<number | null>(null);
  private readonly slug = signal<string | null>(null);
  private openGeneration = 0;
  private readonly pendingShot = signal<{ collage: string; shot: string; token: string } | null>(null);

  private readonly visibleCount = signal(this.config.pageSize);
  /** Grid items: originals are hidden behind their collage. */
  protected readonly galleryPhotos = computed(() => this.store.photos().filter((photo) => !photo.collageId));
  protected readonly visiblePhotos = computed(() => this.galleryPhotos().slice(0, this.visibleCount()));
  /** Private events show photo-only guests their own photos instead of a PIN prompt (there is no guest PIN). */
  protected readonly privateEvent = computed(() => this.events.currentEvent()?.visibility === 'private');

  private readonly requestedId = computed(() => (this.photoId() ?? this.photo())?.trim() || null);
  /** Resets whenever a different photo is requested. */
  private readonly deepLinkTimedOut = linkedSignal({ source: this.requestedId, computation: () => false });
  private openedFromGallery = false;
  private scrollAnchor: { id: string; top: number } | null = null;

  protected readonly viewerView = computed<ViewerView | null>(() => {
    const id = this.requestedId();
    const status = this.store.status();
    if (!id || this.resolveState() !== 'ready' || status === 'locked' || status === 'private' || status === 'not-found') {
      return null;
    }
    const photos = this.store.photos();
    if (this.pendingShot()) return { kind: 'loading' };
    const match = findRequestedPhoto(photos, id);
    if (match) {
      const byId = new Map(photos.map((photo) => [photo.id, photo]));
      const gallery = this.galleryPhotos();
      const index = gallery.indexOf(match);
      const admin = this.events.admin();
      return {
        kind: 'photo',
        photo: match,
        // Originals are reached from their collage, so they have no previous/next.
        hasPrevious: index > 0,
        hasNext: index >= 0 && index < gallery.length - 1,
        originals: match.originalIds.map((original) => byId.get(original)).filter((photo) => photo !== undefined),
        collage: match.collageId ? (byId.get(match.collageId) ?? null) : null,
        canDelete: admin,
        canRevokeShare: admin,
        version: this.revision()?.trim() || null,
      };
    }
    if (status === 'loading') {
      return { kind: 'loading' };
    }
    // Not uploaded yet: keep polling and open it as soon as it appears.
    return this.deepLinkTimedOut() ? { kind: 'timeout' } : { kind: 'waiting' };
  });
  private readonly waitingForUpload = computed(() => this.viewerView()?.kind === 'waiting');
  /** A legacy ?photo= link whose photo is loaded: switch to the canonical photo route. */
  private readonly legacyMatch = computed(() => {
    const legacy = this.photo()?.trim();
    if (!legacy || this.photoId() || this.resolveState() !== 'ready') {
      return null;
    }
    return findRequestedPhoto(this.store.photos(), legacy)?.id ?? null;
  });

  constructor() {
    // A component's token resolves to its collage. Keep a revision link on the shot only
    // when the authorized listing confirms that it belongs to that collage.
    effect(() => {
      const pending = this.pendingShot();
      if (!pending || this.store.status() !== 'ready') return;
      this.pendingShot.set(null);
      if (this.photoId() !== pending.shot || this.token() !== pending.token) return;
      if (!this.store.photos().some(photo => photo.id === pending.shot && photo.collageId === pending.collage)) {
        void this.router.navigate(this.photoPath(pending.collage), { queryParams: { token: pending.token }, replaceUrl: true });
      }
    });
    effect(() => {
      const ref = this.event()?.trim() ?? '';
      untracked(() => void this.openEvent(ref));
    });
    effect(() => {
      const event = this.events.currentEvent();
      this.title.setTitle(event ? `${eventTitle(event, this.config.timeZone)} · ${this.config.appName}` : this.config.appName);
    });
    effect(() => {
      const id = this.legacyMatch();
      const slug = this.slug();
      if (id && slug) {
        untracked(() => void this.router.navigate(['/events', slug, 'photo', id], { queryParams: { photo: null }, queryParamsHandling: 'merge', replaceUrl: true }));
      }
    });
    this.destroyRef.onDestroy(() => {
      this.openGeneration++;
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
    void this.router.navigate(this.photoPath(photo.id));
  }

  protected close(): void {
    if (this.openedFromGallery) {
      // Return to the gallery history entry so the back button behaves naturally.
      this.openedFromGallery = false;
      this.location.back();
    } else {
      void this.router.navigate(this.galleryPath(), { replaceUrl: true });
    }
  }

  protected step(delta: 1 | -1): void {
    const view = this.viewerView();
    if (view?.kind !== 'photo') {
      return;
    }
    const photos = this.galleryPhotos();
    const index = photos.indexOf(view.photo);
    const next = index < 0 ? undefined : photos[index + delta];
    if (next) {
      void this.router.navigate(this.photoPath(next.id), { replaceUrl: true });
    }
  }

  /** From a collage to one of its originals (and back): a new history entry, so Back returns. */
  protected openPhoto(id: string): void {
    void this.router.navigate(this.photoPath(id));
  }

  /** Shows another stored version (revision number or "original") of the photo in the viewer; null = latest. */
  protected selectVersion(version: string | null): void {
    void this.router.navigate([], { queryParams: { revision: version }, queryParamsHandling: 'merge', replaceUrl: true });
  }

  protected async deletePhoto(photo: Photo): Promise<void> {
    const originals = photo.originalIds.length;
    const what = originals > 0 ? `this collage and its ${originals} original ${originals === 1 ? 'photo' : 'photos'}` : 'this photo';
    const versions = photo.revisions.length > 1 || photo.cameraOriginals.length > 0 ? ' All of its versions are deleted too.' : '';
    if (!globalThis.confirm(`Delete ${what}?${versions}\n\nThe files are permanently deleted from the server and the photo booth will not upload them again. This cannot be undone.`)) {
      return;
    }
    try {
      await this.eventApi.deletePhoto(photo.id);
    } catch (error) {
      globalThis.alert(error instanceof EventApiError ? error.message : 'The photo could not be deleted. Please try again.');
      return;
    }
    this.openedFromGallery = false;
    await this.router.navigate(this.galleryPath(), { replaceUrl: true });
    void this.store.refresh();
    void this.events.load();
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

  /**
   * Resolves the event reference, redirects to the canonical slug, signs in with ?token= or ?pin=
   * and then starts loading the photos.
   */
  private async openEvent(ref: string): Promise<void> {
    this.pendingShot.set(null);
    const generation = ++this.openGeneration;
    const current = () => generation === this.openGeneration;
    this.resolveState.set('resolving');
    let resolved;
    try {
      resolved = await this.events.resolve(ref);
    } catch {
      if (current()) {
        this.resolveState.set('error');
        setTimeout(() => current() && void this.openEvent(ref), this.config.pollIntervalMs * 3);
      }
      return;
    }
    if (!current()) {
      return;
    }
    if (!resolved) {
      this.store.stop();
      this.eventId.set(null);
      this.events.currentEventId.set(null);
      this.resolveState.set('not-found');
      return;
    }
    if (ref !== resolved.slug) {
      // Old slug or numeric id: same event, canonical address (photo and query parameters preserved).
      const photo = this.photoId();
      await this.router.navigate(['/events', resolved.slug, ...(photo ? ['photo', photo] : [])], { queryParamsHandling: 'preserve', replaceUrl: true });
      return;
    }

    const token = untracked(() => this.token()?.trim());
    if (token) {
      try {
        const shared = await this.shareApi.open(token);
        if (!current()) {
          return;
        }
        // The token decides which event/photo it opens, not the rest of the URL.
        if (shared.eventId !== resolved.id) {
          await this.router.navigate(['/events', shared.slug, ...(shared.photoId ? ['photo', shared.photoId] : [])], { queryParams: { token }, replaceUrl: true });
          return;
        }
        const requested = this.photoId();
        if (shared.photoId && requested && requested !== shared.photoId) {
          if (this.revision()) {
            this.pendingShot.set({ collage: shared.photoId, shot: requested, token });
          } else {
            await this.router.navigate(['/events', shared.slug, 'photo', shared.photoId], { queryParams: { token }, replaceUrl: true });
          }
        }
      } catch (error) {
        if (error instanceof EventApiError && error.code === 'token_revoked') {
          this.toast.show('This share link is no longer valid.');
        }
      }
    }
    const pin = untracked(() => this.pin()?.trim());
    if (pin) {
      await this.eventApi.unlock(pin, resolved.id).catch(() => undefined); // a wrong PIN just shows the prompt
      await this.router.navigate([], { queryParams: { pin: null }, queryParamsHandling: 'merge', replaceUrl: true });
    }
    if (!current()) {
      return;
    }
    this.eventId.set(resolved.id);
    this.slug.set(resolved.slug);
    this.events.currentEventId.set(resolved.id);
    this.visibleCount.set(this.config.pageSize);
    this.resolveState.set('ready');
    this.store.start(resolved.id);
    void this.events.load();
  }

  private galleryPath(): string[] {
    return ['/events', this.slug() ?? this.event() ?? ''];
  }

  private photoPath(id: string): string[] {
    return [...this.galleryPath(), 'photo', id];
  }

  private loadMoreIfNeeded(): void {
    const sentinel = this.sentinel()?.nativeElement;
    const view = this.document.defaultView;
    if (!sentinel || !view || this.visibleCount() >= this.galleryPhotos().length) {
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
