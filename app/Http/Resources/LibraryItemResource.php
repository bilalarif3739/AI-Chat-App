<?php

namespace App\Http\Resources;

use App\Models\LibraryItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LibraryItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var LibraryItem $item */
        $item = $this->resource;

        return [
            'id' => $item->id,
            'type' => $item->type,
            'title' => $item->title,
            'content' => $item->content,
            'metadata' => $item->metadata,
            'project_id' => $item->project_id,
            'source_conversation_id' => $item->source_conversation_id,
            'file' => $item->file_path === null ? null : [
                'original_filename' => $item->original_filename,
                'mime_type' => $item->mime_type,
                'size_bytes' => $item->file_size,
                'download_url' => route('library-items.file', ['itemId' => $item->id], false),
            ],
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }
}
