<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Domain\FormFieldDefinitions;
use App\Modules\Catalog\Domain\FormSchemaStatus;
use App\Modules\Catalog\Models\EventCategory;
use App\Modules\Catalog\Models\FormSchema;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Catalog\Support\PublicCatalogCache;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reference catalogue (spec § 2, decision 5), ported from the customer app's
 * mock catalogue (CatApp/lib/data/mock/seed_catalog.dart), which the console
 * mock (catapp-admin/src/app/data/mock/seed-catalog.ts) copies: the same ids,
 * names, images and form fields.
 *
 *   - 16 service categories, each with a published form v1 (key = service id);
 *   - 13 event categories with ordered recommended services; `eventCategoryIds`
 *     of a service = the event types that recommend it (console mock rule);
 *   - event-level question forms `event_wedding`, `event_birthday`,
 *     `event_corporate` (mobile `EventCategory.questions`).
 *
 * Idempotent: categories are upserted by id (re-running resets the seeded rows
 * to these values; rows staff created are left alone). A form is created only
 * when its key has no version yet: published versions are immutable, and staff
 * may have published newer ones.
 */
final class CatalogSeeder extends Seeder
{
    private const SEEDED_BY = 'System seed';

    public function run(): void
    {
        DB::transaction(function (): void {
            $now = Carbon::now();

            foreach (self::formSchemas() as $key => [$title, $fields]) {
                if (FormSchema::query()->where('schema_key', $key)->exists()) {
                    continue;
                }
                FormSchema::query()->create([
                    'schema_key' => $key,
                    'version' => 1,
                    'status' => FormSchemaStatus::Published,
                    'title' => $title,
                    'fields' => FormFieldDefinitions::normalize($fields),
                    'published_at' => $now,
                    'published_by_name' => self::SEEDED_BY,
                ]);
            }

            foreach (self::serviceCategories() as $i => [$id, $name, $description, $iconKey, $imageUrl]) {
                $service = ServiceCategory::query()->find($id) ?? new ServiceCategory;
                $service->id = $id;
                $service->fill([
                    'name' => $name,
                    'description' => $description,
                    'icon_key' => $iconKey,
                    'image_url' => $imageUrl,
                    'parent_id' => null,
                    'form_schema_key' => $id,
                    'sort_order' => $i + 1,
                    'active' => true,
                ]);
                if ($service->isDirty() || ! $service->exists) {
                    $service->save();
                }
            }

            $events = self::eventCategories();
            foreach ($events as $i => $e) {
                $category = EventCategory::query()->find($e['id']) ?? new EventCategory;
                $category->id = $e['id'];
                $category->fill([
                    'name' => $e['name'],
                    'description' => $e['description'],
                    'cover_image_url' => $e['cover'],
                    'icon_key' => $e['icon'],
                    'sort_order' => $i + 1,
                    'active' => true,
                    'is_custom' => $e['custom'] ?? false,
                    'questions_schema_key' => $e['questions'] ?? null,
                ]);
                if ($category->isDirty() || ! $category->exists) {
                    $category->save();
                }

                $sync = [];
                foreach ($e['services'] as $n => $serviceId) {
                    $sync[$serviceId] = ['sort_order' => $n + 1];
                }
                $category->recommendedServices()->sync($sync);
            }

            // A service applies to every event type that recommends it.
            foreach (self::serviceCategories() as [$serviceId]) {
                $eventIds = [];
                foreach ($events as $e) {
                    if (in_array($serviceId, $e['services'], true)) {
                        $eventIds[] = $e['id'];
                    }
                }
                ServiceCategory::query()->findOrFail($serviceId)->eventCategories()->sync($eventIds);
            }
        });

        PublicCatalogCache::flush();
    }

    private static function img(string $id, int $w = 900): string
    {
        return "https://images.unsplash.com/photo-{$id}?w={$w}&q=75&auto=format&fit=crop";
    }

    /**
     * Mobile `_f`.
     *
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    private static function f(string $id, string $label, string $type, array $o = []): array
    {
        return ['id' => $id, 'label' => $label, 'type' => $type, 'required' => false, 'options' => [], 'active' => true, ...$o];
    }

    /** @return array<string, mixed> */
    private static function extra(): array
    {
        return self::f('additional', 'Additional requirements', 'longText', ['hint' => 'Anything the team should know']);
    }

