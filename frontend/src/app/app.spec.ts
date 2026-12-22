import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { App, readVersion } from './app';
import { routes } from './app.routes';
import { EventApi } from './events/event-api';
import { EventListResponse } from './events/event.model';
import { EventStore } from './events/event-store';
import { PhotoApi } from './photos/photo-api';

describe('App shell access indicator', () => {
  let admin: boolean;
  let open: boolean;
  let guest: boolean;
  const pin = '4821';
  const list = (): EventListResponse => ({
    activeEventId: 1,
    admin,
    adminExpiresAt: admin ? '2099-01-01T00:00:00Z' : null,
    unlockedEventIds: guest ? [1] : [],
    unassignedPhotoCount: 0,
    events: [{ id: 1, name: 'Party', start: '2026-12-18T19:00:00Z', end: '2026-12-19T14:00:00Z', photoCount: 1, firstPhotoAt: null, lastPhotoAt: null, unlocked: admin || guest || open, open, ...(admin ? { pin } : {}) }],
  });
  let lockAdmin: ReturnType<typeof vi.fn>;
  let updateEvent: ReturnType<typeof vi.fn>;
  let forgetEvent: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    admin = true;
    open = false;
    guest = true;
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
        { provide: PhotoApi, useValue: { fetchPhotos: async () => [] } },
      ],
    });
  });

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
    expect(labels(items)).toEqual(['Photo archive', 'App settings', 'Guest Logout', 'Admin Logout']);
    expect(items[0]?.getAttribute('href')).toBe('/archive');
    expect(items[1]?.getAttribute('href')).toBe('/settings');

    document.dispatchEvent(new MouseEvent('click'));
    fixture.detectChanges();
    expect(el.querySelector('.menu')).toBeNull();

    menuItems(fixture)[3]?.click();
    await vi.waitFor(() => expect(lockAdmin).toHaveBeenCalled());
  });

  it('admin only: Guest Login and Admin Logout', async () => {
    guest = false;
    const fixture = await render();
    expect(labels(menuItems(fixture))).toEqual(['Photo archive', 'App settings', 'Guest Login', 'Admin Logout']);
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

  it('lets admins edit the event in view from the header, including removing its PIN', async () => {
    const fixture = await render();
    const el = fixture.nativeElement as HTMLElement;

    el.querySelector<HTMLButtonElement>('.app-event-edit')?.click();
    fixture.detectChanges();
    const form = el.querySelector<HTMLFormElement>('.event-dialog form');
    const pinInput = Array.from(form?.querySelectorAll('label') ?? [])
      .find((l) => l.textContent?.includes('Event PIN'))
      ?.querySelector('input');
    expect(pinInput?.value).toBe(pin);

    pinInput!.value = '';
    pinInput!.dispatchEvent(new Event('input'));
    form!.dispatchEvent(new Event('submit'));
    await vi.waitFor(() => expect(updateEvent).toHaveBeenCalled());
    expect(updateEvent.mock.calls[0]?.[0]).toBe(1);
    expect(updateEvent.mock.calls[0]?.[4]).toBe('');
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
