<?php

declare(strict_types=1);

namespace Photoz\Tests;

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

    private function assertMatchesSchema(string $schemaFile, string $json): void
    {
        $data = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $schema = json_decode((string) file_get_contents(self::CONTRACTS . '/' . $schemaFile), false, flags: JSON_THROW_ON_ERROR);

        $validator = new Validator();
        $validator->validate($data, $schema);

        $this->assertTrue($validator->isValid(), $schemaFile . ': ' . json_encode($validator->getErrors(), JSON_PRETTY_PRINT));
    }
}
