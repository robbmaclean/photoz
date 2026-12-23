import schema from '../../../../contracts/app-settings.schema.json';
import { AppSettings } from './settings-api';

const fields: Record<keyof AppSettings, true> = {
  adminSessionMinutes: true,
  eventSessionDays: true,
  eventEndHour: true,
  collageWindowSeconds: true,
  newEventPin: true,
  adminPinIsDefault: true,
  photoboothVersion: true,
  photoboothVersions: true,
};

describe('App settings contract', () => {
  it('AppSettings has exactly the schema properties, all required', () => {
    expect(Object.keys(schema.properties).sort()).toEqual(Object.keys(fields).sort());
    expect([...schema.required].sort()).toEqual(Object.keys(fields).sort());
  });
});
