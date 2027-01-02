<?php
declare(strict_types=1);

namespace App\Studio\Domain;

/**
 * What a person agreed to before a post goes out. None of it has a default.
 */
final readonly class Choices
{
    private const LEVELS = ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'];
    private const MOST_UNITS = 2_200;
    private const VIDEO_SECONDS = 60;

    private function __construct(
        public string $description,
        public string $privacyLevel,
        public bool $allowsComments,
        public bool $allowsDuets,
        public bool $allowsStitches,
        public bool $ownBrand,
        public bool $brandedContent,
    ) {
    }

    /** @param array<string, mixed> $said */
    public static function from(array $said): self
    {
        $description = $said['description'] ?? '';
        $level = $said['privacyLevel'] ?? null;
        if (!is_string($description) || !mb_check_encoding($description, 'UTF-8')) {
            throw new StudioRefusal('bad-request');
        }
        if (strlen((string) mb_convert_encoding($description, 'UTF-16LE', 'UTF-8')) / 2 > self::MOST_UNITS) {
            throw new StudioRefusal('description-too-long');
        }
        if (!in_array($level, self::LEVELS, true)) {
            throw new StudioRefusal('choose-privacy');
        }

        $commercial = ($said['commercial'] ?? false) === true;
        $own = $commercial && ($said['ownBrand'] ?? false) === true;
        $branded = $commercial && ($said['brandedContent'] ?? false) === true;
        if ($commercial && !$own && !$branded) {
            throw new StudioRefusal('disclosure-incomplete');
        }
        if ($branded && $level === 'SELF_ONLY') {
            throw new StudioRefusal('branded-private');
        }

        return new self(
            $description,
            $level,
            ($said['allowsComments'] ?? false) === true,
            ($said['allowsDuets'] ?? false) === true,
            ($said['allowsStitches'] ?? false) === true,
            $own,
            $branded,
        );
    }

    /** @return array<string, mixed> what from() reads back */
    public function toArray(): array
    {
        return [...get_object_vars($this), 'commercial' => $this->ownBrand || $this->brandedContent];
    }

    /** @param array<string, mixed> $creator what TikTok says of the account now */
    public function assertHoldFor(array $creator): void
    {
        if (!in_array($this->privacyLevel, $creator['privacyLevels'], true)) {
            throw new StudioRefusal('privacy-unavailable', 409);
        }
        if (($this->allowsComments && $creator['commentsOff'])
            || ($this->allowsDuets && $creator['duetsOff'])
            || ($this->allowsStitches && $creator['stitchesOff'])) {
            throw new StudioRefusal('interaction-unavailable', 409);
        }
        if ($creator['mostSeconds'] > 0 && $creator['mostSeconds'] < self::VIDEO_SECONDS) {
            throw new StudioRefusal('too-long', 409);
        }
    }

    /** @return array<string, mixed> */
    public function asPostInfo(): array
    {
        return [
            'title' => $this->description,
            'privacy_level' => $this->privacyLevel,
            'disable_comment' => !$this->allowsComments,
            'disable_duet' => !$this->allowsDuets,
            'disable_stitch' => !$this->allowsStitches,
            'brand_organic_toggle' => $this->ownBrand,
            'brand_content_toggle' => $this->brandedContent,
        ];
    }
}
