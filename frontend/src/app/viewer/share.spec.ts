import { makePhoto } from '../../testing/photos';
import { photoLink, sharePhoto } from './share';

describe('share', () => {
  const photo = makePhoto('my photo #1.jpg');

  it('builds the public ?photo= deep link with proper encoding', () => {
    expect(photoLink(photo, 'https://photoz.robbmaclean.com/')).toBe('https://photoz.robbmaclean.com/?photo=my%20photo%20%231.jpg');
  });

  it('uses the native share sheet when available', async () => {
    const share = vi.fn().mockResolvedValue(undefined);
    const result = await sharePhoto(photo, 'Photoz', 'https://x.test/', { share } as unknown as Navigator);
    expect(result).toBe('shared');
    expect(share).toHaveBeenCalledWith(expect.objectContaining({ url: 'https://x.test/?photo=my%20photo%20%231.jpg' }));
  });

  it('falls back to copying the link', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    const result = await sharePhoto(photo, 'Photoz', 'https://x.test/', { clipboard: { writeText } } as unknown as Navigator);
    expect(result).toBe('copied');
    expect(writeText).toHaveBeenCalledWith('https://x.test/?photo=my%20photo%20%231.jpg');
  });

  it('treats a dismissed share sheet as cancelled', async () => {
    const share = vi.fn().mockRejectedValue(new DOMException('dismissed', 'AbortError'));
    expect(await sharePhoto(photo, 'Photoz', 'https://x.test/', { share } as unknown as Navigator)).toBe('cancelled');
  });
});
