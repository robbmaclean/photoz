import { ChangeDetectionStrategy, Component, input } from '@angular/core';

export type IconName = 'download' | 'share' | 'close' | 'back' | 'previous' | 'next' | 'camera';

/** Small inline SVG icon set (no icon library). Decorative: label the parent control instead. */
@Component({
  selector: 'app-icon',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { 'aria-hidden': 'true' },
  template: `
    <svg viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor"
         stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">
      @switch (name()) {
        @case ('download') { <path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/> }
        @case ('share') { <path d="M12 15V3"/><path d="m7 8 5-5 5 5"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/> }
        @case ('close') { <path d="M18 6 6 18"/><path d="m6 6 12 12"/> }
        @case ('back') { <path d="M19 12H5"/><path d="m12 19-7-7 7-7"/> }
        @case ('previous') { <path d="m15 18-6-6 6-6"/> }
        @case ('next') { <path d="m9 18 6-6-6-6"/> }
        @case ('camera') {
          <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/>
          <circle cx="12" cy="13" r="3"/>
        }
      }
    </svg>
  `,
  styles: `
    :host { display: inline-flex; line-height: 0; }
    svg { width: 1.25em; height: 1.25em; }
  `,
})
export class Icon {
  readonly name = input.required<IconName>();
}
