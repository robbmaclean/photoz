import {
  crossesMidnight,
  eventDate,
  eventTitle,
  eventTooltip,
  formatDuration,
  fromZonedInput,
  groupByYear,
  seasonName,
  toZonedInput,
} from './event-format';

const TZ = 'America/Los_Angeles';

describe('event formatting', () => {
  it('names seasons by astronomical dates', () => {
    expect(seasonName(3, 19)).toBe('Winter');
    expect(seasonName(3, 20)).toBe('Spring');
    expect(seasonName(6, 21)).toBe('Summer');
    expect(seasonName(9, 23)).toBe('Fall');
    expect(seasonName(12, 20)).toBe('Fall');
    expect(seasonName(12, 21)).toBe('Winter');
    expect(seasonName(1, 5)).toBe('Winter');
  });

  it('uses the name when set, otherwise "<Season> <year>" in the event time zone', () => {
    expect(eventTitle({ name: ' Smith wedding ', start: '2026-12-13T03:00:00Z' }, TZ)).toBe('Smith wedding');
    expect(eventTitle({ name: '', start: '2026-10-13T03:00:00Z' }, TZ)).toBe('Fall 2026');
    // 7pm Dec 31 in LA is already Jan 1 in UTC: still Winter 2026.
    expect(eventTitle({ name: '', start: '2027-01-01T03:00:00Z' }, TZ)).toBe('Winter 2026');
  });

  it('formats the start date as MM/DD/YYYY in the event time zone', () => {
    expect(eventDate({ start: '2026-12-13T03:00:00Z' }, TZ)).toBe('12/12/2026');
  });

  it('detects events whose photos went past midnight', () => {
    const base = { start: '2026-12-13T03:00:00Z' };
    expect(crossesMidnight({ ...base, firstPhotoAt: '2026-12-13T03:00:00Z', lastPhotoAt: '2026-12-13T09:30:00Z' }, TZ)).toBe(true);
    expect(crossesMidnight({ ...base, firstPhotoAt: '2026-12-13T03:00:00Z', lastPhotoAt: '2026-12-13T07:59:00Z' }, TZ)).toBe(false);
    expect(crossesMidnight({ ...base, firstPhotoAt: null, lastPhotoAt: null }, TZ)).toBe(false);
  });

  it('formats durations for people', () => {
    expect(formatDuration('2026-12-13T03:00:00Z', '2026-12-13T03:45:00Z')).toBe('45 min');
    expect(formatDuration('2026-12-13T03:00:00Z', '2026-12-13T08:12:00Z')).toBe('5 h 12 min');
    expect(formatDuration('2026-12-13T03:00:00Z', '2026-12-13T06:00:00Z')).toBe('3 h');
    expect(formatDuration('2026-12-13T03:00:00Z', '2026-12-15T06:00:00Z')).toBe('2 days 3 h');
  });

  it('builds a tooltip with start, end and duration', () => {
    const tooltip = eventTooltip({ start: '2026-12-13T03:00:00Z', end: '2026-12-13T08:12:00Z' }, TZ);
    expect(tooltip).toContain('Start: Sat, Dec 12, 2026, 7:00 PM PST');
    expect(tooltip).toContain('End: Sun, Dec 13, 2026, 12:12 AM PST');
    expect(tooltip).toContain('Duration: 5 h 12 min');
  });

  it('groups events by year, newest year first, keeping order', () => {
    const events = [{ start: '2026-12-13T03:00:00Z' }, { start: '2026-12-04T03:00:00Z' }, { start: '2025-08-22T03:00:00Z' }];
    expect(groupByYear(events, TZ).map((g) => [g.year, g.events.length])).toEqual([
      [2026, 2],
      [2025, 1],
    ]);
  });

  it('converts to and from datetime-local values in the event time zone (incl. DST)', () => {
    expect(toZonedInput('2026-12-13T03:00:00Z', TZ)).toBe('2026-12-12T19:00');
    expect(fromZonedInput('2026-12-12T19:00', TZ)).toBe('2026-12-13T03:00:00Z');
    expect(fromZonedInput('2026-07-04T21:30', TZ)).toBe('2026-07-05T04:30:00Z');
    expect(fromZonedInput('not a date', TZ)).toBeNull();
  });
});
