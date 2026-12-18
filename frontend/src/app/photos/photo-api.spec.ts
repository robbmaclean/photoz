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

    expect(await api.fetchPhotos()).toHaveLength(1);
    expect(await api.fetchPhotos()).toBeNull();

    const [url, firstInit] = fetchMock.mock.calls[0] as [string, RequestInit];
    const [, secondInit] = fetchMock.mock.calls[1] as [string, RequestInit];
    expect(url).toBe('api/photos.php');
    expect(firstInit.cache).toBe('no-store');
    expect((firstInit.headers as Record<string, string>)['If-None-Match']).toBeUndefined();
    expect((secondInit.headers as Record<string, string>)['If-None-Match']).toBe('"v1"');
  });

  it('throws on server errors and malformed responses', async () => {
    const api = TestBed.inject(PhotoApi);
    fetchMock.mockResolvedValueOnce(new Response('{}', { status: 503 }));
    await expect(api.fetchPhotos()).rejects.toBeInstanceOf(PhotoApiError);

    fetchMock.mockResolvedValueOnce(json({ nope: true }, '"x"'));
    await expect(api.fetchPhotos()).rejects.toBeInstanceOf(PhotoApiError);
  });
});
