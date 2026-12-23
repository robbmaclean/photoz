import { TestBed } from '@angular/core/testing';
import { PhotoApi, PhotoApiError } from './photo-api';
import { PhotoStore } from './photo-store';
import { makePhoto } from '../../testing/photos';
import { PhotoListResponse } from './photo.model';
import { DEFAULT_PHOTOZ_CONFIG, PHOTOZ_CONFIG } from '../photoz.config';

describe('PhotoStore', () => {
  let fetchPhotos: ReturnType<typeof vi.fn<(eventId: number) => Promise<PhotoListResponse | null>>>;
  let hidden = false;

  beforeEach(() => {
    vi.useFakeTimers();
    hidden = false;
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
    fetchPhotos = vi.fn<(eventId: number) => Promise<PhotoListResponse | null>>();
    TestBed.configureTestingModule({
      providers: [
        { provide: PhotoApi, useValue: { fetchPhotos } },
        { provide: PHOTOZ_CONFIG, useValue: { ...DEFAULT_PHOTOZ_CONFIG, pollIntervalMs: 3000, maxRetryDelayMs: 20000 } },
      ],
    });
  });

  afterEach(() => {
    TestBed.inject(PhotoStore).stop();
    vi.useRealTimers();
  });

  const setHidden = (value: boolean) => {
    hidden = value;
    document.dispatchEvent(new Event('visibilitychange'));
  };

  it('loads photos, then polls on the configured interval', async () => {
    fetchPhotos.mockResolvedValueOnce({ photos: [makePhoto('a.jpg')], restricted: false }).mockResolvedValue({ photos: [makePhoto('a.jpg'), makePhoto('b.jpg', '2026-12-19T00:00:00Z')], restricted: false });
    const store = TestBed.inject(PhotoStore);

    store.start(1);
    await vi.advanceTimersByTimeAsync(0);
    expect(store.status()).toBe('ready');
    expect(store.photos().map((p) => p.id)).toEqual(['a.jpg']);

    await vi.advanceTimersByTimeAsync(2999);
    expect(fetchPhotos).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(1);
    expect(fetchPhotos).toHaveBeenCalledTimes(2);
    expect(store.photos().map((p) => p.id)).toEqual(['b.jpg', 'a.jpg']);
  });

  it('keeps the current list when the server answers 304 Not Modified', async () => {
    fetchPhotos.mockResolvedValueOnce({ photos: [makePhoto('a.jpg')], restricted: false }).mockResolvedValue(null);
    const store = TestBed.inject(PhotoStore);
    store.start(1);
    await vi.advanceTimersByTimeAsync(0);
    const before = store.photos();

    await vi.advanceTimersByTimeAsync(3000);
    expect(fetchPhotos).toHaveBeenCalledTimes(2);
    expect(store.photos()).toBe(before);
  });

  it('never overlaps requests', async () => {
    let resolve: (list: PhotoListResponse) => void = () => undefined;
    fetchPhotos.mockImplementation(() => new Promise((r) => (resolve = r)));
    const store = TestBed.inject(PhotoStore);

    store.start(1);
    void store.refresh();
    await vi.advanceTimersByTimeAsync(30000);
    expect(fetchPhotos).toHaveBeenCalledTimes(1);

    resolve({ photos: [], restricted: false });
    await vi.advanceTimersByTimeAsync(3000);
    expect(fetchPhotos).toHaveBeenCalledTimes(2);
  });

  it('shows an error before the first load and backs off exponentially, then recovers', async () => {
    fetchPhotos.mockRejectedValue(new TypeError('offline'));
    const store = TestBed.inject(PhotoStore);

    store.start(1);
    await vi.advanceTimersByTimeAsync(0);
    expect(store.status()).toBe('error');
    expect(store.connection()).toBe('reconnecting');

    const delays: number[] = [];
    for (let i = 0; i < 5; i++) {
      delays.push(store.nextDelayMs());
      await vi.advanceTimersByTimeAsync(store.nextDelayMs());
    }
    expect(delays).toEqual([3000, 6000, 12000, 20000, 20000]);

    fetchPhotos.mockResolvedValue({ photos: [makePhoto('a.jpg')], restricted: false });
    await vi.advanceTimersByTimeAsync(20000);
    expect(store.status()).toBe('ready');
    expect(store.connection()).toBe('live');
    expect(store.nextDelayMs()).toBe(3000);
  });

  it('keeps showing photos during temporary failures after the first load', async () => {
    fetchPhotos.mockResolvedValueOnce({ photos: [makePhoto('a.jpg')], restricted: false }).mockRejectedValue(new TypeError('offline'));
    const store = TestBed.inject(PhotoStore);
    store.start(1);
    await vi.advanceTimersByTimeAsync(3000);

    expect(store.status()).toBe('ready');
    expect(store.connection()).toBe('reconnecting');
    expect(store.photos()).toHaveLength(1);
  });

  it('pauses while the tab is hidden and refreshes immediately when visible again', async () => {
    fetchPhotos.mockResolvedValue({ photos: [], restricted: false });
    const store = TestBed.inject(PhotoStore);
    store.start(1);
    await vi.advanceTimersByTimeAsync(0);

    setHidden(true);
    expect(store.connection()).toBe('paused');
    await vi.advanceTimersByTimeAsync(60000);
    expect(fetchPhotos).toHaveBeenCalledTimes(1);

    setHidden(false);
    await vi.advanceTimersByTimeAsync(0);
    expect(fetchPhotos).toHaveBeenCalledTimes(2);
    expect(store.connection()).toBe('live');
  });

  it('loads once even when opened in a hidden tab, then waits for it to become visible', async () => {
    hidden = true;
    fetchPhotos.mockResolvedValue({ photos: [makePhoto('a.jpg')], restricted: false });
    const store = TestBed.inject(PhotoStore);
    store.start(1);
    await vi.advanceTimersByTimeAsync(30000);

    expect(fetchPhotos).toHaveBeenCalledTimes(1);
    expect(store.photos()).toHaveLength(1);
    expect(store.connection()).toBe('paused');
  });

  it('stops polling while the event is locked and resumes after refresh()', async () => {
    fetchPhotos.mockRejectedValueOnce(new PhotoApiError('locked', 401)).mockResolvedValue({ photos: [makePhoto('a.jpg')], restricted: false });
    const store = TestBed.inject(PhotoStore);
    store.start(1);
    await vi.advanceTimersByTimeAsync(0);

    expect(store.status()).toBe('locked');
    await vi.advanceTimersByTimeAsync(30000);
    expect(fetchPhotos).toHaveBeenCalledTimes(1);

    await store.refresh();
    expect(store.status()).toBe('ready');
    expect(store.photos()).toHaveLength(1);
  });

  it('reports unknown events as not-found', async () => {
    fetchPhotos.mockRejectedValue(new PhotoApiError('missing', 404));
    const store = TestBed.inject(PhotoStore);
    store.start(9);
    await vi.advanceTimersByTimeAsync(0);
    expect(store.status()).toBe('not-found');
  });

  it('switching events clears photos and ignores late responses for the old event', async () => {
    let resolveOld: (list: PhotoListResponse) => void = () => undefined;
    fetchPhotos.mockImplementationOnce(() => new Promise((r) => (resolveOld = r))).mockResolvedValue({ photos: [makePhoto('new.jpg')], restricted: false });
    const store = TestBed.inject(PhotoStore);

    store.start(1);
    store.start(2);
    await vi.advanceTimersByTimeAsync(0);
    resolveOld({ photos: [makePhoto('old.jpg')], restricted: false });
    await vi.advanceTimersByTimeAsync(0);

    expect(fetchPhotos).toHaveBeenLastCalledWith(2);
    expect(store.photos().map((p) => p.id)).toEqual(['new.jpg']);
  });
});