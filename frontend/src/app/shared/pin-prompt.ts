import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  afterNextRender,
  booleanAttribute,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { EventApi, EventApiError } from '../events/event-api';
import { Icon } from './icon';

/**
 * Asks for a PIN. Guest sign-in (`[eventId]`) accepts only that event's PIN; admin sign-in (the `admin`
 * attribute) accepts only the admin PIN. The server remembers the sign-in in a cookie.
 */
@Component({
  selector: 'app-pin-prompt',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  template: `
    <form class="pin" (submit)="submit($event)">
      <app-icon name="lock" class="pin-icon" />
      <h2>{{ heading() }}</h2>
      <p class="pin-hint">{{ hint() }}</p>
      <div class="pin-row">
        <label class="visually-hidden" [attr.for]="inputId">PIN</label>
        <input
          #pinInput
          [id]="inputId"
          class="pin-input"
          type="password"
          inputmode="numeric"
          autocomplete="off"
          maxlength="12"
          placeholder="PIN"
          [value]="pin()"
          (input)="onInput($event)"
        />
        <button type="submit" class="button primary" [disabled]="busy() || pin().length === 0">Unlock</button>
      </div>
      <p class="pin-error" role="alert">{{ error() }}</p>
    </form>
  `,
  styles: `
    .pin {
      max-width: 22rem;
      margin: 0 auto;
      text-align: center;
    }
    .pin-icon {
      font-size: 1.75rem;
    }
    h2 {
      margin: 0.5rem 0 0.25rem;
      font-size: 1.2rem;
      font-weight: 600;
    }
    .pin-hint {
      margin: 0 0 1rem;
      color: var(--muted);
    }
    .pin-row {
      display: flex;
      gap: 0.5rem;
      justify-content: center;
    }
    .pin-input {
      width: 8rem;
      min-height: 2.75rem;
      padding: 0 0.75rem;
      border: 1px solid var(--border);
      border-radius: 999px;
      font: inherit;
      font-size: 1.1rem;
      letter-spacing: 0.3em;
      text-align: center;
    }
    .pin-error {
      min-height: 1.5em;
      margin: 0.75rem 0 0;
      color: #b42318;
    }
  `,
})
export class PinPrompt {
  private static nextId = 0;

  /** Admin sign-in (<app-pin-prompt admin />): only the admin PIN works. */
  readonly admin = input(false, { transform: booleanAttribute });
  /** Event for a guest sign-in: only its PIN works. */
  readonly eventId = input<number | null>(null);
  readonly heading = input('Enter the PIN');
  readonly hint = input('Ask the host for this event\u2019s PIN.');
  readonly unlocked = output<void>();

  private readonly api = inject(EventApi);
  private readonly pinInput = viewChild.required<ElementRef<HTMLInputElement>>('pinInput');
  protected readonly inputId = `pin-${PinPrompt.nextId++}`;
  protected readonly pin = signal('');
  protected readonly busy = signal(false);
  protected readonly error = signal('');

  constructor() {
    afterNextRender(() => this.pinInput().nativeElement.focus());
  }

  protected onInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const digits = input.value.replace(/\D/g, '');
    input.value = digits;
    this.pin.set(digits);
    this.error.set('');
  }

  protected async submit(event: Event): Promise<void> {
    event.preventDefault();
    if (this.busy() || !this.pin()) {
      return;
    }
    this.busy.set(true);
    try {
      const eventId = this.eventId();
      if (this.admin()) {
        await this.api.unlockAdmin(this.pin());
      } else if (eventId !== null) {
        await this.api.unlock(this.pin(), eventId);
      } else {
        throw new Error('A guest PIN prompt needs an eventId.');
      }
      this.unlocked.emit();
    } catch (error) {
      this.pin.set('');
      this.error.set(
        error instanceof EventApiError && error.code === 'wrong_pin'
          ? 'That PIN is not correct.'
          : error instanceof EventApiError && error.code === 'too_many_attempts'
            ? 'Too many tries. Please wait a while and try again.'
            : error instanceof EventApiError && error.code === 'forbidden'
              ? error.message
              : 'Something went wrong. Please try again.',
      );
      this.pinInput().nativeElement.focus();
    } finally {
      this.busy.set(false);
    }
  }
}
