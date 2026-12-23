import { ChangeDetectionStrategy, Component, effect, inject, input, signal, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { EventApiError } from '../events/event-api';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { ShareApi } from './share-api';

type ShareState = 'loading' | 'waiting' | 'timeout' | 'revoked' | 'error';

/**
 * /share/{token}: QR codes from the photo booth and share links. The token is resolved by the server
 * (which signs the browser in according to the event's sharing policy), then the visitor lands on the
 * canonical page, e.g. /events/holiday-party/photo/{id}?token={token}. The token stays in that URL so a
 * bookmark works without the PIN. QR codes from an offline booth resolve once the photo is uploaded.
 */
@Component({
  selector: 'app-share-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterLink],
  template: `
    <div class="state" role="status" aria-live="polite">
      @switch (state()) {
        @case ('waiting') {
          <div class="spinner"></div>
          <h2>Your photo isn't available yet</h2>
          <p>The photo booth may still be uploading it. This page opens it automatically as soon as it arrives.</p>
        }
        @case ('timeout') {
          <h2>Your photo isn't available yet</h2>
          <p>It may still be on its way from the photo booth. Please try again in a little while.</p>
          <div class="actions">
            <button type="button" class="button primary" (click)="retry()">Try again</button>
            <a class="button" routerLink="/">Browse the gallery</a>
          </div>
        }
        @case ('revoked') {
          <h2>This link is no longer valid</h2>
          <p>Ask the host for a new link or the event PIN.</p>
          <div class="actions">
            <a class="button primary" routerLink="/">Browse the gallery</a>
          </div>
        }
        @case ('error') {
          <h2>We can't reach the gallery right now</h2>
          <p>{{ errorText() }}</p>
          <div class="actions">
            <button type="button" class="button primary" (click)="retry()">Try again</button>
          </div>
        }
        @default {
          <div class="spinner"></div>
          <p>Opening your photo…</p>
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
    .actions {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 0.75rem;
      margin-top: 1.25rem;
    }
  `,
})
export class SharePage {
  /** Route parameter. */
  readonly token = input<string>();

  private readonly api = inject(ShareApi);
  private readonly router = inject(Router);
  private readonly config = inject(PHOTOZ_CONFIG);
  protected readonly state = signal<ShareState>('loading');
  protected readonly errorText = signal('Please check your connection and try again.');
  private readonly attempt = signal(0);

  constructor() {
    effect((onCleanup) => {
      const token = this.token()?.trim() ?? '';
      this.attempt();
      let timer: ReturnType<typeof setTimeout> | undefined;
      let cancelled = false;
      onCleanup(() => {
        cancelled = true;
        clearTimeout(timer);
      });
      untracked(() => {
        const giveUpAt = Date.now() + this.config.deepLinkTimeoutMs;
        const resolve = async () => {
          try {
            const shared = await this.api.open(token);
            if (!cancelled) {
              const path = ['/events', shared.slug, ...(shared.photoId ? ['photo', shared.photoId] : [])];
              void this.router.navigate(path, { queryParams: { token }, replaceUrl: true });
            }
            return;
          } catch (error) {
            if (cancelled) {
              return;
            }
            const code = error instanceof EventApiError ? error.code : 'network';
            if (code === 'token_revoked') {
              this.state.set('revoked');
              return;
            }
            if (code === 'too_many_attempts') {
              this.errorText.set('Too many attempts. Please wait a while and try again.');
              this.state.set('error');
              return;
            }
            // Unknown token (photo not uploaded yet) or a network problem: keep trying for a while.
            if (Date.now() >= giveUpAt) {
              this.state.set(code === 'token_not_found' ? 'timeout' : 'error');
              return;
            }
            this.state.set(code === 'token_not_found' ? 'waiting' : 'loading');
            timer = setTimeout(resolve, this.config.pollIntervalMs * 2);
          }
        };
        void resolve();
      });
    });
  }

  protected retry(): void {
    this.state.set('loading');
    this.attempt.update((n) => n + 1);
  }
}
