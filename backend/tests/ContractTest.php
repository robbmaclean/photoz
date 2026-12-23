<?php

declare(strict_types=1);

namespace Photoz\Tests;

use JsonSchema\Constraints\Factory;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;
use Photoz\Request;
use PHPUnit\Framework\TestCase;

/**
 * Detects accidental API contract changes by validating real responses
 * against the JSON Schemas in contracts/.
 */
final class ContractTest extends TestCase
{
    use MediaFixtures;
    use BoothFixtures;

    private const CONTRACTS = __DIR__ . '/../../contracts';

    private function adminCookie(): string
    {
        $response = $this->api()->session(new Request('POST', [], '{"pin":"1234","admin":true}', contentType: 'application/json', now: $this->now));
        preg_match('/^photoz_session=([^;]*)/', $response->headers['Set-Cookie'], $m);

        return $m[1];
    }

    public function testPhotoListMatchesSchema(): void
    {
        $this->addImage('a.jpg');
        $this->addImage('b.png', 1_700_000_500, 30, 90);
        $this->api()->listEvents(new Request(now: $this->now));

        $body = $this->api()->listPhotos(new Request('GET', ['event' => '1'], sessionCookie: $this->adminCookie(), now: $this->now))->body;
        $this->assertMatchesSchema('photo-list.schema.json', $body);
    }

    public function testEventListMatchesSchemaForVisitorsAndAdmins(): void
    {
        $this->addImage('a.jpg', 1_700_000_000);
        $this->addImage('b.jpg', 1_700_500_000);

        $this->assertMatchesSchema('event-list.schema.json', $this->api()->listEvents(new Request(now: $this->now))->body);
        $this->assertMatchesSchema('event-list.schema.json', $this->api()->listEvents(new Request(sessionCookie: $this->adminCookie(), now: $this->now))->body);
        $this->assertMatchesSchema('event-list.schema.json', $this->api(['mediaDir' => $this->mediaDir])->listEvents(new Request())->body);
    }

    public function testSessionMatchesSchema(): void
    {
        $this->assertMatchesSchema('session.schema.json', $this->api()->session(new Request())->body);
        $this->assertMatchesSchema('session.schema.json', $this->api()->session(new Request('POST', [], '{"pin":"1234","admin":true}', contentType: 'application/json'))->body);
    }

    public function testAppSettingsMatchSchema(): void
    {
        $cookie = $this->adminCookie();
        $this->assertMatchesSchema('app-settings.schema.json', $this->api()->settings(new Request(sessionCookie: $cookie, now: $this->now))->body);
        $saved = $this->api()->settings(new Request('POST', [], '{"newEventPin":"2468","adminSessionMinutes":30}', $cookie, contentType: 'application/json', now: $this->now));
        $this->assertMatchesSchema('app-settings.schema.json', $saved->body);
    }

    public function testErrorResponsesMatchSchema(): void
    {
        $api = $this->api();
        $this->assertMatchesSchema('error.schema.json', $api->download(new Request('GET', ['photo' => '../x.jpg']))->body);
        $this->assertMatchesSchema('error.schema.json', $api->download(new Request('GET', ['photo' => 'missing.jpg']))->body);
        $this->assertMatchesSchema('error.schema.json', $api->listPhotos(new Request('PUT'))->body);
        $this->assertMatchesSchema('error.schema.json', $api->listPhotos(new Request('GET', ['event' => '7']))->body);
        $this->assertMatchesSchema('error.schema.json', $api->session(new Request('POST', [], '{"pin":"0000","eventId":1}', contentType: 'application/json'))->body);
        $this->assertMatchesSchema('error.schema.json', $api->changeEvent(new Request('POST', [], '{}', contentType: 'application/json'))->body);
    }

    public function testExamplesMatchSchemas(): void
    {
        $this->assertMatchesSchema('photo-list.schema.json', (string) file_get_contents(self::CONTRACTS . '/examples/photo-list.example.json'));
        $this->assertMatchesSchema('event-list.schema.json', (string) file_get_contents(self::CONTRACTS . '/examples/event-list.example.json'));
    }

