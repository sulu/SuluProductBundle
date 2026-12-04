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
use PHPUnit\Framework\Attributes\DataProvider;
use Sulu\Bundle\ActivityBundle\Domain\Model\ActivityInterface;
use Sulu\Bundle\ContactBundle\Entity\Contact;
use Sulu\Bundle\SecurityBundle\Entity\Permission;
use Sulu\Bundle\SecurityBundle\Entity\Role;
use Sulu\Bundle\SecurityBundle\Entity\User;
use Sulu\Bundle\SecurityBundle\Entity\UserRole;
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Content\Domain\Model\WorkflowTransitionRequest\WorkflowTransitionRequest;
use Sulu\Product\Application\MessageHandler\ApplyWorkflowTransitionProductMessageHandler;
use Sulu\Product\Application\Workflow\ProductVariantUnpublisher;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Admin\ProductAdmin;
use Sulu\Product\UserInterface\Controller\Admin\ProductVariantController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

#[CoversClass(ProductVariantController::class)]
#[CoversClass(ProductVariantUnpublisher::class)]
#[CoversClass(ApplyWorkflowTransitionProductMessageHandler::class)]
class ProductVariantReviewTest extends SuluTestCase
{
    private const EDITOR = 'variant_editor';
    private const REVIEWER = 'variant_reviewer';

    private KernelBrowser $client;

    private string $parentId;

    private string $variantId;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient([], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']);
        self::purgeDatabase();

        $this->createUser(self::EDITOR, 64 + 32 + 16); // VIEW, ADD and EDIT
        $this->createUser(self::REVIEWER, 64 + 16 + 128); // VIEW, EDIT and REVIEW

        $family = $this->send('POST', '/admin/api/product-families.json?locale=en', ['locale' => 'en', 'name' => 'Family', 'key' => 'family']);
        $parent = $this->send('POST', '/admin/api/products.json?locale=en', [
            'locale' => 'en',
            'title' => 'Parent',
            'productFamily' => $family['id'],
            'type' => ProductInterface::TYPE_PRODUCT_WITH_VARIANTS,
        ]);
        $this->assertIsString($parent['id']);
        $this->parentId = $parent['id'];
        $this->send('POST', $this->productUrl('publish'));

        $variant = $this->send('POST', $this->variantsUrl(), $this->variantData('Variant'));
        $this->assertIsString($variant['id']);
        $this->variantId = $variant['id'];
    }

    public function testAnEditorPublishesAVariantOnceItsRequestIsApproved(): void
    {
        $variant = $this->send('PUT', $this->variantUrl('request_for_review'), [
            ...$this->variantData('Variant changed'),
            'workflowTransitionRequestData' => ['note' => 'Please check'],
        ], self::EDITOR);

        $this->assertSame('Variant changed', $variant['title']);
        $this->assertSame('review', $variant['workflowPlace']);
        $this->assertTrue($variant['_locked']);
        $this->assertArrayNotHasKey('workflowTransitionRequestData', $variant);
        $this->assertSame(['note' => 'Please check'], $this->findRequest()->getData());
        $request = $variant['activeWorkflowTransitionRequest'];
        $this->assertIsArray($request);
        $this->assertIsString($request['id']);

        $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR, 403);

