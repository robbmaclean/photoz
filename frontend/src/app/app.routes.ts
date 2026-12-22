import { Routes } from '@angular/router';
import { ArchivePage } from './archive/archive-page';
import { GalleryPage } from './gallery/gallery-page';
import { HomePage } from './home/home-page';
import { SettingsPage } from './settings/settings-page';

/**
 *   /                  -> newest event (or, with ?photo=, the event containing that photo: QR codes)
 *   /events/:id        -> an event's gallery; ?photo= opens the viewer (back/forward close it)
 *   /archive           -> all events grouped by year (admin)
 *   /settings          -> app settings (admin)
 */
export const routes: Routes = [
  { path: '', component: HomePage, title: 'Photoz' },
  { path: 'events/:id', component: GalleryPage, title: 'Photoz' },
  { path: 'archive', component: ArchivePage },
  { path: 'settings', component: SettingsPage },
  { path: '**', redirectTo: '' },
];
