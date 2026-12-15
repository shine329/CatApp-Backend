<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Admin;

use App\Modules\Catalog\Actions\SaveEventCategory;
use App\Modules\Catalog\Actions\SaveServiceCategory;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Http\InputCasts;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff catalogue: event and service categories (spec § 2.4). Reads: any
 * internal staff user; writes: `catalog.manage` (event categories also
 * `content.manage`), set on the routes.
 */
final class CatalogController
{
    /** `GET /admin/catalog/event-categories` — all, inactive included. */
    public function eventCategories(): JsonResponse
    {
        $rows = EventCategory::query()->with('recommendedServices')->orderBy('sort_order')->orderBy('id')->get();

        return ApiResponse::data(EventCategoryResource::collection($rows));
    }

    public function storeEventCategory(Request $request, SaveEventCategory $save): JsonResponse
    {
        $category = $save(null, $this->eventCategoryInput($request));

        return ApiResponse::created(new EventCategoryResource($category));
    }

    public function updateEventCategory(Request $request, string $id, SaveEventCategory $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);
        $category = $save($id, $this->eventCategoryInput($request), $expected);

        return ApiResponse::data(new EventCategoryResource($category));
    }

    /** `GET /admin/catalog/service-categories` — all, inactive included. */
    public function serviceCategories(): JsonResponse
    {
        $rows = ServiceCategory::query()->with('eventCategories')->orderBy('sort_order')->orderBy('id')->get();

        return ApiResponse::data(ServiceCategoryResource::collection($rows));
    }

    public function storeServiceCategory(Request $request, SaveServiceCategory $save): JsonResponse
    {
        $service = $save(null, $this->serviceCategoryInput($request));

        return ApiResponse::created(new ServiceCategoryResource($service));
    }

    public function updateServiceCategory(Request $request, string $id, SaveServiceCategory $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);
        $service = $save($id, $this->serviceCategoryInput($request), $expected);

        return ApiResponse::data(new ServiceCategoryResource($service));
    }

    /** @return array<string, mixed> */
    private function eventCategoryInput(Request $request): array
    {
        $input = $request->validate([
            'id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'coverImageUrl' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'iconKey' => ['sometimes', 'nullable', 'string', 'max:64'],
            'recommendedServiceIds' => ['sometimes', 'nullable', 'array', 'max:100'],
            'recommendedServiceIds.*' => ['nullable', 'string', 'max:64'],
            'sortOrder' => ['sometimes', 'nullable', 'integer', 'between:-1000000,1000000'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            'isCustom' => ['sometimes', 'nullable', 'boolean'],
            'questionsSchemaKey' => ['sometimes', 'nullable', 'string', 'max:64'],
        ], ['name.required' => 'Name is required.']);

        return InputCasts::apply($input, bools: ['active', 'isCustom'], ints: ['sortOrder']);
    }

    /** @return array<string, mixed> */
    private function serviceCategoryInput(Request $request): array
    {
        $input = $request->validate([
            'id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'iconKey' => ['sometimes', 'nullable', 'string', 'max:64'],
            'imageUrl' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'parentId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'formSchemaId' => ['sometimes', 'nullable', 'string', 'max:64'],
            'eventCategoryIds' => ['sometimes', 'nullable', 'array', 'max:100'],
            'eventCategoryIds.*' => ['nullable', 'string', 'max:64'],
            'sortOrder' => ['sometimes', 'nullable', 'integer', 'between:-1000000,1000000'],
            'active' => ['sometimes', 'nullable', 'boolean'],
        ], ['name.required' => 'Name is required.']);

        return InputCasts::apply($input, bools: ['active'], ints: ['sortOrder']);
    }
}
