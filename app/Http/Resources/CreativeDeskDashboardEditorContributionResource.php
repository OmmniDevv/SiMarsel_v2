<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CreativeDeskDashboardEditorContributionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'filter' => $this->resource['filter'],
            'is_empty' => $this->resource['is_empty'],
            'metric_definitions' => $this->resource['metric_definitions'],
            'summary' => $this->resource['summary'],
            'divisions' => $this->resource['divisions'],
            'items' => $this->resource['items'],
            'pagination' => $this->resource['pagination'],
            'data_limitations' => $this->resource['data_limitations'],
        ];
    }
}
