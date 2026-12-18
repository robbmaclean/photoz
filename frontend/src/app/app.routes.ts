import { Routes } from '@angular/router';
import { GalleryPage } from './gallery/gallery-page';

/**
 * One page. The open photo lives in the `?photo=` query parameter, which is
 * also the QR code / share link format, so browser back/forward open and close
 * the viewer without reloading.
 */
export const routes: Routes = [
  { path: '', component: GalleryPage, title: 'Photoz' },
  { path: '**', redirectTo: '' },
];
