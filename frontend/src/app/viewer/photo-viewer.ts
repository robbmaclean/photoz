import {
  ChangeDetectionStrategy,
  Component,
  DOCUMENT,
  ElementRef,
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
import { Photo } from '../photos/photo.model';
import { Icon } from '../shared/icon';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { sharePhoto } from './share';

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
    }
  | { kind: 'waiting' }
  | { kind: 'timeout' };

const SWIPE_THRESHOLD_PX = 60;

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

  private readonly document = inject(DOCUMENT);
  private readonly config = inject(PHOTOZ_CONFIG);
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  private readonly returnFocusTo = this.document.activeElement as HTMLElement | null;
  private touchStart: { x: number; y: number } | null = null;
  private toastTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly current = computed(() => {
    const view = this.view();
    return view.kind === 'photo' ? view : null;
  });
  /** Resets whenever a different image is shown. */
  protected readonly loaded = linkedSignal({ source: () => this.current()?.photo.url, computation: () => false });
  protected readonly loadFailed = linkedSignal({ source: () => this.current()?.photo.url, computation: () => false });
  private readonly loadAttempt = linkedSignal({ source: () => this.current()?.photo.url, computation: () => 0 });
  /** Adds a cache-busting parameter when the visitor retries a failed load. */
  protected readonly fullImageUrl = computed(() => {
    const url = this.current()?.photo.url ?? '';
    const attempt = this.loadAttempt();
    return attempt === 0 ? url : `${url}${url.includes('?') ? '&' : '?'}retry=${attempt}`;
  });
  protected readonly toast = signal('');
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

  protected onCancel(event: Event): void {
    // Escape: let the parent update the URL, which removes this component.
    event.preventDefault();
    this.closed.emit();
  }

  protected onKeydown(event: KeyboardEvent): void {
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
    if (!start || !touch || !current) {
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

  protected async share(photo: Photo): Promise<void> {
    const result = await sharePhoto(photo, this.config.appName, this.document.baseURI);
    if (result === 'copied') {
      this.showToast('Link copied to clipboard');
    } else if (result === 'failed') {
      this.showToast('Sharing is not available on this device');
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
