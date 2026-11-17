<?php

namespace Tests\Unit;

use App\Models\Message;
use App\Models\MessageReaction;
use MongoDB\Laravel\Eloquent\Model;
use PHPUnit\Framework\TestCase;

class MessageModelTest extends TestCase
{
    public function test_messaging_models_use_mongodb_base_model(): void
    {
        $this->assertInstanceOf(Model::class, new Message);
        $this->assertInstanceOf(Model::class, new MessageReaction);
    }

    public function test_message_uses_required_collection(): void
    {
        $this->assertSame('messages', (new Message)->getTable());
    }
}