    /**
     * schema key => [title, fields].
     *
     * @return array<string, array{0: string|null, 1: list<array<string, mixed>>}>
     */
    private static function formSchemas(): array
    {
        $f = self::f(...);
        $req = ['required' => true];
        $when = fn (string $fieldId, mixed $equals): array => ['visibleWhen' => ['fieldId' => $fieldId, 'equals' => $equals]];

        return [
            'catering' => ['Catering', [
                $f('guests', 'Guest count for catering', 'number', [...$req, 'min' => 1, 'max' => 100000, 'allowUndecided' => true]),
                $f('mealType', 'Meals required', 'multiSelect', [...$req, 'options' => ['Breakfast', 'Lunch', 'Dinner', 'Snacks', 'Hi-tea']]),
                $f('foodPreference', 'Food preference', 'singleSelect', [...$req, 'options' => ['Vegetarian only', 'Non-vegetarian only', 'Both veg and non-veg']]),
                $f('cuisine', 'Cuisine preference', 'multiSelect', ['options' => ['Kerala', 'South Indian', 'North Indian', 'Chinese', 'Continental', 'Arabic', 'Fusion']]),
                $f('serviceStyle', 'Service style', 'singleSelect', [...$req, 'options' => ['Buffet', 'Plated / served at table', 'Banana-leaf sadya', 'Mixed']]),
                $f('liveCounters', 'Live counters', 'boolean'),
                $f('liveCounterTypes', 'Which live counters?', 'multiSelect', ['options' => ['Dosa', 'Chaat', 'Pasta', 'Grill', 'Desserts', 'Juices'], ...$when('liveCounters', true)]),
                $f('dietary', 'Special dietary requirements', 'text', ['hint' => 'Jain, diabetic-friendly, allergies…']),
                $f('servingStaff', 'Serving staff required', 'boolean'),
                $f('menuReferences', 'Menu references', 'image'),
                self::extra(),
            ]],
            'photography' => ['Photography', [
                $f('styles', 'Photography style', 'multiSelect', [...$req, 'options' => ['Candid', 'Traditional', 'Pre-event shoot', 'Portraits']]),
                $f('coverageHours', 'Coverage duration (hours)', 'number', [...$req, 'min' => 1, 'max' => 72, 'allowUndecided' => true]),
                $f('locations', 'Number of locations', 'number', ['min' => 1, 'max' => 20]),
                $f('drone', 'Drone coverage', 'boolean'),
                $f('album', 'Album requirement', 'singleSelect', ['options' => ['No album', 'One premium album', 'Two albums', 'Digital album only']]),
                $f('references', 'Reference photographs', 'image'),
                self::extra(),
            ]],
            'videography' => ['Videography', [
                $f('styles', 'Video style', 'multiSelect', [...$req, 'options' => ['Cinematic highlights', 'Traditional full coverage', 'Documentary', 'Live streaming']]),
                $f('coverageHours', 'Coverage duration (hours)', 'number', [...$req, 'min' => 1, 'max' => 72, 'allowUndecided' => true]),
                $f('drone', 'Drone coverage', 'boolean'),
                $f('teaser', 'Teaser for social media', 'boolean'),
                $f('references', 'Reference videos or stills', 'image'),
                self::extra(),
            ]],
            'decoration' => ['Stage and decoration', [
                $f('theme', 'Preferred theme', 'singleSelect', [...$req, 'options' => ['Traditional', 'Floral garden', 'Royal', 'Minimal modern', 'Rustic', 'Kids theme', 'Corporate branded', 'Help me decide']]),
                $f('colours', 'Colour preferences', 'text', ['hint' => 'e.g. ivory, gold and blush']),
                $f('stage', 'Stage requirements', 'singleSelect', ['options' => ['Main stage', 'Mandap', 'Backdrop only', 'No stage']]),
                $f('floral', 'Floral decoration', 'boolean'),
                $f('entrance', 'Entrance decoration', 'boolean'),
                $f('setting', 'Setup location', 'singleSelect', ['options' => ['Indoor', 'Outdoor', 'Both']]),
                $f('references', 'Decoration references', 'image'),
                self::extra(),
            ]],
            'sound_lighting' => ['Sound and lighting', [
                $f('durationHours', 'Event duration (hours)', 'number', [...$req, 'min' => 1, 'max' => 48, 'allowUndecided' => true]),
                $f('audience', 'Expected audience size', 'number', ['min' => 1, 'max' => 100000]),
                $f('microphones', 'Microphones', 'singleSelect', ['options' => ['None', '1–2 wireless', '3–5 wireless', 'More than 5']]),
                $f('speakers', 'Speaker setup', 'singleSelect', ['options' => ['Small room', 'Hall', 'Outdoor / large audience']]),
                $f('djSetup', 'DJ setup required', 'boolean'),
                $f('stageLighting', 'Stage lighting', 'boolean'),
                $f('led', 'LED display wall', 'boolean'),
                self::extra(),
            ]],
            'venue' => ['Event venue', [
                $f('area', 'Location preference', 'text', [...$req, 'hint' => 'Area or landmark']),
                $f('capacity', 'Expected capacity', 'number', [...$req, 'min' => 1, 'max' => 100000, 'allowUndecided' => true]),
                $f('type', 'Venue type', 'singleSelect', ['options' => ['Indoor hall', 'Outdoor lawn', 'Beach / waterfront', 'Hotel ballroom', 'Open to suggestions']]),
                $f('ac', 'Air conditioning', 'boolean'),
                $f('parking', 'Parking required', 'boolean'),
                $f('rooms', 'Accommodation rooms needed', 'number', ['min' => 0, 'max' => 500]),
                $f('accessibility', 'Accessibility requirements', 'text', ['hint' => 'Ramps, lifts, accessible restrooms…']),
                $f('facilities', 'Other facilities', 'multiSelect', ['options' => ['Green room', 'Kitchen access', 'Generator backup', 'Valet']]),
                self::extra(),
            ]],
            'makeup' => ['Makeup and styling', [
                $f('people', 'Number of people', 'number', [...$req, 'min' => 1, 'max' => 50]),
                $f('looks', 'Looks required', 'multiSelect', ['options' => ['Bridal', 'Groom', 'Party makeup', 'Hairstyling', 'Saree draping']]),
                $f('trial', 'Trial session', 'boolean'),
                $f('references', 'Look references', 'image'),
                self::extra(),
            ]],
            'entertainment' => ['Entertainment', [
                $f('acts', 'Type of entertainment', 'multiSelect', [...$req, 'options' => ['Live band', 'Classical performance', 'Magician', 'Stand-up comedy', 'Kids entertainer', 'Dance troupe', 'Anchor / emcee']]),
                $f('duration', 'Performance duration (hours)', 'number', ['min' => 1, 'max' => 12]),
                $f('audienceAge', 'Audience', 'singleSelect', ['options' => ['Adults', 'Children', 'Mixed']]),
                self::extra(),
            ]],
            'dj_music' => ['DJ and live music', [
                $f('format', 'Format', 'singleSelect', [...$req, 'options' => ['DJ', 'Live band', 'DJ + live musicians', 'Acoustic']]),
                $f('hours', 'Hours of music', 'number', ['min' => 1, 'max' => 12]),
                $f('genres', 'Preferred genres', 'multiSelect', ['options' => ['Bollywood', 'Malayalam', 'Tamil', 'English pop', 'Retro', 'EDM', 'Sufi']]),
                $f('danceFloor', 'Dance floor needed', 'boolean'),
                self::extra(),
            ]],
            'coordination' => ['Event coordination', [
                $f('scope', 'Coordination scope', 'singleSelect', [...$req, 'options' => ['Day-of coordination', 'Partial planning', 'Full planning']]),
                $f('coordinators', 'On-site coordinators', 'number', ['min' => 1, 'max' => 20]),
                $f('rehearsal', 'Rehearsal management', 'boolean'),
                self::extra(),
            ]],
            'tent_furniture' => ['Tent and furniture rental', [
                $f('items', 'Items needed', 'multiSelect', [...$req, 'options' => ['Shamiana / tent', 'Chairs', 'Round tables', 'Sofa seating', 'Carpet', 'Fans / coolers']]),
                $f('seating', 'Seating count', 'number', ['min' => 1, 'max' => 100000]),
                $f('setupDate', 'Setup date', 'date'),
                self::extra(),
            ]],
            'transportation' => ['Transportation', [
                $f('vehicles', 'Vehicles', 'multiSelect', [...$req, 'options' => ['Decorated car', 'Sedans', 'Tempo traveller', 'Bus', 'Vintage car']]),
                $f('trips', 'Approximate trips', 'number', ['min' => 1, 'max' => 200]),
                $f('pickupTime', 'First pickup time', 'time'),
                self::extra(),
            ]],
            'invitations' => ['Invitations and printing', [
                $f('format', 'Format', 'multiSelect', [...$req, 'options' => ['Printed cards', 'Digital invite', 'Video invite', 'Signage and banners']]),
                $f('quantity', 'Printed quantity', 'number', ['min' => 1, 'max' => 10000]),
                $f('languages', 'Languages', 'text', ['hint' => 'e.g. English and Malayalam']),
                $f('design', 'Design references', 'file'),
                self::extra(),
            ]],
            'return_gifts' => ['Return gifts', [
                $f('quantity', 'Quantity', 'number', [...$req, 'min' => 1, 'max' => 10000]),
                $f('budgetPerGift', 'Budget per gift (₹)', 'number', ['min' => 1]),
                $f('personalised', 'Personalised packaging', 'boolean'),
                self::extra(),
            ]],
            'security' => ['Security services', [
                $f('guards', 'Number of guards', 'number', [...$req, 'min' => 1, 'max' => 200]),
                $f('hours', 'Hours of cover', 'number', ['min' => 1, 'max' => 48]),
                $f('valet', 'Valet / parking management', 'boolean'),
                self::extra(),
            ]],
            'other_services' => ['Other services', [
                $f('describe', 'What do you need?', 'longText', [...$req, 'hint' => 'Describe the service you are looking for']),
                $f('references', 'References', 'image'),
            ]],

            // Event-level category questions (decision 5; mobile `_questions`).
            'event_wedding' => [null, [
                $f('tradition', 'Ceremony tradition', 'singleSelect', ['options' => ['Hindu', 'Christian', 'Muslim', 'Inter-faith', 'Civil / registered', 'Other']]),
                $f('functions', 'Functions to plan', 'multiSelect', ['options' => ['Mehendi', 'Haldi', 'Sangeet', 'Ceremony', 'Reception']]),
            ]],
            'event_birthday' => [null, [
                $f('age', 'Age being celebrated', 'number', ['min' => 0, 'max' => 120]),
                $f('theme', 'Party theme', 'text', ['hint' => 'e.g. Jungle safari, Space, Pastel']),
            ]],
            'event_corporate' => [null, [
                $f('company', 'Company name', 'text'),
                $f('gstInvoice', 'GST invoice required', 'boolean'),
            ]],
        ];
    }

