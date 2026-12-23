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
use Sulu\Bundle\TestBundle\Testing\SuluTestCase;
use Sulu\Content\Domain\Model\WorkflowTransitionRequest\WorkflowTransitionRequest;
use Sulu\Product\Application\MessageHandler\ApplyWorkflowTransitionProductMessageHandler;
use Sulu\Product\Application\Workflow\ProductVariantUnpublisher;
use Sulu\Product\Domain\Model\ProductInterface;
use Sulu\Product\Infrastructure\Sulu\Content\RequestWorkflow\ProductSubmitTransitionSubscriber;
use Sulu\Product\Tests\Functional\CreatesProductUserTrait;
use Sulu\Product\UserInterface\Controller\Admin\ProductVariantController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

#[CoversClass(ProductVariantController::class)]
#[CoversClass(ProductVariantUnpublisher::class)]
#[CoversClass(ApplyWorkflowTransitionProductMessageHandler::class)]
#[CoversClass(ProductSubmitTransitionSubscriber::class)]
class ProductVariantReviewTest extends SuluTestCase
{
    use CreatesProductUserTrait;

    private const EDITOR = 'variant_editor';
    private const REVIEWER = 'variant_reviewer';

    private KernelBrowser $client;

    private string $parentId;

    private string $variantId;

    protected function setUp(): void
    {
        $this->client = $this->createAuthenticatedClient([], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json']);
        self::purgeDatabase();

        $this->createUserWithPermissions(self::EDITOR, 64 + 32 + 16); // VIEW, ADD and EDIT
        $this->createUserWithPermissions(self::REVIEWER, 64 + 16 + 128); // VIEW, EDIT and REVIEW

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
        $variant = $this->send('PUT', $this->variantUrl('request_for_review'), $this->variantData('Variant changed'), self::EDITOR);

        $this->assertSame('Variant changed', $variant['title']);
        $this->assertSame('unpublished', $variant['workflowPlace']);
        $this->assertFalse($variant['_locked']);
        $this->assertIsArray($variant['activeWorkflowTransitionRequest']);
        $created = $this->findRequest();
        $this->assertSame('created', $created->getPlace()->value);
        $this->assertSame($created->getId(), $variant['activeWorkflowTransitionRequest']['id']);

        $this->submitRequest(self::EDITOR, ['note' => 'Please check']);
        $this->assertSame(1, self::getEntityManager()->getRepository(ActivityInterface::class)->count([
            'resourceId' => $this->variantId,
            'type' => 'workflow_transition.request_for_review',
        ]));

        $variant = $this->send('GET', $this->variantUrl(), null, self::EDITOR);
        $this->assertSame('review', $variant['workflowPlace']);
        $this->assertTrue($variant['_locked']);
        $request = $this->findRequest();
        $this->assertSame('open', $request->getPlace()->value);
        $this->assertSame(['note' => 'Please check'], $request->getData());

        $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR, 403);

        $this->send('POST', '/admin/api/workflow-transition-requests/' . $request->getId() . '.json?action=approve', [], self::REVIEWER);
        $variant = $this->send('POST', $this->variantUrl('publish'), null, self::EDITOR);

        $this->assertSame('published', $variant['workflowPlace']);
        $this->assertFalse($variant['_locked']);
        $this->assertSame('published', $this->findRequest()->getPlace()->value);
    }

    public function testAProductEntersReviewWhenItsRequestIsSubmitted(): void
    {
        $product = $this->send('PUT', $this->productUrl('request_for_review_draft'), ['title' => 'Parent changed'], self::EDITOR);
        $this->assertSame('draft', $product['workflowPlace']);

        $this->submitRequest(self::EDITOR, ['note' => 'Please check'], $this->parentId);

        $this->assertSame('review_draft', $this->send('GET', $this->productUrl('draft'))['workflowPlace']);
        $this->assertSame(['note' => 'Please check'], $this->findRequest($this->parentId)->getData());
    }

    public function testCreatingAVariantCanRequestItsReview(): void
    {
        $variant = $this->send('POST', $this->variantsUrl('request_for_review'), $this->variantData('Second'), self::EDITOR);
        $this->assertIsString($variant['id']);

        $this->assertSame('unpublished', $variant['workflowPlace']);
        $this->assertSame('created', $this->findRequest($variant['id'])->getPlace()->value);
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
        $this->createUserWithPermissions('variant_remover', 64 + 8); // VIEW and DELETE

        $this->send('DELETE', '/admin/api/products/' . $this->parentId . '.json?locale=en&deleteLocale=true', null, 'variant_remover', 204);

        $this->assertSame('unpublished', $this->getVariant()['workflowPlace']);
        $this->assertSame('cancelled', $this->findRequest()->getPlace()->value);
    }

    public function testAnApprovedVariantWaitsForItsProduct(): void
    {
        $this->send('POST', $this->productUrl('unpublish'));
        $this->send('PUT', $this->variantUrl('request_for_review'), $this->variantData('Variant'), self::EDITOR);
        $this->submitRequest(self::EDITOR);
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

        $this->assertSame('review_draft', $this->getFirstListItem($this->variantsUrl() . '&fields=name', 'product_variants')['workflowPlace']);
    }

    public function testTheListFiltersByRequestedForPublish(): void
    {
        $this->send('POST', $this->variantsUrl(), $this->variantData('Not requested'));
        $this->assertSame([], $this->listRequestedForPublishIds());

        $this->send('PUT', $this->variantUrl('request_for_review'), $this->variantData('Variant'), self::EDITOR);
        $this->submitRequest(self::EDITOR);
        $this->assertSame([$this->variantId], $this->listRequestedForPublishIds());

        $this->publishVariant();
        $this->assertSame([], $this->listRequestedForPublishIds());
    }

    public function testTheListFiltersByRequestedForPublishWithAPublishedVariant(): void
    {
        $this->send('POST', $this->variantsUrl(), $this->variantData('Not requested'));
        $this->publishVariant();
        $this->requestDraftReview();

        $this->assertSame([$this->variantId], $this->listRequestedForPublishIds());
    }

    /**
     * @return array<mixed>
     */
    private function listRequestedForPublishIds(): array
    {
        $embedded = $this->send('GET', $this->variantsUrl() . '&filter[publishedState]=review,review_draft')['_embedded'];
        $this->assertIsArray($embedded);
        $this->assertIsArray($embedded['product_variants']);

        return \array_column($embedded['product_variants'], 'id');
    }

    private function publishVariant(): void
    {
        $this->send('POST', $this->variantUrl('publish'));
    }

    private function requestDraftReview(): void
    {
        $this->send('PUT', $this->variantUrl('request_for_review_draft'), $this->variantData('Variant draft'), self::EDITOR);
        $this->submitRequest(self::EDITOR);
        $this->assertSame('review_draft', $this->getVariant()['workflowPlace']);
    }

    /**
     * Hands the request created by the click over to review, as the form of the admin does.
     *
     * @param array<string, mixed> $data
     */
    private function submitRequest(string $username, array $data = [], ?string $resourceId = null): void
    {
        $url = '/admin/api/workflow-transition-requests/' . $this->findRequest($resourceId)->getId() . '.json?action=submit';
        $this->send('POST', $url, $data, $username);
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

    private function findRequest(?string $resourceId = null): WorkflowTransitionRequest
    {
        self::getEntityManager()->clear();
        $request = self::getEntityManager()->getRepository(WorkflowTransitionRequest::class)->findOneBy(['resourceId' => $resourceId ?? $this->variantId]);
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
}
