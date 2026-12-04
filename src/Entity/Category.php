<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Entity;

use App\Repository\CategoryRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Stringable;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What an event is (Concert, Théâtre, Marché…): a short list kept in the back office, where the tags were a category
 * per source spelling (1,235 of them, "En ville" and "66" among them). It is to replace the five agenda types
 * (AgendaType), whose pages keep their URLs (/{location}/agenda/sortir/{slug}): the first five categories bear their
 * slugs.
 *
 * Stage 1: the list, and the tags mapped to it (Tag::$category); the events and the pages still read the tags and the
 * agenda types.
 */
#[ORM\Entity(repositoryClass: CategoryRepository::class)]
#[ORM\UniqueConstraint(name: 'category_name_unique', columns: ['name'])]
#[ORM\UniqueConstraint(name: 'category_slug_unique', columns: ['slug'])]
#[UniqueEntity(fields: ['name'], message: 'Une catégorie porte déjà ce nom')]
#[UniqueEntity(fields: ['slug'], message: 'Une catégorie a déjà cette adresse')]
class Category implements Stringable
{
    use EntityIdentityTrait;
    use EntityTimestampableTrait;

    /** The name of one event of the category: "Concert" */
    #[ORM\Column(type: Types::STRING, length: 64)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    private ?string $name = null;

    /** The name of its page: "Concerts", "Sorties en famille" */
    #[ORM\Column(type: Types::STRING, length: 64)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    private ?string $pluralName = null;

    /** Its pages' segment (/toulouse/agenda/sortir/concert): kept when the name changes, or its URLs would */
    #[ORM\Column(type: Types::STRING, length: 64)]
    #[Gedmo\Slug(fields: ['name'], updatable: false, unique: false)]
    private ?string $slug = null;

    /** Its place in the lists, the smallest first */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $position = 0;

    /** Among the shortcuts of the header's menu */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $inMenu = false;

    /** A UX Icons name ("lucide:music") */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $icon = null;

    /** The schema.org type of its events (MusicEvent, TheaterEvent…), Event when none */
    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $schemaType = null;

    /**
     * The words that tell an event of the category from its name and description, for the events no source gives a
     * category (the agenda types' AgendaType::getTerms() for the first five)
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $keywords = [];

    /** @var Collection<int, Tag> the tags whose events are of this category */
    #[ORM\OneToMany(targetEntity: Tag::class, mappedBy: 'category')]
    #[ORM\OrderBy(['upcomingEvents' => 'DESC'])]
    private Collection $tags;

    public function __construct()
    {
        $this->tags = new ArrayCollection();
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getPluralName(): ?string
    {
        return $this->pluralName;
    }

    public function setPluralName(?string $pluralName): self
    {
        $this->pluralName = $pluralName;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): self
    {
        $this->slug = $slug;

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

    public function isInMenu(): bool
    {
        return $this->inMenu;
    }

    public function setInMenu(bool $inMenu): self
    {
        $this->inMenu = $inMenu;

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function setIcon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function getSchemaType(): ?string
    {
        return $this->schemaType;
    }

    public function setSchemaType(?string $schemaType): self
    {
        $this->schemaType = $schemaType;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return $this->keywords;
    }

    /**
     * @param array<array-key, string|null> $keywords
     */
    public function setKeywords(array $keywords): self
    {
        $this->keywords = array_values(array_unique(array_filter(array_map(
            static fn (?string $keyword): string => mb_strtolower(trim((string) $keyword)),
            $keywords,
        ), static fn (string $keyword): bool => '' !== $keyword)));

        return $this;
    }

    /**
     * @return Collection<int, Tag>
     */
    public function getTags(): Collection
    {
        return $this->tags;
    }
}
