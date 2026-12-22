import { ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, computed, inject, signal, viewChild } from '@angular/core';
import { RouterLink, RouterOutlet } from '@angular/router';
import { EventApi } from './events/event-api';
import { EventStore } from './events/event-store';
import { eventTitle } from './events/event-format';
import { PhotoStore } from './photos/photo-store';
import { PHOTOZ_CONFIG } from './photoz.config';
import { Icon } from './shared/icon';
import { PinPrompt } from './shared/pin-prompt';

@Component({
  selector: 'app-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterOutlet, RouterLink, Icon, PinPrompt],
  template: `
    <header class="app-header">
      <h1 class="app-title">
        <a routerLink="/" class="app-home"><app-icon name="camera" /> {{ appName }}</a>
        @if (eventName(); as name) {
          <span class="app-event">{{ name }}</span>
        }
      </h1>
      @if (showStatus()) {
        <span class="app-status" [attr.data-state]="store.connection()" role="status" [attr.title]="statusTitle()">
          <span class="dot" aria-hidden="true"></span>
          <span class="status-label">{{ statusLabel() }}</span>
        </span>
      }
    </header>
    <main class="app-main">
      <router-outlet />
    </main>
    <footer class="app-footer">
      <a routerLink="/archive" class="footer-link"><app-icon name="archive" /> Photo archive</a>
      <span aria-hidden="true">·</span>
      @if (events.admin()) {
        <button type="button" class="footer-link" (click)="lockAdmin()" title="Admin unlocked – click to lock">
          <app-icon name="unlock" /> Admin
        </button>
      } @else {
        <button type="button" class="footer-link" (click)="openAdmin()" aria-label="Admin sign-in">
          <app-icon name="lock" />
        </button>
      }
      <span aria-hidden="true">·</span>
      <span>{{ appName }} {{ version }}</span>
    </footer>

    <dialog #adminDialog class="admin-dialog" aria-label="Admin PIN" (close)="adminOpen.set(false)">
      @if (adminOpen()) {
        <app-pin-prompt heading="Admin" hint="Enter the admin PIN." (unlocked)="onAdminUnlocked()" />
        <button type="button" class="icon-button admin-close" (click)="adminDialog.close()" aria-label="Close">
          <app-icon name="close" />
        </button>
      }
    </dialog>
  `,
  styleUrl: './app.css',
})
export class App {
  protected readonly store = inject(PhotoStore);
  protected readonly events = inject(EventStore);
  private readonly api = inject(EventApi);
  private readonly config = inject(PHOTOZ_CONFIG);
  protected readonly appName = this.config.appName;
  /** Stamped into index.html at build time (see tools/build-deploy.sh). */
  protected readonly version = readVersion(inject(DOCUMENT));
  private readonly adminDialog = viewChild.required<ElementRef<HTMLDialogElement>>('adminDialog');
  protected readonly adminOpen = signal(false);

  protected readonly eventName = computed(() => {
    const event = this.events.currentEvent();
    return event ? eventTitle(event, this.config.timeZone) : null;
  });
  protected readonly showStatus = computed(() => this.events.currentEventId() !== null && this.store.status() === 'ready');

  protected readonly statusLabel = computed(() => {
    const count = this.store.photos().length;
    switch (this.store.connection()) {
      case 'reconnecting':
        return 'Reconnecting…';
      case 'paused':
        return 'Paused';
      default:
        return `${count} ${count === 1 ? 'photo' : 'photos'}`;
    }
  });
  protected readonly statusTitle = computed(() =>
    this.store.connection() === 'live' ? 'Live: new photos appear automatically' : this.statusLabel(),
  );

  protected openAdmin(): void {
    this.adminOpen.set(true);
    this.adminDialog().nativeElement.showModal?.();
  }

  protected onAdminUnlocked(): void {
    this.adminDialog().nativeElement.close();
    void this.events.load();
    void this.store.refresh();
  }

  protected async lockAdmin(): Promise<void> {
    await this.api.lockAdmin().catch(() => undefined);
    await this.events.load();
    void this.store.refresh();
  }
}

export function readVersion(document: Document): string {
  const version = document.querySelector('meta[name="photoz-version"]')?.getAttribute('content')?.trim() || 'dev';
  return /^\d/.test(version) ? `v${version}` : version;
}
