<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Model;

use ApiPlatform\Metadata\ApiProperty;

final readonly class PublisherListDto
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $uid,
        public string $id,
        public bool $default,
    ) {
    }
}
