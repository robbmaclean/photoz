import { ChangeDetectionStrategy, Component, effect, inject, signal, untracked } from '@angular/core';
import { Title } from '@angular/platform-browser';
import { EventApiError } from '../events/event-api';
import { EventStore } from '../events/event-store';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { Icon } from '../shared/icon';
import { PinPrompt } from '../shared/pin-prompt';
import { AppSettings, AppSettingsUpdate, SettingsApi } from './settings-api';
import { DevicesPanel } from './devices-panel';

/** App settings (admin only). Values are saved on the server and apply immediately. */
@Component({
  selector: 'app-settings-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, PinPrompt, DevicesPanel],
  templateUrl: './settings-page.html',
  styleUrl: './settings-page.css',
})
export class SettingsPage {
  protected readonly events = inject(EventStore);
  private readonly api = inject(SettingsApi);

  protected readonly settings = signal<AppSettings | null>(null);
  protected readonly adminSessionMinutes = signal('');
  protected readonly eventSessionDays = signal('');
  protected readonly eventEndHour = signal('6');
  protected readonly collageWindowSeconds = signal('');
  protected readonly newEventPin = signal('');
  protected readonly photoboothVersion = signal('v9');
  protected readonly adminPin = signal('');
  protected readonly adminPinConfirm = signal('');
  protected readonly busy = signal(false);
  protected readonly message = signal<{ text: string; error: boolean } | null>(null);
  protected readonly hours = Array.from({ length: 24 }, (_, hour) => ({
    value: String(hour),
    label: new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit', timeZone: 'UTC' }).format(Date.UTC(2000, 0, 1, hour)),
  }));

  constructor() {
    inject(Title).setTitle(`App settings · ${inject(PHOTOZ_CONFIG).appName}`);
    this.events.currentEventId.set(null);
    void this.events.load();
    // Load the settings once the admin PIN has been entered (or right away when already admin).
    effect(() => {
      if (this.events.admin()) {
        untracked(() => void this.reload());
      }
    });
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement | HTMLSelectElement).value;
  }

  protected async save(submit: Event): Promise<void> {
    submit.preventDefault();
    const update: AppSettingsUpdate = {
      adminSessionMinutes: Number(this.adminSessionMinutes()),
      eventSessionDays: Number(this.eventSessionDays()),
      eventEndHour: Number(this.eventEndHour()),
      collageWindowSeconds: Number(this.collageWindowSeconds()),
      newEventPin: this.newEventPin().trim(),
      photoboothVersion: this.photoboothVersion(),
    };
    const newAdminPin = this.adminPin().trim();
    if (newAdminPin || this.adminPinConfirm()) {
      if (newAdminPin !== this.adminPinConfirm().trim()) {
        this.message.set({ text: 'The two admin PIN entries do not match.', error: true });
        return;
      }
      update.adminPin = newAdminPin;
    }

    this.busy.set(true);
    this.message.set(null);
    try {
      this.apply(await this.api.save(update));
      this.adminPin.set('');
      this.adminPinConfirm.set('');
      this.message.set({ text: update.adminPin ? 'Saved. Use the new admin PIN from now on.' : 'Saved.', error: false });
    } catch (error) {
      this.message.set({ text: error instanceof EventApiError ? error.message : 'Saving failed. Please try again.', error: true });
    } finally {
      this.busy.set(false);
    }
  }

  private async reload(): Promise<void> {
    try {
      this.apply(await this.api.load());
    } catch {
      this.message.set({ text: 'The settings could not be loaded.', error: true });
    }
  }

  private apply(settings: AppSettings): void {
    this.settings.set(settings);
    this.adminSessionMinutes.set(String(settings.adminSessionMinutes));
    this.eventSessionDays.set(String(settings.eventSessionDays));
    this.eventEndHour.set(String(settings.eventEndHour));
    this.collageWindowSeconds.set(String(settings.collageWindowSeconds));
    this.newEventPin.set(settings.newEventPin);
    this.photoboothVersion.set(settings.photoboothVersion);
  }
}
