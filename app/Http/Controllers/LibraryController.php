<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\LibraryItem;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\Rule;

class LibraryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $items = LibraryItem::where('user_id', $request->user()->id)
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')->toString()))
            ->when($request->filled('project_id'), fn ($query) => $query->where('project_id', $request->integer('project_id')))
            ->orderByDesc('updated_at')
            ->paginate(20);

        return Response::success('Library items retrieved.', ['items' => $items->getCollection()], 200, [
            'current_page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
            'per_page' => $items->perPage(),
            'total' => $items->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'max:32', Rule::in(['conversation', 'prompt', 'note', 'file', 'image'])],
            'title' => [
                Rule::requiredUnless(in_array($request->input('type'), ['file', 'image'], true)),
                'nullable',
                'string',
                'max:255',
            ],
            'content' => ['nullable', 'string', 'max:50000'],
            'metadata' => ['nullable', 'array'],
            'project_id' => ['nullable', 'integer'],
            'source_conversation_id' => ['nullable', 'integer'],
            'file' => [
                Rule::requiredIf(in_array($request->input('type'), ['file', 'image'], true)),
                'nullable',
                'file',
                'max:20480',
                ...($request->input('type') === 'image' ? ['image'] : []),
                Rule::prohibitedIf(! in_array($request->input('type'), ['file', 'image'], true)),
            ],
        ]);

        $this->validateOwnedProjectAndConversation($request, $validated);

        unset($validated['file']);

        if ($request->hasFile('file')) {
            $uploadedFile = $request->file('file');
            $filePath = $uploadedFile->store("library/{$request->user()->id}", 'local');

            if (! is_string($filePath) || $filePath === '') {
                return Response::error('Uploaded file could not be stored.', 500);
            }

            $validated['file_path'] = $filePath;

            if (! filled($validated['title'] ?? null)) {
                $validated['title'] = pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME);
            }
        }

        $item = new LibraryItem($validated);
        $item->user_id = $request->user()->id;
        $item->save();

        return Response::success('Library item created.', ['item' => $item], 201);
    }

    public function show(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);

        return Response::success('Library item retrieved.', ['item' => $item]);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);
        $type = $request->input('type', $item->type);
        $validated = $request->validate([
            'type' => ['sometimes', 'string', 'max:32', Rule::in(['conversation', 'prompt', 'note', 'file', 'image'])],
            'title' => ['sometimes', 'string', 'max:255'],
            'content' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'project_id' => ['sometimes', 'nullable', 'integer'],
            'source_conversation_id' => ['sometimes', 'nullable', 'integer'],
            'file' => [
                Rule::requiredIf($type === 'image' && ! $item->file_path),
                'nullable',
                'file',
                'max:20480',
                ...($type === 'image' ? ['image'] : []),
                Rule::prohibitedIf(! in_array($type, ['file', 'image'], true)),
            ],
        ]);

        $this->validateOwnedProjectAndConversation($request, $validated);
        unset($validated['file']);

        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->store("library/{$request->user()->id}", 'local');

            if (! is_string($filePath) || $filePath === '') {
                return Response::error('Uploaded file could not be stored.', 500);
            }

            $validated['file_path'] = $filePath;
        }

        $item->update($validated);

        return Response::success('Library item updated.', ['item' => $item->fresh()]);
    }

    public function destroy(Request $request, int $itemId): JsonResponse
    {
        $item = LibraryItem::where('user_id', $request->user()->id)->findOrFail($itemId);
        $item->delete();

        return Response::success('Library item deleted.');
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
