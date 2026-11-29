<?php

namespace App\Http\Controllers\Ideas;

use App\Http\Controllers\OwnListController;
use App\Modules\Ideas\IdeaWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IdeaController extends OwnListController
{
    public function __construct(private readonly IdeaWriter $ideas)
    {
        parent::__construct($ideas);
    }

    protected function listing(): array
    {
        return ['ideas', [['created_at', 'desc']]];
    }

    public function convert(Request $request, string $id): JsonResponse
    {
        return $this->record($this->ideas->convert($request->user()->id, $id, $request->json()->all()));
    }
}
