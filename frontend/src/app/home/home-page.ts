import { ChangeDetectionStrategy, Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { EventApi } from '../events/event-api';
import { EventStore } from '../events/event-store';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { Icon } from '../shared/icon';

type HomeState = 'loading' | 'waiting' | 'timeout' | 'empty' | 'error';

/**
 * The default route.
 *   /                 -> /events/{newest event}
 *   /?photo={file}    -> legacy QR code link: waits until the photo is uploaded, then opens it at
 *                        /events/{event slug}/photo/{id} (which asks for the PIN if needed).
 *   &pin={event PIN}  -> optional; passed on so guests are unlocked without typing it.
 */
@Component({
  selector: 'app-home-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  template: `
    <div class="state" role="status" aria-live="polite">
      @switch (state()) {
        @case ('waiting') {
          <div class="spinner"></div>
          <h2>Your photo is being uploaded…</h2>
          <p>Hang tight — it will open here automatically in a moment.</p>
        }
        @case ('timeout') {
          <h2>We can't find that photo yet</h2>
          <p>It may still be uploading, or the link may be incorrect.</p>
          <div class="actions">
            <button type="button" class="button primary" (click)="keepWaiting()">Keep waiting</button>
            <button type="button" class="button" (click)="browse()">Browse the gallery</button>
          </div>
        }
        @case ('empty') {
          <app-icon name="camera" class="state-icon" />
          <h2>No photos yet</h2>
          <p>Strike a pose at the photo booth — new photos will appear here automatically.</p>
        }
        @case ('error') {
          <h2>We can't reach the gallery right now</h2>
          <p>Please check your connection. We'll keep trying automatically.</p>
        }
        @default {
          <div class="spinner"></div>
          <p>Loading photos…</p>
        }
      }
    </div>
  `,
  styles: `
    .state {
      max-width: 26rem;
      margin: 18vh auto 0;
      padding: 0 1rem;
      text-align: center;
      color: var(--muted);
    }
    h2 {
      margin: 0.75rem 0 0.5rem;
      color: var(--text);
      font-size: 1.2rem;
      font-weight: 600;
    }
    .spinner {
      margin: 0 auto 0.75rem;
    }
    .state-icon {
      font-size: 2rem;
    }
    .actions {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 0.75rem;
      margin-top: 1.25rem;
    }
  `,
})
export class HomePage {
  /** Bound from the `?photo=` query parameter (QR codes: https://…/?photo={filename}). */
  readonly photo = input<string>();
  /** `?pin=` from the QR link is passed on to the event page, which unlocks with it. */
  readonly pin = input<string>();

  private readonly api = inject(EventApi);
  private readonly events = inject(EventStore);
  private readonly router = inject(Router);
  private readonly config = inject(PHOTOZ_CONFIG);
  protected readonly state = signal<HomeState>('loading');
  private readonly attempt = signal(0);

  constructor() {
    effect((onCleanup) => {
      const photo = this.photo()?.trim();
      this.attempt();
      let timer: ReturnType<typeof setTimeout> | undefined;
      let cancelled = false;
      onCleanup(() => {
        cancelled = true;
        clearTimeout(timer);
      });
      const schedule = (run: () => void, ms: number) => (timer = setTimeout(run, ms));

      untracked(() => {
        if (photo) {
          const giveUpAt = Date.now() + this.config.deepLinkTimeoutMs;
          const locate = async () => {
            const found = await this.api.locate(photo).catch(() => null);
            if (cancelled) {
              return;
            }
            if (found !== null) {
              void this.router.navigate(['/events', found.slug || found.eventId, 'photo', found.photoId], { queryParams: { pin: this.pin() || null }, replaceUrl: true });
            } else if (Date.now() >= giveUpAt) {
              this.state.set('timeout');
            } else {
              this.state.set('waiting');
              schedule(locate, this.config.pollIntervalMs);
            }
          };
          void locate();
        } else {
          const openNewest = async () => {
            await this.events.load();
            if (cancelled) {
              return;
            }
            const active = this.events.activeEventId();
            if (active !== null) {
              const slug = this.events.events().find((event) => event.id === active)?.slug;
              void this.router.navigate(['/events', slug || active], { queryParams: { pin: this.pin() || null }, replaceUrl: true });
              return;
            }
            this.state.set(this.events.error() ? 'error' : 'empty');
            schedule(openNewest, this.events.error() ? this.config.pollIntervalMs * 3 : this.config.pollIntervalMs);
          };
          void openNewest();
        }
      });
    });
  }

  protected keepWaiting(): void {
    this.state.set('waiting');
    this.attempt.update((n) => n + 1);
  }

  protected browse(): void {
    void this.router.navigate(['/'], { replaceUrl: true });
  }
}
