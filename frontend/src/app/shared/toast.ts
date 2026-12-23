import { Injectable, signal } from '@angular/core';

/** App-wide snackbar ("Share link copied to clipboard"), shown by the App component. */
@Injectable({ providedIn: 'root' })
export class Toast {
  private readonly messageSignal = signal('');
  private timer: ReturnType<typeof setTimeout> | undefined;
  readonly message = this.messageSignal.asReadonly();

  show(message: string, durationMs = 2500): void {
    this.messageSignal.set(message);
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.messageSignal.set(''), durationMs);
  }
}