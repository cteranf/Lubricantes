<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveCatalogServiceRequest;
use App\Http\Resources\AdminCatalogServiceResource;
use App\Models\CatalogService;
use App\Support\ServiceUnitCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceCatalogController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'in:0,1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $query = CatalogService::query();

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $pattern = '%'.$term.'%';
            $query->where(function ($builder) use ($pattern): void {
                $builder->whereRaw("code LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', $filters['is_active'] === '1');
        }

        $paginator = $query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 15)->withQueryString();

        return response()->json([
            'data' => AdminCatalogServiceResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'service_units' => ServiceUnitCatalog::UNITS,
            ],
        ]);
    }

    public function show(CatalogService $service)
    {
        return response()->json((new AdminCatalogServiceResource($service))->resolve(request()));
    }

    public function store(SaveCatalogServiceRequest $request)
    {
        try {
            $service = CatalogService::query()->create($this->attributes($request->validated()));
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages(['code' => ['Ya existe un servicio con este código normalizado.']]);
        }

        return response()->json((new AdminCatalogServiceResource($service))->resolve($request), 201);
    }

    public function update(SaveCatalogServiceRequest $request, CatalogService $service)
    {
        try {
            $service = DB::transaction(function () use ($request, $service): CatalogService {
                $locked = CatalogService::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
                $locked->fill($this->attributes($request->validated()))->save();

                return $locked->refresh();
            }, 3);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages(['code' => ['Ya existe un servicio con este código normalizado.']]);
        }

        return response()->json((new AdminCatalogServiceResource($service))->resolve($request));
    }

    public function status(Request $request, CatalogService $service)
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $service = DB::transaction(function () use ($data, $service): CatalogService {
            $locked = CatalogService::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            $locked->is_active = (bool) $data['is_active'];
            $locked->save();

            return $locked->refresh();
        }, 3);

        return response()->json((new AdminCatalogServiceResource($service))->resolve($request));
    }

    private function attributes(array $data): array
    {
        unset($data['normalized_code']);
        $data['normalized_code'] = CatalogService::normalizeCode($data['code']);
        $data['currency'] = 'PEN';
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $data;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $errorCode = $exception->errorInfo[1] ?? null;
        $message = strtolower($exception->getMessage());

        return $errorCode === 1062
            || str_contains($message, 'unique constraint failed')
            || str_contains($message, 'duplicate entry');
    }
}
