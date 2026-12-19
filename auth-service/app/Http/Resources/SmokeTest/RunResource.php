<?php

namespace App\Http\Resources\SmokeTest;

use App\Services\SmokeTest\Readiness;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->attributesToArray() + [
            'duration_seconds' => max(0, (int) $this->started_at->diffInSeconds($this->finalized_at ?? now())),
            'summary' => Readiness::calculate($this->items),
        ];
    }
}
