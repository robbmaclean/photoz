import { TestBed } from '@angular/core/testing';
import { EventApi } from './event-api';
import { EventListResponse } from './event.model';
import { EventStore } from './event-store';

describe('EventStore', () => {
  const list = (admin: boolean): EventListResponse => ({ activeEventId: 1, admin, adminExpiresAt: null, unlockedEventIds: [], unassignedPhotoCount: 0, events: [] });

  it('applies the newest response even if an older request finishes later (e.g. right after a PIN unlock)', async () => {
    let finishOld: (value: EventListResponse) => void = () => undefined;
    const fetchEvents = vi
      .fn<() => Promise<EventListResponse>>()
      .mockImplementationOnce(() => new Promise((resolve) => (finishOld = resolve)))
      .mockResolvedValueOnce(list(true));
    TestBed.configureTestingModule({ providers: [{ provide: EventApi, useValue: { fetchEvents } }] });
    const store = TestBed.inject(EventStore);

    const stale = store.load();
    await store.load();
    finishOld(list(false));
    await stale;

    expect(fetchEvents).toHaveBeenCalledTimes(2);
    expect(store.admin()).toBe(true);
  });
});
