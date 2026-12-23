<?php

namespace App\Http\Resources;

use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * @mixin Post
 */
class WrappedPostResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'heading' => $this->resource->title,
            'author' => $this->whenLoaded('user', fn () => ['name' => 'Joe']),
            'user' => UserResource::make($this->whenLoaded('user')),
            'picked' => $this->resource->only(['id', 'title']),
            $this->merge(Arr::only(parent::toArray($request), ['id', 'body'])),
            $this->mergeWhen($request->has('extra'), ['extra' => 1]),
        ];
    }
}
