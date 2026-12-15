<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Content\Domain\HomeBlockKind;
use App\Modules\Content\Models\Faq;
use App\Modules\Content\Models\HomeContentBlock;
use App\Modules\Content\Models\InspirationItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Reference content (spec § 3):
 *   - home blocks from the console mock (`seedHomeContent`);
 *   - inspiration items from the customer app mock (`seedInspiration`, 32
 *     items with event links), credited as in the console mock;
 *   - FAQs from the customer app mock (`seedFaqs`).
 * Images stay as the mocks' Unsplash URLs.
 *
 * Every row has a fixed ULID, so the seeder upserts by id: re-running resets
 * seeded rows to these values and leaves rows staff created alone.
 */
final class ContentSeeder extends Seeder
{
    private const CREDIT = 'Unsplash (Unsplash License) — same assets as the customer app';

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::homeBlocks() as $n => $b) {
                self::upsert(HomeContentBlock::class, self::id('H', $n + 1), [
                    'kind' => $b['kind'],
                    'title' => $b['title'],
                    'body' => $b['body'] ?? null,
                    'image_url' => $b['image'] ?? null,
                    'link_target' => null,
                    'active' => $b['active'] ?? true,
                    'sort_order' => $n + 1,
                    'starts_on' => null,
                    'ends_on' => null,
                ]);
            }

            foreach (self::inspiration() as $n => [$title, $category, $image, $description, $tags, $events, $service]) {
                self::upsert(InspirationItem::class, self::id('N', $n + 1), [
                    'title' => $title,
                    'description' => $description,
                    'image_url' => $image,
                    'category' => $category,
                    'tags' => $tags,
                    'service_category_ids' => [$service],
                    'event_category_ids' => $events,
                    'published' => true,
                    'featured' => $n < 4,
                    'sort_order' => $n + 1,
                    'credit' => self::CREDIT,
                ]);
            }

            $order = [];
            foreach (self::faqs() as $n => [$topic, $question, $answer]) {
                $order[$topic] = ($order[$topic] ?? 0) + 1;
                self::upsert(Faq::class, self::id('F', $n + 1), [
                    'question' => $question,
                    'answer' => $answer,
                    'topic' => $topic,
                    'sort_order' => $order[$topic],
                    'published' => true,
                ]);
            }
        });
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $values
     */
    private static function upsert(string $class, string $id, array $values): void
    {
        $model = $class::query()->find($id) ?? new $class;
        $model->setAttribute('id', $id);
        $model->fill($values);
        if (! $model->exists || $model->isDirty()) {
            $model->save();
        }
    }

    /** A fixed, valid ULID per seeded row: 01KCJ6S0 + a letter + a 17-digit number. */
    private static function id(string $kind, int $n): string
    {
        return '01KCJ6S0'.$kind.str_pad((string) $n, 17, '0', STR_PAD_LEFT);
    }

    private static function img(string $id, int $w = 900): string
    {
        return "https://images.unsplash.com/photo-{$id}?w={$w}&q=75&auto=format&fit=crop";
    }

    /** @return list<array{kind: HomeBlockKind, title: string, body?: string, image?: string, active?: bool}> */
    private static function homeBlocks(): array
    {
        return [
            ['kind' => HomeBlockKind::HeroBanner, 'title' => 'Plan your wedding with one team', 'body' => 'Tell us what you need — we collect quotations from trusted partners.', 'image' => self::img('1583939003579-730e3918a45a')],
            ['kind' => HomeBlockKind::FeaturedEvents, 'title' => 'Popular events', 'body' => 'wedding,reception,birthday,corporate'],
            ['kind' => HomeBlockKind::FeaturedServices, 'title' => 'Most requested services', 'body' => 'catering,photography,decoration,venue'],
            ['kind' => HomeBlockKind::Inspiration, 'title' => 'Ideas for your event'],
            ['kind' => HomeBlockKind::Promotion, 'title' => 'Season offer: complimentary welcome drinks', 'body' => 'On selected catering packages booked before 31 January.', 'image' => self::img('1414235077428-338989a2e8c0'), 'active' => false],
            ['kind' => HomeBlockKind::CareInfo, 'title' => 'Talk to CatApp care', 'body' => 'Mon–Sat, 9 am – 8 pm'],
            ['kind' => HomeBlockKind::Announcement, 'title' => 'Now serving Kozhikode and Kannur'],
        ];
    }

    /**
     * [title, category, image, description, tags, eventCategoryIds, serviceCategoryId] (mobile `_i`).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<string>, 5: list<string>, 6: string}>
     */
    private static function inspiration(): array
    {
        $i = self::img(...);

        return [
            ['Ivory and gold mandap', 'Wedding themes', $i('1583939003579-730e3918a45a'), 'Traditional mandap with ivory drapes, marigold strings and brass lamps.', ['mandap', 'gold', 'traditional'], ['wedding'], 'decoration'],
            ['Garden aisle with blush florals', 'Wedding themes', $i('1529636798458-92182e662485'), 'Outdoor aisle lined with blush roses and greenery.', ['outdoor', 'floral', 'pastel'], ['wedding'], 'decoration'],
            ['Long-table reception dinner', 'Wedding themes', $i('1469371670807-013ccf25f16a'), 'Long banquet tables with candles and low centrepieces.', ['reception', 'candles'], ['wedding', 'reception'], 'decoration'],
            ['Pastel balloon garland', 'Birthday decoration', $i('1530103862676-de8c9debad1d'), 'Organic balloon garland in pastel tones over a dessert table.', ['balloons', 'pastel', 'kids'], ['birthday', 'baby_shower'], 'decoration'],
            ['Celebration cake table', 'Birthday decoration', $i('1464349095431-e9a21285b5f3'), 'Two-tier cake with fresh flowers and candles.', ['cake', 'dessert'], ['birthday', 'anniversary'], 'catering'],
            ['Confetti photo corner', 'Birthday decoration', $i('1513151233558-d860c5398176'), 'Fun confetti backdrop for guest photos.', ['photo booth', 'fun'], ['birthday', 'private_party'], 'decoration'],
            ['Floral stage backdrop', 'Stage designs', $i('1519167758481-83f550bb49b3'), 'Full floral wall stage with warm lighting.', ['stage', 'floral'], ['wedding', 'engagement'], 'decoration'],
            ['Conference keynote stage', 'Stage designs', $i('1475721027785-f74eccf877e2'), 'Clean keynote stage with LED wall and branded podium.', ['LED', 'corporate'], ['conference', 'corporate'], 'sound_lighting'],
            ['Fairy-light canopy', 'Lighting designs', $i('1478146896981-b80fe463b330'), 'Warm fairy-light canopy over an outdoor dinner.', ['lights', 'outdoor', 'evening'], ['reception', 'anniversary'], 'sound_lighting'],
            ['Concert-style wash lighting', 'Lighting designs', $i('1514525253161-7a46d19cd819'), 'Colour wash and beam lights for a high-energy stage.', ['concert', 'party'], ['private_party', 'corporate'], 'sound_lighting'],
            ['Dance floor party lights', 'Lighting designs', $i('1492684223066-81342ee5ff30'), 'Moving heads and haze for the dance floor.', ['dance', 'DJ'], ['reception', 'private_party'], 'dj_music'],
            ['Fresh rose arrangements', 'Floral arrangements', $i('1523438885200-e635ba2c371e'), 'Low arrangements of garden roses and eucalyptus.', ['roses', 'centrepiece'], ['wedding', 'anniversary', 'engagement'], 'decoration'],
            ['Banquet place setting', 'Floral arrangements', $i('1478147427282-58a87a120781'), 'Gold-rimmed plates with a single-stem floral accent.', ['table', 'gold'], ['wedding', 'reception'], 'decoration'],
            ['Team offsite dinner', 'Corporate events', $i('1511578314322-379afb476865'), 'Relaxed networking dinner for a sales team.', ['networking', 'dinner'], ['corporate'], 'catering'],
            ['Theatre-style seminar', 'Corporate events', $i('1505373877841-8d25f7d46678'), 'Theatre seating with clear sightlines and screens.', ['seminar', 'seating'], ['conference', 'corporate'], 'venue'],
            ['Full-house summit', 'Corporate events', $i('1540575467063-178a50c2df87'), 'Large plenary hall for a 500-person summit.', ['summit', 'large'], ['conference'], 'venue'],
            ['Grand buffet spread', 'Catering menus', $i('1555244162-803834f70033'), 'Buffet with chafing dishes and labelled stations.', ['buffet'], ['wedding', 'corporate', 'family_gathering'], 'catering'],
            ['Plated three-course dinner', 'Catering menus', $i('1414235077428-338989a2e8c0'), 'Restaurant-style plated dinner service.', ['plated', 'fine dining'], ['anniversary', 'reception'], 'catering'],
            ['Colourful thali platter', 'Catering menus', $i('1504674900247-0877df9cc836'), 'Vibrant platter with seasonal dishes.', ['thali', 'colourful'], ['family_gathering', 'housewarming'], 'catering'],
            ['Dessert bar', 'Catering menus', $i('1563245372-f21724e3856d'), 'Mini desserts and a live sweet counter.', ['dessert', 'live counter'], ['birthday', 'wedding'], 'catering'],
            ['Candid couple portraits', 'Photography styles', $i('1522673607200-164d1b6ce486'), 'Natural-light candid portraits.', ['candid', 'portrait'], ['wedding', 'engagement'], 'photography'],
            ['Documentary wedding moments', 'Photography styles', $i('1511285560929-80b456fea0bc'), 'Story-led coverage of the day.', ['documentary'], ['wedding'], 'photography'],
            ['Family group portraits', 'Photography styles', $i('1511895426328-dc8714191300'), 'Relaxed multi-generation family portraits.', ['family', 'group'], ['family_gathering', 'housewarming'], 'photography'],
            ['Waterfront lawn venue', 'Venue inspiration', $i('1517457373958-b7bdd4587205'), 'Open lawn by the water for sunset ceremonies.', ['outdoor', 'waterfront'], ['wedding', 'reception'], 'venue'],
            ['Classic banquet hall', 'Venue inspiration', $i('1505236858219-8359eb29e329'), 'Air-conditioned hall with chandeliers.', ['indoor', 'hall'], ['wedding', 'corporate'], 'venue'],
            ['Cosy home celebration', 'Venue inspiration', $i('1564013799919-ab600027ffc6'), 'Intimate gathering at home with garden seating.', ['home', 'intimate'], ['housewarming', 'family_gathering'], 'venue'],
            ['Blush and ivory palette', 'Colour themes', $i('1465495976277-4387d4b0b4c6'), 'Soft blush, ivory and sage for a romantic feel.', ['blush', 'ivory'], ['wedding', 'engagement', 'baby_shower'], 'decoration'],
            ['Gold and marigold palette', 'Colour themes', $i('1606800052052-a08af7148866'), 'Warm marigold with antique gold accents.', ['marigold', 'gold', 'traditional'], ['wedding', 'cultural'], 'decoration'],
            ['Midnight and silver palette', 'Colour themes', $i('1533174072545-7a4b6ad7a6c3'), 'Deep navy with silver sparkle for evening parties.', ['navy', 'silver'], ['private_party', 'corporate'], 'decoration'],
            ['Garden party friends', 'Birthday decoration', $i('1529156069898-49953e39b3ac'), 'Casual garden gathering with string lights.', ['garden', 'casual'], ['private_party', 'birthday'], 'decoration'],
            ['Engagement ring moment', 'Wedding themes', $i('1515934751635-c81c6bc9a2d8'), 'Close-up ring exchange styled with florals.', ['rings', 'engagement'], ['engagement'], 'photography'],
            ['Live music evening', 'Lighting designs', $i('1493225457124-a3eb161ffa5f'), 'Acoustic set with warm stage lighting.', ['live music', 'acoustic'], ['anniversary', 'private_party'], 'dj_music'],
        ];
    }

    /**
     * [topic, question, answer] (mobile `seedFaqs`).
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function faqs(): array
    {
        return [
            ['Getting started', 'How does CatApp work?', 'Tell us about your event and the services you need. Our customer care team reviews your requirements, works with verified service partners and publishes quotations to you in the app. You compare, choose and we confirm the bookings.'],
            ['Getting started', 'Do I need to know my budget?', 'No. Budget is optional. You can give a range, an amount, or leave it undecided and still submit your request.'],
            ['Quotations', 'Is my booking confirmed when I accept a quotation?', 'Not yet. Accepting tells us your choice. CatApp then confirms availability and booking details with the partner. The booking shows as confirmed only after that.'],
            ['Quotations', 'Can I ask for changes to a quotation?', 'Yes. Open the quotation and choose "Request changes" or "Ask a question". Our team will respond in your event conversation.'],
            ['Quotations', 'Why can I not accept an expired quotation?', 'Prices and availability can change after the validity date. Ask our team to refresh it and a new version will be published.'],
            ['Payments', 'How do I pay?', 'In this phase, pay using the instructions shared by CatApp and upload your payment proof in the booking. The payment is marked paid after our team verifies it.'],
            ['Collaboration', 'Can family members help plan?', 'Yes. Invite them from the event Team tab as a Viewer or Collaborator. Only you can accept quotations, make financial decisions or cancel the event.'],
            ['Bookings', 'How do I cancel a booking?', 'Open the booking and choose "Request cancellation". You will see the cancellation terms first. Our team reviews every request before anything is cancelled.'],
        ];
    }
}
