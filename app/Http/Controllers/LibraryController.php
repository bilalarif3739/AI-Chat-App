<?php

namespace App\Http\Controllers;

use App\Models\LibraryItem;
use App\Models\Conversation;
use App\Http\Resources\LibraryItemResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

class LibraryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $items = LibraryItem::where('user_id', $request->user()->id)
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->when($request->filled('project_id'), fn ($query) => $query->where('project_id', $request->integer('project_id')))
            ->orderByDesc('updated_at')
            ->paginate(20);

        return Response::success('Library items retrieved.', [
            'items' => $items->getCollection()
                ->map(fn (LibraryItem $item): array => (new LibraryItemResource($item))->resolve($request))
                ->values(),
        ], 200, [
            'current_page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
            'per_page' => $items->perPage(),
            'total' => $items->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'max:32', Rule::in(['conversation', 'prompt', 'note', 'file'])],
            'title' => [
                Rule::requiredIf($request->input('type') !== 'file'),
                'nullable',
                'string',
                'max:255',
            ],
            'content' => ['nullable', 'string', 'max:50000'],
            'metadata' => ['nullable', 'array'],
            'project_id' => ['nullable', 'integer'],
            'source_conversation_id' => ['nullable', 'integer'],
            'file' => [
                $request->input('type') === 'file' ? 'required' : 'prohibited',
                'file',
                'max:10240',
            ],
        ]);

        $this->validateOwnedProjectAndConversation($request, $validated);

        $file = $validated['file'] ?? null;
        unset($validated['file']);

        $item = new LibraryItem($validated);
        $item->user_id = $request->user()->id;

        if ($file !== null) {
            $path = $file->store('library-files/'.$request->user()->id, 'local');

            if (! is_string($path) || $path === '') {
                Log::error('Unable to store a library file.', ['user_id' => $request->user()->id]);

                return Response::error('Unable to save the uploaded file.', 500);
            }

            $originalFilename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
            $item->title = ($validated['title'] ?? null) ?: $originalFilename;
            $item->file_path = $path;
            $item->original_filename = $originalFilename;
            $item->mime_type = $file->getMimeType();
            $item->file_size = $file->getSize();
        }

        try {
            $item->save();
        } catch (Throwable $exception) {
            if ($file !== null && ! Storage::disk('local')->delete($item->file_path)) {
                Log::error('Unable to clean up an orphaned library file.', [
                    'user_id' => $request->user()->id,
                ]);
            }

            throw $exception;
        }

        return Response::success('Library item created.', [
            'item' => (new LibraryItemResource($item))->resolve($request),
        ], 201);
    }

    public function show(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);

        return Response::success('Library item retrieved.', [
            'item' => (new LibraryItemResource($item))->resolve($request),
        ]);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);
        $validated = $request->validate([
            'type' => ['sometimes', 'string', 'max:32', Rule::in(['conversation', 'prompt', 'note', 'file'])],
            'title' => ['sometimes', 'string', 'max:255'],
            'content' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'project_id' => ['sometimes', 'nullable', 'integer'],
            'source_conversation_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $this->validateOwnedProjectAndConversation($request, $validated);
        $item->update($validated);

        return Response::success('Library item updated.', [
            'item' => (new LibraryItemResource($item->fresh()))->resolve($request),
        ]);
    }

    public function destroy(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);
        $item->delete();

        return Response::success('Library item deleted.');
    }

    public function download(Request $request, int $itemId)
    {
        $item = LibraryItem::where('user_id', $request->user()->id)
            ->where('type', 'file')
            ->findOrFail($itemId);

        if (! $item->file_path || ! Storage::disk('local')->exists($item->file_path)) {
            return Response::error('Library file not found.', 404);
        }

        return Storage::disk('local')->download(
            $item->file_path,
            $item->original_filename,
            ['Content-Type' => $item->mime_type ?? 'application/octet-stream']
        );
    }

    private function validateOwnedProjectAndConversation(Request $request, array $validated): void
    {
        if (isset($validated['project_id'])) {
            Project::where('user_id', $request->user()->id)->findOrFail($validated['project_id']);
        }

        if (isset($validated['source_conversation_id'])) {
            Conversation::where('user_id', $request->user()->id)->findOrFail($validated['source_conversation_id']);
        }
    }
}
