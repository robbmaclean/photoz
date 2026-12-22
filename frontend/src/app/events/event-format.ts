import { PhotoEvent } from './event.model';

/**
 * Event date helpers. All event dates are shown in the event time zone (the photo booth's,
 * configured in photoz.config.ts) regardless of where the visitor is.
 */

interface ZonedParts {
  year: number;
  month: number;
  day: number;
  hour: number;
  minute: number;
}

const partsFormatters = new Map<string, Intl.DateTimeFormat>();

function zonedParts(date: Date, timeZone: string): ZonedParts {
  let formatter = partsFormatters.get(timeZone);
  if (!formatter) {
    formatter = new Intl.DateTimeFormat('en-US', {
      timeZone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    });
    partsFormatters.set(timeZone, formatter);
  }
  const parts = Object.fromEntries(formatter.formatToParts(date).map((p) => [p.type, p.value]));
  return {
    year: Number(parts['year']),
    month: Number(parts['month']),
    day: Number(parts['day']),
    hour: Number(parts['hour']),
    minute: Number(parts['minute']),
  };
}

const pad = (value: number) => String(value).padStart(2, '0');

/** Astronomical seasons (approximate equinox/solstice dates). */
export function seasonName(month: number, day: number): 'Winter' | 'Spring' | 'Summer' | 'Fall' {
  const md = month * 100 + day;
  if (md >= 1221 || md < 320) {
    return 'Winter';
  }
  if (md < 621) {
    return 'Spring';
  }
  if (md < 923) {
    return 'Summer';
  }
  return 'Fall';
}

/** The event's name, or "<Season> <year>" of its start date when it has no name. */
export function eventTitle(event: Pick<PhotoEvent, 'name' | 'start'>, timeZone: string): string {
  const name = event.name.trim();
  if (name) {
    return name;
  }
  const { year, month, day } = zonedParts(new Date(event.start), timeZone);
  return `${seasonName(month, day)} ${year}`;
}

/** MM/DD/YYYY of the event's start. */
export function eventDate(event: Pick<PhotoEvent, 'start'>, timeZone: string): string {
  const { year, month, day } = zonedParts(new Date(event.start), timeZone);
  return `${pad(month)}/${pad(day)}/${year}`;
}

/** True when the event's photos span more than one calendar day (it went past midnight). */
export function crossesMidnight(event: Pick<PhotoEvent, 'start' | 'firstPhotoAt' | 'lastPhotoAt'>, timeZone: string): boolean {
  const first = zonedParts(new Date(event.firstPhotoAt ?? event.start), timeZone);
  const last = zonedParts(new Date(event.lastPhotoAt ?? event.firstPhotoAt ?? event.start), timeZone);
  return first.year !== last.year || first.month !== last.month || first.day !== last.day;
}

export function formatDateTime(iso: string, timeZone: string): string {
  return new Intl.DateTimeFormat('en-US', {
    timeZone,
    weekday: 'short',
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    timeZoneName: 'short',
  }).format(new Date(iso));
}

/** Human friendly duration, e.g. "45 min", "5 h 12 min", "2 days 3 h". */
export function formatDuration(startIso: string, endIso: string): string {
  const minutes = Math.max(0, Math.round((Date.parse(endIso) - Date.parse(startIso)) / 60000));
  const days = Math.floor(minutes / 1440);
  const hours = Math.floor((minutes % 1440) / 60);
  const mins = minutes % 60;
  if (days > 0) {
    return [`${days} ${days === 1 ? 'day' : 'days'}`, hours ? `${hours} h` : ''].filter(Boolean).join(' ');
  }
  if (hours > 0) {
    return [`${hours} h`, mins ? `${mins} min` : ''].filter(Boolean).join(' ');
  }
  return `${mins} min`;
}

export function eventTooltip(event: Pick<PhotoEvent, 'start' | 'end'>, timeZone: string): string {
  return [
    `Start: ${formatDateTime(event.start, timeZone)}`,
    `End: ${formatDateTime(event.end, timeZone)}`,
    `Duration: ${formatDuration(event.start, event.end)}`,
  ].join('\n');
}

export interface EventYear<T> {
  year: number;
  events: T[];
}

/** Groups events (already newest first) by the year of their start date, newest year first. */
export function groupByYear<T extends Pick<PhotoEvent, 'start'>>(events: readonly T[], timeZone: string): EventYear<T>[] {
  const years = new Map<number, T[]>();
  for (const event of events) {
    const { year } = zonedParts(new Date(event.start), timeZone);
    years.set(year, [...(years.get(year) ?? []), event]);
  }
  return [...years.entries()].sort(([a], [b]) => b - a).map(([year, list]) => ({ year, events: list }));
}

/** ISO instant -> "YYYY-MM-DDTHH:mm" wall-clock time in the zone (for <input type="datetime-local">). */
export function toZonedInput(iso: string, timeZone: string): string {
  const p = zonedParts(new Date(iso), timeZone);
  return `${p.year}-${pad(p.month)}-${pad(p.day)}T${pad(p.hour)}:${pad(p.minute)}`;
}

/** "YYYY-MM-DDTHH:mm" wall-clock time in the zone -> ISO instant (UTC), or null if invalid. */
export function fromZonedInput(value: string, timeZone: string): string | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value);
  if (!match) {
    return null;
  }
  const [year, month, day, hour, minute] = match.slice(1).map(Number) as [number, number, number, number, number];
  const wallAsUtc = Date.UTC(year, month - 1, day, hour, minute);
  const offset = (instant: number) => {
    const p = zonedParts(new Date(instant), timeZone);
    return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute) - instant;
  };
  let instant = wallAsUtc - offset(wallAsUtc);
  instant = wallAsUtc - offset(instant);
  return Number.isNaN(instant) ? null : new Date(instant).toISOString().replace('.000Z', 'Z');
}
