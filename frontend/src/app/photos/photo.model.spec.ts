import schema from '../../../../contracts/photo-list.schema.json';
import errorSchema from '../../../../contracts/error.schema.json';
import example from '../../../../contracts/examples/photo-list.example.json';
import { ApiErrorResponse, Photo, PhotoFile, PhotoListResponse } from './photo.model';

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
  source: true,
  mediaType: true,
  revisionNumber: true,
  revisions: true,
  cameraOriginals: true,
};
const fileFields: Record<keyof PhotoFile, true> = {
  revision: true,
  role: true,
  filename: true,
  url: true,
  downloadUrl: true,
  thumbnailUrl: true,
  width: true,
  height: true,
  size: true,
  contentType: true,
};
const listFields: Record<keyof PhotoListResponse, true> = { photos: true, restricted: true };
const contentTypes: Record<Photo['contentType'], true> = { 'image/jpeg': true, 'image/png': true, 'image/gif': true };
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
  token_not_found: true,
  token_revoked: true,
  sharing_disabled: true,
  private_event: true,
  device_not_found: true,
  unauthorized: true,
  rate_limited: true,
  not_found: true,
  unsupported_version: true,
  invalid_metadata: true,
  unsupported_media_type: true,
  device_mismatch: true,
  payload_too_large: true,
  upload_incomplete: true,
  integrity_mismatch: true,
  invalid_image: true,
  content_type_mismatch: true,
  identifier_conflict: true,
  revision_conflict: true,
  deleted: true,
  archive_unavailable: true,
  media_not_found: true,
  operation_conflict: true,
  invalid_cursor: true,
};

describe('API contract', () => {
  const photoSchema = schema.$defs.Photo;

  it('Photo and PhotoFile interfaces have exactly the schema properties, all required', () => {
    const fields = Object.keys(photoFields).sort();
    expect(Object.keys(photoSchema.properties).sort()).toEqual(fields);
    expect([...photoSchema.required].sort()).toEqual(fields);
    expect(Object.keys(schema.$defs.PhotoFile.properties).sort()).toEqual(Object.keys(fileFields).sort());
    expect(Object.keys(schema.properties).sort()).toEqual(Object.keys(listFields).sort());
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
      for (const file of [...photo.revisions, ...photo.cameraOriginals]) {
        expect(Object.keys(file).sort()).toEqual(Object.keys(fileFields).sort());
      }
    }
  });
});