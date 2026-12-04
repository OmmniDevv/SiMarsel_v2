<?php

namespace App\Http\Controllers\CreativeDesk;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreativeDesk\CreativeDeskDashboardEditorContributionRequest;
use App\Http\Resources\CreativeDeskDashboardEditorContributionResource;
use App\Services\CreativeDeskDashboardEditorContributionService;

class CreativeDeskDashboardEditorContributionController extends Controller
{
    public function __construct(
        private CreativeDeskDashboardEditorContributionService $editorContributionService,
    ) {}

    public function __invoke(
        CreativeDeskDashboardEditorContributionRequest $request,
    ): CreativeDeskDashboardEditorContributionResource {
        return CreativeDeskDashboardEditorContributionResource::make(
            $this->editorContributionService->summary(
                $request->filter(),
                $request->page(),
                $request->perPage(),
            ),
        );
    }
}
