import { TestBed } from '@angular/core/testing';
import { Location } from '@angular/common';
import { provideRouter, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { EventApi } from '../events/event-api';
import { EventListResponse } from '../events/event.model';
import { PhotoApi } from '../photos/photo-api';
import { PhotoStore } from '../photos/photo-store';
import { DEFAULT_PHOTOZ_CONFIG, PHOTOZ_CONFIG } from '../photoz.config';

describe('HomePage', () => {
  let activeEventId: number | null;
  let located: Record<string, number>;
  let locateFails: boolean;

  beforeEach(() => {
    vi.useFakeTimers();
    activeEventId = 3;
    located = {};
    locateFails = false;
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes, withComponentInputBinding()),
        {
          provide: EventApi,
          useValue: {
            fetchEvents: async (): Promise<EventListResponse> => ({ activeEventId, admin: false, adminExpiresAt: null, unlockedEventIds: [], unassignedPhotoCount: 0, events: [] }),
            locate: async (photo: string) => {
              if (locateFails) {
                throw new TypeError('offline');
              }
              const eventId = located[photo];
              return eventId ? { eventId, slug: `event-${eventId}`, photoId: photo } : null;
            },
            resolve: async () => null,
          },
        },
        { provide: PhotoApi, useValue: { fetchPhotos: async () => ({ photos: [], restricted: false }) } },
        { provide: PHOTOZ_CONFIG, useValue: { ...DEFAULT_PHOTOZ_CONFIG, pollIntervalMs: 3000, deepLinkTimeoutMs: 30000 } },
      ],
    });
  });

  afterEach(() => {
    TestBed.inject(PhotoStore).stop();
    vi.useRealTimers();
  });

  async function render(url: string) {
    const harness = await RouterTestingHarness.create();
    await harness.navigateByUrl(url);
    await settle(harness);
    return harness;
  }

  async function settle(harness: RouterTestingHarness, ms = 0) {
    await vi.advanceTimersByTimeAsync(ms);
    harness.detectChanges();
    await vi.advanceTimersByTimeAsync(0);
    harness.detectChanges();
  }

  const path = () => TestBed.inject(Location).path();
  const text = (harness: RouterTestingHarness) => (harness.routeNativeElement as HTMLElement).textContent ?? '';

  it('forwards to the newest event', async () => {
    await render('/');
    expect(path()).toBe('/events/3');
  });

  it('shows an empty state until the first event exists', async () => {
    activeEventId = null;
    const harness = await render('/');
    expect(text(harness)).toContain('No photos yet');

    activeEventId = 1;
    await settle(harness, 3000);
    expect(path()).toBe('/events/1');
  });

  it('opens a QR link in the event that contains the photo', async () => {
    located['IMG_1.jpg'] = 2;
    await render('/?photo=IMG_1.jpg');
    expect(path()).toBe('/events/event-2/photo/IMG_1.jpg');
  });

  it('waits for a QR photo that is still uploading (through API failures), then opens it', async () => {
    const harness = await render('/?photo=new%20one.jpg');
    expect(text(harness)).toContain('Your photo is being uploaded');

    locateFails = true;
    await settle(harness, 3000);
    expect(text(harness)).toContain('Your photo is being uploaded');

    locateFails = false;
    located['new one.jpg'] = 4;
    await settle(harness, 3000);
    expect(path()).toBe('/events/event-4/photo/new%20one.jpg');
  });

  it('times out with "Keep waiting" and "Browse the gallery"', async () => {
    const harness = await render('/?photo=never.jpg');
    await settle(harness, 33000);
    expect(text(harness)).toContain("We can't find that photo yet");

    const buttons = Array.from((harness.routeNativeElement as HTMLElement).querySelectorAll('button'));
    buttons.find((b) => b.textContent?.includes('Keep waiting'))?.click();
    await settle(harness);
    expect(text(harness)).toContain('Your photo is being uploaded');

    located['never.jpg'] = 3;
    await settle(harness, 3000);
    expect(path()).toBe('/events/event-3/photo/never.jpg');
  });
});
