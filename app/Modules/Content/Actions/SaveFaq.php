<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Catalog\Actions\CatalogInput;
use App\Modules\Catalog\Http\ExpectedVersion;
use App\Modules\Content\Models\Faq;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `POST /admin/content/faqs` and `PUT …/{id}` (spec § 3.3, decision 7):
 * question and answer required; topic defaults to "General". Audit
 * content.faq_saved `{published}`.
 */
final class SaveFaq
{
    /**
     * @param  array<string, mixed>  $input  validated request (camelCase keys)
     */
    public function __invoke(?string $id, array $input, ?int $expectedVersion = null): Faq
    {
        $question = CatalogInput::text($input['question'] ?? null);
        $answer = CatalogInput::text($input['answer'] ?? null);
        $errors = [];
        if ($question === null) {
            $errors['question'] = ['Question is required.'];
        }
        if ($answer === null) {
            $errors['answer'] = ['Answer is required.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($id, $input, $question, $answer, $expectedVersion): Faq {
            if ($id !== null) {
                $faq = Faq::query()->lockForUpdate()->find($id);
                if ($faq === null) {
                    throw new HttpException(404, 'FAQ not found.');
                }
                ExpectedVersion::assert($expectedVersion, $faq->version);
            } else {
                $faq = new Faq;
            }

            $keep = CatalogInput::keeper($input, $faq);
            $faq->fill([
                'question' => $question,
                'answer' => $answer,
                'topic' => CatalogInput::text($input['topic'] ?? null) ?? 'General',
                'sort_order' => $keep('sortOrder', 'sort_order', 0),
                'published' => $keep('published', 'published', true),
            ])->save();

            Audit::record('content.faq_saved', $faq, after: ['published' => $faq->published, 'topic' => $faq->topic], entityLabel: $faq->question);

            return $faq;
        });
    }
}
