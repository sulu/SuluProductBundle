<?php

declare(strict_types=1);

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Product\Tests\Functional\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Depends;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Product\UserInterface\Controller\Admin\AttributeController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AttributeController::class)]
class AttributeControllerTest extends SuluTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient(
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        \restore_exception_handler();
    }

    private function createGroup(string $name = 'Test Group'): string
    {
        $this->client->request(
            'POST',
            '/admin/api/attribute-groups.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'name' => $name, 'description' => null, 'attributes' => []]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);

        return $id;
    }

    public function testGetEmptyList(): void
    {
        self::purgeDatabase();

        $this->client->request('GET', '/admin/api/attributes.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
    }

    public function testGetListIncludesAuditFields(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => 'color', 'name' => 'Color', 'type' => 'text_single_line', 'group' => $groupId]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/attributes.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        /** @var array{_embedded: array{attributes: list<array<string, mixed>>}} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $item = $data['_embedded']['attributes'][0];

        $this->assertArrayHasKey('created', $item);
        $this->assertNotNull($item['created']);
        $this->assertArrayHasKey('changed', $item);
        $this->assertNotNull($item['changed']);
    }

    public function testGetListFiltersByAttributeGroup(): void
    {
        self::purgeDatabase();
        $groupAId = $this->createGroup('Group A');
        $groupBId = $this->createGroup('Group B');

        foreach (['attr-a1', 'attr-a2'] as $key) {
            $this->client->request(
                'POST',
                '/admin/api/attributes.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'key' => $key, 'name' => $key, 'type' => 'text_single_line', 'group' => $groupAId]) ?: null,
            );
            $this->assertHttpStatusCode(201, $this->client->getResponse());
        }

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => 'attr-b1', 'name' => 'attr-b1', 'type' => 'text_single_line', 'group' => $groupBId]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request('GET', '/admin/api/attributes.json?locale=en&group=' . $groupAId);
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        /** @var array{_embedded: array{attributes: list<array{key: string}>}} $data */
        $keys = \array_column($data['_embedded']['attributes'], 'key');
        \sort($keys);
        $this->assertSame(['attr-a1', 'attr-a2'], $keys);
    }

    /** The list XML declares a selection filter on the group, so the admin and the overlay can narrow by it. */
    public function testGetListFiltersByGroupFilterParameter(): void
    {
        self::purgeDatabase();
        $groupAId = $this->createGroup('Group A');
        $groupBId = $this->createGroup('Group B');
        $groupCId = $this->createGroup('Group C');

        foreach ([['attr-a', $groupAId], ['attr-b', $groupBId], ['attr-c', $groupCId]] as [$key, $group]) {
            $this->client->request(
                'POST',
                '/admin/api/attributes.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'key' => $key, 'name' => $key, 'type' => 'text_single_line', 'group' => $group]) ?: null,
            );
            $this->assertHttpStatusCode(201, $this->client->getResponse());
        }

        $this->client->request(
            'GET',
            '/admin/api/attributes.json?locale=en&filter[group]=' . $groupAId . ',' . $groupCId,
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        /** @var array{_embedded: array{attributes: list<array{key: string}>}} $data */
        $keys = \array_column($data['_embedded']['attributes'], 'key');
        \sort($keys);
        $this->assertSame(['attr-a', 'attr-c'], $keys);
    }

    public function testGetListSortsByGroupNameThenPosition(): void
    {
        self::purgeDatabase();
        $techno = $this->createGroup('Techno');
        $general = $this->createGroup('Attributes');

        // Positions count per group, so created interleaved they overlap across groups.
        foreach ([['techno-a', $techno], ['attr-a', $general], ['techno-b', $techno], ['attr-b', $general]] as [$key, $group]) {
            $this->client->request(
                'POST',
                '/admin/api/attributes.json?locale=en',
                [],
                [],
                [],
                \json_encode(['locale' => 'en', 'key' => $key, 'name' => $key, 'type' => 'text_single_line', 'group' => $group]) ?: null,
            );
            $this->assertHttpStatusCode(201, $this->client->getResponse());
        }

        $this->client->request('GET', '/admin/api/attributes.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);
        /** @var array{_embedded: array{attributes: list<array{key: string}>}} $data */
        $this->assertSame(
            ['attr-a', 'attr-b', 'techno-a', 'techno-b'],
            \array_column($data['_embedded']['attributes'], 'key'),
        );
    }

    public function testListAlwaysReturnsGroupFieldsAndPosition(): void
    {
        // The "product_family_attributes" field groups the rows by these, and the admin's list
        // requests only visible columns, so the controller adds them regardless of "fields".
        self::purgeDatabase();
        $groupId = $this->createGroup('Group For Fields');

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'probe',
                'name' => 'Probe',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $postData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request(
            'GET',
            '/admin/api/attributes.json?locale=en&ids=' . $id . '&fields=id,name',
        );
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        /** @var array{_embedded: array{attributes: list<array<string, mixed>>}} $data */
        $data = \json_decode((string) $response->getContent(), true);
        $item = $data['_embedded']['attributes'][0];

        $this->assertSame($id, $item['id']);
        $this->assertSame('Probe', $item['name']);
        $this->assertSame($groupId, $item['group']);
        $this->assertSame('Group For Fields', $item['groupName']);
        $this->assertSame(0, $item['position']);

        // groupName is a visible, sortable column in the list and the selection overlay.
        $this->client->request('GET', '/admin/api/attributes.json?locale=en&sortBy=groupName&sortOrder=asc');
        $this->assertHttpStatusCode(200, $this->client->getResponse());
    }

    public function testPost(): string
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'color',
                'name' => 'Color',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(201, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $id = $data['id'];
        $this->assertIsString($id);
        $this->assertNotEmpty($id);

        return $id;
    }

    #[Depends('testPost')]
    public function testGet(string $id): string
    {
        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('color', $data['key']);

        return $id;
    }

    #[Depends('testGet')]
    public function testPut(string $id): string
    {
        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'colour',
                'name' => 'Colour',
                'type' => 'text_single_line',
                'position' => 0,
            ]) ?: null,
        );

        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('colour', $data['key']);

        return $id;
    }

    #[Depends('testPut')]
    public function testDelete(string $id): void
    {
        $this->client->request('DELETE', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(204, $response);
    }

    public function testGetSerializesOptions(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'size',
                'name' => 'Size',
                'type' => 'option_single',
                'group' => $groupId,
                'options' => [
                    ['key' => 'small', 'name' => 'Small'],
                    ['key' => 'large', 'name' => 'Large'],
                ],
            ]) ?: null,
        );
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        /** @var array{options: list<array{id: string, type: string, key: string, name: string}>} $data */
        $this->assertCount(2, $data['options']);
        $this->assertTrue(Uuid::isValid($data['options'][0]['id']));
        $this->assertSame('option', $data['options'][0]['type']);
        $this->assertSame('small', $data['options'][0]['key']);
        $this->assertSame('Small', $data['options'][0]['name']);
    }

    public function testPutSwapsOptionKeys(): void
    {
        self::purgeDatabase();
        $id = $this->createOptionsAttribute(['red' => 'Red', 'blue' => 'Blue']);
        $options = $this->getOptions($id);

        $this->putOptions($id, [
            ['id' => $options[0]['id'], 'key' => 'blue', 'name' => 'Red'],
            ['id' => $options[1]['id'], 'key' => 'red', 'name' => 'Blue'],
        ]);
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $swapped = $this->getOptions($id);
        $this->assertSame($options[0]['id'], $swapped[0]['id']);
        $this->assertSame('blue', $swapped[0]['key']);
        $this->assertSame($options[1]['id'], $swapped[1]['id']);
        $this->assertSame('red', $swapped[1]['key']);
    }

    public function testPutRejectsDuplicateOptionKeys(): void
    {
        self::purgeDatabase();
        $id = $this->createOptionsAttribute(['red' => 'Red']);

        $this->putOptions($id, [
            ['key' => 'red', 'name' => 'Red'],
            ['key' => 'red', 'name' => 'Another red'],
        ]);

        $this->assertHttpStatusCode(409, $this->client->getResponse());
    }

    public function testPostRejectsDuplicateOptionKeys(): void
    {
        self::purgeDatabase();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'color',
                'name' => 'Color',
                'type' => 'option_single',
                'group' => $this->createGroup(),
                'options' => [
                    ['key' => 'red', 'name' => 'Red'],
                    ['key' => 'red', 'name' => 'Another red'],
                ],
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(409, $response);

        /** @var array{detail: string} $data */
        $data = \json_decode((string) $response->getContent(), true);
        $this->assertSame('The option key "red" is used more than once.', $data['detail']);
    }

    /**
     * @param array<string, string> $options
     */
    private function createOptionsAttribute(array $options): string
    {
        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'color',
                'name' => 'Color',
                'type' => 'option_single',
                'group' => $this->createGroup(),
                'options' => \array_map(
                    static fn (string $key, string $name): array => ['key' => $key, 'name' => $name],
                    \array_keys($options),
                    $options,
                ),
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        /** @var array{id: string} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return $data['id'];
    }

    /**
     * @return list<array{id: string, key: string, name: string}>
     */
    private function getOptions(string $id): array
    {
        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        /** @var array{options: list<array{id: string, key: string, name: string}>} $data */
        $data = \json_decode((string) $this->client->getResponse()->getContent(), true);

        return $data['options'];
    }

    /**
     * @param list<array{id?: string, key: string, name: string}> $options
     */
    private function putOptions(string $id, array $options): void
    {
        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'color',
                'name' => 'Color',
                'type' => 'option_single',
                'options' => $options,
            ]) ?: null,
        );
    }

    public function testDerivesMeasurementFamilyFromStoredUnitAndDoesNotPersistIt(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'weight',
                'name' => 'Weight',
                'type' => 'number',
                'group' => $groupId,
                'measurementFamily' => 'weight',
                'config' => ['unit' => 'KILOGRAM'],
            ]) ?: null,
        );
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);

        $this->assertSame('weight', $data['measurementFamily']);

        $config = $data['config'];
        $this->assertIsArray($config);
        $this->assertSame('KILOGRAM', $config['unit']);
        $this->assertArrayNotHasKey('measurementFamily', $config);
    }

    public function testMeasurementFamilyIsNullWhenNoUnitStored(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'note',
                'name' => 'Note',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $postData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertNull($data['measurementFamily']);
    }

    public function testPersistsFormatInConfig(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'insulation-resistance',
                'name' => 'Insulation resistance',
                'type' => 'number',
                'group' => $groupId,
                'config' => ['displayFormat' => '> %value% GΩ'],
            ]) ?: null,
        );
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);

        $config = $data['config'];
        $this->assertIsArray($config);
        $this->assertSame('> %value% GΩ', $config['displayFormat']);
    }

    public function testFilterableRoundTripsAndIsRejectedForText(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        foreach (['number' => true, 'text' => false] as $type => $expected) {
            $this->client->request(
                'POST',
                '/admin/api/attributes.json?locale=en',
                [],
                [],
                [],
                \json_encode([
                    'locale' => 'en',
                    'key' => 'filterable-' . $type,
                    'name' => 'Filterable ' . $type,
                    'type' => $type,
                    'group' => $groupId,
                    'filterable' => true,
                ]) ?: null,
            );
            $postResponse = $this->client->getResponse();
            $this->assertHttpStatusCode(201, $postResponse);
            $postData = \json_decode((string) $postResponse->getContent(), true);
            $this->assertIsArray($postData);
            $id = $postData['id'];
            $this->assertIsString($id);

            $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
            $response = $this->client->getResponse();
            $this->assertHttpStatusCode(200, $response);

            $data = \json_decode((string) $response->getContent(), true);
            $this->assertIsArray($data);
            $this->assertSame($expected, $data['filterable']);
        }
    }

    public function testFilterableCanBeSwitchedOnForAnExistingNumberButNotText(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        foreach (['number' => true, 'text' => false] as $type => $expected) {
            $this->client->request(
                'POST',
                '/admin/api/attributes.json?locale=en',
                [],
                [],
                [],
                \json_encode([
                    'locale' => 'en',
                    'key' => 'switched-' . $type,
                    'name' => 'Switched ' . $type,
                    'type' => $type,
                    'group' => $groupId,
                ]) ?: null,
            );
            $postResponse = $this->client->getResponse();
            $this->assertHttpStatusCode(201, $postResponse);
            $postData = \json_decode((string) $postResponse->getContent(), true);
            $this->assertIsArray($postData);
            $this->assertFalse($postData['filterable']);
            $id = $postData['id'];
            $this->assertIsString($id);

            $this->client->request(
                'PUT',
                '/admin/api/attributes/' . $id . '.json?locale=en',
                [],
                [],
                [],
                \json_encode([
                    'locale' => 'en',
                    'key' => 'switched-' . $type,
                    'name' => 'Switched ' . $type,
                    'type' => $type,
                    'group' => $groupId,
                    'filterable' => true,
                ]) ?: null,
            );
            $this->assertHttpStatusCode(200, $this->client->getResponse());

            $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
            $response = $this->client->getResponse();
            $this->assertHttpStatusCode(200, $response);

            $data = \json_decode((string) $response->getContent(), true);
            $this->assertIsArray($data);
            $this->assertSame($expected, $data['filterable']);
        }
    }

    public function testMultiOptionsAttributeKeepsItsOptionsAndIsFilterable(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $payload = [
            'locale' => 'en',
            'key' => 'colours',
            'name' => 'Colours',
            'type' => 'option_multi',
            'group' => $groupId,
            'filterable' => true,
            'options' => [
                ['key' => 'red', 'name' => 'Red'],
                ['key' => 'blue', 'name' => 'Blue'],
            ],
        ];

        $this->client->request('POST', '/admin/api/attributes.json?locale=en', [], [], [], \json_encode($payload) ?: null);
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);
        $this->assertTrue($postData['filterable']);

        $options = $this->assertMultiOptionsAttribute($id, true, [['red', 'Red'], ['blue', 'Blue']]);

        $payload['filterable'] = false;
        $payload['options'] = [
            ['id' => $options[0]['id'], 'key' => 'red', 'name' => 'Red'],
            ['id' => $options[1]['id'], 'key' => 'blue', 'name' => 'Navy'],
            ['key' => 'green', 'name' => 'Green'],
        ];
        $this->client->request('PUT', '/admin/api/attributes/' . $id . '.json?locale=en', [], [], [], \json_encode($payload) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertMultiOptionsAttribute($id, false, [['red', 'Red'], ['blue', 'Navy'], ['green', 'Green']]);
    }

    /**
     * @param list<array{string, string}> $expectedOptions key and name of each option
     *
     * @return list<array{id: string, key: string, name: string}>
     */
    private function assertMultiOptionsAttribute(string $id, bool $expectedFilterable, array $expectedOptions): array
    {
        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('option_multi', $data['type']);
        $this->assertSame($expectedFilterable, $data['filterable']);
        /** @var array{options: list<array{id: string, key: string, name: string}>} $data */
        $this->assertSame(
            $expectedOptions,
            \array_map(static fn (array $option): array => [$option['key'], $option['name']], $data['options']),
        );

        return $data['options'];
    }

    public function testRangeAttributeRoundTripsItsConfigAndIsNeverFilterable(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $payload = [
            'locale' => 'en',
            'key' => 'temperature',
            'name' => 'Temperature',
            'type' => 'number_range',
            'group' => $groupId,
            'filterable' => true,
            'config' => ['unit' => 'CELSIUS', 'min' => -50, 'max' => 150, 'displayFormat' => '%from% to %to% %unit%'],
        ];

        $this->client->request('POST', '/admin/api/attributes.json?locale=en', [], [], [], \json_encode($payload) ?: null);
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->assertRangeAttribute($id, 'Temperature', ['unit' => 'CELSIUS', 'min' => -50, 'max' => 150, 'displayFormat' => '%from% to %to% %unit%']);

        $payload['name'] = 'Operating temperature';
        $payload['config'] = ['unit' => 'CELSIUS', 'min' => 0, 'max' => 100, 'step' => 0.5];
        $this->client->request('PUT', '/admin/api/attributes/' . $id . '.json?locale=en', [], [], [], \json_encode($payload) ?: null);
        $this->assertHttpStatusCode(200, $this->client->getResponse());

        $this->assertRangeAttribute($id, 'Operating temperature', ['unit' => 'CELSIUS', 'min' => 0, 'max' => 100, 'step' => 0.5]);
    }

    /**
     * @param array<string, mixed> $expectedConfig
     */
    private function assertRangeAttribute(string $id, string $expectedName, array $expectedConfig): void
    {
        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=en');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $this->assertSame('number_range', $data['type']);
        $this->assertSame($expectedName, $data['name']);
        $this->assertSame('temperature', $data['measurementFamily']);
        $this->assertFalse($data['filterable'], 'A range has no filter field.');
        $this->assertEquals($expectedConfig, $data['config']);
    }

    public function testRejectsAKeyThatIsANumberOnCreateAndUpdate(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => '10', 'name' => 'Size', 'type' => 'number', 'group' => $groupId]) ?: null,
        );
        $this->assertHttpStatusCode(400, $this->client->getResponse());

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => 'size', 'name' => 'Size', 'type' => 'number', 'group' => $groupId]) ?: null,
        );
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        /** @var array{id: string} $created */
        $created = \json_decode((string) $postResponse->getContent(), true);
        $uuid = $created['id'];

        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $uuid . '.json?locale=en',
            [],
            [],
            [],
            \json_encode(['locale' => 'en', 'key' => '10', 'name' => 'Size', 'type' => 'number']) ?: null,
        );
        $this->assertHttpStatusCode(400, $this->client->getResponse());
    }

    public function testRejectsADateDisplayFormatThatRendersNoDateOnCreateAndUpdate(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'released',
                'name' => 'Released',
                'type' => 'date',
                'group' => $groupId,
                'config' => ['displayFormat' => 'Released MMMM yyyy'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(400, $this->client->getResponse());

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'released',
                'name' => 'Released',
                'type' => 'date',
                'group' => $groupId,
            ]) ?: null,
        );
        $postResponse = $this->client->getResponse();
        $this->assertHttpStatusCode(201, $postResponse);
        $postData = \json_decode((string) $postResponse->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $id . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'released',
                'name' => 'Released',
                'type' => 'date',
                'group' => $groupId,
                'config' => ['displayFormat' => 'Released MMMM yyyy'],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(400, $this->client->getResponse());
    }

    public function testGetNotFound(): void
    {
        $this->client->request('GET', '/admin/api/attributes/non-existent-uuid.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(404, $response);
    }

    public function testPutNotFound(): void
    {
        $this->client->request(
            'PUT',
            '/admin/api/attributes/non-existent-uuid.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'color',
                'name' => 'Color',
                'type' => 'text_single_line',
                'position' => 0,
            ]) ?: null,
        );

        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(404, $response);
    }

    public function testDeleteNotFound(): void
    {
        $this->client->request('DELETE', '/admin/api/attributes/non-existent-uuid.json?locale=en');
        $response = $this->client->getResponse();

        $this->assertHttpStatusCode(404, $response);
    }

    public function testPostDuplicate(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'post-dup-unique',
                'name' => 'Post Dup Unique',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'post-dup-unique',
                'name' => 'Post Dup Unique Duplicate',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(409, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $detail = $data['detail'];
        $this->assertIsString($detail);
        $this->assertStringContainsString('post-dup-unique', $detail);
    }

    public function testPutDuplicate(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'put-dup-first',
                'name' => 'Put Dup First',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'put-dup-second',
                'name' => 'Put Dup Second',
                'type' => 'text_single_line',
                'group' => $groupId,
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $secondData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($secondData);
        $secondId = $secondData['id'];
        $this->assertIsString($secondId);

        $this->client->request(
            'PUT',
            '/admin/api/attributes/' . $secondId . '.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'put-dup-first',
                'name' => 'Put Dup First Duplicate',
                'type' => 'text_single_line',
                'position' => 0,
            ]) ?: null,
        );

        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(409, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        $detail = $data['detail'];
        $this->assertIsString($detail);
        $this->assertStringContainsString('put-dup-first', $detail);
    }

    public function testGetFallsBackToDefaultLocaleForTranslation(): void
    {
        self::purgeDatabase();
        $groupId = $this->createGroup();

        $this->client->request(
            'POST',
            '/admin/api/attributes.json?locale=en',
            [],
            [],
            [],
            \json_encode([
                'locale' => 'en',
                'key' => 'weight',
                'name' => 'Weight',
                'type' => 'option_single',
                'group' => $groupId,
                'options' => [
                    ['key' => 'heavy', 'name' => 'Heavy'],
                ],
            ]) ?: null,
        );
        $this->assertHttpStatusCode(201, $this->client->getResponse());
        $postData = \json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($postData);
        $id = $postData['id'];
        $this->assertIsString($id);

        // Fetch in a locale with no translation → falls back to defaultLocale ('en')
        $this->client->request('GET', '/admin/api/attributes/' . $id . '.json?locale=fr');
        $response = $this->client->getResponse();
        $this->assertHttpStatusCode(200, $response);

        $data = \json_decode((string) $response->getContent(), true);
        $this->assertIsArray($data);
        // Attribute name falls back to English
        $this->assertSame('Weight', $data['name']);
        // Option name also falls back to English
        $options = $data['options'];
        $this->assertIsArray($options);
        $this->assertCount(1, $options);
        $this->assertIsArray($options[0]);
        $this->assertSame('Heavy', $options[0]['name']);
    }
}
