import { TestBed } from '@angular/core/testing';
import { Location } from '@angular/common';
import { provideRouter, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { routes } from '../app.routes';
import { PhotoApi, PhotoApiError } from '../photos/photo-api';
import { EventApi, EventApiError } from '../events/event-api';
import { EventListResponse, EventRef, EventVisibility } from '../events/event.model';
import { PhotoStore } from '../photos/photo-store';
import { Photo, PhotoFile } from '../photos/photo.model';
import { DEFAULT_PHOTOZ_CONFIG, PHOTOZ_CONFIG } from '../photoz.config';
import { ShareApi, ShareOpenResponse } from '../share/share-api';
import { makePhoto } from '../../testing/photos';

describe('GalleryPage', () => {
  let serverPhotos: Photo[];
  let restricted: boolean;
  let failNext = false;
  let locked = false;
  let unlock: ReturnType<typeof vi.fn>;
  let deletePhoto: ReturnType<typeof vi.fn>;
  let openShare: ReturnType<typeof vi.fn>;
  let sharePhoto: ReturnType<typeof vi.fn>;
  let revokePhoto: ReturnType<typeof vi.fn>;
  let writeText: ReturnType<typeof vi.fn>;
  let admin = false;
  let visibility: EventVisibility = 'pin';
  const eventList = (): EventListResponse => ({
    activeEventId: 1,
    admin,
    adminExpiresAt: null,
    unlockedEventIds: locked ? [] : [1],
    unassignedPhotoCount: 0,
    events: [
      {
        id: 1,
        name: '',
        slug: 'party',
        start: '2026-12-18T19:00:00Z',
        end: '2026-12-19T14:00:00Z',
        photoCount: serverPhotos.length,
        firstPhotoAt: null,
        lastPhotoAt: null,
        unlocked: !locked,
        visibility,
        sharing: true,
        access: admin ? 'admin' : locked ? 'none' : 'pin',
      },
    ],
  });
  const resolve = async (ref: string): Promise<EventRef | null> =>
    ['1', 'party', 'old-name'].includes(ref) ? { id: 1, slug: 'party' } : ref === 'other' ? { id: 2, slug: 'other' } : null;

  beforeEach(() => {
    vi.useFakeTimers();
    current = null;
    serverPhotos = [makePhoto('older.jpg', '2026-12-18T19:00:00Z'), makePhoto('newer.jpg', '2026-12-18T20:00:00Z')];
    restricted = false;
    failNext = false;
    locked = false;
    admin = false;
    visibility = 'pin';
    deletePhoto = vi.fn().mockResolvedValue({ deletedPhotos: 1 });
    openShare = vi.fn(async (): Promise<ShareOpenResponse> => ({ type: 'photo', eventId: 1, slug: 'party', photoId: 'newer.jpg', access: 'event' }));
    sharePhoto = vi.fn().mockResolvedValue({ token: 's'.repeat(43), url: `events/party/photo/newer.jpg?token=${'s'.repeat(43)}` });
    revokePhoto = vi.fn().mockResolvedValue({ revokedTokens: 2 });
    writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });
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
                throw new PhotoApiError('locked', 401, visibility === 'private' ? 'private_event' : 'locked');
              }
              if (failNext) {
                failNext = false;
                throw new TypeError('offline');
              }
              return { photos: [...serverPhotos], restricted };
            },
          },
        },
        { provide: EventApi, useValue: { fetchEvents: async () => eventList(), unlock, deletePhoto, locate: async () => null, resolve } },
        { provide: ShareApi, useValue: { open: openShare, sharePhoto, revokePhoto } },
        { provide: PHOTOZ_CONFIG, useValue: { ...DEFAULT_PHOTOZ_CONFIG, pollIntervalMs: 3000, deepLinkTimeoutMs: 30000 } },
      ],
    });
  });

  afterEach(() => {
    TestBed.inject(PhotoStore).stop();
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  let current: RouterTestingHarness | null = null;

  async function render(url: string) {
    current ??= await RouterTestingHarness.create();
    const harness = current;
    await harness.navigateByUrl(url);
    await settle(harness);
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
  const path = () => TestBed.inject(Location).path();
  const viewerImage = (harness: RouterTestingHarness) => el(harness).querySelector<HTMLImageElement>('dialog img.full');
  const file = (revision: number | null, name: string): PhotoFile => ({
    revision,
    role: revision === null ? 'original' : 'processed',
    filename: name,
    url: `api/image.php?photo=m1&file=${name}`,
    downloadUrl: `api/download.php?photo=m1&file=${name}`,
    thumbnailUrl: `api/thumbnail.php?photo=m1&file=${name}`,
    width: 300,
    height: 200,
    size: 10,
    contentType: 'image/jpeg',
  });

  it('renders photos newest first with download links', async () => {
    const harness = await render('/events/party');
    const tiles = Array.from(el(harness).querySelectorAll<HTMLElement>('.tile'));
    expect(tiles.map((t) => t.dataset['id'])).toEqual(['newer.jpg', 'older.jpg']);
    expect(tiles[0]?.querySelector('a.tile-download')?.getAttribute('href')).toBe('api/download.php?photo=newer.jpg&v=r1');
    expect(el(harness).querySelector('dialog')).toBeNull();
  });

  it('redirects numeric and old slugs to the current slug, keeping the photo and query', async () => {
    await render('/events/1');
    expect(path()).toBe('/events/party');

    const harness = await render('/events/old-name/photo/newer.jpg?revision=2');
    expect(path()).toBe('/events/party/photo/newer.jpg?revision=2');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('turns legacy ?photo= links into the photo route', async () => {
    const harness = await render('/events/1?photo=newer.jpg');
    expect(path()).toBe('/events/party/photo/newer.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('adds new photos without re-creating existing tiles', async () => {
    const harness = await render('/events/party');
    const existingTile = el(harness).querySelector('[data-id="newer.jpg"]');

    serverPhotos = [...serverPhotos, makePhoto('newest.jpg', '2026-12-18T21:00:00Z')];
    await settle(harness, 3000);

    const ids = Array.from(el(harness).querySelectorAll<HTMLElement>('.tile')).map((t) => t.dataset['id']);
    expect(ids).toEqual(['newest.jpg', 'newer.jpg', 'older.jpg']);
    expect(el(harness).querySelector('[data-id="newer.jpg"]')).toBe(existingTile);
  });

  it('opens the viewer from a tile and closes it with browser-style back navigation', async () => {
    const harness = await render('/events/party');
    const tile = el(harness).querySelector('[data-id="older.jpg"]');
    el(harness).querySelector<HTMLButtonElement>('[data-id="older.jpg"] .tile-open')?.click();
    await settle(harness);

    expect(path()).toBe('/events/party/photo/older.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('older.jpg');
    expect(el(harness).querySelector('[data-id="older.jpg"]')).toBe(tile);
    expect(el(harness).querySelector('dialog .actions a')?.getAttribute('href')).toBe('api/download.php?photo=older.jpg&v=r1');

    const back = vi.spyOn(TestBed.inject(Location), 'back').mockImplementation(() => undefined);
    el(harness).querySelector<HTMLButtonElement>('dialog [aria-label="Back to gallery"]')?.click();
    expect(back).toHaveBeenCalledOnce();
  });

  it('closing a deep-linked photo returns to the gallery', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    el(harness).querySelector<HTMLButtonElement>('dialog [aria-label="Back to gallery"]')?.click();
    await settle(harness);

    expect(path()).toBe('/events/party');
    expect(el(harness).querySelector('dialog')).toBeNull();
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(2);
  });

  it('steps to the next photo with the arrow key', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    el(harness).querySelector('dialog')?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    await settle(harness);
    expect(path()).toBe('/events/party/photo/older.jpg');
  });

  it('decodes encoded photo ids', async () => {
    serverPhotos = [makePhoto('party pic #2.jpg')];
    const harness = await render('/events/party/photo/party%20pic%20%232.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('party%20pic%20%232.jpg');
  });

  it('waits for a linked photo that is still uploading, then opens it automatically', async () => {
    const harness = await render('/events/party/photo/uploading.jpg');
    expect(el(harness).querySelector('dialog')?.textContent).toContain('Your photo is being uploaded');

    serverPhotos = [...serverPhotos, makePhoto('uploading.jpg', '2026-12-18T21:00:00Z')];
    await settle(harness, 3000);

    expect(viewerImage(harness)?.getAttribute('src')).toContain('uploading.jpg');
  });

  it('keeps waiting through temporary API failures', async () => {
    const harness = await render('/events/party/photo/uploading.jpg');
    failNext = true;
    await settle(harness, 3000);
    expect(el(harness).querySelector('dialog')?.textContent).toContain('Your photo is being uploaded');

    serverPhotos = [...serverPhotos, makePhoto('uploading.jpg')];
    await settle(harness, 6000);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('uploading.jpg');
  });

  it('times out with a retry option, and still opens the photo if it arrives later', async () => {
    const harness = await render('/events/party/photo/never.jpg');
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
    const harness = await render('/events/party/photo/never.jpg');
    for (let i = 0; i < 10; i++) {
      serverPhotos = [...serverPhotos, makePhoto(`other-${i}.jpg`, `2026-12-18T21:0${i}:00Z`)];
      await settle(harness, 3000);
    }
    expect(el(harness).querySelector('dialog')?.textContent).toContain("We can't find that photo yet");
  });

  it('offers a retry when the full-size image fails to load', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    viewerImage(harness)?.dispatchEvent(new Event('error'));
    await settle(harness);
    expect(el(harness).querySelector('dialog [role="alert"]')?.textContent).toContain("couldn't be loaded");

    el(harness).querySelector<HTMLButtonElement>('dialog [role="alert"] button')?.click();
    await settle(harness);
    expect(el(harness).querySelector('dialog [role="alert"]')).toBeNull();
    expect(viewerImage(harness)?.getAttribute('src')).toContain('retry=1');
  });

  it('does not close the viewer when new photos arrive', async () => {
    const harness = await render('/events/party/photo/older.jpg');
    serverPhotos = [...serverPhotos, makePhoto('brand-new.jpg', '2026-12-18T22:00:00Z')];
    await settle(harness, 3000);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('older.jpg');
  });

  it('shows a friendly empty state', async () => {
    serverPhotos = [];
    const harness = await render('/events/party');
    expect(el(harness).textContent).toContain('No photos yet');
  });

  it('shows a friendly error state when the backend is unavailable', async () => {
    failNext = true;
    const harness = await render('/events/party');
    expect(el(harness).textContent).toContain("We can't reach the gallery right now");

    await settle(harness, 3000);
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(2);
  });

  it('asks for the PIN when the event is locked, then shows the photos', async () => {
    locked = true;
    const harness = await render('/events/party/photo/newer.jpg');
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
    const harness = await render('/events/party');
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
    const harness = await render('/events/party');
    expect(Array.from(el(harness).querySelectorAll<HTMLElement>('.tile')).map((t) => t.dataset['id'])).toEqual(['strip.jpg', 'single.jpg']);

    el(harness).querySelector<HTMLButtonElement>('[data-id="strip.jpg"] .tile-open')?.click();
    await settle(harness);
    const originals = el(harness).querySelectorAll<HTMLButtonElement>('dialog .originals:not(.versions) .original-open');
    expect(originals).toHaveLength(2);
    expect(el(harness).querySelector('dialog .originals h2')?.textContent).toContain('Original photos (2)');

    originals[1]?.click();
    await settle(harness);
    expect(path()).toBe('/events/party/photo/shot2.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('shot2.jpg');
    expect(el(harness).querySelector('dialog .bar-link')?.textContent).toContain('View collage');
  });

  it('expands the loaded image in place and exits before closing the viewer', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    const image = viewerImage(harness)!;
    const dialog = image.closest('dialog')!;
    const frame = image.closest('button')!;
    expect(frame.disabled).toBe(true);
    image.dispatchEvent(new Event('load'));
    await settle(harness);
    image.click();
    await settle(harness);
    expect(dialog.classList.contains('expanded')).toBe(true);
    expect(frame.getAttribute('aria-label')).toBe('Exit full screen');
    dialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    dialog.dispatchEvent(new Event('cancel', { cancelable: true }));
    await settle(harness);
    expect(dialog.classList.contains('expanded')).toBe(false);
    expect(path()).toBe('/events/party/photo/newer.jpg');
    expect(viewerImage(harness)).toBe(image);
  });

  it.each([['Latest', '2', 'rev2'], ['No filter', '0', 'rev0'], ['Camera original', 'original', 'raw']])(
    'pins %s in the URL and reopens the copied share link', async (label, key, name) => {
      serverPhotos = [makePhoto('m1', '2026-12-18T20:00:00Z', 'r2', {
        revisionNumber: 2, revisions: [file(2, 'rev2'), file(0, 'rev0')], cameraOriginals: [file(null, 'raw')],
      })];
      const token = 's'.repeat(43);
      sharePhoto.mockResolvedValue({ token, url: `events/party/photo/m1?token=${token}` });
      openShare.mockResolvedValue({ type: 'photo', eventId: 1, slug: 'party', photoId: 'm1', access: 'photo' });
      const harness = await render('/events/party/photo/m1');
      el(harness).querySelector<HTMLButtonElement>(`[aria-label="Show ${label}"]`)!.click();
      await settle(harness);
      expect(path()).toBe(`/events/party/photo/m1?revision=${key}`);
      el(harness).querySelector<HTMLButtonElement>('dialog .actions button')!.click();
      await settle(harness);
      const link = new URL(writeText.mock.calls[0]![0]);
      expect(link.search).toBe(`?token=${token}&revision=${key}`);
      await render('/events/party/photo/m1');
      await render(link.pathname + link.search);
      expect(viewerImage(harness)?.src).toContain(name);
    },
  );

  it.each([true, false])('checks a shared revision against its collage (related: %s)', async related => {
    serverPhotos = [makePhoto('newer.jpg', '2026-12-18T20:00:00Z'),
      makePhoto('shot', '2026-12-18T19:00:00Z', 'r1', {
        collageId: related ? 'newer.jpg' : null, cameraOriginals: [file(null, 'raw')],
      })];
    const token = 'q'.repeat(43);
    const url = `/events/party/photo/shot?token=${token}&revision=original`;
    const harness = await render(url);
    expect(path()).toBe(related ? url : `/events/party/photo/newer.jpg?token=${token}`);
    expect(viewerImage(harness)?.src).toContain(related ? 'raw' : 'newer.jpg');
  });

  it('shows earlier revisions and the camera original, selectable through ?revision=', async () => {
    serverPhotos = [
      makePhoto('m1', '2026-12-18T20:00:00Z', 'r2', {
        source: 'gallerysync',
        mediaType: 'image',
        revisionNumber: 2,
        url: 'api/image.php?photo=m1&file=rev2',
        revisions: [file(2, 'rev2'), file(1, 'rev1'), file(0, 'rev0')],
        cameraOriginals: [file(null, 'raw')],
      }),
    ];
    const harness = await render('/events/party/photo/m1');
    const versions = Array.from(el(harness).querySelectorAll<HTMLElement>('dialog .versions li'));
    expect(versions.map((v) => v.textContent?.trim())).toEqual(['Latest', 'Filter 1', 'No filter', 'Camera original']);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('rev2');

    versions[1]?.querySelector<HTMLButtonElement>('button')?.click();
    await settle(harness);
    expect(path()).toBe('/events/party/photo/m1?revision=1');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('rev1');
    expect(el(harness).querySelector('dialog .actions a')?.getAttribute('href')).toContain('rev1');
    expect(el(harness).querySelectorAll('dialog .versions .version-close')).toHaveLength(1);

    el(harness).querySelector<HTMLButtonElement>('dialog .versions li.current .version-close')?.click();
    await settle(harness);
    expect(path()).toBe('/events/party/photo/m1');
    expect(el(harness).querySelector('dialog .versions .version-close')).toBeNull();

    el(harness).querySelectorAll<HTMLButtonElement>('dialog .versions li button')[1]?.click();
    await settle(harness);
    el(harness).querySelector<HTMLButtonElement>('dialog .bar-link')?.click();
    await settle(harness);
    expect(path()).toBe('/events/party/photo/m1');

    const original = await render('/events/party/photo/m1?revision=original');
    expect(viewerImage(original)?.getAttribute('src')).toContain('raw');
  });

  it('unlocks with a PIN from the link and removes it from the address bar', async () => {
    locked = true;
    const harness = await render('/events/1?photo=newer.jpg&pin=4321');
    await settle(harness);

    expect(unlock).toHaveBeenCalledWith('4321', 1);
    expect(path()).toBe('/events/party/photo/newer.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('a wrong PIN in the link falls back to the PIN prompt', async () => {
    locked = true;
    const harness = await render('/events/1?pin=0000');
    await settle(harness);
    expect(path()).toBe('/events/party');
    expect(el(harness).querySelector('app-pin-prompt')).not.toBeNull();
  });

  it('signs in with a share token and keeps it in the address bar', async () => {
    locked = true;
    openShare.mockImplementation(async () => {
      locked = false;
      return { type: 'photo', eventId: 1, slug: 'party', photoId: 'newer.jpg', access: 'event' };
    });
    const harness = await render(`/events/party/photo/newer.jpg?token=${'q'.repeat(43)}`);

    expect(openShare).toHaveBeenCalledWith('q'.repeat(43));
    expect(path()).toBe(`/events/party/photo/newer.jpg?token=${'q'.repeat(43)}`);
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('lets the token, not the URL, decide which event and photo open', async () => {
    openShare.mockResolvedValue({ type: 'photo', eventId: 1, slug: 'party', photoId: 'older.jpg', access: 'event' });
    await render(`/events/party/photo/newer.jpg?token=${'q'.repeat(43)}`);
    expect(path()).toBe(`/events/party/photo/older.jpg?token=${'q'.repeat(43)}`);

    openShare.mockResolvedValue({ type: 'photo', eventId: 1, slug: 'party', photoId: 'newer.jpg', access: 'event' });
    await render(`/events/other?token=${'q'.repeat(43)}`);
    expect(path()).toBe(`/events/party/photo/newer.jpg?token=${'q'.repeat(43)}`);
  });

  it('photo-only guests see the PIN prompt for the event but can open the shared photo', async () => {
    restricted = true;
    serverPhotos = [makePhoto('newer.jpg', '2026-12-18T20:00:00Z')];
    const harness = await render('/events/party');
    expect(el(harness).querySelector('.tile')).toBeNull();
    expect(el(harness).textContent).toContain('Enter the PIN to see all photos');

    Array.from(el(harness).querySelectorAll<HTMLButtonElement>('.shared-photos button'))[0]?.click();
    await settle(harness);
    expect(path()).toBe('/events/party/photo/newer.jpg');
    expect(viewerImage(harness)?.getAttribute('src')).toContain('newer.jpg');
  });

  it('private events show guests their own photos without a PIN prompt', async () => {
    visibility = 'private';
    restricted = true;
    serverPhotos = [makePhoto('newer.jpg', '2026-12-18T20:00:00Z')];
    const harness = await render('/events/party');
    await settle(harness);

    expect(el(harness).querySelector('app-pin-prompt')).toBeNull();
    expect(el(harness).querySelectorAll('.tile')).toHaveLength(1);
    expect(el(harness).querySelector('.private-note')?.textContent).toContain('This event is private');
  });

  it('private events explain how to see your photos instead of asking for a PIN', async () => {
    visibility = 'private';
    locked = true;
    const harness = await render('/events/party');

    expect(el(harness).querySelector('app-pin-prompt')).toBeNull();
    expect(el(harness).textContent).toContain('This event is private');
  });

  it('copies a share link for the photo shown', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    Array.from(el(harness).querySelectorAll<HTMLButtonElement>('dialog .actions button')).find((b) => b.textContent?.includes('Share'))?.click();
    await vi.waitFor(() => expect(writeText).toHaveBeenCalled());
    await settle(harness);

    expect(sharePhoto).toHaveBeenCalledWith('newer.jpg');
    expect(writeText.mock.calls[0]?.[0]).toMatch(/\/events\/party\/photo\/newer\.jpg\?token=s{43}$/);
    expect(el(harness).querySelector('dialog .toast')?.textContent).toContain('Share link copied to clipboard');
  });

  it('lets admins delete the photo shown in the viewer', async () => {
    admin = true;
    const confirm = vi.spyOn(globalThis, 'confirm').mockReturnValue(true);
    const harness = await render('/events/party/photo/newer.jpg');
    await settle(harness);

    el(harness).querySelector<HTMLButtonElement>('dialog .button.danger')?.click();
    await settle(harness);

    expect(confirm.mock.calls[0]?.[0]).toContain('Delete this photo?');
    expect(deletePhoto).toHaveBeenCalledWith('newer.jpg');
    expect(path()).toBe('/events/party');
    confirm.mockRestore();
  });

  it('lets admins regenerate the share token of a photo', async () => {
    admin = true;
    const confirm = vi.spyOn(globalThis, 'confirm').mockReturnValue(true);
    const harness = await render('/events/party/photo/newer.jpg');
    await settle(harness);

    Array.from(el(harness).querySelectorAll<HTMLButtonElement>('dialog .actions button')).find((b) => b.textContent?.includes('Regenerate'))?.click();
    await settle(harness);

    expect(confirm.mock.calls[0]?.[0]).toContain('invalidate all previously issued share links and QR codes for this photo');
    expect(revokePhoto).toHaveBeenCalledWith('newer.jpg');
    confirm.mockRestore();
  });

  it('does not offer delete or token regeneration to guests', async () => {
    const harness = await render('/events/party/photo/newer.jpg');
    expect(viewerImage(harness)).not.toBeNull();
    expect(el(harness).querySelector('dialog .button.danger')).toBeNull();
    expect(el(harness).querySelector('dialog .actions')?.textContent).not.toContain('Regenerate');
  });
});
