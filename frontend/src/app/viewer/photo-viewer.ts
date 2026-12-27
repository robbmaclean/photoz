import {
  ChangeDetectionStrategy,
  Component,
  DOCUMENT,
  ElementRef,
  Injector,
  OnDestroy,
  afterNextRender,
  computed,
  inject,
  input,
  linkedSignal,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { Photo, PhotoFile } from '../photos/photo.model';
import { Icon } from '../shared/icon';
import { copyText } from '../shared/clipboard';
import { EventApiError } from '../events/event-api';
import { ShareApi } from '../share/share-api';

export type ViewerView =
  | { kind: 'loading' }
  | {
      kind: 'photo';
      photo: Photo;
      hasPrevious: boolean;
      hasNext: boolean;
      /** For a collage: the single photos it was made from. */
      originals: Photo[];
      /** For an original: the collage it belongs to. */
      collage: Photo | null;
      /** Admin mode: show the delete button. */
      canDelete: boolean;
      /** Admin mode: allow invalidating the photo's share links and QR code. */
      canRevokeShare: boolean;
      /** ?revision=: a processed revision number or "original"; null = latest. */
      version: string | null;
    }
  | { kind: 'waiting' }
  | { kind: 'timeout' };

/** A stored version of the photo offered below it (GallerySync revisions and camera originals). */
export interface PhotoVersion {
  /** Stable value for ?revision=, even when a newer filter arrives. */
  key: string;
  label: string;
  file: PhotoFile;
}

const SWIPE_THRESHOLD_PX = 60;

/**
 * Label of an earlier processed revision. Photobooth-app starts at revision 0 (the processed photo before
 * any filter) and increments the revision each time a filter is applied.
 */
export function revisionLabel(revision: number | null): string {
  return revision === null || revision <= 0 ? 'No filter' : `Filter ${revision}`;
}

/** Versions to offer: all processed revisions (when there is more than one) and the camera originals. */
export function photoVersions(photo: Photo): PhotoVersion[] {
  const versions: PhotoVersion[] = [];
  if (photo.revisions.length > 1) {
    photo.revisions.forEach((file, index) => {
      versions.push({ key: String(file.revision), label: index === 0 ? 'Latest' : revisionLabel(file.revision), file });
    });
  }
  photo.cameraOriginals.forEach((file, index) => {
    versions.push({ key: index === 0 ? 'original' : `original-${index + 1}`, label: 'Camera original', file });
  });
  return versions;
}

/**
 * Full-screen photo viewer built on the native <dialog> element, which provides
 * the modal top layer, focus containment and Escape handling.
 */
@Component({
  selector: 'app-photo-viewer',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  templateUrl: './photo-viewer.html',
  styleUrl: './photo-viewer.css',
})
export class PhotoViewer implements OnDestroy {
  readonly view = input.required<ViewerView>();
  readonly closed = output<void>();
  /** +1 = next (older) photo, -1 = previous (newer) photo. */
  readonly step = output<1 | -1>();
  readonly retry = output<void>();
  /** Open another photo (an original of this collage, or the collage of this original). */
  readonly openPhoto = output<string>();
  readonly deletePhoto = output<Photo>();
  /** Show another stored version (null = latest). */
  readonly selectVersion = output<string | null>();

  private readonly document = inject(DOCUMENT);
  private readonly injector = inject(Injector);
  private readonly shareApi = inject(ShareApi);
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  private readonly stage = viewChild.required<ElementRef<HTMLElement>>('stage');
  private detailScroll = 0;
  private readonly returnFocusTo = this.document.activeElement as HTMLElement | null;
  private touchStart: { x: number; y: number } | null = null;
  private toastTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly current = computed(() => {
    const view = this.view();
    return view.kind === 'photo' ? view : null;
  });
  protected readonly versions = computed(() => {
    const photo = this.current()?.photo;
    return photo ? photoVersions(photo) : [];
  });
  /** The version on screen (null key = latest). Unknown ?revision= values fall back to the latest. */
  protected readonly selected = computed<PhotoVersion | null>(() => {
    const key = this.current()?.version ?? null;
    return key === null ? null : (this.versions().find((version) => version.key === key) ?? null);
  });
  /** What the stage shows: the selected version's file, or the photo itself. */
  protected readonly displayed = computed(() => {
    const photo = this.current()?.photo;
    const file = this.selected()?.file;
    return photo ? (file ?? photo) : null;
  });
  /** Resets whenever a different image is shown. */
  protected readonly loaded = linkedSignal({ source: () => this.displayed()?.url, computation: () => false });
  protected readonly expanded = linkedSignal({ source: () => this.displayed()?.url, computation: () => false });
  protected readonly activeKey = computed(() => this.selected()?.key ?? this.current()?.photo.revisionNumber?.toString());
  protected readonly loadFailed = linkedSignal({ source: () => this.displayed()?.url, computation: () => false });
  private readonly loadAttempt = linkedSignal({ source: () => this.displayed()?.url, computation: () => 0 });
  /** Adds a cache-busting parameter when the visitor retries a failed load. */
  protected readonly fullImageUrl = computed(() => {
    const url = this.displayed()?.url ?? '';
    const attempt = this.loadAttempt();
    return attempt === 0 ? url : `${url}${url.includes('?') ? '&' : '?'}retry=${attempt}`;
  });
  protected readonly hasSections = computed(() => (this.current()?.originals.length ?? 0) > 0 || this.versions().length > 0);
  protected readonly toast = signal('');
  protected readonly busy = signal(false);
  protected readonly takenAt = computed(() => {
    const photo = this.current()?.photo;
    return photo ? formatTakenAt(photo.takenAt) : '';
  });

  constructor() {
    afterNextRender(() => {
      const dialog = this.dialog().nativeElement;
      if (typeof dialog.showModal === 'function') {
        dialog.showModal();
      } else {
        dialog.setAttribute('open', '');
      }
    });
  }

  ngOnDestroy(): void {
    clearTimeout(this.toastTimer);
    if (this.returnFocusTo?.isConnected) {
      this.returnFocusTo.focus({ preventScroll: true });
    }
  }

  protected showVersion(key: string | null): void {
    this.stage().nativeElement.scrollTop = 0;
    this.selectVersion.emit(key);
  }

  protected toggleFullscreen(): void {
    const stage = this.stage().nativeElement;
    if (!this.expanded()) {
      this.detailScroll = stage.scrollTop;
    }
    this.expanded.update((value) => !value);
    // Wait for the details to return before restoring their scroll position.
    afterNextRender(() => {
      stage.scrollTop = this.expanded() ? 0 : this.detailScroll;
    }, { injector: this.injector });
  }

  protected onCancel(event: Event): void {
    // Escape leaves full screen first, then lets the parent close the viewer.
    event.preventDefault();
    if (this.expanded()) {
      this.toggleFullscreen();
    } else {
      this.closed.emit();
    }
  }

  protected onKeydown(event: KeyboardEvent): void {
    if (this.expanded()) return;
    const current = this.current();
    if (event.key === 'ArrowRight' && current?.hasNext) {
      this.step.emit(1);
    } else if (event.key === 'ArrowLeft' && current?.hasPrevious) {
      this.step.emit(-1);
    }
  }

  protected onTouchStart(event: TouchEvent): void {
    const touch = event.touches[0];
    this.touchStart = event.touches.length === 1 && touch ? { x: touch.clientX, y: touch.clientY } : null;
  }

  protected onTouchEnd(event: TouchEvent): void {
    const start = this.touchStart;
    const touch = event.changedTouches[0];
    this.touchStart = null;
    const current = this.current();
    if (this.expanded() || !start || !touch || !current) {
      return;
    }
    const dx = touch.clientX - start.x;
    const dy = touch.clientY - start.y;
    if (Math.abs(dx) < SWIPE_THRESHOLD_PX || Math.abs(dy) > Math.abs(dx)) {
      return;
    }
    if (dx < 0 && current.hasNext) {
      this.step.emit(1);
    } else if (dx > 0 && current.hasPrevious) {
      this.step.emit(-1);
    }
  }

  protected retryLoad(): void {
    this.loadFailed.set(false);
    this.loadAttempt.update((attempt) => attempt + 1);
  }

  /** Copies a share link that lets recipients view this photo without the PIN (works with sharing off too). */
  protected async share(photo: Photo): Promise<void> {
    let failure = 'The share link could not be copied.';
    const revision = this.selected()?.key;
    const link = this.shareApi.sharePhoto(photo.id).then(
      (issued) => {
        const url = new URL(issued.url, this.document.baseURI);
        if (revision) url.searchParams.set('revision', revision);
        return url.href;
      },
      (error: unknown) => {
        if (error instanceof EventApiError) {
          failure = error.message;
        }
        throw error;
      },
    );
    this.showToast((await copyText(link)) ? 'Share link copied to clipboard' : failure);
  }

  /** Admin: invalidates every share link and QR code of this photo. */
  protected async regenerateShare(photo: Photo): Promise<void> {
    if (!globalThis.confirm('This will invalidate all previously issued share links and QR codes for this photo. A new share link will be available.')) {
      return;
    }
    this.busy.set(true);
    try {
      await this.shareApi.revokePhoto(photo.id);
      this.showToast('Old share links revoked. Use Share for a new link.');
    } catch (error) {
      this.showToast(error instanceof EventApiError ? error.message : 'The share links could not be revoked.');
    } finally {
      this.busy.set(false);
    }
  }

  private showToast(message: string): void {
    this.toast.set(message);
    clearTimeout(this.toastTimer);
    this.toastTimer = setTimeout(() => this.toast.set(''), 2500);
  }
}

function formatTakenAt(iso: string): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date);
}
