<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthToken;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LibraryFileUploadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->string('remembertoken')->nullable();
            $table->unsignedBigInteger('last_activity')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection('sqlite')->create('library_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('type', 32);
            $table->string('title');
            $table->text('content')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('source_conversation_id')->nullable();
            $table->string('file_path')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Storage::fake('local');
        $this->withHeaders(['Accept' => 'application/json']);
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs(User::query()->create([
            'name' => 'Test User',
            'email' => 'library@example.com',
            'password' => 'password',
            'role' => 'user',
        ]));
    }

    public function test_user_can_upload_a_file_to_the_library_and_receive_its_storage_path(): void
    {
        $response = $this->post('/api/library/items', [
            'type' => 'file',
            'file' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.item.type', 'file')
            ->assertJsonPath('data.item.title', 'document');

        $filePath = $response->json('data.item.file_path');
        $this->assertIsString($filePath);
        Storage::disk('local')->assertExists($filePath);
        $this->assertDatabaseHas('library_items', ['file_path' => $filePath]);
    }

    public function test_user_can_upload_an_image_to_the_library(): void
    {
        $response = $this->post('/api/library/items', [
            'type' => 'image',
            'title' => 'Test image',
            'file' => UploadedFile::fake()->createWithContent(
                'photo.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lq8AAAAASUVORK5CYII=')
            ),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.item.type', 'image');

        Storage::disk('local')->assertExists($response->json('data.item.file_path'));
    }

    public function test_image_library_item_rejects_non_image_uploads(): void
    {
        $this->post('/api/library/items', [
            'type' => 'image',
            'title' => 'Not an image',
            'file' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ])->assertUnprocessable();

        Storage::disk('local')->assertDirectoryEmpty('library');
    }

    public function test_file_library_item_requires_an_upload(): void
    {
        $this->post('/api/library/items', [
            'type' => 'file',
            'title' => 'Missing file',
        ])->assertUnprocessable();
    }
}
