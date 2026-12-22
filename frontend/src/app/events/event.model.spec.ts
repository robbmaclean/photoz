import eventSchema from '../../../../contracts/event-list.schema.json';
import sessionSchema from '../../../../contracts/session.schema.json';
import example from '../../../../contracts/examples/event-list.example.json';
import { EventListResponse, PhotoEvent, SessionResponse } from './event.model';

/** Guards against the TypeScript models drifting from contracts/event-list.schema.json and session.schema.json. */
const eventFields: Record<keyof PhotoEvent, true> = {
  id: true,
  name: true,
  start: true,
  end: true,
  photoCount: true,
  firstPhotoAt: true,
  lastPhotoAt: true,
  unlocked: true,
  open: true,
  pin: true,
};
const listFields: Record<keyof EventListResponse, true> = { activeEventId: true, admin: true, adminExpiresAt: true, unlockedEventIds: true, unassignedPhotoCount: true, events: true };
const sessionFields: Record<keyof SessionResponse, true> = { admin: true, unlockedEventIds: true };

describe('Event API contract', () => {
  it('PhotoEvent has exactly the schema properties; only pin is optional', () => {
    const schema = eventSchema.$defs.Event;
    expect(Object.keys(schema.properties).sort()).toEqual(Object.keys(eventFields).sort());
    expect([...schema.required].sort()).toEqual(Object.keys(eventFields).filter((k) => k !== 'pin').sort());
  });

  it('list and session responses match their schemas', () => {
    expect(Object.keys(eventSchema.properties).sort()).toEqual(Object.keys(listFields).sort());
    expect(Object.keys(sessionSchema.properties).sort()).toEqual(Object.keys(sessionFields).sort());
  });

  it('the documented example is a valid EventListResponse', () => {
    const response = example as EventListResponse;
    expect(response.events.every((e) => Object.keys(e).every((k) => k in eventFields))).toBe(true);
  });
});
