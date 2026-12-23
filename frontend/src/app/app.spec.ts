import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { App, readVersion } from './app';
import { routes } from './app.routes';
import { EventApi } from './events/event-api';
import { EventListResponse } from './events/event.model';
import { EventStore } from './events/event-store';
import { PhotoApi } from './photos/photo-api';
import { ShareApi } from './share/share-api';

describe('App shell access indicator', () => {
  let admin: boolean;
  let open: boolean;
  let guest: boolean;
  let sharing: boolean;
  const pin = '4821';
  const list = (): EventListResponse => ({
    activeEventId: 1,
    admin,
    adminExpiresAt: admin ? '2099-01-01T00:00:00Z' : null,
    unlockedEventIds: guest ? [1] : [],
    unassignedPhotoCount: 0,
    events: [{ id: 1, name: 'Party', slug: 'party', start: '2026-12-18T19:00:00Z', end: '2026-12-19T14:00:00Z', photoCount: 1, firstPhotoAt: null, lastPhotoAt: null, unlocked: admin || guest || open, visibility: open ? 'public' : 'pin', sharing, access: admin ? 'admin' : open ? 'open' : guest ? 'pin' : 'none', ...(admin || (guest && sharing) ? { pin } : {}) }],
  });
  let lockAdmin: ReturnType<typeof vi.fn>;
  let updateEvent: ReturnType<typeof vi.fn>;
  let forgetEvent: ReturnType<typeof vi.fn>;
  let shareEvent: ReturnType<typeof vi.fn>;
  let revokeEvent: ReturnType<typeof vi.fn>;
  let writeText: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    admin = true;
    open = false;
    guest = true;
    sharing = true;
    shareEvent = vi.fn().mockResolvedValue({ token: 't'.repeat(43), url: 'events/party?token=' + 't'.repeat(43) });
    revokeEvent = vi.fn().mockResolvedValue({ id: 1, pinChanged: true });
    writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    forgetEvent = vi.fn(async () => {
      guest = false;
      return { admin, unlockedEventIds: [] };
    });
    updateEvent = vi.fn().mockResolvedValue({ id: 1 });
    lockAdmin = vi.fn(async () => {
      admin = false;
      return { admin: false, unlockedEventIds: [1] };
    });
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes),
        { provide: EventApi, useValue: { fetchEvents: async () => list(), lockAdmin, updateEvent, forgetEvent } },
        { provide: PhotoApi, useValue: { fetchPhotos: async () => ({ photos: [], restricted: false }) } },
        { provide: ShareApi, useValue: { shareEvent, revokeEvent } },
      ],
    });
  });

  afterEach(() => vi.unstubAllGlobals());

  async function render() {
    const fixture = TestBed.createComponent(App);
    const events = TestBed.inject(EventStore);
    events.currentEventId.set(1);
    await events.load();
    await fixture.whenStable();
    fixture.detectChanges();
    return fixture;
  }

  it('shows the admin chip and banner, and exiting admin mode falls back to guest', async () => {
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.access-admin')?.textContent).toContain('Admin');
    expect(el.querySelector('.admin-banner')?.textContent).toContain('Admin mode');
    expect(el.querySelector('footer')?.textContent).not.toContain('Admin');
    expect(el.querySelector('footer')?.textContent).not.toContain('Photo archive');

    el.querySelector<HTMLButtonElement>('.admin-banner-exit')?.click();
    await vi.waitFor(() => expect(lockAdmin).toHaveBeenCalled());
    await fixture.whenStable();
    fixture.detectChanges();

    expect(el.querySelector('.admin-banner')).toBeNull();
    expect(el.querySelector('.access-guest')?.textContent).toContain('Guest');
    expect(el.querySelector('footer')?.textContent).toContain('Admin');
  });

  function menuItems(fixture: { nativeElement: HTMLElement; detectChanges(): void }): HTMLElement[] {
    const el = fixture.nativeElement;
    if (!el.querySelector('.menu')) {
      el.querySelector<HTMLButtonElement>('button.access')?.click();
      fixture.detectChanges();
    }
    return Array.from(el.querySelectorAll<HTMLElement>('.menu [role="menuitem"]'));
  }
  const labels = (items: HTMLElement[]) => items.map((i) => i.textContent?.trim());

  it('admin + guest: archive, settings, Guest Logout and Admin Logout', async () => {
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.menu')).toBeNull();

    const items = menuItems(fixture);
    expect(labels(items)).toEqual(['Photo archive', 'App settings', 'Revoke Share Tokens for This Event', 'Guest Logout', 'Admin Logout']);
    expect(items[0]?.getAttribute('href')).toBe('/archive');
    expect(items[1]?.getAttribute('href')).toBe('/settings');

    document.dispatchEvent(new MouseEvent('click'));
    fixture.detectChanges();
    expect(el.querySelector('.menu')).toBeNull();

    menuItems(fixture)[4]?.click();
    await vi.waitFor(() => expect(lockAdmin).toHaveBeenCalled());
  });

  it('admin only: Guest Login and Admin Logout', async () => {
    guest = false;
    const fixture = await render();
    expect(labels(menuItems(fixture))).toEqual(['Photo archive', 'App settings', 'Revoke Share Tokens for This Event', 'Guest Login', 'Admin Logout']);
  });

  it('guest only: Guest Logout signs out of the event, Admin Login opens the admin-only prompt', async () => {
    admin = false;
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.access-guest')?.textContent).toContain('Guest');
    expect(labels(menuItems(fixture))).toEqual(['Guest Logout', 'Admin Login']);

    menuItems(fixture)[1]?.click();
    fixture.detectChanges();
    expect(el.querySelector('dialog app-pin-prompt')?.hasAttribute('admin')).toBe(true);
    expect(el.querySelector('dialog h2')?.textContent).toBe('Admin sign-in');

    menuItems(fixture)[0]?.click();
    await vi.waitFor(() => expect(forgetEvent).toHaveBeenCalledWith(1));
  });

  it('nobody signed in: a key button with Guest Login and Admin Login', async () => {
    admin = false;
    guest = false;
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('button.access-none')?.getAttribute('aria-label')).toBe('Sign in');
    expect(labels(menuItems(fixture))).toEqual(['Guest Login', 'Admin Login']);

    menuItems(fixture)[0]?.click();
    fixture.detectChanges();
    expect(el.querySelector('dialog h2')?.textContent).toBe('Guest sign-in');
    expect(el.querySelector('dialog app-pin-prompt')?.hasAttribute('admin')).toBe(false);
  });

  it('lets admins edit the event in view from the header, including making it public', async () => {
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;

    el.querySelector<HTMLButtonElement>('.app-event-edit')?.click();
    fixture.detectChanges();
    const form = el.querySelector<HTMLFormElement>('.event-dialog form');
    const pinInput = Array.from(form?.querySelectorAll('label') ?? [])
      .find((l) => l.textContent?.includes('Event PIN'))
      ?.querySelector('input');
    expect(pinInput?.value).toBe(pin);

    const publicOption = form!.querySelector<HTMLInputElement>('input[type="radio"][value="public"]')!;
    publicOption.checked = true;
    publicOption.dispatchEvent(new Event('change'));
    form!.dispatchEvent(new Event('submit'));
    await vi.waitFor(() => expect(updateEvent).toHaveBeenCalled());
    expect(updateEvent.mock.calls[0]?.[0]).toBe(1);
    expect(updateEvent.mock.calls[0]?.[1]).toMatchObject({ visibility: 'public' });
  });

  it('shows the PIN with a copy button and a Share Event action while sharing is on', async () => {
    admin = false;
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.pin-chip')?.textContent).toContain(pin);
    expect(el.querySelector('.app-event-date')?.textContent).toBe('12/18/2026');

    el.querySelector<HTMLButtonElement>('.pin-copy')?.click();
    await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith(pin));
    await fixture.whenStable();
    fixture.detectChanges();
    expect(el.querySelector('.app-toast')?.textContent).toContain('Event PIN copied to clipboard');

    el.querySelector<HTMLButtonElement>('.share-event')?.click();
    await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith(`${document.baseURI.replace(/\/$/, '')}/events/party?token=${'t'.repeat(43)}`));
    expect(shareEvent).toHaveBeenCalledWith(1);
    await fixture.whenStable();
    fixture.detectChanges();
    expect(el.querySelector('.app-toast')?.textContent).toContain('Share link copied to clipboard');
  });

  it('hides the PIN and Share Event when event sharing is off (also for admins)', async () => {
    sharing = false;
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.pin-chip')).toBeNull();
    expect(el.querySelector('.share-event')).toBeNull();
  });

  it('does not claim success when copying fails', async () => {
    admin = false;
    writeText.mockRejectedValue(new DOMException('denied', 'NotAllowedError'));
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    el.querySelector<HTMLButtonElement>('.pin-copy')?.click();
    await vi.waitFor(() => expect(writeText).toHaveBeenCalled());
    await fixture.whenStable();
    fixture.detectChanges();
    expect(el.querySelector('.app-toast')?.textContent).toContain('could not be copied');
  });

  it('admins can revoke the event share tokens, optionally for all photos and with a new PIN', async () => {
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    menuItems(fixture)[2]?.click();
    fixture.detectChanges();
    const dialog = el.querySelector<HTMLElement>('dialog[aria-label="Revoke share tokens"]')!;
    expect(dialog.textContent).toContain('will invalidate all existing event share links.');

    const checkbox = dialog.querySelector<HTMLInputElement>('input[type="checkbox"]')!;
    checkbox.checked = true;
    checkbox.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(dialog.textContent).toContain('QR codes of every photo');
    const pinInput = dialog.querySelector<HTMLInputElement>('input[type="text"]')!;
    pinInput.value = '975310';
    pinInput.dispatchEvent(new Event('input'));
    dialog.querySelector<HTMLFormElement>('form')!.dispatchEvent(new Event('submit'));

    await vi.waitFor(() => expect(revokeEvent).toHaveBeenCalledWith(1, true, '975310'));
  });

  it('open event visitors: no edit button, no guest chip and only Admin Login', async () => {
    admin = false;
    guest = false;
    open = true;
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.app-event-edit')).toBeNull();
    expect(el.querySelector('.access-guest')).toBeNull();
    expect(labels(menuItems(fixture))).toEqual(['Admin Login']);
  });
});
describe('readVersion', () => {
  const docWith = (content: string | null) => {
    const doc = document.implementation.createHTMLDocument('');
    if (content !== null) {
      const meta = doc.createElement('meta');
      meta.name = 'photoz-version';
      meta.content = content;
      doc.head.append(meta);
    }
    return doc;
  };

  it('prefixes numeric versions with "v"', () => {
    expect(readVersion(docWith('1.4.2 (abc1234)'))).toBe('v1.4.2 (abc1234)');
    expect(readVersion(docWith('1.5.0-my-branch.2 (abc1234)'))).toBe('v1.5.0-my-branch.2 (abc1234)');
  });

  it('shows non-numeric markers as-is and falls back to "dev"', () => {
    expect(readVersion(docWith('local'))).toBe('local');
    expect(readVersion(docWith(''))).toBe('dev');
    expect(readVersion(docWith(null))).toBe('dev');
  });
});
