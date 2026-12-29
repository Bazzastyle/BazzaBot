<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Tests\Unit\Update;

use Bazzastyle\BazzaBot\Update\UpdateType;
use PHPUnit\Framework\TestCase;

final class UpdateTypeTest extends TestCase
{
    public function testDetectsKnownTypeAndFallsBackToUnknown(): void
    {
        self::assertSame(UpdateType::Message, UpdateType::detect((object) ['update_id' => 1, 'message' => (object) []]));
        self::assertSame(UpdateType::Unknown, UpdateType::detect((object) ['update_id' => 1, 'brand_new_kind' => (object) []]));
    }
}
