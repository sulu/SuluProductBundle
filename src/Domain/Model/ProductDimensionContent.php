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

namespace Sulu\Product\Domain\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Sulu\Bundle\CategoryBundle\Entity\CategoryInterface;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Content\Domain\Model\AuditableTrait;
use Sulu\Content\Domain\Model\AuthorTrait;
use Sulu\Content\Domain\Model\ContentRichEntityInterface;
use Sulu\Content\Domain\Model\DimensionContentTrait;
use Sulu\Content\Domain\Model\ExcerptTrait;
use Sulu\Content\Domain\Model\RoutableTrait;
use Sulu\Content\Domain\Model\SeoTrait;
use Sulu\Content\Domain\Model\ShadowTrait;
use Sulu\Content\Domain\Model\TaxonomyTrait;
use Sulu\Content\Domain\Model\TemplateTrait;
use Sulu\Content\Domain\Model\WebspaceTrait;
use Sulu\Content\Domain\Model\WorkflowTrait;

class ProductDimensionContent implements ProductDimensionContentInterface
{
    use AuditableTrait;
    use AuthorTrait;
    use DimensionContentTrait;
    use ExcerptTrait;
    use TaxonomyTrait {
        TaxonomyTrait::setExcerptCategories as parentSetExcerptCategories;
    }
    use RoutableTrait;
    use SeoTrait;
    use ShadowTrait;
    use TemplateTrait {
        TemplateTrait::setTemplateData as parentSetTemplateData;
    }
    use WebspaceTrait;
    use WorkflowTrait;

    protected int $id;

    protected ProductInterface $product;

    protected ?string $title = null;

    private bool $customizeWebspaceSettings = false;

    /**
     * @var Collection<int, ProductDimensionContentAdditionalWebspace>
     */
    protected Collection $additionalWebspaces;

    protected ?string $code = null;

    protected ?string $externalIdentifier = null;

    protected ?ProductFamilyInterface $productFamily = null;

    protected ?CategoryInterface $mainCategory = null;

    /**
     * @var Collection<int, ProductAttributeValueInterface>
     */
    protected Collection $attributes;

    /**
     * @var Collection<int, ProductAssociationInterface>
     */
    protected Collection $associations;

    /**
     * @var Collection<int, MediaInterface>
     */
    protected Collection $documents;

    protected string $status = self::DEFAULT_STATUS;

    /**
     * @var array<string, mixed>
     */
    protected array $detailsData = [];

    public function __construct(ProductInterface $product)
    {
        $this->product = $product;
        $this->additionalWebspaces = new ArrayCollection();
        $this->attributes = new ArrayCollection();
        $this->associations = new ArrayCollection();
        $this->documents = new ArrayCollection();
        $this->created = new \DateTimeImmutable();
        $this->changed = new \DateTimeImmutable();
    }

