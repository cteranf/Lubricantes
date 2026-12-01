<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CatalogService;
use Illuminate\Http\Request;

class PublicServiceCatalogController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $query = CatalogService::query()->where('is_active', true);
        if (filled($data['search'] ?? null)) {
            $term = trim($data['search']);
            $query->where(fn ($builder) => $builder
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('code', 'like', '%'.$term.'%')
                ->orWhere('normalized_code', 'like', '%'.CatalogService::normalizeCode($term).'%'));
        }
        $services = $query->orderBy('name')->orderBy('id')->paginate($data['per_page'] ?? 20);

        return response()->json([
            'data' => $services->getCollection()->map(fn (CatalogService $service): array => [
                'id' => (int) $service->id,
                'code' => (string) $service->code,
                'name' => (string) $service->name,
                'description' => $service->description,
                'price' => (string) $service->price,
                'currency' => (string) $service->currency,
                'estimated_duration_minutes' => $service->estimated_duration_minutes,
                'tax_affectation' => $service->tax_affectation,
            ])->values(),
            'meta' => [
                'current_page' => $services->currentPage(),
                'last_page' => $services->lastPage(),
                'per_page' => $services->perPage(),
                'total' => $services->total(),
            ],
        ]);
    }
}
