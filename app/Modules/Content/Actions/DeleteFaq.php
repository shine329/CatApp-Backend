<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Content\Models\Faq;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** `DELETE /admin/content/faqs/{id}` — hard delete. Audit content.faq_deleted. */
final class DeleteFaq
{
    public function __invoke(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $faq = Faq::query()->lockForUpdate()->find($id);
            if ($faq === null) {
                throw new HttpException(404, 'FAQ not found.');
            }
            $faq->delete();

            Audit::record('content.faq_deleted', $faq, before: ['question' => $faq->question, 'topic' => $faq->topic], entityLabel: $faq->question);
        });
    }
}
