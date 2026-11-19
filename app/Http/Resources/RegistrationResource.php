<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RegistrationResource extends JsonResource
{

   
    public function toArray(Request $request): array
    {
        
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role'=>  $this->role,
            'avatar' => $this->avatar,
            'created_at' => now(),//$this->created_at->format('Y-m-d H:i:s'),
        ];
    }
}
