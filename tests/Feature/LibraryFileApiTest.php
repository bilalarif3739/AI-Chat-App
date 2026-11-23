<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthToken;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LibraryFileApiTest extends TestCase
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
            $table->foreignId('user_id');
            $table->foreignId('project_id')->nullable();
            $table->string('type', 32);
            $table->string('title');
            $table->text('content')->nullable();
            $table->json('metadata')->nullable();
            $table->foreignId('source_conversation_id')->nullable();
            $table->string('file_path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_user_can_upload_list_and_download_a_private_library_file(): void
    {
        Storage::fake('local');
        $user = $this->createUser('owner@example.com');
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $response = $this->post('/api/library/items', [
            'type' => 'file',
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'private library content'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.item.type', 'file')
            ->assertJsonPath('data.item.title', 'notes.txt')
            ->assertJsonPath('data.item.file.original_filename', 'notes.txt')
            ->assertJsonPath('data.item.file.mime_type', 'text/plain');

        $itemId = $response->json('data.item.id');
        $item = LibraryItem::query()->findOrFail($itemId);
        Storage::disk('local')->assertExists($item->file_path);

        $this->getJson('/api/library/items?type=file')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $itemId)
            ->assertJsonPath('data.items.0.file.download_url', "/api/library/items/{$itemId}/file");

        $this->get("/api/library/items/{$itemId}/file")
            ->assertOk()
            ->assertDownload('notes.txt')
            ->assertStreamedContent('private library content');
    }

    public function test_users_cannot_download_another_users_library_file(): void
    {
        Storage::fake('local');
        $owner = $this->createUser('owner@example.com');
        $item = new LibraryItem([
            'type' => 'file',
            'title' => 'private.txt',
            'file_path' => 'library-files/owner/private.txt',
            'original_filename' => 'private.txt',
            'mime_type' => 'text/plain',
            'file_size' => 6,
        ]);
        $item->user_id = $owner->id;
        $item->save();
        Storage::disk('local')->put($item->file_path, 'secret');

        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($this->createUser('other@example.com'));

        $this->getJson("/api/library/items/{$item->id}/file")->assertNotFound();
    }

    public function test_deleting_a_library_file_hides_its_record_but_retains_the_private_file(): void
    {
        Storage::fake('local');
        $user = $this->createUser('owner@example.com');
        $item = new LibraryItem([
            'type' => 'file',
            'title' => 'notes.txt',
            'file_path' => 'library-files/owner/notes.txt',
            'original_filename' => 'notes.txt',
            'mime_type' => 'text/plain',
            'file_size' => 4,
        ]);
        $item->user_id = $user->id;
        $item->save();
        Storage::disk('local')->put($item->file_path, 'data');

        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $this->deleteJson("/api/library/items/{$item->id}")->assertOk();

        $this->assertNotNull(LibraryItem::withTrashed()->findOrFail($item->id)->deleted_at);
        Storage::disk('local')->assertExists($item->file_path);
        $this->getJson("/api/library/items/{$item->id}")->assertNotFound();
        $this->getJson("/api/library/items/{$item->id}/file")->assertNotFound();
    }

    private function createUser(string $email): User
    {
        return User::query()->create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
            'role' => 'user',
        ]);
    }
}
