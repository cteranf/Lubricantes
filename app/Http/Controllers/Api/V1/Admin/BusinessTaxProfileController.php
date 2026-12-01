<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreBusinessTaxProfileVersionRequest;
use App\Services\BusinessTaxProfileService;
use Illuminate\Http\Request;

class BusinessTaxProfileController extends Controller
{
    public function __construct(private BusinessTaxProfileService $profiles) {}

    public function show(Request $request): array
    {
        $state = $this->profiles->present();
        $history = $this->profiles->history($request->integer('per_page', 10));

        return [
            'data' => $state + [
                'history' => [
                    'data' => $history->getCollection()->map(fn ($version): array => $this->profiles->versionResource($version))->values(),
                    'current_page' => $history->currentPage(),
                    'last_page' => $history->lastPage(),
                    'per_page' => $history->perPage(),
                    'total' => $history->total(),
                ],
            ],
        ];
    }

    public function store(StoreBusinessTaxProfileVersionRequest $request)
    {
        $result = $this->profiles->record($request->validated(), $request->user());
        $replayed = $result['replayed'];

        return response()->json([
            'message' => $replayed ? 'Se recuperó la versión ya registrada.' : 'La declaración tributaria quedó registrada para revisión.',
            'data' => [
                ...$this->profiles->present(),
                'version' => $this->profiles->versionResource($result['version']),
                'replayed' => $replayed,
            ],
        ], $replayed ? 200 : 201);
    }
}
