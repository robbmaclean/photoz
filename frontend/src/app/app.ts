import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { PhotoStore } from './photos/photo-store';
import { PHOTOZ_CONFIG } from './photoz.config';
import { Icon } from './shared/icon';

@Component({
  selector: 'app-root',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterOutlet, Icon],
  template: `
    <header class="app-header">
      <h1 class="app-title"><app-icon name="camera" /> {{ appName }}</h1>
      @if (store.status() === 'ready') {
        <span class="app-status" [attr.data-state]="store.connection()" role="status" [attr.title]="statusTitle()">
          <span class="dot" aria-hidden="true"></span>
          <span class="status-label">{{ statusLabel() }}</span>
        </span>
      }
    </header>
    <main class="app-main">
      <router-outlet />
    </main>
  `,
  styleUrl: './app.css',
})
export class App {
  protected readonly store = inject(PhotoStore);
  protected readonly appName = inject(PHOTOZ_CONFIG).appName;

  protected readonly statusLabel = computed(() => {
    const count = this.store.photos().length;
    switch (this.store.connection()) {
      case 'reconnecting':
        return 'Reconnecting…';
      case 'paused':
        return 'Paused';
      default:
        return `${count} ${count === 1 ? 'photo' : 'photos'}`;
    }
  });
  protected readonly statusTitle = computed(() =>
    this.store.connection() === 'live' ? 'Live: new photos appear automatically' : this.statusLabel(),
  );
}
