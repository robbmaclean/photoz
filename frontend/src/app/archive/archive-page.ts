import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Title } from '@angular/platform-browser';
import { EventApi, EventApiError } from '../events/event-api';
import { EventEditForm } from '../events/event-edit-form';
import { EventStore } from '../events/event-store';
import { PhotoEvent } from '../events/event.model';
import {
  crossesMidnight,
  eventDate,
  eventTitle,
  eventTooltip,
  groupByYear,
} from '../events/event-format';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { Icon } from '../shared/icon';
import { PinPrompt } from '../shared/pin-prompt';

interface EventRow {
  event: PhotoEvent;
  label: string;
  tooltip: string;
  isActive: boolean;
}

/** List of all events (photo bursts) grouped by year — admin only. Admins can rename, reschedule and delete. */
@Component({
  selector: 'app-archive-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [RouterLink, Icon, PinPrompt, EventEditForm],
  templateUrl: './archive-page.html',
  styleUrl: './archive-page.css',
})
export class ArchivePage {
  protected readonly events = inject(EventStore);
  private readonly api = inject(EventApi);
  private readonly config = inject(PHOTOZ_CONFIG);

  protected readonly years = computed(() => {
    const tz = this.config.timeZone;
    const active = this.events.activeEventId();
    const rows = this.events.events().map<EventRow & { start: string }>((event) => ({
      event,
      start: event.start,
      label: `${eventDate(event, tz)}${crossesMidnight(event, tz) ? '+' : ''} ${eventTitle(event, tz)}`,
      tooltip: eventTooltip(event, tz),
      isActive: event.id === active,
    }));
    return groupByYear(rows, tz);
  });

  protected readonly editingId = signal<number | null>(null);
  protected readonly busy = signal(false);
  protected readonly message = signal('');

  constructor() {
    inject(Title).setTitle(`Photo archive · ${this.config.appName}`);
    this.events.currentEventId.set(null);
    void this.events.load();
  }

  protected photoCount(event: PhotoEvent): string {
    return `${event.photoCount} ${event.photoCount === 1 ? 'photo' : 'photos'}`;
  }

  protected edit(event: PhotoEvent): void {
    this.message.set('');
    this.editingId.set(event.id);
  }

  protected cancelEdit(): void {
    this.editingId.set(null);
  }

  protected onSaved(): void {
    this.editingId.set(null);
    void this.events.load();
  }

  protected async remove(row: EventRow): Promise<void> {
    const title = eventTitle(row.event, this.config.timeZone);
    const ok = globalThis.confirm(
      `Delete "${title}" (${eventDate(row.event, this.config.timeZone)}) and its ${this.photoCount(row.event)}?\n\n` +
        'The photo files are permanently deleted from the server. This cannot be undone.',
    );
    if (!ok) {
      return;
    }
    await this.run(async () => {
      const result = await this.api.deleteEvent(row.event.id);
      this.message.set(`Deleted "${title}" and ${result.deletedPhotos} ${result.deletedPhotos === 1 ? 'photo' : 'photos'}.`);
    });
  }

  private async run(action: () => Promise<void>): Promise<void> {
    this.busy.set(true);
    this.message.set('');
    try {
      await action();
    } catch (error) {
      this.message.set(error instanceof EventApiError ? error.message : 'Something went wrong. Please try again.');
    } finally {
      this.busy.set(false);
      await this.events.load();
    }
  }
}
