import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Title } from '@angular/platform-browser';
import { EventApi, EventApiError } from '../events/event-api';
import { EventStore } from '../events/event-store';
import { PhotoEvent } from '../events/event.model';
import {
  crossesMidnight,
  eventDate,
  eventTitle,
  eventTooltip,
  fromZonedInput,
  groupByYear,
  toZonedInput,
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
  imports: [RouterLink, Icon, PinPrompt],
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
  protected readonly draftName = signal('');
  protected readonly draftStart = signal('');
  protected readonly draftEnd = signal('');
  protected readonly draftPin = signal('');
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
    this.draftName.set(event.name);
    this.draftStart.set(toZonedInput(event.start, this.config.timeZone));
    this.draftEnd.set(toZonedInput(event.end, this.config.timeZone));
    this.draftPin.set(event.pin ?? '');
  }

  protected cancelEdit(): void {
    this.editingId.set(null);
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected async save(event: PhotoEvent, submit: Event): Promise<void> {
    submit.preventDefault();
    const start = fromZonedInput(this.draftStart(), this.config.timeZone);
    const end = fromZonedInput(this.draftEnd(), this.config.timeZone);
    if (!start || !end || Date.parse(end) <= Date.parse(start)) {
      this.message.set('The end must be after the start.');
      return;
    }
    const pin = this.draftPin().trim();
    if (!/^\d{4,12}$/.test(pin)) {
      this.message.set('The event PIN must be 4 to 12 digits.');
      return;
    }
    await this.run(async () => {
      await this.api.updateEvent(event.id, this.draftName().trim(), start, end, pin !== event.pin ? pin : undefined);
      this.editingId.set(null);
    });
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
