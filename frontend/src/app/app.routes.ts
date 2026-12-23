import { Routes, UrlMatchResult, UrlSegment } from '@angular/router';
import { ArchivePage } from './archive/archive-page';
import { GalleryPage } from './gallery/gallery-page';
import { HomePage } from './home/home-page';
import { SettingsPage } from './settings/settings-page';
import { SharePage } from './share/share-page';

/**
 *   /                                  -> newest event (or, with ?photo=, the event containing that photo: legacy QR codes)
 *   /events/:event                     -> an event's gallery; :event = id, slug or any old slug (redirects to the
 *                                         current slug). ?token= signs in with a share link (kept in the URL)
 *   /events/:event/photo/:photoId      -> the viewer (?revision=N or ?revision=original); back/forward close it
 *   /share/:token                      -> QR codes / share links: resolves the token and opens its photo or event
 *   /archive                           -> all events grouped by year (admin)
 *   /settings                          -> app settings (admin)
 */
export const routes: Routes = [
  { path: '', component: HomePage, title: 'Photoz' },
  // One route (one GalleryPage instance) for the gallery and its viewer, so the grid stays rendered.
  { matcher: eventRouteMatcher, component: GalleryPage, title: 'Photoz' },
  { path: 'share/:token', component: SharePage, title: 'Photoz' },
  { path: 'archive', component: ArchivePage },
  { path: 'settings', component: SettingsPage },
  { path: '**', redirectTo: '' },
];

export function eventRouteMatcher(segments: UrlSegment[]): UrlMatchResult | null {
  const [events, event, photo, photoId] = segments;
  if (events?.path !== 'events' || !event) {
    return null;
  }
  if (segments.length === 2) {
    return { consumed: segments, posParams: { event } };
  }
  if (segments.length === 4 && photo?.path === 'photo' && photoId) {
    return { consumed: segments, posParams: { event, photoId } };
  }
  return null;
}