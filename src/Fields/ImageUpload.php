<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class ImageUpload extends FileUpload
{
    protected bool $avatarMode = false;

    /** @var array{width: int, height: int}|null */
    protected ?array $minDimensions = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->accept(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
    }

    public function getComponent(): string
    {
        return 'image';
    }

    public function avatarMode(bool $avatar = true): static
    {
        $this->avatarMode = $avatar;

        return $this;
    }

    public function isAvatarMode(): bool
    {
        return $this->avatarMode;
    }

    public function minDimensions(int $width, int $height): static
    {
        $this->minDimensions = [
            'width' => max(1, $width),
            'height' => max(1, $height),
        ];

        return $this;
    }

    /**
     * @return array{width: int, height: int}|null
     */
    public function getMinDimensions(): ?array
    {
        return $this->minDimensions;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            ...parent::getComponentProps($context),
            'avatarMode' => $this->avatarMode,
            'minDimensions' => $this->minDimensions,
        ];
    }
}
