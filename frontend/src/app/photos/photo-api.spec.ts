import { TestBed } from '@angular/core/testing';
import { PhotoApi, PhotoApiError } from './photo-api';
import { makePhoto } from '../../testing/photos';

describe('PhotoApi', () => {
  let fetchMock: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
  });

  afterEach(() => vi.unstubAllGlobals());

  const json = (body: unknown, etag: string) =>
    new Response(JSON.stringify(body), { status: 200, headers: { ETag: etag, 'Content-Type': 'application/json' } });

  it('sends If-None-Match after the first response and treats 304 as "unchanged"', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(json({ photos: [makePhoto('a.jpg')] }, '"v1"'));
    fetchMock.mockResolvedValueOnce(new Response(null, { status: 304 }));

    expect((await api.fetchPhotos(1))?.photos).toHaveLength(1);
    expect(await api.fetchPhotos(1)).toBeNull();

    const [url, firstInit] = fetchMock.mock.calls[0] as [string, RequestInit];
    const [, secondInit] = fetchMock.mock.calls[1] as [string, RequestInit];
    expect(url).toBe('api/photos.php?event=1');
    expect(firstInit.cache).toBe('no-store');
    expect((firstInit.headers as Record<string, string>)['If-None-Match']).toBeUndefined();
    expect((secondInit.headers as Record<string, string>)['If-None-Match']).toBe('"v1"');
  });

  it('does not reuse an ETag from another event', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(json({ photos: [] }, '"v1"'));
    fetchMock.mockResolvedValueOnce(json({ photos: [] }, '"v2"'));
    await api.fetchPhotos(1);
    await api.fetchPhotos(2);

    const [url, init] = fetchMock.mock.calls[1] as [string, RequestInit];
    expect(url).toBe('api/photos.php?event=2');
    expect((init.headers as Record<string, string>)['If-None-Match']).toBeUndefined();
  });

  it('forgets the ETag after an error so a re-unlocked event gets the full list', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(json({ photos: [makePhoto('a.jpg')] }, '"v1"'));
    fetchMock.mockResolvedValueOnce(new Response('{}', { status: 401 }));
    fetchMock.mockResolvedValueOnce(json({ photos: [makePhoto('a.jpg')] }, '"v1"'));
    await api.fetchPhotos(1);
    await expect(api.fetchPhotos(1)).rejects.toBeInstanceOf(PhotoApiError);

    expect((await api.fetchPhotos(1))?.photos).toHaveLength(1);
    const [, init] = fetchMock.mock.calls[2] as [string, RequestInit];
    expect((init.headers as Record<string, string>)['If-None-Match']).toBeUndefined();
  });

  it('passes on whether the list is restricted to shared photos', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(json({ photos: [makePhoto('a.jpg')], restricted: true }, '"v1"'));
    expect(await api.fetchPhotos(1)).toEqual({ photos: [makePhoto('a.jpg')], restricted: true });
  });

  it('throws on server errors and malformed responses', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(new Response('{}', { status: 503 }));
    await expect(api.fetchPhotos(1)).rejects.toBeInstanceOf(PhotoApiError);

    fetchMock.mockResolvedValueOnce(json({ nope: true }, '"x"'));
    await expect(api.fetchPhotos(1)).rejects.toBeInstanceOf(PhotoApiError);
  });
});
