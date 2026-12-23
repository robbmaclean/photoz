import { ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, computed, effect, inject, signal, viewChild } from '@angular/core';
import { Location } from '@angular/common';
import { Router, RouterLink, RouterOutlet } from '@angular/router';
import { EventApi, EventApiError } from './events/event-api';
import { EventEditForm } from './events/event-edit-form';
import { EventStore } from './events/event-store';
import { eventDate, eventTitle } from './events/event-format';
import { EventRef, eventSharing } from './events/event.model';
import { PhotoStore } from './photos/photo-store';
import { PHOTOZ_CONFIG } from './photoz.config';
import { ShareApi, absoluteUrl } from './share/share-api';
import { copyText } from './shared/clipboard';
import { Icon } from './shared/icon';
import { PinPrompt } from './shared/pin-prompt';
import { Toast } from './shared/toast';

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
            @if (eventDateText(); as date) {
              <span class="app-event-date">{{ date }}</span>
            }
            @if (events.admin() && events.currentEvent()) {
              <button type="button" class="icon-button app-event-edit" title="Edit event details" aria-label="Edit event details" (click)="openEventEdit()">
                <app-icon name="edit" />
              </button>
            }
          </span>
          @if (headerPin() || canShareEvent()) {
            <span class="app-event-tools">
              @if (headerPin(); as pin) {
                <span class="pin-chip" title="Event PIN">
                  PIN <strong>{{ pin }}</strong>
                  <button type="button" class="icon-button pin-copy" aria-label="Copy the event PIN" title="Copy the event PIN" (click)="copyPin(pin)">
                    <app-icon name="copy" />
                  </button>
                </span>
              }
              @if (canShareEvent()) {
                <button
                  type="button"
                  class="share-event"
                  title="Copy a share link that lets recipients view this event without entering a PIN."
                  (click)="shareEvent()"
                >
                  <app-icon name="share" /> <span class="share-event-label">Share Event</span>
                </button>
              }
            </span>
          }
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
                @if (events.currentEvent()) {
                  <button type="button" role="menuitem" (click)="closeMenu(); openRevoke()"><app-icon name="ban" /> Revoke Share Tokens for This Event</button>
                }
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
        <app-event-edit-form [event]="event" (saved)="onEventSaved($event)" (cancelled)="eventDialog.close()" />
        <button type="button" class="icon-button admin-close" (click)="eventDialog.close()" aria-label="Close">
          <app-icon name="close" />
        </button>
      }
    </dialog>

    <dialog #revokeDialog class="admin-dialog event-dialog" aria-label="Revoke share tokens" (close)="revokeOpen.set(false)">
      @if (revokeOpen() && events.currentEvent(); as event) {
        <form class="revoke" (submit)="revoke($event, event.id)">
          <h2 class="event-dialog-title">Revoke share tokens for this event</h2>
          <p>
            @if (revokePhotos()) {
              Revoking the share tokens for this event will invalidate all existing event share links, and the share links
              and QR codes of every photo in this event.
            } @else {
              Revoking the share tokens for this event will invalidate all existing event share links.
            }
            Use this option only in an emergency when you need to revoke access granted through previously shared links.
          </p>
          <label class="check">
            <input type="checkbox" [checked]="revokePhotos()" (change)="revokePhotos.set(checked($event))" />
            Also revoke share tokens for all individual photos in this event
          </label>
          @if (event.visibility === 'pin') {
            <label class="field">
              Reset event PIN
              <input type="text" inputmode="numeric" maxlength="12" placeholder="Keep the current PIN" [value]="revokePin()" (input)="revokePin.set(value($event))" />
              <span class="hint">
                To more thoroughly restrict access for people who previously had access to this event, specify a new PIN.
                Leave this field blank to keep the existing PIN.
              </span>
            </label>
          }
          @if (revokeError()) {
            <p class="error" role="alert">{{ revokeError() }}</p>
          }
          <div class="dialog-actions">
            <button type="submit" class="button danger-solid" [disabled]="revokeBusy()">Revoke</button>
            <button type="button" class="button" [disabled]="revokeBusy()" (click)="revokeDialog.close()">Cancel</button>
          </div>
        </form>
        <button type="button" class="icon-button admin-close" (click)="revokeDialog.close()" aria-label="Close">
          <app-icon name="close" />
        </button>
      }
    </dialog>

    <p class="app-toast" [class.visible]="toast.message()" role="status" aria-live="polite">{{ toast.message() }}</p>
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
  private readonly shareApi = inject(ShareApi);
  protected readonly toast = inject(Toast);
  private readonly router = inject(Router);
  private readonly location = inject(Location);
  private readonly config = inject(PHOTOZ_CONFIG);
  protected readonly appName = this.config.appName;
  /** Stamped into index.html at build time (see tools/build-deploy.sh). */
  private readonly document = inject(DOCUMENT);
  protected readonly version = readVersion(this.document);
  private readonly signInDialog = viewChild.required<ElementRef<HTMLDialogElement>>('signInDialog');
  private readonly eventDialog = viewChild.required<ElementRef<HTMLDialogElement>>('eventDialog');
  private readonly revokeDialog = viewChild.required<ElementRef<HTMLDialogElement>>('revokeDialog');
  /** Which sign-in prompt is open: guest (event PIN only) or admin (admin PIN only). */
  protected readonly signIn = signal<'admin' | 'guest' | null>(null);
  protected readonly editOpen = signal(false);
  protected readonly menuOpen = signal(false);
  protected readonly revokeOpen = signal(false);
  protected readonly revokePhotos = signal(false);
  protected readonly revokePin = signal('');
  protected readonly revokeBusy = signal(false);
  protected readonly revokeError = signal('');

  protected readonly eventName = computed(() => {
    const event = this.events.currentEvent();
    return event ? eventTitle(event, this.config.timeZone) : null;
  });
  protected readonly eventDateText = computed(() => {
    const event = this.events.currentEvent();
    return event ? eventDate(event, this.config.timeZone) : null;
  });
  /** The PIN is shown on PIN-protected events while sharing is on, to admins and guests with event-wide access (the server only sends it to them). */
  protected readonly headerPin = computed(() => {
    const event = this.events.currentEvent();
    return event?.visibility === 'pin' && event.sharing && event.pin ? event.pin : null;
  });
  protected readonly canShareEvent = computed(() => {
    const event = this.events.currentEvent();
    return !!event && eventSharing(event) && event.unlocked;
  });
  protected readonly showStatus = computed(() => this.events.currentEventId() !== null && this.store.status() === 'ready');

  /** Guest sign-in/out only makes sense on an event page for a PIN-protected event. */
  protected readonly guestApplicable = computed(() => this.events.currentEvent()?.visibility === 'pin');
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

  protected onEventSaved(saved: EventRef): void {
    this.eventDialog().nativeElement.close?.();
    this.editOpen.set(false);
    // A new web address: move to it (old addresses keep working anyway).
    const match = /^\/events\/[^/?#]+(.*)$/.exec(this.location.path());
    if (match && this.events.currentEventId() === saved.id) {
      void this.router.navigateByUrl(`/events/${saved.slug}${match[1] ?? ''}`, { replaceUrl: true });
    }
    this.refreshAccess();
  }

  protected async copyPin(pin: string): Promise<void> {
    this.toast.show((await copyText(pin)) ? 'Event PIN copied to clipboard' : 'The PIN could not be copied.');
  }

  protected async shareEvent(): Promise<void> {
    const id = this.events.currentEventId();
    if (id === null) {
      return;
    }
    let failure = 'The share link could not be copied.';
    const link = this.shareApi.shareEvent(id).then(
      (issued) => absoluteUrl(issued.url, this.document.baseURI),
      (error: unknown) => {
        if (error instanceof EventApiError) {
          failure = error.message;
        }
        throw error;
      },
    );
    this.toast.show((await copyText(link)) ? 'Share link copied to clipboard' : failure);
  }

  protected openRevoke(): void {
    this.revokePhotos.set(false);
    this.revokePin.set('');
    this.revokeError.set('');
    this.revokeOpen.set(true);
    this.revokeDialog().nativeElement.showModal?.();
  }

  protected async revoke(submit: Event, eventId: number): Promise<void> {
    submit.preventDefault();
    const pin = this.revokePin().trim();
    if (pin !== '' && !/^\d{4,12}$/.test(pin)) {
      this.revokeError.set('The new PIN must be 4 to 12 digits, or empty to keep the current PIN.');
      return;
    }
    this.revokeBusy.set(true);
    this.revokeError.set('');
    try {
      const result = await this.shareApi.revokeEvent(eventId, this.revokePhotos(), pin);
      this.revokeDialog().nativeElement.close?.();
      this.revokeOpen.set(false);
      this.toast.show(result.pinChanged ? 'Share tokens revoked and PIN changed' : 'Share tokens revoked');
      this.refreshAccess();
    } catch (error) {
      this.revokeError.set(error instanceof EventApiError ? error.message : 'Something went wrong. Please try again.');
    } finally {
      this.revokeBusy.set(false);
    }
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected checked(event: Event): boolean {
    return (event.target as HTMLInputElement).checked;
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
