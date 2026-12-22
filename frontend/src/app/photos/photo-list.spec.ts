import { makePhoto } from '../../testing/photos';
import { comparePhotos, findRequestedPhoto, mergePhotos } from './photo-list';

describe('photo list', () => {
  it('sorts newest first, breaking timestamp ties by filename descending', () => {
    const photos = [
      makePhoto('a.jpg', '2026-01-01T10:00:00Z'),
      makePhoto('b.jpg', '2026-01-01T12:00:00Z'),
      makePhoto('c.jpg', '2026-01-01T10:00:00Z'),
    ];
    expect([...photos].sort(comparePhotos).map((p) => p.id)).toEqual(['b.jpg', 'c.jpg', 'a.jpg']);
  });

  it('inserts newly discovered photos in chronological position', () => {
    const current = mergePhotos([], [makePhoto('old.jpg', '2026-01-01T10:00:00Z')]);
    const next = mergePhotos(current, [
      makePhoto('old.jpg', '2026-01-01T10:00:00Z'),
      makePhoto('new.jpg', '2026-01-01T11:00:00Z'),
    ]);
    expect(next.map((p) => p.id)).toEqual(['new.jpg', 'old.jpg']);
  });

  it('reuses unchanged photo objects so existing images are not re-rendered', () => {
    const current = mergePhotos([], [makePhoto('a.jpg')]);
    const next = mergePhotos(current, [makePhoto('a.jpg'), makePhoto('b.jpg', '2026-12-19T00:00:00Z')]);
    expect(next[1]).toBe(current[0]);
  });

  it('returns the same array when nothing changed', () => {
    const current = mergePhotos([], [makePhoto('a.jpg'), makePhoto('b.jpg')]);
    expect(mergePhotos(current, [makePhoto('b.jpg'), makePhoto('a.jpg')])).toBe(current);
  });

  it('replaces modified photos', () => {
    const current = mergePhotos([], [makePhoto('a.jpg', undefined, 'r1')]);
    const next = mergePhotos(current, [makePhoto('a.jpg', undefined, 'r2')]);
    expect(next[0]).not.toBe(current[0]);
    expect(next[0]?.revision).toBe('r2');
  });

  it('replaces originals when their collage arrives later', () => {
    const current = mergePhotos([], [makePhoto('shot.jpg')]);
    const next = mergePhotos(current, [
      makePhoto('shot.jpg', undefined, 'r1', { collageId: 'strip.jpg' }),
      makePhoto('strip.jpg', '2026-12-18T20:00:30Z', 'r1', { originalIds: ['shot.jpg'] }),
    ]);
    expect(next.find((p) => p.id === 'shot.jpg')?.collageId).toBe('strip.jpg');
  });

  it('removes deleted photos', () => {
    const current = mergePhotos([], [makePhoto('a.jpg'), makePhoto('b.jpg')]);
    expect(mergePhotos(current, [makePhoto('b.jpg')]).map((p) => p.id)).toEqual(['b.jpg']);
  });

  it('ignores duplicate entries', () => {
    expect(mergePhotos([], [makePhoto('a.jpg'), makePhoto('a.jpg'), makePhoto('a.jpg')])).toHaveLength(1);
  });

  describe('findRequestedPhoto', () => {
    const photos = [makePhoto('20261218-201530.jpg'), makePhoto('Strip 2.PNG')];

    it('matches the exact filename', () => {
      expect(findRequestedPhoto(photos, '20261218-201530.jpg')?.id).toBe('20261218-201530.jpg');
    });

    it('tolerates case and extension differences', () => {
      expect(findRequestedPhoto(photos, '20261218-201530')?.id).toBe('20261218-201530.jpg');
      expect(findRequestedPhoto(photos, 'strip 2.png')?.id).toBe('Strip 2.PNG');
    });

    it('returns undefined for unknown or path-like names', () => {
      expect(findRequestedPhoto(photos, 'missing.jpg')).toBeUndefined();
      expect(findRequestedPhoto(photos, '../20261218-201530.jpg')).toBeUndefined();
      expect(findRequestedPhoto(photos, '')).toBeUndefined();
    });
  });
});
