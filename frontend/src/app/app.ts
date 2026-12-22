import { ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, computed, effect, inject, signal, viewChild } from '@angular/core';
import { RouterLink, RouterOutlet } from '@angular/router';
import { EventApi } from './events/event-api';
import { EventEditForm } from './events/event-edit-form';
import { EventStore } from './events/event-store';
import { eventTitle } from './events/event-format';
import { PhotoStore } from './photos/photo-store';
import { PHOTOZ_CONFIG } from './photoz.config';
import { Icon } from './shared/icon';
import { PinPrompt } from './shared/pin-prompt';

/**
 * Access levels shown in the header:
 *   Guest — this browser unlocked the current event with its event PIN (never expires in practice).
 *   Admin — the admin PIN was entered: everything is unlocked and editable for adminSessionMinutes (default 15). Admin mode is a
 *           layer on top of guest access: exiting it (or its timeout) returns to the guest unlocks.
 */
@Component({
  selector: 'app-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterOutlet, RouterLink, Icon, PinPrompt, EventEditForm],
  template: `
    <header class="app-header">
      <h1 class="app-title">
        <a routerLink="/" class="app-home"><app-icon name="camera" /> {{ appName }}</a>
        @if (eventName(); as name) {
          <span class="app-event-group">
            <span class="app-event">{{ name }}</span>
            @if (events.admin() && events.currentEvent()) {
              <button type="button" class="icon-button app-event-edit" title="Edit event details" aria-label="Edit event details" (click)="openEventEdit()">
                <app-icon name="edit" />
              </button>
            }
          </span>
        }
      </h1>
      <div class="app-header-end">
        @if (showStatus()) {
          <span class="app-status" [attr.data-state]="store.connection()" role="status" [attr.title]="statusTitle()">
            <span class="dot" aria-hidden="true"></span>
            <span class="status-label">{{ statusLabel() }}</span>
          </span>
        }
        <div class="access-menu">
          <button
            type="button"
            class="access"
            [class.access-admin]="access() === 'admin'"
            [class.access-guest]="access() === 'guest'"
            [class.access-none]="access() === null"
            aria-haspopup="menu"
            [attr.aria-expanded]="menuOpen()"
            aria-controls="access-menu"
            [attr.aria-label]="accessTitle()"
            [title]="accessTitle()"
            (click)="toggleMenu($event)"
          >
            @switch (access()) {
              @case ('admin') {
                <app-icon name="shield" /> <span class="access-label">Admin</span>
              }
              @case ('guest') {
                <app-icon name="key" /> <span class="access-label">Guest</span>
              }
              @default {
                <app-icon name="key" />
              }
            }
            <app-icon name="chevron-down" />
          </button>
          @if (menuOpen()) {
            <div id="access-menu" class="menu" role="menu" (keydown)="onMenuKeydown($event)">
              @if (events.admin()) {
                <a role="menuitem" routerLink="/archive" (click)="closeMenu()"><app-icon name="archive" /> Photo archive</a>
                <a role="menuitem" routerLink="/settings" (click)="closeMenu()"><app-icon name="settings" /> App settings</a>
                <hr />
              }
              @if (guestApplicable()) {
                @if (guestSignedIn()) {
                  <button type="button" role="menuitem" (click)="closeMenu(); guestLogout()"><app-icon name="logout" /> Guest Logout</button>
                } @else {
                  <button type="button" role="menuitem" (click)="closeMenu(); openSignIn('guest')"><app-icon name="key" /> Guest Login</button>
                }
              }
              @if (events.admin()) {
                <button type="button" role="menuitem" (click)="closeMenu(); lockAdmin()"><app-icon name="logout" /> Admin Logout</button>
              } @else {
                <button type="button" role="menuitem" (click)="closeMenu(); openSignIn('admin')"><app-icon name="shield" /> Admin Login</button>
              }
            </div>
          }
        </div>
      </div>
    </header>

    @if (events.admin()) {
      <div class="admin-banner" role="status">
        <app-icon name="shield" />
        <span class="admin-banner-text">
          <strong>Admin mode</strong>
          <span class="admin-banner-detail"> · editing and deleting are enabled{{ adminUntilText() }}</span>
        </span>
        <button type="button" class="admin-banner-exit" (click)="lockAdmin()">Exit admin mode</button>
      </div>
    }

    <main class="app-main">
      <router-outlet />
    </main>

    <footer class="app-footer">
      @if (!events.admin()) {
        <button type="button" class="footer-link" (click)="openSignIn('admin')"><app-icon name="lock" /> Admin</button>
        <span aria-hidden="true">·</span>
      }
      <span>{{ appName }} {{ version }}</span>
    </footer>

    <dialog #signInDialog class="admin-dialog" [attr.aria-label]="signIn() === 'guest' ? 'Guest sign-in' : 'Admin sign-in'" (close)="signIn.set(null)">
      @switch (signIn()) {
        @case ('admin') {
          <app-pin-prompt admin heading="Admin sign-in" hint="Enter the admin PIN." (unlocked)="onSignedIn()" />
        }
        @case ('guest') {
          <app-pin-prompt [eventId]="events.currentEventId()" heading="Guest sign-in" (unlocked)="onSignedIn()" />
        }
      }
      @if (signIn()) {
        <button type="button" class="icon-button admin-close" (click)="signInDialog.close()" aria-label="Close">
          <app-icon name="close" />
        </button>
      }
    </dialog>

    <dialog #eventDialog class="admin-dialog event-dialog" aria-label="Edit event details" (close)="editOpen.set(false)">
      @if (editOpen() && events.currentEvent(); as event) {
        <h2 class="event-dialog-title">Edit event details</h2>
        <app-event-edit-form [event]="event" (saved)="onEventSaved()" (cancelled)="eventDialog.close()" />
        <button type="button" class="icon-button admin-close" (click)="eventDialog.close()" aria-label="Close">
          <app-icon name="close" />
        </button>
      }
    </dialog>
  `,
  styleUrl: './app.css',
  host: {
    '(document:click)': 'closeMenu()',
    '(document:keydown.escape)': 'closeMenu()',
  },
})
export class App {
  protected readonly store = inject(PhotoStore);
  protected readonly events = inject(EventStore);
  private readonly api = inject(EventApi);
  private readonly config = inject(PHOTOZ_CONFIG);
  protected readonly appName = this.config.appName;
  /** Stamped into index.html at build time (see tools/build-deploy.sh). */
  private readonly document = inject(DOCUMENT);
  protected readonly version = readVersion(this.document);
  private readonly signInDialog = viewChild.required<ElementRef<HTMLDialogElement>>('signInDialog');
  private readonly eventDialog = viewChild.required<ElementRef<HTMLDialogElement>>('eventDialog');
  /** Which sign-in prompt is open: guest (event PIN only) or admin (admin PIN only). */
  protected readonly signIn = signal<'admin' | 'guest' | null>(null);
  protected readonly editOpen = signal(false);
  protected readonly menuOpen = signal(false);

