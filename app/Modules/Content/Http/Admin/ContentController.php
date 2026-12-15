<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Admin;

use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Catalog\Http\InputCasts;
use App\Modules\Content\Actions\DeleteFaq;
use App\Modules\Content\Actions\DeleteInspirationItem;
use App\Modules\Content\Actions\SaveFaq;
use App\Modules\Content\Actions\SaveHomeContentBlock;
use App\Modules\Content\Actions\SaveInspirationItem;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff content management (spec § 3.3): inspiration, home blocks, FAQs.
 * Reads: any internal staff user; writes: `content.manage` (on the routes).
 */
final class ContentController
{
    // ------------------------------------------------------------ inspiration

    public function inspiration(): JsonResponse
    {
        $rows = InspirationItem::query()->orderByDesc('featured')->orderBy('sort_order')->orderByDesc('created_at')->get();

        return ApiResponse::data(InspirationItemResource::collection($rows));
    }

    public function storeInspiration(Request $request, SaveInspirationItem $save): JsonResponse
    {
        return ApiResponse::created(new InspirationItemResource($save(null, $this->inspirationInput($request))));
    }

    public function updateInspiration(Request $request, string $id, SaveInspirationItem $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);

        return ApiResponse::data(new InspirationItemResource($save($id, $this->inspirationInput($request), $expected)));
    }

    public function destroyInspiration(string $id, DeleteInspirationItem $delete): JsonResponse
    {
        $delete($id);

        return ApiResponse::noContent();
    }

    // ------------------------------------------------------------ home blocks

    public function home(): JsonResponse
    {
        $rows = HomeContentBlock::query()->orderBy('sort_order')->orderBy('created_at')->get();

        return ApiResponse::data(HomeContentBlockResource::collection($rows));
    }

    public function storeHome(Request $request, SaveHomeContentBlock $save): JsonResponse
    {
        return ApiResponse::created(new HomeContentBlockResource($save(null, $this->homeInput($request))));
    }

    public function updateHome(Request $request, string $id, SaveHomeContentBlock $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);

        return ApiResponse::data(new HomeContentBlockResource($save($id, $this->homeInput($request), $expected)));
    }

    // ------------------------------------------------------------ FAQs

    public function faqs(): JsonResponse
    {
        $rows = Faq::query()->orderBy('topic')->orderBy('sort_order')->orderBy('created_at')->get();

        return ApiResponse::data(FaqResource::collection($rows));
    }

    public function storeFaq(Request $request, SaveFaq $save): JsonResponse
    {
        return ApiResponse::created(new FaqResource($save(null, $this->faqInput($request))));
    }

    public function updateFaq(Request $request, string $id, SaveFaq $save): JsonResponse
    {
        $expected = ExpectedVersion::from($request);

        return ApiResponse::data(new FaqResource($save($id, $this->faqInput($request), $expected)));
    }

    public function destroyFaq(string $id, DeleteFaq $delete): JsonResponse
    {
        $delete($id);

        return ApiResponse::noContent();
    }

    // ------------------------------------------------------------ input

    /** @return array<string, mixed> */
    private function inspirationInput(Request $request): array
    {
        $input = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'imageUrl' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:30'],
            'tags.*' => ['nullable', 'string', 'max:50'],
            'serviceCategoryIds' => ['sometimes', 'nullable', 'array', 'max:50'],
            'serviceCategoryIds.*' => ['nullable', 'string', 'max:64'],
            'eventCategoryIds' => ['sometimes', 'nullable', 'array', 'max:50'],
            'eventCategoryIds.*' => ['nullable', 'string', 'max:64'],
            'published' => ['sometimes', 'nullable', 'boolean'],
            'featured' => ['sometimes', 'nullable', 'boolean'],
            'sortOrder' => ['sometimes', 'nullable', 'integer', 'between:-1000000,1000000'],
            'credit' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return InputCasts::apply($input, bools: ['published', 'featured'], ints: ['sortOrder']);
    }

    /** @return array<string, mixed> */
    private function homeInput(Request $request): array
    {
        $input = $request->validate([
            'kind' => ['sometimes', 'nullable', 'string', 'max:32'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'body' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'imageUrl' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'linkTarget' => ['sometimes', 'nullable', 'string', 'max:500'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            'sortOrder' => ['sometimes', 'nullable', 'integer', 'between:-1000000,1000000'],
            'startsOn' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'endsOn' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ], [
            'startsOn.date_format' => 'Use the format yyyy-MM-dd.',
            'endsOn.date_format' => 'Use the format yyyy-MM-dd.',
        ]);

        return InputCasts::apply($input, bools: ['active'], ints: ['sortOrder']);
    }

    /** @return array<string, mixed> */
    private function faqInput(Request $request): array
    {
        $input = $request->validate([
            'question' => ['sometimes', 'nullable', 'string', 'max:500'],
            'answer' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'topic' => ['sometimes', 'nullable', 'string', 'max:120'],
            'sortOrder' => ['sometimes', 'nullable', 'integer', 'between:-1000000,1000000'],
            'published' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return InputCasts::apply($input, bools: ['published'], ints: ['sortOrder']);
    }
}
