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
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Component\Persistence\Model\AuditableTrait;
use Sulu\Content\Domain\Model\ContentRichEntityTrait;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Symfony\Component\Uid\Uuid;

class Product implements ProductInterface
{
    /**
     * @phpstan-use ContentRichEntityTrait<ProductDimensionContentInterface>
     */
    use ContentRichEntityTrait;
    use AuditableTrait;

    protected string $uuid;

    protected string $type = ProductInterface::TYPE_PRODUCT;

    protected ?ProductInterface $parent = null;

    /** Sort order among its siblings; the first variant is what a bare product URL shows. */
    protected int $position = 0;

    /** @var Collection<int, ProductInterface> */
    protected Collection $variants;

    /** @var Collection<int, MediaInterface> */
    protected Collection $medias;

    public function __construct(?string $uuid = null)
    {
        $this->uuid = $uuid ?: Uuid::v7()->toRfc4122();
        $this->initializeDimensionContents();
        $this->variants = new ArrayCollection();
        $this->medias = new ArrayCollection();
    }

    public function getId(): string
    {
        return $this->uuid;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    /**
     * @return ProductDimensionContentInterface
     */
    public function createDimensionContent(): DimensionContentInterface
    {
        return new ProductDimensionContent($this);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function isType(string $type): bool
    {
        return $type === $this->type;
    }

    public function getParent(): ?ProductInterface
    {
        return $this->parent;
    }

    public function setParent(?ProductInterface $parent): self
    {
        $this->parent = $parent;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;

        return $this;
    }

    /**
     * @return Collection<int, ProductInterface>
     */
    public function getVariants(): Collection
    {
        return $this->variants;
    }

    /**
     * @return Collection<int, MediaInterface>
     */
    public function getMedias(): Collection
    {
        return $this->medias;
    }

    public function getMediaIds(): array
    {
        $ids = $this->medias->map(static fn (MediaInterface $media): int => $media->getId())->toArray();
        \sort($ids);

        return $ids;
    }

    public function addMedia(MediaInterface $media): self
    {
        if (!$this->medias->contains($media)) {
            $this->medias->add($media);
        }

        return $this;
    }

    public function removeMedia(MediaInterface $media): self
    {
        $this->medias->removeElement($media);

        return $this;
    }
}
