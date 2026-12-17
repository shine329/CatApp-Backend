<?php

declare(strict_types=1);

namespace App\Modules\Partners\Http\Admin;

use App\Modules\Content\Domain\PublicImage;
use App\Modules\Customers\Models\InternalNote;
use App\Modules\Files\Http\AttachmentResource;
use App\Modules\Partners\Models\PartnerDocument;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerPortfolioItem;
use App\Modules\Partners\Models\PartnerService;
use App\Modules\Partners\Models\PartnerVerification;
use App\Modules\Partners\Models\ServicePartner;
use App\Modules\Partners\Support\PartnerInput;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Console `ServicePartner` (catapp-admin `core/models/people.ts`, spec § 5.2).
 * Used by `/admin` (with internal notes) and by the partner's own profile on
 * `/partner` (internal notes always `[]`). Bank details are never exposed;
 * only `bankDetailsOnFile`.
 *
 * @property ServicePartner $resource
 */
final class ServicePartnerResource extends JsonResource
{
    public function __construct(ServicePartner $resource, private readonly string $surface = 'admin')
    {
        parent::__construct($resource);
    }

    /** Relations the resource reads; load them with `$partner->load(...)`. */
    public const RELATIONS = ['services', 'packages', 'portfolio', 'documents.attachment', 'verificationHistory'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;
        $p->loadMissing(self::RELATIONS);
        $commission = $p->currentCommission();

        $internalNotes = [];
        if ($this->surface === 'admin') {
            $internalNotes = InternalNote::query()
                ->where('subject_type', $p->getMorphClass())
                ->where('subject_id', $p->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (InternalNote $n): array => [
                    'id' => $n->id,
                    'text' => $n->text,
                    'authorId' => $n->author_id,
                    'authorName' => $n->author_name,
                    'at' => $n->created_at->toIso8601ZuluString(),
                ])->all();
        }

        return array_filter([
            'id' => $p->id,
            'reference' => $p->reference,
            'businessName' => $p->business_name,
            'contactName' => $p->contact_name,
            'phone' => $p->phone,
            'email' => $p->email,
            'city' => $p->city,
            'address' => $p->address,
            'services' => $p->services->map(fn (PartnerService $s): array => array_filter([
                'serviceCategoryId' => $s->service_category_id,
                'startingPrice' => $s->starting_price,
                'description' => $s->description,
            ], fn ($v) => $v !== null))->values()->all(),
            'serviceAreas' => PartnerInput::canonicalAreas($p->service_areas),
            'verification' => $p->verification_status->value,
            'accountStatus' => $p->account_status->value,
            'description' => $p->description,
            'yearsOfExperience' => $p->years_of_experience,
            'dailyCapacity' => $p->daily_capacity,
            'documents' => $p->documents->map(fn (PartnerDocument $d): array => array_filter([
                'id' => $d->id,
                'type' => $d->type->value,
                'label' => $d->label,
                'attachment' => (new AttachmentResource($d->attachment, $this->surface))->toArray($request),
                'status' => $d->status->value,
                'note' => $d->note,
            ], fn ($v) => $v !== null))->values()->all(),
            'verificationHistory' => $p->verificationHistory->map(fn (PartnerVerification $v): array => array_filter([
                'id' => $v->id,
                'action' => $v->action->value,
                'note' => $v->note,
                'byId' => $v->by_id ?? 'system',
                'byName' => $v->by_name,
                'at' => $v->at->toIso8601ZuluString(),
            ], fn ($x) => $x !== null))->values()->all(),
            'packages' => $p->packages->map(fn (PartnerPackage $k): array => array_filter([
                'id' => $k->id,
                'serviceCategoryId' => $k->service_category_id,
                'name' => $k->name,
                'description' => $k->description,
                'startingPrice' => $k->starting_price,
            ], fn ($v) => $v !== null))->values()->all(),
            'portfolio' => $p->portfolio->map(fn (PartnerPortfolioItem $i): array => array_filter([
                'id' => $i->id,
                'imageUrl' => PublicImage::present($i->image_url),
                'caption' => $i->caption,
                'serviceCategoryId' => $i->service_category_id,
            ], fn ($v) => $v !== null))->values()->all(),
            'commission' => $commission?->toApi(),
            'internalNotes' => $internalNotes,
            'bankDetailsOnFile' => $p->getRawOriginal('bank_details') !== null,
            'createdAt' => $p->created_at?->toIso8601ZuluString(),
            'source' => $p->source->value,
            'relationshipManagerId' => $p->relationship_manager_id,
            'logoColor' => $p->logo_color,
            'version' => $p->version,
            'location' => $p->locationApi(),
        ], fn ($v, $k) => $v !== null || $k === 'location', ARRAY_FILTER_USE_BOTH);
    }
}