        $this->send('POST', '/admin/api/workflow-transition-requests/' . $request['id'] . '.json?action=approve', [], self::REVIEWER);
        $variant = $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR);

        $this->assertSame('published', $variant['workflowPlace']);
        $this->assertFalse($variant['_locked']);
        $this->assertSame('published', $this->findRequest()->getPlace()->value);
    }

    public function testAProductKeepsTheDataOfItsRequest(): void
    {
        $this->send('PUT', $this->productUrl('request_for_review_draft'), [
            'title' => 'Parent changed',
            'workflowTransitionRequestData' => ['note' => 'Please check'],
        ], self::EDITOR);

        $request = self::getEntityManager()->getRepository(WorkflowTransitionRequest::class)->findOneBy(['resourceId' => $this->parentId]);
        $this->assertSame(['note' => 'Please check'], $request?->getData());
    }

    public function testCreatingAVariantCanRequestItsReview(): void
    {
        $variant = $this->send('POST', $this->variantsUrl('request_for_review'), $this->variantData('Second'), self::EDITOR);

        $this->assertSame('review', $variant['workflowPlace']);
    }

    public function testAVariantInReviewCannotBeChanged(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('PUT', $this->variantUrl('draft'), $this->variantData('Other'), null, 409);
        $this->send('PUT', $this->variantUrl('publish'), $this->variantData('Other'), null, 409);
        $this->send('POST', $this->variantUrl('remove_draft'), null, null, 409);
        $this->send('POST', $this->variantUrl('unpublish'), null, null, 409);

        $this->assertSame('Variant draft', $this->getVariant()['title']);
    }

    public function testAVersionCannotBeRestoredDuringAReview(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();
        $version = $this->getFirstListItem('/admin/api/products/' . $this->variantId . '/versions.json?locale=en', 'products_versions')['version'];
        $this->assertIsInt($version);

        $this->send('POST', '/admin/api/products/' . $this->variantId . '.json?locale=en&action=restore&version=' . $version, null, null, 409);

        $this->assertSame('Variant draft', $this->getVariant()['title']);
    }

    /**
     * @param 'cancel_review_draft'|'reject_draft' $transition
     */
    #[DataProvider('provideTransitionsOutOfReview')]
    public function testLeavingTheReviewUnlocksTheVariant(string $transition, string $username): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $variant = $this->send('POST', $this->variantUrl($transition), null, $username);

        $this->assertSame('draft', $variant['workflowPlace']);
        $this->assertFalse($variant['_locked']);
        $this->assertSame('cancelled', $this->findRequest()->getPlace()->value);
    }

    /**
     * @return iterable<string, array{'cancel_review_draft'|'reject_draft', string}>
     */
    public static function provideTransitionsOutOfReview(): iterable
    {
        yield 'the editor cancels' => ['cancel_review_draft', self::EDITOR];
        yield 'the reviewer rejects' => ['reject_draft', self::REVIEWER];
    }

    public function testAnEditorCannotRejectAReview(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('POST', $this->variantUrl('reject_draft'), null, self::EDITOR, 403);
    }

    public function testPublishingWithoutApprovalIsRecordedAsBypassingTheReview(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('POST', $this->variantUrl('publish'));

        $this->assertSame('bypassed', $this->findRequest()->getPlace()->value);
        $this->assertSame(1, self::getEntityManager()->getRepository(ActivityInterface::class)->count([
            'resourceId' => $this->variantId,
            'type' => 'workflow_transition.publish_without_review',
        ]));
    }

    public function testUnpublishingTheProductTakesAVariantInReviewOffline(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('POST', $this->productUrl('unpublish'));

        $variant = $this->getVariant();
        $this->assertSame('unpublished', $variant['workflowPlace']);
        $this->assertSame('Variant draft', $variant['title']);
        $this->assertFalse($variant['_locked']);
        $this->assertSame('cancelled', $this->findRequest()->getPlace()->value);
    }

    public function testRemovingTheTranslationOfTheProductTakesOnlyTheDeletePermission(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();
        $this->createUser('variant_remover', 64 + 8); // VIEW and DELETE

        $this->send('DELETE', '/admin/api/products/' . $this->parentId . '.json?locale=en&deleteLocale=true', null, 'variant_remover', 204);

        $this->assertSame('unpublished', $this->getVariant()['workflowPlace']);
        $this->assertSame('cancelled', $this->findRequest()->getPlace()->value);
    }

    public function testMalformedRequestDataIsRefusedBeforeTheSave(): void
    {
        $data = [...$this->variantData('Refused'), 'workflowTransitionRequestData' => 'text'];

        $this->send('POST', $this->variantsUrl('request_for_review'), $data, null, 400);
        $this->send('PUT', $this->variantUrl('request_for_review'), $data, null, 400);
        $this->send('PUT', $this->productUrl('request_for_review_draft'), $data, null, 400);

        $this->assertSame(1, $this->send('GET', $this->variantsUrl())['total']);
        $this->assertSame('Variant', $this->getVariant()['title']);
        $this->assertSame('Parent', $this->send('GET', $this->productUrl('draft'))['title']);
    }

    public function testAnApprovedVariantWaitsForItsProduct(): void
    {
        $this->send('POST', $this->productUrl('unpublish'));
        $this->send('PUT', $this->variantUrl('request_for_review'), $this->variantData('Variant'), self::EDITOR);
        $this->send('POST', '/admin/api/workflow-transition-requests/' . $this->findRequest()->getId() . '.json?action=approve', [], self::REVIEWER);

        $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR, 409);
        $this->assertSame('open', $this->findRequest()->getPlace()->value);

        $this->send('POST', $this->productUrl('publish'));
        $this->assertSame('published', $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR)['workflowPlace']);
    }

    public function testAProductIsPublishedWhileItsVariantIsInReview(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('POST', $this->productUrl('publish'));

        $this->assertSame('review_draft', $this->getVariant()['workflowPlace']);
    }

    public function testDeletingTheProductRemovesTheRequestsOfItsVariants(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->send('DELETE', '/admin/api/products/' . $this->parentId . '.json?locale=en', null, null, 204);

        $this->assertSame(0, self::getEntityManager()->getRepository(WorkflowTransitionRequest::class)->count([]));
    }

    public function testTheListShowsTheReview(): void
    {
        $this->publishVariant();
        $this->requestDraftReview();

        $this->assertSame('review_draft', $this->getFirstListItem($this->variantsUrl(), 'product_variants')['workflowPlace']);
    }

    private function publishVariant(): void
    {
        $this->send('POST', $this->variantUrl('publish'));
    }

    private function requestDraftReview(): void
    {
        $variant = $this->send('PUT', $this->variantUrl('request_for_review_draft'), $this->variantData('Variant draft'), self::EDITOR);
        $this->assertSame('review_draft', $variant['workflowPlace']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getVariant(): array
    {
        return $this->send('GET', $this->variantUrl());
    }

    /**
     * @return array<mixed>
     */
    private function getFirstListItem(string $url, string $listKey): array
    {
        $embedded = $this->send('GET', $url)['_embedded'];
        $this->assertIsArray($embedded);
        $this->assertIsArray($embedded[$listKey]);
        $this->assertIsArray($embedded[$listKey][0]);

        return $embedded[$listKey][0];
    }

    private function findRequest(): WorkflowTransitionRequest
    {
        self::getEntityManager()->clear();
        $request = self::getEntityManager()->getRepository(WorkflowTransitionRequest::class)->findOneBy(['resourceId' => $this->variantId]);
        $this->assertInstanceOf(WorkflowTransitionRequest::class, $request);

        return $request;
    }

    private function productUrl(string $action): string
    {
        return '/admin/api/products/' . $this->parentId . '.json?locale=en&action=' . $action;
    }

    private function variantsUrl(?string $action = null): string
    {
        return '/admin/api/products/' . $this->parentId . '/variants.json?locale=en' . ($action ? '&action=' . $action : '');
    }

    private function variantUrl(?string $action = null): string
    {
        return '/admin/api/products/' . $this->parentId . '/variants/' . $this->variantId . '.json?locale=en' . ($action ? '&action=' . $action : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function variantData(string $title): array
    {
        $slug = \strtolower(\str_replace(' ', '-', $title));

        return ['locale' => 'en', 'title' => $title, 'code' => $slug, 'url' => '/' . $slug];
    }

    /**
     * @param array<string, mixed>|null $data
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $url, ?array $data = null, ?string $username = null, ?int $status = null): array
    {
        $server = $username ? ['PHP_AUTH_USER' => $username, 'PHP_AUTH_PW' => 'test'] : ['PHP_AUTH_USER' => 'test', 'PHP_AUTH_PW' => 'test'];
        $this->client->request($method, $url, [], [], $server, null === $data ? null : (string) \json_encode($data));
        $response = $this->client->getResponse();

        if (null === $status) {
            $this->assertTrue($response->isSuccessful(), $method . ' ' . $url . ': ' . $response->getContent());
        } else {
            $this->assertHttpStatusCode($status, $response);
        }

        /** @var array<string, mixed> */
        return \json_decode((string) $response->getContent(), true) ?? [];
    }

    private function createUser(string $username, int $permissions): void
    {
        $entityManager = self::getEntityManager();

        $role = new Role();
        $role->setName($username);
        $role->setSystem('Sulu');
        $entityManager->persist($role);

        $permission = new Permission();
        $permission->setRole($role);
        $permission->setPermissions($permissions);
        $permission->setContext(ProductAdmin::SECURITY_CONTEXT);
        $entityManager->persist($permission);

        $contact = new Contact();
        $contact->setFirstName('Test');
        $contact->setLastName($username);
        $entityManager->persist($contact);

        $user = new User();
        $user->setUsername($username);
        $user->setSalt('');
        $user->setLocale('en');
        $user->setEmail($username . '@test.com');
        $user->setContact($contact);
        /** @var PasswordHasherFactoryInterface $passwordHasherFactory */
        $passwordHasherFactory = self::getContainer()->get('security.password_hasher_factory');
        $user->setPassword($passwordHasherFactory->getPasswordHasher($user)->hash('test'));
        $entityManager->persist($user);

        $userRole = new UserRole();
        $userRole->setRole($role);
        $userRole->setUser($user);
        $userRole->setLocale((string) \json_encode(['en']));
        $user->addUserRole($userRole);
        $entityManager->persist($userRole);

        $entityManager->flush();
        $entityManager->clear();
    }
}
