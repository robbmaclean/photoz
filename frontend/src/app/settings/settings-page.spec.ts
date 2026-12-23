import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { EventApi } from '../events/event-api';
import { EventListResponse } from '../events/event.model';
import { AppSettings, SettingsApi } from './settings-api';
import { DevicesApi, DeviceListResponse } from './devices-api';

describe('SettingsPage', () => {
  let admin: boolean;
  let save: ReturnType<typeof vi.fn>;
  let devices: DeviceListResponse['devices'];
  let create: ReturnType<typeof vi.fn>;
  const current: AppSettings = {
    adminSessionMinutes: 15,
    eventSessionDays: 400,
    eventEndHour: 6,
    collageWindowSeconds: 30,
    newEventPin: '',
    adminPinIsDefault: true,
    photoboothVersion: 'v9',
    photoboothVersions: [{ value: 'v9', label: 'Version 9.x' }],
  };

  beforeEach(() => {
    admin = true;
    devices = [];
    create = vi.fn(async (name: string) => {
      devices = [{ id: 'booth-1', name, enabled: true, createdAt: 1, rotatedAt: 1 }];
      return { devices, credential: { deviceId: 'booth-1', token: 'pzd_secret' } };
    });
    save = vi.fn(async (update: Partial<AppSettings>) => ({ ...current, ...update, adminPinIsDefault: false }));
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes),
        {
          provide: EventApi,
          useValue: {
            fetchEvents: async (): Promise<EventListResponse> => ({ activeEventId: 1, admin, adminExpiresAt: null, unlockedEventIds: [], unassignedPhotoCount: 0, events: [] }),
          },
        },
        { provide: SettingsApi, useValue: { load: async () => current, save } },
        { provide: DevicesApi, useValue: { list: async () => ({ devices }), create, change: vi.fn() } },
      ],
    });
  });

  async function render() {
    const harness = await RouterTestingHarness.create('/settings');
    await harness.fixture.whenStable();
    harness.detectChanges();
    await harness.fixture.whenStable();
    harness.detectChanges();
    return harness;
  }

  const input = (page: HTMLElement, label: string) =>
    Array.from(page.querySelectorAll('label')).find((l) => l.textContent?.includes(label))?.querySelector('input, select') as HTMLInputElement;

  it('is admin-only', async () => {
    admin = false;
    const page = (await render()).routeNativeElement as HTMLElement;
    expect(page.querySelector('app-pin-prompt')).not.toBeNull();
    expect(page.querySelector('form fieldset')).toBeNull();
  });

  it('shows the current values and warns about the default admin PIN', async () => {
    const page = (await render()).routeNativeElement as HTMLElement;
    expect(input(page, 'Admin sign-in ends after').value).toBe('15');
    expect(input(page, 'Guest access lasts').value).toBe('400');
    expect(input(page, 'New events end').value).toBe('6');
    expect(page.querySelector('.warning')?.textContent).toContain('default admin PIN');
  });

  it('saves changes, including a confirmed new admin PIN', async () => {
    const harness = await render();
    const page = harness.routeNativeElement as HTMLElement;
    const type = (label: string, value: string) => {
      const el = input(page, label);
      el.value = value;
      el.dispatchEvent(new Event('input'));
    };
    type('Admin sign-in ends after', '30');
    type('New admin PIN', '4826');
    type('Repeat new admin PIN', '4827');
    page.querySelector('form')!.dispatchEvent(new Event('submit'));
    harness.detectChanges();
    expect(save).not.toHaveBeenCalled();
    expect(page.querySelector('.message.error')?.textContent).toContain('do not match');

    type('Repeat new admin PIN', '4826');
    page.querySelector('form')!.dispatchEvent(new Event('submit'));
    await vi.waitFor(() => expect(save).toHaveBeenCalled());
    expect(save.mock.calls[0]?.[0]).toEqual({
      adminSessionMinutes: 30,
      eventSessionDays: 400,
      eventEndHour: 6,
      collageWindowSeconds: 30,
      newEventPin: '',
      photoboothVersion: 'v9',
      adminPin: '4826',
    });
  });

  it('offers the photobooth-app version and adds photo booths, showing the credential once', async () => {
    const harness = await render();
    const page = harness.routeNativeElement as HTMLElement;
    expect(input(page, 'Photobooth-app version').value).toBe('v9');
    expect(page.querySelector('app-devices-panel')?.textContent).toContain('No photo booths yet');

    const name = input(page, 'Booth name');
    name.value = 'Booth 1';
    name.dispatchEvent(new Event('input'));
    harness.detectChanges();
    page.querySelector<HTMLFormElement>('app-devices-panel form')!.dispatchEvent(new Event('submit'));
    await vi.waitFor(() => expect(create).toHaveBeenCalledWith('Booth 1', ''));
    await harness.fixture.whenStable();
    harness.detectChanges();

    expect(page.querySelector('.credential')?.textContent).toContain('pzd_secret');
    expect(page.querySelector('.devices')?.textContent).toContain('booth-1');
  });
});
