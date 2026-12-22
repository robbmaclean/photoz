import { TestBed } from '@angular/core/testing';
import { Location } from '@angular/common';
import { provideRouter, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { PhotoApi, PhotoApiError } from '../photos/photo-api';
import { EventApi, EventApiError } from '../events/event-api';
import { EventListResponse } from '../events/event.model';
import { PhotoStore } from '../photos/photo-store';
import { Photo } from '../photos/photo.model';
import { DEFAULT_PHOTOZ_CONFIG, PHOTOZ_CONFIG } from '../photoz.config';
import { makePhoto } from '../../testing/photos';

describe('GalleryPage', () => {
  let serverPhotos: Photo[];
  let failNext = false;
  let locked = false;
  let unlock: ReturnType<typeof vi.fn>;
  let deletePhoto: ReturnType<typeof vi.fn>;
  let admin = false;
  const eventList = (): EventListResponse => ({
    activeEventId: 1,
    admin,
    adminExpiresAt: null,
    unlockedEventIds: locked ? [] : [1],
    unassignedPhotoCount: 0,
    events: [{ id: 1, name: '', start: '2026-12-18T19:00:00Z', end: '2026-12-19T14:00:00Z', photoCount: serverPhotos.length, firstPhotoAt: null, lastPhotoAt: null, unlocked: !locked, open: false }],
  });

  beforeEach(() => {
    vi.useFakeTimers();
    serverPhotos = [makePhoto('older.jpg', '2026-12-18T19:00:00Z'), makePhoto('newer.jpg', '2026-12-18T20:00:00Z')];
    failNext = false;
    locked = false;
    admin = false;
    deletePhoto = vi.fn().mockResolvedValue({ deletedPhotos: 1 });
    unlock = vi.fn(async (pin: string) => {
      if (pin !== '4321') {
        throw new EventApiError(403, 'wrong_pin', 'That PIN is not correct.');
      }
      locked = false;
      return { admin: false, unlockedEventIds: [1] };
    });
    TestBed.configureTestingModule({
      providers: [
        provideRouter(routes, withComponentInputBinding()),
        {
          provide: PhotoApi,
          useValue: {
            fetchPhotos: async (eventId: number) => {
              if (eventId !== 1) {
                throw new PhotoApiError('missing', 404);
              }
              if (locked) {
                throw new PhotoApiError('locked', 401);
              }
              if (failNext) {
                failNext = false;
                throw new TypeError('offline');
              }
              return [...serverPhotos];
            },
          },
        },
        { provide: EventApi, useValue: { fetchEvents: async () => eventList(), unlock, deletePhoto, locate: async () => null } },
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

  const el = (harness: RouterTestingHarness) => harness.routeNativeElement as HTMLElement;
  const viewerImage = (harness: RouterTestingHarness) => el(harness).querySelector<HTMLImageElement>('dialog img.full');

  it('renders photos newest first with download links', async () => {
    const harness = await render('/events/1');
    const tiles = Array.from(el(harness).querySelectorAll<HTMLElement>('.tile'));
    expect(tiles.map((t) => t.dataset['id'])).toEqual(['newer.jpg', 'older.jpg']);
    expect(tiles[0]?.querySelector('a.tile-download')?.getAttribute('href')).toBe('api/download.php?photo=newer.jpg&v=r1');
    expect(el(harness).querySelector('dialog')).toBeNull();
  });

  it('adds new photos without re-creating existing tiles', async () => {
    const harness = await render('/events/1');
    const existingTile = el(harness).querySelector('[data-id="newer.jpg"]');

    serverPhotos = [...serverPhotos, makePhoto('newest.jpg', '2026-12-18T21:00:00Z')];
    await settle(harness, 3000);

    const ids = Array.from(el(harness).querySelectorAll<HTMLElement>('.tile')).map((t) => t.dataset['id']);
    expect(ids).toEqual(['newest.jpg', 'newer.jpg', 'older.jpg']);
    expect(el(harness).querySelector('[data-id="newer.jpg"]')).toBe(existingTile);
  });

  it('opens the viewer from a tile and closes it with browser-style back navigation', async () => {
    const harness = await render('/events/1');
    el(harness).querySelector<HTMLButtonElement>('[data-id="older.jpg"] .tile-open')?.click();
    await settle(harness);

    expect(TestBed.inject(Location).path()).toBe('/events/1?photo=older.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('older.jpg');
    expect(el(harness).querySelector('dialog .actions a')?.getAttribute('href')).toBe('api/download.php?photo=older.jpg&v=r1');

    const back = vi.spyOn(TestBed.inject(Location), 'back').mockImplementation(() => undefined);
    el(harness).querySelector<HTMLButtonElement>('dialog [aria-label="Back to gallery"]')?.click();
    expect(back).toHaveBeenCalledOnce();
  });

  it('closing a deep-linked photo returns to the gallery', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    el(harness).querySelector<HTMLButtonElement>('dialog [aria-label="Back to gallery"]')?.click();
    await settle(harness);

    expect(TestBed.inject(Location).path()).toBe('/events/1');
    expect(el(harness).querySelector('dialog')).toBeNull();
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(2);
  });

  it('steps to the next photo with the arrow key', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    el(harness).querySelector('dialog')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    await settle(harness);
    expect(TestBed.inject(Location).path()).toBe('/events/1?photo=older.jpg');
  });

  it('opens a QR deep link directly', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('decodes encoded deep links', async () => {
    serverPhotos = [makePhoto('party pic #2.jpg')];
    const harness = await render('/events/1?photo=party%20pic%20%232.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('party%20pic%20%232.jpg');
  });

  it('waits for a deep-linked photo that is still uploading, then opens it automatically', async () => {
    const harness = await render('/events/1?photo=uploading.jpg');
    expect(el(harness).querySelector('dialog')?.textContent).toContain('Your photo is being uploaded');

    serverPhotos = [...serverPhotos, makePhoto('uploading.jpg', '2026-12-18T21:00:00Z')];
    await settle(harness, 3000);

    expect(viewerImage(harness)?.getAttribute('src')).toContain('uploading.jpg');
  });

  it('keeps waiting through temporary API failures', async () => {
    const harness = await render('/events/1?photo=uploading.jpg');
    failNext = true;
    await settle(harness, 3000);
    expect(el(harness).querySelector('dialog')?.textContent).toContain('Your photo is being uploaded');

    serverPhotos = [...serverPhotos, makePhoto('uploading.jpg')];
    await settle(harness, 6000);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('uploading.jpg');
  });

  it('times out with a retry option, and still opens the photo if it arrives later', async () => {
    const harness = await render('/events/1?photo=never.jpg');
    await settle(harness, 30000);
    const dialog = el(harness).querySelector('dialog');
    expect(dialog?.textContent).toContain("We can't find that photo yet");

    const keepWaiting = Array.from(dialog?.querySelectorAll('button') ?? []).find((b) => b.textContent?.includes('Keep waiting'));
    keepWaiting?.click();
    await settle(harness);
    expect(el(harness).querySelector('dialog')?.textContent).toContain('Your photo is being uploaded');

    serverPhotos = [...serverPhotos, makePhoto('never.jpg')];
    await settle(harness, 3000);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('never.jpg');
  });

  it('does not postpone the deep-link timeout when other photos arrive', async () => {
    const harness = await render('/events/1?photo=never.jpg');
    for (let i = 0; i < 10; i++) {
      serverPhotos = [...serverPhotos, makePhoto(`other-${i}.jpg`, `2026-12-18T21:0${i}:00Z`)];
      await settle(harness, 3000);
    }
    expect(el(harness).querySelector('dialog')?.textContent).toContain("We can't find that photo yet");
  });

  it('offers a retry when the full-size image fails to load', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    viewerImage(harness)?.dispatchEvent(new Event('error'));
    await settle(harness);
    expect(el(harness).querySelector('dialog [role="alert"]')?.textContent).toContain("couldn't be loaded");

    el(harness).querySelector<HTMLButtonElement>('dialog [role="alert"] button')?.click();
    await settle(harness);
    expect(el(harness).querySelector('dialog [role="alert"]')).toBeNull();
    expect(viewerImage(harness)?.getAttribute('src')).toContain('retry=1');
  });

  it('does not close the viewer when new photos arrive', async () => {
    const harness = await render('/events/1?photo=older.jpg');
    serverPhotos = [...serverPhotos, makePhoto('brand-new.jpg', '2026-12-18T22:00:00Z')];
    await settle(harness, 3000);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('older.jpg');
  });

  it('shows a friendly empty state', async () => {
    serverPhotos = [];
    const harness = await render('/events/1');
    expect(el(harness).textContent).toContain('No photos yet');
  });

  it('shows a friendly error state when the backend is unavailable', async () => {
    failNext = true;
    const harness = await render('/events/1');
    expect(el(harness).textContent).toContain("We can't reach the gallery right now");

    await settle(harness, 3000);
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(2);
  });

  it('asks for the PIN when the event is locked, then shows the photos', async () => {
    locked = true;
    const harness = await render('/events/1?photo=newer.jpg');
    expect(el(harness).querySelector('.tile')).toBeNull();
    expect(el(harness).querySelector('dialog')).toBeNull();
    expect(el(harness).textContent).toContain('These photos are private');

    const input = el(harness).querySelector<HTMLInputElement>('app-pin-prompt input')!;
    input.value = '4321';
    input.dispatchEvent(new Event('input'));
    harness.detectChanges();
    el(harness).querySelector<HTMLFormElement>('app-pin-prompt form')!.dispatchEvent(new Event('submit'));
    await settle(harness);
    await settle(harness);

    expect(unlock).toHaveBeenCalledWith('4321', 1);
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(2);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('shows an error for a wrong PIN', async () => {
    locked = true;
    const harness = await render('/events/1');
    const input = el(harness).querySelector<HTMLInputElement>('app-pin-prompt input')!;
    input.value = '0000';
    input.dispatchEvent(new Event('input'));
    el(harness).querySelector<HTMLFormElement>('app-pin-prompt form')!.dispatchEvent(new Event('submit'));
    await settle(harness);

    expect(el(harness).querySelector('.tile')).toBeNull();
    expect(el(harness).querySelector('app-pin-prompt [role="alert"]')?.textContent).toContain('That PIN is not correct');
  });

  it('explains when an event does not exist', async () => {
    const harness = await render('/events/7');
    expect(el(harness).textContent).toContain("This event doesn't exist");
  });

  it('hides collage originals in the grid and shows them under the collage in the viewer', async () => {
    serverPhotos = [
      makePhoto('shot1.jpg', '2026-12-18T20:00:00Z', 'r1', { collageId: 'strip.jpg' }),
      makePhoto('shot2.jpg', '2026-12-18T20:00:05Z', 'r1', { collageId: 'strip.jpg' }),
      makePhoto('strip.jpg', '2026-12-18T20:00:15Z', 'r1', { width: 600, height: 1800, originalIds: ['shot1.jpg', 'shot2.jpg'] }),
      makePhoto('single.jpg', '2026-12-18T19:00:00Z'),
    ];
    const harness = await render('/events/1');
    expect(Array.from(el(harness).querySelectorAll<HTMLElement>('.tile')).map((t) => t.dataset['id'])).toEqual(['strip.jpg', 'single.jpg']);

    el(harness).querySelector<HTMLButtonElement>('[data-id="strip.jpg"] .tile-open')?.click();
    await settle(harness);
    const originals = el(harness).querySelectorAll<HTMLButtonElement>('dialog .originals .original-open');
    expect(originals).toHaveLength(2);
    expect(el(harness).querySelector('dialog .originals h2')?.textContent).toContain('Original photos (2)');

    originals[1]?.click();
    await settle(harness);
    expect(TestBed.inject(Location).path()).toBe('/events/1?photo=shot2.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('shot2.jpg');
    expect(el(harness).querySelector('dialog .bar-link')?.textContent).toContain('View collage');
  });

  it('unlocks with a PIN from the link and removes it from the address bar', async () => {
    locked = true;
    const harness = await render('/events/1?photo=newer.jpg&pin=4321');
    await settle(harness);

    expect(unlock).toHaveBeenCalledWith('4321', 1);
    expect(TestBed.inject(Location).path()).toBe('/events/1?photo=newer.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('a wrong PIN in the link falls back to the PIN prompt', async () => {
    locked = true;
    const harness = await render('/events/1?pin=0000');
    await settle(harness);
    expect(TestBed.inject(Location).path()).toBe('/events/1');
    expect(el(harness).querySelector('app-pin-prompt')).not.toBeNull();
  });

  it('lets admins delete the photo shown in the viewer', async () => {
    admin = true;
    const confirm = vi.spyOn(globalThis, 'confirm').mockReturnValue(true);
    const harness = await render('/events/1?photo=newer.jpg');
    await settle(harness);

    el(harness).querySelector<HTMLButtonElement>('dialog .button.danger')?.click();
    await settle(harness);

    expect(confirm.mock.calls[0]?.[0]).toContain('Delete this photo?');
    expect(deletePhoto).toHaveBeenCalledWith('newer.jpg');
    expect(TestBed.inject(Location).path()).toBe('/events/1');
    confirm.mockRestore();
  });

  it('does not offer delete to guests', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    expect(viewerImage(harness)).not.toBeNull();
    expect(el(harness).querySelector('dialog .button.danger')).toBeNull();
  });
});