    public function testSharingAndDeviceResponsesMatchSchemas(): void
    {
        $credential = $this->device();
        $this->upload($credential, ['photo_share_token_hash' => hash('sha256', str_repeat('z', 43))]);
        $admin = $this->adminCookie();

        $this->assertMatchesSchema('share-open.schema.json', $this->call('share', [], null, ['token' => str_repeat('z', 43)])->body);
        $this->assertMatchesSchema('share-issue.schema.json', $this->call('share', [], $admin, ['action' => 'issue', 'type' => 'event', 'eventId' => 1])->body);
        $this->assertMatchesSchema('device-list.schema.json', $this->call('devices', [], $admin)->body);
        $this->assertMatchesSchema('device-list.schema.json', $this->call('devices', [], $admin, ['action' => 'create', 'name' => 'Booth 2'])->body);
        $this->assertMatchesSchema('locate.schema.json', $this->call('locate', ['photo' => 'clicked.jpg'])->body);
        $this->assertMatchesSchema('photo-list.schema.json', $this->call('listPhotos', ['event' => '1'], $admin)->body);
        $this->assertMatchesSchema('error.schema.json', $this->call('share', [], null, ['token' => str_repeat('y', 43)])->body);
    }

    public function testGallerySyncResponsesMatchTheSharedContract(): void
    {
        $credential = $this->device();
        $this->assertMatchesSchema('gallerysync-v1/archive-ack.schema.json', $this->upload($credential, ['photo_share_token_hash' => hash('sha256', 'x')])->body);
        $this->assertMatchesSchema('gallerysync-v1/archive-ack.schema.json', $this->upload($credential, ['file_role' => 'original', 'revision' => 0])->body);
        $id = self::uuid('photo-1');
        $this->assertMatchesSchema('gallerysync-v1/media-status.schema.json', $this->deviceRequest($credential, 'GET', "media/{$id}")->body);
        $this->assertMatchesSchema('gallerysync-v1/event.schema.json', $this->deviceRequest($credential, 'GET', 'events/1/settings')->body);
        $this->assertMatchesSchema('gallerysync-v1/deletion-ack.schema.json', $this->deviceRequest($credential, 'POST', 'deletions', ['operation_id' => self::uuid('op'), 'device_id' => 'booth-1', 'scope' => 'media', 'identifier' => $id])->body);
        $this->assertMatchesSchema('gallerysync-v1/media-status.schema.json', $this->deviceRequest($credential, 'GET', "media/{$id}")->body);
        $this->assertMatchesSchema('gallerysync-v1/deletion-list.schema.json', $this->deviceRequest($credential, 'GET', 'deletions')->body);
        $this->assertMatchesSchema('error.schema.json', $this->upload($credential)->body);
        $this->assertMatchesSchema('error.schema.json', $this->upload('wrong-credential-wrong-credential')->body);

        $metadata = ['device_id' => 'booth-1', 'photobooth_version' => '9.2.2', 'identifier' => $id, 'job_identifier' => $id, 'revision' => 1, 'media_type' => 'image', 'show_in_gallery' => true, 'captured_at' => '2026-12-22T19:30:00Z', 'file_role' => 'processed', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'byte_size' => 1, 'sha256' => str_repeat('a', 64)];
        $this->assertMatchesSchema('gallerysync-v1/media-metadata.schema.json', (string) json_encode($metadata));
    }

    public function testOpenApiDocumentReferencesExistingSchemas(): void
    {
        $yaml = (string) file_get_contents(self::CONTRACTS . '/gallerysync-v1.openapi.yaml');
        preg_match_all('/\$ref:\s*"?([^"\s}#][^"\s},]*)/', $yaml, $m);

        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $ref) {
            $this->assertFileExists(self::CONTRACTS . '/' . $ref);
        }
    }

    private function assertMatchesSchema(string $schemaFile, string $json): void
    {
        $data = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $storage = new SchemaStorage();
        foreach ([...glob(self::CONTRACTS . '/*.schema.json') ?: [], ...glob(self::CONTRACTS . '/gallerysync-v1/*.schema.json') ?: []] as $file) {
            $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
            $storage->addSchema($schema->{'$id'}, $schema);
        }
        $schema = json_decode((string) file_get_contents(self::CONTRACTS . '/' . $schemaFile), false, flags: JSON_THROW_ON_ERROR);

        $validator = new Validator(new Factory($storage));
        $validator->validate($data, $storage->getSchema($schema->{'$id'}));

        $this->assertTrue($validator->isValid(), $schemaFile . ': ' . json_encode($validator->getErrors(), JSON_PRETTY_PRINT));
    }
}
