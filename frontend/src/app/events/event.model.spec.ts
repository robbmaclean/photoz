import eventSchema from '../../../../contracts/event-list.schema.json';
import sessionSchema from '../../../../contracts/session.schema.json';
import locateSchema from '../../../../contracts/locate.schema.json';
import example from '../../../../contracts/examples/event-list.example.json';
import { EventAccess, EventListResponse, EventVisibility, LocateResponse, PhotoEvent, SessionResponse } from './event.model';

/** Guards against the TypeScript models drifting from contracts/event-list.schema.json and session.schema.json. */
const eventFields: Record<keyof PhotoEvent, true> = {
  id: true,
  name: true,
  slug: true,
  slugs: true,
  start: true,
  end: true,
  photoCount: true,
  firstPhotoAt: true,
  lastPhotoAt: true,
  unlocked: true,
  visibility: true,
  sharing: true,
  access: true,
  pin: true,
};
const optional = ['pin', 'slugs'];
const accessLevels: Record<EventAccess, true> = { admin: true, open: true, pin: true, share: true, photo: true, none: true };
const visibilities: Record<EventVisibility, true> = { public: true, pin: true, private: true };
const listFields: Record<keyof EventListResponse, true> = { activeEventId: true, admin: true, adminExpiresAt: true, unlockedEventIds: true, unassignedPhotoCount: true, events: true };
const sessionFields: Record<keyof SessionResponse, true> = { admin: true, unlockedEventIds: true };
const locateFields: Record<keyof LocateResponse, true> = { eventId: true, slug: true, photoId: true };

describe('Event API contract', () => {
  it('PhotoEvent has exactly the schema properties; only pin and slugs are optional', () => {
    const schema = eventSchema.$defs.Event;
    expect(Object.keys(schema.properties).sort()).toEqual(Object.keys(eventFields).sort());
    expect([...schema.required].sort()).toEqual(Object.keys(eventFields).filter((k) => !optional.includes(k)).sort());
    expect([...schema.properties.access.enum].sort()).toEqual(Object.keys(accessLevels).sort());
    expect([...schema.properties.visibility.enum].sort()).toEqual(Object.keys(visibilities).sort());
  });

  it('list, session and locate responses match their schemas', () => {
    expect(Object.keys(eventSchema.properties).sort()).toEqual(Object.keys(listFields).sort());
    expect(Object.keys(sessionSchema.properties).sort()).toEqual(Object.keys(sessionFields).sort());
    expect(Object.keys(locateSchema.properties).sort()).toEqual(Object.keys(locateFields).sort());
  });

  it('the documented example is a valid EventListResponse', () => {
    const response = example as EventListResponse;
    expect(response.events.every((e) => Object.keys(e).every((k) => k in eventFields))).toBe(true);
  });
});