import { Photo } from '../photos/photo.model';

/** Public deep link for a photo: https://<host>/?photo=<filename> (same format as the QR codes). */
export function photoLink(photo: Photo, baseUri: string): string {
  const url = new URL(baseUri);
  url.search = `?photo=${encodeURIComponent(photo.id)}`;
  url.hash = '';
  return url.href;
}

export type ShareResult = 'shared' | 'copied' | 'cancelled' | 'failed';

/** Uses the native share sheet when available, otherwise copies the link to the clipboard. */
export async function sharePhoto(photo: Photo, appName: string, baseUri: string, nav: Navigator = navigator): Promise<ShareResult> {
  const url = photoLink(photo, baseUri);
  if (typeof nav.share === 'function') {
    try {
      await nav.share({ title: appName, text: `A photo from ${appName}`, url });
      return 'shared';
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') {
        return 'cancelled';
      }
      // Fall through to copying the link.
    }
  }
  try {
    await nav.clipboard.writeText(url);
    return 'copied';
  } catch {
    return 'failed';
  }
}