    /**
     * [id, name, description, iconKey, imageUrl], in sort order.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private static function serviceCategories(): array
    {
        return [
            ['catering', 'Catering', 'Menus, buffets, live counters and serving staff.', 'catering', self::img('1555244162-803834f70033')],
            ['photography', 'Photography', 'Candid, traditional and portrait coverage.', 'photography', self::img('1452587925148-ce544e77e70d')],
            ['videography', 'Videography', 'Cinematic films, highlights and live streams.', 'videography', self::img('1502920917128-1aa500764cbd')],
            ['decoration', 'Stage and decoration', 'Stages, florals, entrances and themes.', 'decoration', self::img('1519167758481-83f550bb49b3')],
            ['sound_lighting', 'Sound and lighting', 'PA systems, microphones, stage lights and LED walls.', 'sound', self::img('1514525253161-7a46d19cd819')],
            ['venue', 'Event venue', 'Halls, lawns, ballrooms and waterfront venues.', 'venue', self::img('1505236858219-8359eb29e329')],
            ['makeup', 'Makeup and styling', 'Bridal, party makeup and hairstyling.', 'makeup', self::img('1487412947147-5cebf100ffc2')],
            ['entertainment', 'Entertainment', 'Performers, anchors and kids entertainers.', 'entertainment', self::img('1501386761578-eac5c94b800a')],
            ['dj_music', 'DJ and live music', 'DJs, live bands and acoustic sets.', 'music', self::img('1470225620780-dba8ba36b745')],
            ['coordination', 'Event coordination', 'Planners and on-the-day coordinators.', 'coordination', self::img('1511578314322-379afb476865')],
            ['tent_furniture', 'Tent and furniture', 'Shamianas, seating, tables and fittings.', 'tent', self::img('1464366400600-7168b8af9bc3')],
            ['transportation', 'Transportation', 'Guest transport and decorated cars.', 'transport', self::img('1449965408869-eaa3f722e40d')],
            ['invitations', 'Invitations and printing', 'Cards, digital invites and signage.', 'invitations', self::img('1513201099705-a9746e1e201f')],
            ['return_gifts', 'Return gifts', 'Curated and personalised return gifts.', 'gift', self::img('1549465220-1a8b9238cd48')],
            ['security', 'Security services', 'Guards, crowd and parking management.', 'security', self::img('1527529482837-4698179dc6ce')],
            ['other_services', 'Other services', 'Anything else your event needs.', 'other', self::img('1533174072545-7a4b6ad7a6c3')],
        ];
    }

    /**
     * In sort order.
     *
     * @return list<array{id: string, name: string, description: string, icon: string, cover: string, services: list<string>, questions?: string, custom?: bool}>
     */
    private static function eventCategories(): array
    {
        return [
            ['id' => 'wedding', 'name' => 'Wedding', 'icon' => 'wedding', 'cover' => self::img('1583939003579-730e3918a45a'),
                'description' => 'Ceremonies, rituals and the celebrations around them.',
                'services' => ['catering', 'photography', 'videography', 'decoration', 'venue', 'makeup'], 'questions' => 'event_wedding'],
            ['id' => 'engagement', 'name' => 'Engagement', 'icon' => 'engagement', 'cover' => self::img('1605100804763-247f67b3557e'),
                'description' => 'Ring ceremonies and engagement parties.',
                'services' => ['catering', 'photography', 'decoration', 'venue']],
            ['id' => 'reception', 'name' => 'Wedding reception', 'icon' => 'reception', 'cover' => self::img('1460978812857-470ed1c77af0'),
                'description' => 'Evening receptions with dinner, music and lights.',
                'services' => ['catering', 'decoration', 'sound_lighting', 'dj_music', 'photography']],
            ['id' => 'birthday', 'name' => 'Birthday', 'icon' => 'birthday', 'cover' => self::img('1530103862676-de8c9debad1d'),
                'description' => 'Kids parties, milestone birthdays and surprises.',
                'services' => ['catering', 'decoration', 'entertainment', 'photography', 'return_gifts'], 'questions' => 'event_birthday'],
            ['id' => 'anniversary', 'name' => 'Anniversary', 'icon' => 'anniversary', 'cover' => self::img('1518199266791-5375a83190b7'),
                'description' => 'Intimate dinners to milestone celebrations.',
                'services' => ['catering', 'decoration', 'dj_music', 'photography']],
            ['id' => 'housewarming', 'name' => 'Housewarming', 'icon' => 'housewarming', 'cover' => self::img('1600585154340-be6161a56a0c'),
                'description' => 'Griha pravesh pujas and housewarming lunches.',
                'services' => ['catering', 'decoration', 'tent_furniture']],
            ['id' => 'baby_shower', 'name' => 'Baby shower', 'icon' => 'baby', 'cover' => self::img('1464366400600-7168b8af9bc3'),
                'description' => 'Seemantham, valaikaapu and baby showers.',
                'services' => ['catering', 'decoration', 'photography', 'return_gifts']],
            ['id' => 'corporate', 'name' => 'Corporate event', 'icon' => 'corporate', 'cover' => self::img('1511578314322-379afb476865'),
                'description' => 'Offsites, launches, award nights and team events.',
                'services' => ['venue', 'catering', 'sound_lighting', 'decoration', 'coordination'], 'questions' => 'event_corporate'],
            ['id' => 'conference', 'name' => 'Conference', 'icon' => 'conference', 'cover' => self::img('1540575467063-178a50c2df87'),
                'description' => 'Seminars, summits and multi-track conferences.',
                'services' => ['venue', 'sound_lighting', 'catering', 'coordination', 'videography']],
            ['id' => 'private_party', 'name' => 'Private party', 'icon' => 'party', 'cover' => self::img('1492684223066-81342ee5ff30'),
                'description' => 'House parties, farewells and get-togethers with friends.',
                'services' => ['catering', 'dj_music', 'decoration', 'sound_lighting']],
            ['id' => 'family_gathering', 'name' => 'Family get-together', 'icon' => 'family', 'cover' => self::img('1511895426328-dc8714191300'),
                'description' => 'Reunions, naming ceremonies and family lunches.',
                'services' => ['catering', 'venue', 'photography']],
            ['id' => 'cultural', 'name' => 'Religious or cultural event', 'icon' => 'cultural', 'cover' => self::img('1523438885200-e635ba2c371e'),
                'description' => 'Poojas, festivals, feasts and community events.',
                'services' => ['catering', 'decoration', 'sound_lighting', 'tent_furniture']],
            ['id' => 'other', 'name' => 'Other or custom event', 'icon' => 'custom', 'cover' => self::img('1533174072545-7a4b6ad7a6c3'),
                'description' => 'Something else? Describe it and we will help.',
                'services' => ['catering', 'decoration'], 'custom' => true],
        ];
    }
}
