import schema from '../../../../contracts/photo-list.schema.json';
import errorSchema from '../../../../contracts/error.schema.json';
import example from '../../../../contracts/examples/photo-list.example.json';
import { ApiErrorResponse, Photo, PhotoListResponse } from './photo.model';

/**
 * Guards against the TypeScript models drifting from contracts/*.schema.json.
 * The objects below must list every interface field (enforced by the compiler).
 */
const photoFields: Record<keyof Photo, true> = {
  id: true,
  filename: true,
  url: true,
  downloadUrl: true,
  thumbnailUrl: true,
  takenAt: true,
  size: true,
  width: true,
  height: true,
  contentType: true,
  revision: true,
  originalIds: true,
  collageId: true,
};
const contentTypes: Record<Photo['contentType'], true> = { 'image/jpeg': true, 'image/png': true };
const errorCodes: Record<ApiErrorResponse['error']['code'], true> = {
  invalid_photo: true,
  photo_not_found: true,
  invalid_request: true,
  event_not_found: true,
  locked: true,
  wrong_pin: true,
  too_many_attempts: true,
  forbidden: true,
  method_not_allowed: true,
  media_unavailable: true,
  internal_error: true,
};

describe('API contract', () => {
  const photoSchema = schema.$defs.Photo;

  it('Photo interface has exactly the schema properties, all required', () => {
    const fields = Object.keys(photoFields).sort();
    expect(Object.keys(photoSchema.properties).sort()).toEqual(fields);
    expect([...photoSchema.required].sort()).toEqual(fields);
  });

  it('enumerations match the schema', () => {
    expect([...photoSchema.properties.contentType.enum].sort()).toEqual(Object.keys(contentTypes).sort());
    expect([...errorSchema.properties.error.properties.code.enum].sort()).toEqual(Object.keys(errorCodes).sort());
  });

  it('the documented example is a valid PhotoListResponse', () => {
    const response: PhotoListResponse = example as PhotoListResponse;
    for (const photo of response.photos) {
      expect(Object.keys(photo).sort()).toEqual(Object.keys(photoFields).sort());
      expect(Number.isNaN(Date.parse(photo.takenAt))).toBe(false);
    }
  });
});
