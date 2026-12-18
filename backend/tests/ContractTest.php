<?php

declare(strict_types=1);

namespace Photoz\Tests;

use JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Detects accidental API contract changes by validating real responses
 * against the JSON Schemas in contracts/.
 */
final class ContractTest extends TestCase
{
    use MediaFixtures;

    private const CONTRACTS = __DIR__ . '/../../contracts';

    public function testPhotoListMatchesSchema(): void
    {
        $this->addImage('a.jpg');
        $this->addImage('b.png', 1_700_000_500, 30, 90);

        $this->assertMatchesSchema('photo-list.schema.json', $this->api()->listPhotos('GET', null)->body);
    }

    public function testEmptyPhotoListMatchesSchema(): void
    {
        $this->assertMatchesSchema('photo-list.schema.json', $this->api()->listPhotos('GET', null)->body);
    }

    public function testErrorResponsesMatchSchema(): void
    {
        $this->assertMatchesSchema('error.schema.json', $this->api()->download('GET', '../x.jpg')->body);
        $this->assertMatchesSchema('error.schema.json', $this->api()->download('GET', 'missing.jpg')->body);
        $this->assertMatchesSchema('error.schema.json', $this->api()->listPhotos('PUT', null)->body);
    }

    public function testExampleMatchesSchema(): void
    {
        $this->assertMatchesSchema('photo-list.schema.json', (string) file_get_contents(self::CONTRACTS . '/examples/photo-list.example.json'));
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
