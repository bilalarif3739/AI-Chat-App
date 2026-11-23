<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;

class ProjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $projects = Project::where('user_id', $request->user()->id)
            ->where('is_archived', $request->boolean('archived', false))
            ->orderByDesc('updated_at')
            ->paginate(20);

        return Response::success('Projects retrieved.', ['projects' => $projects->getCollection()], 200, [
            'current_page' => $projects->currentPage(),
            'last_page' => $projects->lastPage(),
            'per_page' => $projects->perPage(),
            'total' => $projects->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'instructions' => ['nullable', 'string', 'max:50000'],
            //'color' => ['nullable', 'string', 'max:32'],
        ]);

        $project = new Project($validated);
        $project->user_id = $request->user()->id;
        $project->save();

        return Response::success('Project created.', ['project' => $project], 201);
    }

    public function show(Request $request, int $projectId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)
            ->withCount(['conversations', 'libraryItems'])
            ->findOrFail($projectId);

        return Response::success('Project retrieved.', ['project' => $project]);
    }

    public function update(Request $request, int $projectId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)->findOrFail($projectId);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:50000'],
            //'color' => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_archived' => ['sometimes', 'boolean'],
        ]);

        $project->update($validated);

        return Response::success('Project updated.', ['project' => $project->fresh()]);
    }

    public function destroy(Request $request, int $projectId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)->findOrFail($projectId);
        $project->delete();

        return Response::success('Project deleted.');
    }

    public function attachConversation(Request $request, int $projectId, int $conversationId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)->findOrFail($projectId);
        $conversation = Conversation::where('user_id', $request->user()->id)->findOrFail($conversationId);
        $project->conversations()->syncWithoutDetaching([$conversation->id]);

        return Response::success('Conversation added to project.', ['project_id' => $project->id, 'conversation_id' => $conversation->id]);
    }

    public function detachConversation(Request $request, int $projectId, int $conversationId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)->findOrFail($projectId);
        $project->conversations()->detach($conversationId);

        return Response::success('Conversation removed from project.');
    }

    public function conversations(Request $request, int $projectId): JsonResponse
    {
        $project = Project::where('user_id', $request->user()->id)->findOrFail($projectId);
        $conversations = $project->conversations()
            ->orderByDesc('updated_at')
            ->paginate(20);

        return Response::success('Project conversations retrieved.', ['conversations' => $conversations->getCollection()], 200, [
            'current_page' => $conversations->currentPage(),
            'last_page' => $conversations->lastPage(),
            'per_page' => $conversations->perPage(),
            'total' => $conversations->total(),
        ]);
    }
}