    /**
     * @return ProductInterface
     */
    public function getResource(): ContentRichEntityInterface
    {
        return $this->product;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function setTemplateData(array $templateData): void
    {
        // Merged content keeps the title ProductDetailsMerger gave it.
        if (!$this->isMerged()
            && \array_key_exists('title', $templateData)
            && \is_string($templateData['title'])
        ) {
            $this->title = $templateData['title'];
        }

        $this->parentSetTemplateData($templateData);
    }

    public static function getTemplateType(): string
    {
        return ProductInterface::TEMPLATE_TYPE;
    }

    public static function isRouteMandatory(): bool
    {
        return false;
    }

    /**
     * @internal
     */
    public function removeRoute(): void
    {
        $this->route = null;
    }

    public static function getResourceKey(): string
    {
        return ProductInterface::RESOURCE_KEY;
    }

    public function getCustomizeWebspaceSettings(): bool
    {
        return $this->customizeWebspaceSettings;
    }

    public function setCustomizeWebspaceSettings(bool $customizeWebspaceSettings): static
    {
        $this->customizeWebspaceSettings = $customizeWebspaceSettings;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getAdditionalWebspaces(): array
    {
        return \array_values(\array_map(
            fn ($webspace) => $webspace->getAdditionalWebspace(),
            $this->additionalWebspaces->toArray(),
        ));
    }

    /**
     * @param string[] $additionalWebspaces
     */
    public function setAdditionalWebspaces(array $additionalWebspaces): static
    {
        $existingAdditionalWebspaces = [];
        foreach ($this->additionalWebspaces as $existingAdditionalWebspace) {
            $existingAdditionalWebspaces[$existingAdditionalWebspace->getAdditionalWebspace()] = $existingAdditionalWebspace;
        }

        foreach ($additionalWebspaces as $additionalWebspace) {
            if (!\array_key_exists($additionalWebspace, $existingAdditionalWebspaces)) {
                $this->additionalWebspaces->add($this->createAdditionalWebspace($additionalWebspace));
            }
            unset($existingAdditionalWebspaces[$additionalWebspace]);
        }

        foreach ($existingAdditionalWebspaces as $additionalWebspace) {
            $this->additionalWebspaces->removeElement($additionalWebspace);
        }

        return $this;
    }

    public function addAdditionalWebspace(string $additionalWebspace): static
    {
        if (!$this->hasAdditionalWebspace($additionalWebspace)) {
            $this->additionalWebspaces->add($this->createAdditionalWebspace($additionalWebspace));
        }

        return $this;
    }

    public function hasAdditionalWebspace(string $additionalWebspace): bool
    {
        foreach ($this->additionalWebspaces as $webspace) {
            if ($webspace->getAdditionalWebspace() === $additionalWebspace) {
                return true;
            }
        }

        return false;
    }

    private function createAdditionalWebspace(string $additionalWebspace): ProductDimensionContentAdditionalWebspace
    {
        return new ProductDimensionContentAdditionalWebspace(
            $additionalWebspace,
            $this,
        );
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): static
    {
        $this->code = $code;

        return $this;
    }

    public function getExternalIdentifier(): ?string
    {
        return $this->externalIdentifier;
    }

    public function setExternalIdentifier(?string $externalIdentifier): static
    {
        $this->externalIdentifier = $externalIdentifier;

        return $this;
    }

    public function getProductFamily(): ?ProductFamilyInterface
    {
        return $this->productFamily;
    }

    public function setProductFamily(ProductFamilyInterface $productFamily): static
    {
        $this->productFamily = $productFamily;

        return $this;
    }

    public function getMainCategory(): ?CategoryInterface
    {
        return $this->mainCategory;
    }

    public function setMainCategory(?CategoryInterface $mainCategory): static
    {
        if ($this->mainCategory === $mainCategory) {
            return $this;
        }

        $this->initializeCategories();

        if (null !== $this->mainCategory) {
            $this->excerptCategories->removeElement($this->mainCategory);
        }

        if (null !== $mainCategory && !$this->excerptCategories->contains($mainCategory)) {
            $this->excerptCategories->add($mainCategory);
        }

        $this->mainCategory = $mainCategory;

        return $this;
    }

    /**
     * @param CategoryInterface[] $excerptCategories
     */
    public function setExcerptCategories(array $excerptCategories): void
    {
        // The main category can only be deselected via it's own setter.
        if (null !== $this->mainCategory && !\in_array($this->mainCategory, $excerptCategories, true)) {
            $excerptCategories[] = $this->mainCategory;
        }

        $this->parentSetExcerptCategories($excerptCategories);
    }

    /**
     * @return Collection<int, ProductAttributeValueInterface>
     */
    public function getAttributes(): Collection
    {
        return $this->attributes;
    }

    public function addAttribute(ProductAttributeValueInterface $attribute): static
    {
        if (!$this->attributes->contains($attribute)) {
            $this->attributes->add($attribute);
        }

        return $this;
    }

    public function removeAttribute(ProductAttributeValueInterface $attribute): static
    {
        $this->attributes->removeElement($attribute);

        return $this;
    }

    /**
     * @return ProductAssociationInterface[]
     */
    public function getAssociations(): array
    {
        return $this->associations->toArray();
    }

    public function addAssociation(ProductAssociationInterface $association): void
    {
        if (!$this->associations->contains($association)) {
            $this->associations->add($association);
        }
    }

    public function removeAssociation(ProductAssociationInterface $association): void
    {
        $this->associations->removeElement($association);
    }

    /**
     * @return ProductAssociationInterface[]
     */
    public function getAssociationsByType(string $type): array
    {
        $associations = \array_values(\array_filter(
            $this->getAssociations(),
            static fn (ProductAssociationInterface $association): bool => $type === $association->getType(),
        ));

        \usort($associations, static fn (ProductAssociationInterface $a, ProductAssociationInterface $b) => $a->getPosition() <=> $b->getPosition());

        return $associations;
    }

    /**
     * @return Collection<int, MediaInterface>
     */
    public function getDocuments(): Collection
    {
        return $this->documents;
    }

    public function getDocumentIds(): array
    {
        $ids = $this->documents->map(static fn (MediaInterface $document): int => $document->getId())->toArray();
        \sort($ids);

        return $ids;
    }

    public function addDocument(MediaInterface $document): static
    {
        if (!$this->documents->contains($document)) {
            $this->documents->add($document);
        }

        return $this;
    }

    public function removeDocument(MediaInterface $document): static
    {
        $this->documents->removeElement($document);

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetailsData(): array
    {
        return $this->detailsData;
    }

    /**
     * @param array<string, mixed> $detailsData
     */
    public function setDetailsData(array $detailsData): static
    {
        $this->detailsData = $detailsData;

        return $this;
    }
}
