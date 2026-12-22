import { ChangeDetectionStrategy, Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { EventApi, EventApiError } from './event-api';
import { PhotoEvent } from './event.model';
import { fromZonedInput, toZonedInput } from './event-format';

/** Admin form to rename, reschedule or change/remove the PIN of an event. Used by the archive and the header. */
@Component({
  selector: 'app-event-edit-form',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <form class="edit" (submit)="save($event)">
      <label>
        Name
        <input type="text" maxlength="80" placeholder="e.g. Smith wedding" [value]="name()" (input)="name.set(value($event))" />
      </label>
      <label>
        Start
        <input type="datetime-local" required [value]="start()" (input)="start.set(value($event))" />
      </label>
      <label>
        End
        <input type="datetime-local" required [value]="end()" (input)="end.set(value($event))" />
      </label>
      <label>
        Event PIN
        <input
          type="text"
          inputmode="numeric"
          pattern="[0-9]{4,12}"
          maxlength="12"
          placeholder="No PIN — anyone with the link can view"
          [value]="pin()"
          (input)="pin.set(value($event))"
        />
      </label>
      <p class="hint">
        Times are Pacific time. Leave the name empty to show the season. Leave the PIN empty to make the event open
        to anyone with the link. Changing the PIN doesn't sign out guests who already unlocked the event.
      </p>
      @if (error()) {
        <p class="error" role="alert">{{ error() }}</p>
      }
      <div class="actions">
        <button type="submit" class="button primary" [disabled]="busy()">Save</button>
        <button type="button" class="button" [disabled]="busy()" (click)="cancelled.emit()">Cancel</button>
      </div>
    </form>
  `,
  styles: `
    .edit {
      display: grid;
      gap: 0.5rem;
      width: 100%;
      padding: 0.75rem 0;
    }
    label {
      display: grid;
      gap: 0.2rem;
      font-size: 0.85rem;
      color: var(--muted);
    }
    input {
      min-height: 2.5rem;
      padding: 0 0.6rem;
      border: 1px solid var(--border);
      border-radius: 8px;
      color: var(--text);
      font: inherit;
    }
    .hint {
      margin: 0;
      color: var(--muted);
      font-size: 0.8rem;
    }
    .error {
      margin: 0;
      color: #b42318;
      font-size: 0.85rem;
    }
    .actions {
      display: flex;
      gap: 0.5rem;
    }
  `,
})
export class EventEditForm {
  readonly event = input.required<PhotoEvent>();
  readonly saved = output<void>();
  readonly cancelled = output<void>();

  private readonly api = inject(EventApi);
  private readonly timeZone = inject(PHOTOZ_CONFIG).timeZone;
  protected readonly name = signal('');
  protected readonly start = signal('');
  protected readonly end = signal('');
  protected readonly pin = signal('');
  protected readonly busy = signal(false);
  protected readonly error = signal('');

  constructor() {
    // Reset the drafts only when a different event is edited, so background reloads don't wipe typing.
    const eventId = computed(() => this.event().id);
    effect(() => {
      eventId();
      untracked(() => {
        const event = this.event();
        this.name.set(event.name);
        this.start.set(toZonedInput(event.start, this.timeZone));
        this.end.set(toZonedInput(event.end, this.timeZone));
        this.pin.set(event.pin ?? '');
        this.error.set('');
      });
    });
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected async save(submit: Event): Promise<void> {
    submit.preventDefault();
    const event = this.event();
    const start = fromZonedInput(this.start(), this.timeZone);
    const end = fromZonedInput(this.end(), this.timeZone);
    if (!start || !end || Date.parse(end) <= Date.parse(start)) {
      this.error.set('The end must be after the start.');
      return;
    }
    const pin = this.pin().trim();
    if (pin !== '' && !/^\d{4,12}$/.test(pin)) {
      this.error.set('The event PIN must be 4 to 12 digits, or empty for no PIN.');
      return;
    }
    this.busy.set(true);
    this.error.set('');
    try {
      await this.api.updateEvent(event.id, this.name().trim(), start, end, pin !== (event.pin ?? '') ? pin : undefined);
      this.saved.emit();
    } catch (error) {
      this.error.set(error instanceof EventApiError ? error.message : 'Something went wrong. Please try again.');
    } finally {
      this.busy.set(false);
    }
  }
}
