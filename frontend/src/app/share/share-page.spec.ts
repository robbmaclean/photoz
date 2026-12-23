import { TestBed } from '@angular/core/testing';
import { Location } from '@angular/common';
import { provideRouter, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { EventApi, EventApiError } from '../events/event-api';
import { PhotoApi } from '../photos/photo-api';
import { PhotoStore } from '../photos/photo-store';
import { DEFAULT_PHOTOZ_CONFIG, PHOTOZ_CONFIG } from '../photoz.config';
import { ShareApi, ShareOpenResponse } from './share-api';

describe('SharePage', () => {
  const token = 'T'.repeat(43);
  let open: ReturnType<typeof vi.fn<(token: string) => Promise<ShareOpenResponse>>>;

  beforeEach(() => {
    vi.useFakeTimers();
    open = vi.fn<(token: string) => Promise<ShareOpenResponse>>();
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes, withComponentInputBinding()),
        { provide: ShareApi, useValue: { open } },
        { provide: EventApi, useValue: { fetchEvents: async () => ({ activeEventId: null, admin: false, adminExpiresAt: null, unlockedEventIds: [], unassignedPhotoCount: 0, events: [] }), resolve: async () => null } },
        { provide: PhotoApi, useValue: { fetchPhotos: async () => ({ photos: [], restricted: false }) } },
        { provide: PHOTOZ_CONFIG, useValue: { ...DEFAULT_PHOTOZ_CONFIG, pollIntervalMs: 1000, deepLinkTimeoutMs: 10000 } },
      ],
    });
  });

  afterEach(() => {
    TestBed.inject(PhotoStore).stop();
    vi.useRealTimers();
  });

  async function render() {
    const harness = await RouterTestingHarness.create();
    await harness.navigateByUrl(`/share/${token}`);
    await settle(harness);
    return harness;
  }

  async function settle(harness: RouterTestingHarness, ms = 0) {
    await vi.advanceTimersByTimeAsync(ms);
    harness.detectChanges();
  }

  const path = () => TestBed.inject(Location).path();
  const text = (harness: RouterTestingHarness) => (harness.routeNativeElement as HTMLElement).textContent ?? '';

  it('opens the canonical photo page and keeps the token in the URL', async () => {
    open.mockResolvedValue({ type: 'photo', eventId: 4, slug: 'holiday-party', photoId: 'abc', access: 'event' });
    await render();
    expect(open).toHaveBeenCalledWith(token);
    expect(path()).toBe(`/events/holiday-party/photo/abc?token=${token}`);
  });

  it('opens the event gallery for event links', async () => {
    open.mockResolvedValue({ type: 'event', eventId: 4, slug: 'holiday-party', photoId: null, access: 'none' });
    await render();
    expect(path()).toBe(`/events/holiday-party?token=${token}`);
  });

  it('waits for a photo that has not been uploaded yet (offline booth), then opens it', async () => {
    open.mockRejectedValue(new EventApiError(404, 'token_not_found', 'This photo is not available yet.'));
    const harness = await render();
    expect(text(harness)).toContain("Your photo isn't available yet");

    open.mockResolvedValue({ type: 'photo', eventId: 4, slug: 'party', photoId: 'abc', access: 'event' });
    await settle(harness, 2000);
    expect(path()).toBe(`/events/party/photo/abc?token=${token}`);
  });

  it('gives up after a while with a retry button', async () => {
    open.mockRejectedValue(new EventApiError(404, 'token_not_found', 'x'));
    const harness = await render();
    await settle(harness, 12000);
    expect(text(harness)).toContain('Try again');
    expect(text(harness)).not.toContain('opens it automatically');
  });

  it('explains revoked links without revealing anything else', async () => {
    open.mockRejectedValue(new EventApiError(410, 'token_revoked', 'This share link is no longer valid.'));
    const harness = await render();
    expect(text(harness)).toContain('This link is no longer valid');
    expect(path()).toBe(`/share/${token}`);
  });
});
