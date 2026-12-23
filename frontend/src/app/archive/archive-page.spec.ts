import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { EventApi } from '../events/event-api';
import { EventListResponse, PhotoEvent } from '../events/event.model';

describe('ArchivePage', () => {
  let admin: boolean;
  let deleteEvent: ReturnType<typeof vi.fn>;
  const events: PhotoEvent[] = [
    {
      id: 3,
      name: '',
      slug: '2026-12-12',
      sharing: true,
      access: 'admin',
      start: '2026-12-13T03:00:00Z',
      end: '2026-12-13T09:30:00Z',
      photoCount: 12,
      firstPhotoAt: '2026-12-13T03:00:00Z',
      lastPhotoAt: '2026-12-13T09:30:00Z',
      unlocked: true,
      visibility: 'pin',
      pin: '4821',
    },
    {
      id: 1,
      name: 'Smith wedding',
      slug: 'smith-wedding',
      sharing: false,
      access: 'admin',
      start: '2025-08-22T02:00:00Z',
      end: '2025-08-22T05:00:00Z',
      photoCount: 1,
      firstPhotoAt: '2025-08-22T02:00:00Z',
      lastPhotoAt: '2025-08-22T05:00:00Z',
      unlocked: true,
      visibility: 'public',
      pin: '',
    },
    {
      id: 2,
      name: 'Gala',
      slug: 'gala',
      sharing: true,
      access: 'admin',
      start: '2025-06-01T02:00:00Z',
      end: '2025-06-01T05:00:00Z',
      photoCount: 1,
      firstPhotoAt: '2025-06-01T02:00:00Z',
      lastPhotoAt: '2025-06-01T05:00:00Z',
      unlocked: true,
      visibility: 'private',
      pin: '5555',
    },
  ];

  beforeEach(() => {
    admin = false;
    deleteEvent = vi.fn().mockResolvedValue({ deletedPhotos: 12 });
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes),
        {
          provide: EventApi,
          useValue: {
            fetchEvents: async (): Promise<EventListResponse> => ({
              activeEventId: 3,
              admin,
              adminExpiresAt: null, unlockedEventIds: [], unassignedPhotoCount: 0,
              events: events.map((e) => (admin ? e : { ...e, pin: undefined })),
            }),
            deleteEvent,
          },
        },
      ],
    });
  });

  async function render() {
    const harness = await RouterTestingHarness.create('/archive');
    await harness.fixture.whenStable();
    harness.detectChanges();
    return harness.routeNativeElement as HTMLElement;
  }

  it('is admin-only: visitors get the admin PIN prompt', async () => {
    const page = await render();
    expect(page.querySelector('app-pin-prompt')).not.toBeNull();
    expect(page.querySelector('a.event-link')).toBeNull();
  });

  it('lists events by year with date, midnight marker, title, count and tooltip', async () => {
    admin = true;
    const page = await render();

    expect(Array.from(page.querySelectorAll('h3')).map((h) => h.textContent?.trim())).toEqual(['2026', '2025']);
    const links = Array.from(page.querySelectorAll<HTMLAnchorElement>('a.event-link'));
    expect(links[0]?.querySelector('.event-label')?.textContent).toBe('12/12/2026+ Fall 2026');
    expect(links[0]?.querySelector('.event-count')?.textContent).toBe('(12 photos)');
    expect(links[0]?.querySelector('.badge')?.textContent).toBe('Current');
    expect(links[0]?.getAttribute('href')).toBe('/events/2026-12-12');
    expect(links[0]?.title).toContain('Duration: 6 h 30 min');
    expect(links[1]?.querySelector('.event-label')?.textContent).toBe('08/21/2025 Smith wedding');
    expect(links[1]?.querySelector('.event-lock')).toBeNull();
  });

  it('shows PINs and admin actions to admins, and deletes after confirmation', async () => {
    admin = true;
    const confirm = vi.spyOn(globalThis, 'confirm').mockReturnValue(true);
    const page = await render();

    expect(page.textContent).toContain('PIN 4821');
    expect(page.textContent).toContain('Public');
    expect(page.textContent).toContain('Private');
    expect(page.textContent).not.toContain('PIN 5555');
    page.querySelector<HTMLButtonElement>('button[aria-label^="Delete 12/12/2026"]')?.click();
    await vi.waitFor(() => expect(deleteEvent).toHaveBeenCalledWith(3));
    expect(confirm.mock.calls[0]?.[0]).toContain('12 photos');
    confirm.mockRestore();
  });
});
