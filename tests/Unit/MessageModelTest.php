<?php

namespace Tests\Unit;

use App\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Tests\TestCase;

class MessageModelTest extends TestCase
{
    public function test_message_uses_the_application_eloquent_model(): void
    {
        $this->assertInstanceOf(Model::class, new Message);
    }

    public function test_message_uses_required_collection(): void
    {
        $this->assertSame('messages', (new Message)->getTable());
    }
}