  protected readonly eventName = computed(() => {
    const event = this.events.currentEvent();
    return event ? eventTitle(event, this.config.timeZone) : null;
  });
  protected readonly showStatus = computed(() => this.events.currentEventId() !== null && this.store.status() === 'ready');

  /** Guest sign-in/out only makes sense on an event page for an event that has a PIN. */
  protected readonly guestApplicable = computed(() => {
    const event = this.events.currentEvent();
    return event !== null && !event.open;
  });
  protected readonly guestSignedIn = computed(() => {
    const id = this.events.currentEventId();
    return this.guestApplicable() && id !== null && this.events.unlockedEventIds().includes(id);
  });

  /** Admin wins; otherwise "guest" when this browser signed in to the event in view with its PIN. */
  protected readonly access = computed<'admin' | 'guest' | null>(() => {
    if (this.events.admin()) {
      return 'admin';
    }
    return this.guestSignedIn() ? 'guest' : null;
  });
  protected readonly accessTitle = computed(() => {
    switch (this.access()) {
      case 'admin':
        return this.guestSignedIn() ? 'Signed in as admin and guest' : 'Signed in as admin';
      case 'guest':
        return 'Signed in as guest';
      default:
        return 'Sign in';
    }
  });

  protected readonly adminUntilText = computed(() => {
    const until = this.events.adminExpiresAt();
    if (!until) {
      return '';
    }
    const time = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' }).format(new Date(until));
    return ` until ${time}`;
  });

  protected readonly statusLabel = computed(() => {
    const count = this.store.photos().filter((photo) => !photo.collageId).length;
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

  constructor() {
    // When admin mode times out, fall back to guest access without a page reload.
    effect((onCleanup) => {
      const until = this.events.adminExpiresAt();
      if (!until) {
        return;
      }
      const timer = setTimeout(() => this.refreshAccess(), Math.max(0, Date.parse(until) - Date.now()) + 1000);
      onCleanup(() => clearTimeout(timer));
    });
  }

  protected toggleMenu(event: Event): void {
    event.stopPropagation(); // the document click handler would close it again
    this.menuOpen.update((open) => !open);
    if (this.menuOpen()) {
      setTimeout(() => this.document.querySelector<HTMLElement>('#access-menu [role="menuitem"]')?.focus());
    }
  }

  protected closeMenu(): void {
    this.menuOpen.set(false);
  }

  /** Arrow keys move between menu items (standard menu keyboard behaviour). */
  protected onMenuKeydown(event: KeyboardEvent): void {
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
      return;
    }
    event.preventDefault();
    const items = Array.from(this.document.querySelectorAll<HTMLElement>('#access-menu [role="menuitem"]'));
    const index = items.indexOf(this.document.activeElement as HTMLElement);
    const next = event.key === 'ArrowDown' ? index + 1 : index - 1;
    items[(next + items.length) % items.length]?.focus();
  }

  protected openSignIn(kind: 'admin' | 'guest'): void {
    this.signIn.set(kind);
    this.signInDialog().nativeElement.showModal?.();
  }

  protected onSignedIn(): void {
    this.signInDialog().nativeElement.close?.();
    this.signIn.set(null);
    this.refreshAccess();
  }

  protected async guestLogout(): Promise<void> {
    const id = this.events.currentEventId();
    if (id !== null) {
      await this.api.forgetEvent(id).catch(() => undefined);
    }
    this.refreshAccess();
  }

  protected openEventEdit(): void {
    this.editOpen.set(true);
    this.eventDialog().nativeElement.showModal?.();
  }

  protected onEventSaved(): void {
    this.eventDialog().nativeElement.close?.();
    this.editOpen.set(false);
    this.refreshAccess();
  }

  protected async lockAdmin(): Promise<void> {
    await this.api.lockAdmin().catch(() => undefined);
    this.refreshAccess();
  }

  private refreshAccess(): void {
    void this.events.load();
    void this.store.refresh();
  }
}

export function readVersion(document: Document): string {
  const version = document.querySelector('meta[name="photoz-version"]')?.getAttribute('content')?.trim() || 'dev';
  return /^\d/.test(version) ? `v${version}` : version;
}
