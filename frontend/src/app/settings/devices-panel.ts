import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { EventApiError } from '../events/event-api';
import { copyText } from '../shared/clipboard';
import { Icon } from '../shared/icon';
import { Toast } from '../shared/toast';
import { BoothDevice, DeviceListResponse, DevicesApi } from './devices-api';

/**
 * App settings → Photo booths: GallerySync device credentials. Each booth gets its own credential
 * (shown once); disabling or deleting a booth, or issuing a new credential, stops the old one at once.
 */
@Component({
  selector: 'app-devices-panel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon],
  template: `
    <fieldset>
      <legend>Photo booths (GallerySync)</legend>
      <p class="hint">
        Booths running the GallerySync plugin upload with their own credential. Enter the device id and
        credential in the plugin settings; the gallery URL is this site.
      </p>
      @if (credential(); as shown) {
        <div class="credential" role="status">
          <strong>Copy this credential now — it is not shown again.</strong>
          <span>Device id: <code>{{ shown.deviceId }}</code></span>
          <code class="token">{{ shown.token }}</code>
          <div class="row">
            <button type="button" class="button" (click)="copy(shown.token)"><app-icon name="copy" /> Copy credential</button>
            <button type="button" class="button" (click)="credential.set(null)">Done</button>
          </div>
        </div>
      }
      @if (devices().length === 0) {
        <p class="hint">No photo booths yet.</p>
      } @else {
        <ul class="devices">
          @for (device of devices(); track device.id) {
            <li>
              <span class="device-name">
                {{ device.name }}
                @if (!device.enabled) {
                  <span class="badge">Disabled</span>
                }
                <code class="device-id">{{ device.id }}</code>
              </span>
              <span class="row">
                <button type="button" class="button small" [disabled]="busy()" (click)="change('rotate', device)">New credential</button>
                <button type="button" class="button small" [disabled]="busy()" (click)="change(device.enabled ? 'disable' : 'enable', device)">{{ device.enabled ? 'Disable' : 'Enable' }}</button>
                <button type="button" class="button small danger" [disabled]="busy()" (click)="change('delete', device)" [attr.aria-label]="'Remove ' + device.name"><app-icon name="trash" /></button>
              </span>
            </li>
          }
        </ul>
      }
      <form class="add" (submit)="add($event)">
        <label>
          Booth name
          <input type="text" maxlength="60" placeholder="e.g. Booth 1" [value]="name()" (input)="name.set(value($event))" />
        </label>
        <label>
          Device id (optional)
          <input type="text" maxlength="64" autocapitalize="none" spellcheck="false" placeholder="Generated" [value]="deviceId()" (input)="deviceId.set(value($event))" />
        </label>
        <button type="submit" class="button" [disabled]="busy() || !name().trim()">Add photo booth</button>
      </form>
      @if (error()) {
        <p class="error" role="alert">{{ error() }}</p>
      }
    </fieldset>
  `,
  styles: `
    :host {
      display: block;
      margin-top: 1rem;
    }
    fieldset {
      margin: 0;
      padding: 0.9rem 1rem 1rem;
      border: 1px solid var(--border);
      border-radius: 12px;
    }
    legend {
      padding: 0 0.35rem;
      font-weight: 600;
    }
    label {
      display: grid;
      gap: 0.3rem;
      font-size: 0.9rem;
    }
    input {
      min-height: 2.5rem;
      padding: 0 0.6rem;
      border: 1px solid var(--border);
      border-radius: 8px;
      background: #fff;
      color: var(--text);
      font: inherit;
    }
    .add .button {
      justify-self: start;
    }
    .hint {
      margin: 0 0 0.75rem;
      color: var(--muted);
      font-size: 0.8rem;
    }
    .devices {
      display: grid;
      gap: 0.5rem;
      margin: 0 0 0.75rem;
      padding: 0;
      list-style: none;
    }
    .devices li {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 0.5rem;
      padding: 0.5rem 0;
      border-bottom: 1px solid var(--border);
    }
    .device-name {
      display: grid;
      gap: 0.1rem;
      font-weight: 600;
    }
    .device-id {
      color: var(--muted);
      font-size: 0.75rem;
      font-weight: 400;
      word-break: break-all;
    }
    .badge {
      margin-left: 0.4rem;
      padding: 0.05rem 0.4rem;
      border-radius: 999px;
      background: var(--surface);
      color: var(--muted);
      font-size: 0.7rem;
    }
    .row {
      display: flex;
      flex-wrap: wrap;
      gap: 0.4rem;
    }
    .button.small {
      min-height: 2.25rem;
      padding: 0 0.7rem;
      font-size: 0.8rem;
    }
    .button.danger {
      color: #b42318;
    }
    .credential {
      display: grid;
      gap: 0.4rem;
      margin-bottom: 0.75rem;
      padding: 0.75rem;
      border: 1px solid #f3d9a4;
      border-radius: 8px;
      background: #fef6e7;
      font-size: 0.85rem;
    }
    .token {
      padding: 0.4rem;
      border-radius: 6px;
      background: #fff;
      word-break: break-all;
    }
    .add {
      display: grid;
      gap: 0.5rem;
    }
    .error {
      color: #b42318;
      font-size: 0.85rem;
    }
  `,
})
export class DevicesPanel {
  private readonly api = inject(DevicesApi);
  private readonly toast = inject(Toast);
  protected readonly devices = signal<BoothDevice[]>([]);
  protected readonly credential = signal<DeviceListResponse['credential'] | null>(null);
  protected readonly name = signal('');
  protected readonly deviceId = signal('');
  protected readonly busy = signal(false);
  protected readonly error = signal('');

  constructor() {
    void this.run(() => this.api.list());
  }

  protected value(event: Event): string {
    return (event.target as HTMLInputElement).value;
  }

  protected async add(submit: Event): Promise<void> {
    submit.preventDefault();
    if (await this.run(() => this.api.create(this.name().trim(), this.deviceId().trim()))) {
      this.name.set('');
      this.deviceId.set('');
    }
  }

  protected async change(action: 'rotate' | 'enable' | 'disable' | 'delete', device: BoothDevice): Promise<void> {
    const questions = {
      rotate: `Issue a new credential for "${device.name}"? The current one stops working immediately.`,
      delete: `Remove "${device.name}"? It can no longer upload. Its photos stay in the gallery.`,
      disable: null,
      enable: null,
    };
    const question = questions[action];
    if (question && !globalThis.confirm(question)) {
      return;
    }
    await this.run(() => this.api.change(action, device.id));
  }

  protected async copy(token: string): Promise<void> {
    this.toast.show((await copyText(token)) ? 'Credential copied to clipboard' : 'The credential could not be copied.');
  }

  private async run(request: () => Promise<DeviceListResponse>): Promise<boolean> {
    this.busy.set(true);
    this.error.set('');
    try {
      const result = await request();
      this.devices.set(result.devices);
      if (result.credential) {
        this.credential.set(result.credential);
      }
      return true;
    } catch (error) {
      this.error.set(error instanceof EventApiError ? error.message : 'Something went wrong. Please try again.');
      return false;
    } finally {
      this.busy.set(false);
    }
  }
}