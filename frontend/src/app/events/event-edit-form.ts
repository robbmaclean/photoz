import { ChangeDetectionStrategy, Component, computed, effect, inject, input, output, signal, untracked } from '@angular/core';
import { PHOTOZ_CONFIG } from '../photoz.config';
import { EventApi, EventApiError, EventUpdate } from './event-api';
import { EventRef, PhotoEvent } from './event.model';
import { fromZonedInput, toZonedInput } from './event-format';

/** Lower-case letters, digits and hyphens (the server applies the same rule). */
export function normalizeSlug(value: string): string {
  return value
    .trim()
    .toLowerCase()
    .replace(/[\s_.]+/g, '-')
    .replace(/[^a-z0-9-]/g, '')
    .replace(/-{2,}/g, '-')
    .replace(/^-+|-+$/g, '');
}

/**
 * Admin form to rename, reschedule, change the URL, sharing policy or PIN of an event.
 * Used by the archive and the header.
 */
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
        Web address
        <input
          type="text"
          maxlength="60"
          autocapitalize="none"
          spellcheck="false"
          [attr.list]="listId"
          [value]="slug()"
          (input)="slug.set(value($event))"
        />
        <datalist [id]="listId">
          @for (alias of event().slugs ?? []; track alias) {
            <option [value]="alias"></option>
          }
        </datalist>
        <span class="hint">/events/{{ normalizedSlug() || '…' }} · old addresses keep working</span>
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
      <label class="check">
        <input type="checkbox" [checked]="sharing()" (change)="sharing.set(checked($event))" />
        <span>
          Enable event sharing
          <span class="hint">Share links and QR codes sign guests in to the whole event, and guests see the PIN. When off, they only show the shared photo.</span>
        </span>
      </label>
      <p class="hint">
        Times are Pacific time. Leave the name empty to show the season. Leave the PIN empty to make the event open
        to anyone with the link. Changing the PIN signs out every guest of this event, including people who opened
        a share link; they need the new PIN or a valid share link to get back in.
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
    input:not([type='checkbox']) {
      min-height: 2.5rem;
      padding: 0 0.6rem;
      border: 1px solid var(--border);
      border-radius: 8px;
      color: var(--text);
      font: inherit;
    }
    .check {
      display: flex;
      align-items: flex-start;
      gap: 0.5rem;
      color: var(--text);
    }
    .check input {
      width: 1.1rem;
      height: 1.1rem;
      margin: 0.1rem 0 0;
    }
    .check .hint {
      display: block;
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
  private static nextId = 0;

  readonly event = input.required<PhotoEvent>();
  /** Emits the event's (possibly new) id and slug. */
  readonly saved = output<EventRef>();
  readonly cancelled = output<void>();

  private readonly api = inject(EventApi);
  private readonly timeZone = inject(PHOTOZ_CONFIG).timeZone;
  protected readonly listId = `event-slugs-${EventEditForm.nextId++}`;
  protected readonly name = signal('');
  protected readonly start = signal('');
  protected readonly end = signal('');
  protected readonly slug = signal('');
  protected readonly pin = signal('');
  protected readonly sharing = signal(true);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly normalizedSlug = computed(() => normalizeSlug(this.slug()));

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
        this.slug.set(event.slug);
        this.pin.set(event.pin ?? '');
        this.sharing.set(event.sharing);
        this.error.set('');
      });
    });
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected checked(event: Event): boolean {
    return (event.target as HTMLInputElement).checked;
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
    const slug = this.normalizedSlug();
    if (!slug || /^\d+$/.test(slug)) {
      this.error.set('The web address needs at least one letter (lower-case letters, digits and hyphens).');
      return;
    }
    const update: EventUpdate = {
      name: this.name().trim(),
      start,
      end,
      pin: pin !== (event.pin ?? '') ? pin : undefined,
      slug: slug !== event.slug ? slug : undefined,
      sharing: this.sharing() !== event.sharing ? this.sharing() : undefined,
    };
    this.busy.set(true);
    this.error.set('');
    try {
      this.saved.emit(await this.api.updateEvent(event.id, update));
    } catch (error) {
      this.error.set(error instanceof EventApiError ? error.message : 'Something went wrong. Please try again.');
    } finally {
      this.busy.set(false);
    }
  }
}
