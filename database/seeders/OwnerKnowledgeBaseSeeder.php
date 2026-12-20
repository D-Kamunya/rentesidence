<?php

namespace Database\Seeders;

use App\Models\KnowledgeBaseArticle;
use App\Models\KnowledgeBaseCategory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * PRODUCTION-SAFE knowledge-base content for PROPERTY OWNERS — a rich, self-serve
 * help library covering every action an owner can take, so onboarding doesn't rely
 * on hand-holding. Mirrors KnowledgeBaseSeeder (finance partners): keyed by slug with
 * updateOrCreate, so re-running refreshes the SHIPPED content to the current product.
 * Run it on deploy to keep the owner KB in step with the code.
 *
 * (After go-live, admin edits in the UI are the source of truth — don't re-run blindly
 * if owners rely on hand-tuned articles; slugs here are the anchor for a controlled refresh.)
 *
 *   php artisan db:seed --class=Database\\Seeders\\OwnerKnowledgeBaseSeeder
 */
class OwnerKnowledgeBaseSeeder extends Seeder
{
    public function run(): void
    {
        // Articles need an author (kb_articles.created_by FK) — attribute to an admin;
        // bail quietly on a bare install with no users yet.
        $authorId = User::where('role', USER_ROLE_ADMIN)->value('id') ?? User::value('id');
        if (! $authorId) {
            return;
        }

        // [name, description, remix-icon class, sort_order]
        $categories = [
            'ow-start'       => ['Getting started', 'Your dashboard, the two pricing modes, and a first-week checklist.', 'ri-rocket-line', 1],
            'ow-properties'  => ['Properties & units', 'Add, edit and remove properties and the units inside them.', 'ri-building-2-line', 2],
            'ow-vacancies'   => ['Vacancies & photos', 'Share your vacant units by link or QR poster, and add the photos that fill them.', 'ri-qr-code-line', 3],
            'ow-tenants'     => ['Tenants', 'Add, onboard, edit, move out and import your tenants.', 'ri-group-line', 4],
            'ow-deposits'    => ['Deposits & moving out', 'Collect a deposit, take notice to vacate, and settle up at move-out.', 'ri-logout-box-r-line', 5],
            'ow-billing'     => ['Rent, invoices & charges', 'How rent is billed, manual invoices, receipts and expenses.', 'ri-bill-line', 6],
            'ow-payments'    => ['Getting paid', 'How tenants pay you, your wallet, and withdrawing to M-Pesa.', 'ri-wallet-3-line', 7],
            'ow-shop'        => ['Marketplace (My Shop)', 'Sell products to your tenants and fulfil the orders.', 'ri-store-2-line', 8],
            'ow-financing'   => ['Financing your property', 'Fund smart infrastructure and repay from rent, at source.', 'ri-coins-line', 9],
            'ow-screening'   => ['Tenant screening', 'Check a tenant\'s objective rental payment record before you sign.', 'ri-shield-user-line', 10],
            'ow-agreements'  => ['Agreements & e-signing', 'Send a lease and have the tenant sign it in-portal.', 'ri-quill-pen-line', 11],
            'ow-listings'    => ['Listings (House Hunt)', 'Advertise a vacant unit for rent or sale and take enquiries.', 'ri-home-4-line', 12],
            'ow-maintenance' => ['Maintenance & caretakers', 'Caretakers, maintenance requests, tickets and the notice board.', 'ri-tools-line', 13],
            'ow-sms'         => ['SMS credits & notifications', 'Buy SMS credits and understand what sends a message.', 'ri-message-2-line', 14],
            'ow-reports'     => ['Reports', 'Earnings, occupancy, lease and tenant reports — and exporting them.', 'ri-bar-chart-box-line', 15],
            'ow-settings'    => ['Settings, profile & subscription', 'Your profile, currency, tax, email and your plan.', 'ri-settings-3-line', 16],
        ];

        $cat = [];
        foreach ($categories as $slug => [$name, $desc, $icon, $order]) {
            $cat[$slug] = KnowledgeBaseCategory::updateOrCreate(['slug' => $slug], [
                'name' => $name, 'description' => $desc, 'icon' => $icon,
                'audience' => 'owners', 'sort_order' => $order, 'is_active' => true,
            ]);
        }

        foreach ($this->articles() as $i => $a) {
            KnowledgeBaseArticle::updateOrCreate(['slug' => $a['slug']], [
                'kb_category_id' => $cat[$a['category']]->id, 'created_by' => $authorId, 'updated_by' => $authorId,
                'title' => $a['title'], 'type' => 'article', 'audience' => 'owners',
                'status' => 'published', 'excerpt' => $a['excerpt'], 'body' => $a['body'],
                'sort_order' => $i + 1, 'published_at' => Carbon::now(),
            ]);
        }
    }

    /** All owner articles, in display order, grouped by the category they belong to. */
    private function articles(): array
    {
        return array_merge(
            $this->gettingStarted(),
            $this->properties(),
            $this->vacancies(),
            $this->tenants(),
            $this->deposits(),
            $this->billing(),
            $this->payments(),
            $this->shop(),
            $this->financing(),
            $this->screening(),
            $this->agreements(),
            $this->listings(),
            $this->maintenance(),
            $this->sms(),
            $this->reports(),
            $this->settings(),
        );
    }

    /** Small helper to keep the article arrays terse and consistent. */
    private function a(string $category, string $slug, string $title, string $excerpt, string $body): array
    {
        return compact('category', 'slug', 'title', 'excerpt', 'body');
    }

    // ══════════════════════════════════════════════════════════════════════
    // 1 · GETTING STARTED
    // ══════════════════════════════════════════════════════════════════════
    private function gettingStarted(): array
    {
        return [
            $this->a('ow-start', 'ow-welcome',
                'Welcome — a quick tour of your dashboard',
                'What each part of your owner account does and where to find it.',
                '<h3>Welcome</h3><p>Your owner account is where you manage everything about your rentals — properties and units, tenants, rent and invoices, payments, maintenance, and more. This guide library explains every action step by step.</p><h3>The main sections (left sidebar)</h3><ul><li><strong>Dashboard</strong> — a snapshot: occupancy, pending items, recent activity.</li><li><strong>Properties</strong> — your buildings and the units inside them.</li><li><strong>Tenants</strong> — everyone renting from you, plus applications and history.</li><li><strong>Billing Center</strong> — invoices, recurring rent settings, expenses, documents and SMS credits.</li><li><strong>Financing</strong> — fund smart meters/locks and repay from rent.</li><li><strong>My Shop</strong> — sell products to tenants.</li><li><strong>Maintenance</strong> — caretakers, requests, tickets and the notice board.</li><li><strong>Report</strong> — earnings, occupancy and more.</li><li><strong>Wallet</strong> — your money and withdrawals.</li><li><strong>Settings</strong> &amp; <strong>Profile</strong> — how your account behaves and your login.</li></ul><p>New here? Start with <em>Your first week: a setup checklist</em>.</p>'),
            $this->a('ow-start', 'ow-pricing-modes',
                'Subscription vs Transaction mode — what changes',
                'The one setting that decides how rent reaches you and whether you can finance.',
                '<h3>Two ways to run your account</h3><p>Your account runs in one of two pricing modes, and it changes how money moves:</p><ul><li><strong>Subscription (or Free) mode</strong> — tenant rent goes <em>straight to your own payment account</em>. You pay a monthly plan (or use the free tier). Simple and direct.</li><li><strong>Transaction mode</strong> — rent is collected through the Centresidence account, a small fee (1%) is taken, and the rest is credited to your in-app <strong>wallet</strong>, which you withdraw. There\'s no monthly subscription.</li></ul><h3>Why it matters</h3><p><strong>Financing requires transaction mode.</strong> Because a facility is repaid from your rent at source, the rent has to flow through the system first. If you want to finance smart meters or locks, you switch to transaction mode when you apply.</p><p>You can see and change your mode from <strong>My Subscription</strong>. If you have an active facility, you can\'t leave transaction mode until it\'s cleared.</p>'),
            $this->a('ow-start', 'ow-plan-lapse',
                'If your plan isn\'t renewed: grace, then pause',
                'What keeps running, what stops, and how to get going again.',
                '<h3>There is no auto-renew</h3><p>Plans don\'t renew themselves — you renew at checkout. When a plan ends without a renewal, what happens depends on your size:</p>'
                . '<ul><li><strong>Within the Free plan\'s unit limit</strong> — you simply carry on under <strong>Free terms</strong>. Nothing pauses.</li>'
                . '<li><strong>Over the Free limit</strong> — you get a <strong>grace period</strong> (5 days unless we tell you otherwise) where everything keeps running exactly as before. Then your account <strong>pauses</strong> until you renew or switch plan.</li><li><strong>Never had a plan, and over the Free limit</strong> (for example an older account) — the account is paused straight away, because no plan covers its size. Choose a plan, or switch to Transaction, and it reopens at once.</li></ul>'
                . '<h3>You\'re told at every step</h3><p>You get an SMS, an email and a notice when your plan ends, again midway through the grace period, and when the account pauses. The dashboard shows a countdown during grace. These messages are on us — they don\'t use your SMS credits.</p>'
                . '<h3>While paused, these stop</h3><ul><li>Automatic monthly invoices, reminders and new manual invoices</li><li>New properties, units, tenants and caretakers</li><li>Approving applications and instant booking. People can still apply (see below), but nothing is booked until you\'re back</li><li>Sending agreements, screening, and SMS or email to tenants</li><li>Your marketplace — tenants see the shop as unavailable</li></ul>'
                . '<h3>While paused, these keep working</h3><ul><li><strong>Invoices already issued stay payable</strong>, and you can still confirm cash, bank or M-Pesa code payments</li><li>Tickets, notices and maintenance requests</li><li>Tenants\' utility tokens (power and water)</li><li>Withdrawals from your wallet, move-outs and deposit refunds</li><li>Finishing or refunding marketplace orders that were already paid</li><li><strong>Your homes stay on show</strong> on House Hunt, your QR posters and your shared links, and people can still apply. You\'re told about each new applicant straight away, but their details are kept safe until you renew; then you see everyone who applied and can book them in one click. Your QR never goes dark</li><li>Everything stays viewable — nothing is deleted</li><li>Hiding a unit that\'s been taken from your listings (Property pages &amp; QR → Manage what\'s listed), so your page stays accurate</li><li>Removing things (a unit, a tenant, a product) — and if removing units takes you back within the Free limit, you\'re on Free terms and running again straight away</li><li>Your past tax reports — every month stays viewable and downloadable, and you can still mark them filed</li></ul>'
                . '<p>Buttons for anything that\'s on hold are greyed out, so you\'re never sent to fill in a form that can\'t be saved.</p>'
                . '<h3>Getting going again</h3><p>Renew your plan, or switch to the <strong>Transaction plan</strong>, which has no upfront payment (a small share of the rent you collect instead). The pause screen shows which costs you less at your size. Everything resumes immediately. <strong>Nothing is back-billed</strong> — billing restarts from the current month.</p>'
                . '<h3>Marketplace suspensions are different</h3><p>If your marketplace is ever <strong>suspended</strong> for breaking the marketplace rules, you\'ll see the reason on your Marketplace page. Renewing doesn\'t lift a suspension — open a support ticket to appeal. Paid orders still need to be completed or refunded, and your wallet stays withdrawable.</p>'),
            $this->a('ow-start', 'ow-first-week',
                'Your first week: a setup checklist',
                'The fastest path from empty account to collecting rent.',
                '<h3>Set up in order</h3><ol><li><strong>Add a property</strong> — Properties → All Property → <em>Add</em>. See <em>Add a property</em>.</li><li><strong>Add its units</strong> — open the property and add each rentable unit with its rent. See <em>Add units to a property</em>.</li><li><strong>Add your tenants</strong> — assign a tenant to a unit; their login is sent automatically. See <em>Add a tenant to a unit</em>.</li><li><strong>Choose how you get paid</strong> — set up your payment gateway (subscription mode) or switch to transaction mode for a wallet. See <em>How your tenants pay you</em>.</li><li><strong>Turn on recurring rent</strong> — confirm Recurring Setting so invoices generate every month.</li></ol><h3>Optional but powerful</h3><ul><li><strong>Screen tenants</strong> before you sign them.</li><li><strong>Send a lease</strong> for in-app signing.</li><li><strong>Finance</strong> smart infrastructure to add recurring income.</li></ul><p>Each step has its own article — search the knowledge base any time from the search box.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 2 · PROPERTIES & UNITS
    // ══════════════════════════════════════════════════════════════════════
    private function properties(): array
    {
        return [
            $this->a('ow-properties', 'ow-add-property',
                'Add a property',
                'Register a building so you can add units and tenants to it.',
                '<h3>Add a property</h3><ol><li>Go to <strong>Properties → All Property</strong>.</li><li>Click <strong>Add</strong>.</li><li>Fill in the name, type and location (you can pin it on the map).</li><li>Choose what it\'s <strong>used for</strong>: <strong>Residential</strong> (homes), <strong>Commercial</strong> (shops, offices) or <strong>Both</strong> — for a mixed building, set each unit as residential or commercial on the units page. Residential rent goes into your monthly rental income tax report.</li><li>Add a photo so it\'s easy to recognise.</li><li>Save.</li></ol><p>A property is just the container — it holds the individual <strong>units</strong> your tenants actually rent. After saving, open the property and add its units next.</p><h3>Own vs leased property</h3><p>If you manage a building you don\'t own, you can still add it. <strong>Own Property</strong> and <strong>Lease Property</strong> in the sidebar simply filter your list by that distinction.</p>'),
            $this->a('ow-properties', 'ow-edit-property',
                'Edit or update a property',
                'Change a property\'s details, location or photo.',
                '<h3>Edit a property</h3><ol><li>Go to <strong>Properties → All Property</strong>.</li><li>Find the property and open it (or use its <strong>Edit</strong> action).</li><li>Update any detail — name, type, address/map pin, or photo.</li><li>Save.</li></ol><p>Editing a property does not affect the tenants or invoices attached to its units — it only updates the building\'s own information.</p>'),
            $this->a('ow-properties', 'ow-add-units',
                'Add units to a property',
                'Create the individual rentable spaces and set their rent.',
                '<h3>Add a unit</h3><ol><li>Open the property from <strong>All Property</strong>.</li><li>Choose <strong>Add unit</strong>.</li><li>Give the unit a name/number, its rent amount and rent type (monthly, yearly or custom).</li><li>Add a photo if you like, then save.</li></ol><p>Repeat for every rentable space. Units are what you assign tenants to and what rent invoices are raised against.</p><h3>Where rent lives</h3><p><strong>All Unit</strong> in the sidebar lists every unit across all your properties and is the single place to review or change a unit\'s rent. Set the rent correctly here — invoices are generated from it.</p>'),
            $this->a('ow-properties', 'ow-edit-unit-rent',
                'Edit a unit and change its rent',
                'Update a unit\'s details or its monthly rent.',
                '<h3>Edit a unit</h3><ol><li>Go to <strong>Properties → All Unit</strong> (or open the property and find the unit).</li><li>Use the unit\'s <strong>Edit</strong> action.</li><li>Change the name, rent amount, rent type or photo.</li><li>Save.</li></ol><h3>About changing rent</h3><p>A new rent amount applies to <em>future</em> invoices — invoices already generated for the current period stand. If a tenant is assigned, review their rent from All Unit, the single source of truth for rent, so figures never disagree across pages.</p><h3>Deposit</h3><p>Once you\'ve set a <strong>deposit rule</strong> (Tenants → Bookings &amp; Deposits), a unit\'s deposit is set from it and shown read-only here — change the policy to change it for every unit.</p>'),
            $this->a('ow-properties', 'ow-unit-property-photos',
                'Add or change property & unit photos',
                'Upload, replace or remove images and set a main photo.',
                '<h3>Photos</h3><p>Good photos make your properties and units easy to recognise and are reused if you list a unit publicly.</p><ol><li>Open the property or unit and use its image/edit action.</li><li>Upload one or more images. Large phone photos are automatically shrunk in your browser before upload, so they upload quickly.</li><li>Set a main/thumbnail image, or delete any image you don\'t want.</li></ol>'),
            $this->a('ow-properties', 'ow-delete-property-unit',
                'Delete a unit or a property',
                'Remove a unit or a whole property, and what to do first.',
                '<h3>Before you delete</h3><p>Deleting is permanent. If a unit currently has a tenant, <strong>move the tenant out first</strong> (close the tenancy) — see <em>Move a tenant out</em>. A property should be emptied of units before it\'s removed.</p><h3>Delete a unit</h3><ol><li>Go to <strong>All Unit</strong> (or open the property).</li><li>Use the unit\'s delete action and confirm.</li></ol><h3>Delete a property</h3><ol><li>Go to <strong>All Property</strong>.</li><li>Use the property\'s delete action and confirm.</li></ol><p>Historical records tied to past tenancies remain for your reports even after a unit is removed.</p>'),
            $this->a('ow-properties', 'ow-property-lists',
                'All Property, Own, Lease and All Unit — what each list is',
                'Find the right view quickly.',
                '<h3>The four property views</h3><ul><li><strong>All Property</strong> — every building you\'ve added.</li><li><strong>Own Property</strong> — only the ones you own.</li><li><strong>Lease Property</strong> — only ones you manage on behalf of someone else.</li><li><strong>All Unit</strong> — every individual unit across all properties, and the place to manage rent.</li></ul><p>They\'re filters over the same data, so a unit you add always shows up wherever it belongs.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 2b · VACANCIES & PHOTOS (Share Vacancies storefront + Property Photos)
    // ══════════════════════════════════════════════════════════════════════
    private function vacancies(): array
    {
        return [
            $this->a('ow-vacancies', 'ow-share-vacancies',
                'Share your vacancies with a link or QR code',
                'Every vacant unit is already a live web page. Share one link, and tenants can browse and apply on their own.',
                '<h3>What it is</h3><p>Every vacant unit you have is <strong>already a live, shareable page</strong>. There is nothing to set up and nothing to take down. When a unit is let it disappears from the page by itself, and when it falls vacant again it reappears. Tenants see real photos, the rent and the unit details, and they can <strong>apply in a couple of minutes</strong> without calling you.</p>'
                . '<h3>Open it</h3><p>Go to <strong>Properties → Property pages & QR</strong>.</p>'
                . '<h3>Two kinds of link</h3><ul><li><strong>Your vacancies, all properties</strong>: one link that covers every property you manage. Use it in WhatsApp, in your social media bio or on a flyer.</li><li><strong>Per-property links</strong>: a link and QR code for each building, opening that property\'s own page. This is the one to use <em>on the premises</em>, because the person scanning is standing right there.</li></ul>'
                . '<h3>Ways to share</h3><ul><li><strong>Copy link</strong>: paste it anywhere.</li><li><strong>WhatsApp</strong>: opens WhatsApp with a ready-made message and your link.</li><li><strong>Preview</strong>: see exactly what tenants see.</li><li><strong>Poster</strong> / <strong>Print poster</strong>: a printable QR poster (see <em>Print and post your vacancies QR poster</em>).</li></ul>'
                . '<h3>When you have no vacancies</h3><p>The page doesn\'t break. It says there\'s nothing available right now and lets visitors ask to be <strong>notified</strong> when something opens up. So your link and QR keep collecting interested tenants even when you are full.</p>'
                . '<h3>What happens when someone applies</h3><p>You get a notification, an email and (if you have SMS credits) an SMS. The applicant appears under <strong>Tenants → Tenant Applications</strong>, where you can screen them, approve them with a tenancy agreement, or drop them — see <em>Approve applicants</em>. While an approved applicant is signing, the unit shows as <strong>Reserved</strong> on this page.</p>'
                . '<p><strong>Tip:</strong> units with real photos get far more applications. The share page flags anything missing; see <em>Add photos to your properties and units</em>.</p>'),

            $this->a('ow-vacancies', 'ow-vacancy-qr-poster',
                'Print and post your property\'s QR poster',
                'A permanent QR poster for your gate or entrance that opens your property\'s own page.',
                '<h3>Why a poster</h3><p><strong>The QR code never changes, the page does.</strong> Scanning it opens your property\'s own page: its name and photo, what\'s available now, how to apply, what\'s nearby and a sign-in for residents. Post it once and it stays up to date. You don\'t need to swap "To Let" signs or answer the same calls over and over.</p>'
                . '<h3>What\'s on your property page</h3><ul><li>The property name, building photo, location and a directions link</li><li>The number of homes, and the units available now with photos and rent</li><li>Your description, features, house rules and the contact you choose (see below), plus the nearby places you added under <strong>Information</strong></li><li>A way to be notified when nothing is free</li></ul><p>It never shows who lives where, what anyone pays or which occupied unit is whose. It stays online even if your plan lapses.</p>'
                . '<h3>Edit a property\'s page</h3><p>Go to <strong>Properties → Property pages & QR</strong> and click <strong>Edit this property\'s page</strong> on the property. Write a short description, tick the features, add house rules one per line, and choose who people can contact: your phone, your caretaker\'s phone, or nobody. Your phone is shown unless you change this.</p>'
                . '<h3>Page strength</h3><p>Each property shows how complete its public page is, with a link for every gap: building photo, photos of vacant units, a description, at least three features, house rules, three nearby places and a working contact. You\'ll see the reminder on your dashboard, after saving a property and before printing a poster. It never stops you printing, and it goes away once your pages reach 70%.</p>'
                . '<h3>Make Nearby look good</h3><p>Nearby places come from <strong>Information</strong> in your menu. Add a photo to each one and it appears on the property page; without a photo the page shows a branded cover that matches the kind of place.</p>'
                . '<h3>Keep it honest: hide a unit that\'s taken</h3><p>If a unit was filled outside the app, or isn\'t ready to show, open <strong>Properties → Property pages & QR</strong>, then <strong>Manage what\'s listed</strong> on that property, and click <strong>Taken? Hide</strong>. It comes off your page, House Hunt and alerts straight away, and comes back by itself after 30 days (or click <strong>Show again</strong>). This works even while your account is paused.</p>'
                . '<h3>Counting scans</h3><p>Each property has its own short code in the QR, and <strong>Property pages & QR</strong> shows how many times it was scanned this month. We only count; we don\'t record who scanned. Posters you printed before keep working, but only newly printed ones are counted.</p>'
                . '<h3>Print it</h3><ol><li>Go to <strong>Properties → Property pages & QR</strong>.</li><li>Find the property and click <strong>Poster</strong>. To print one poster covering all your properties, use <strong>Print poster</strong> at the top instead.</li><li>Click <strong>Print</strong>. Print in colour if you can, on thick paper or laminated so it lasts outdoors.</li></ol>'
                . '<h3>Where to put it</h3><ul><li>At the <strong>gate or main entrance</strong>, at eye level, where passers-by and house-hunters stop.</li><li>On the caretaker\'s office door or the notice board.</li><li>Use the <em>per-property</em> poster on a building, so people only see units in the building they are standing at.</li></ul>'
                . '<h3>How tenants use it</h3><p>They open their phone camera, point it at the code and tap the link. No app is needed. They see the available units with photos and can apply on the spot.</p>'),

            $this->a('ow-vacancies', 'ow-what-do-you-have',
                'Someone asked "what do you have available?" Here\'s what to send',
                'The quickest way to answer a vacancy enquiry: one link instead of a long call or a pile of photos.',
                '<h3>Answer with your link</h3><ol><li>Go to <strong>Properties → Property pages & QR</strong>.</li><li>If they want <em>anything you have</em>, use the <strong>all properties</strong> link. If they asked about a <em>specific building</em>, use that property\'s link.</li><li>Tap <strong>WhatsApp</strong> to send it straight away, or <strong>Copy link</strong> to paste it into an SMS, email or social media message.</li></ol>'
                . '<h3>Why this beats sending photos</h3><ul><li>They see <strong>every</strong> available unit with photos, rent and details, all in one place.</li><li>It is always current, so you never send a unit that has already been let.</li><li>They can <strong>apply themselves</strong>, and the application arrives in <strong>Tenants → Tenant Applications</strong> ready for you to review.</li></ul>'
                . '<h3>In person</h3><p>If they are standing at the property, point them to the QR poster at the entrance, or show the code from your phone (open the property\'s <strong>Preview</strong>) and let them scan it.</p>'
                . '<h3>Save it for later</h3><p>Keep your all-properties link handy, for example pinned in WhatsApp or saved as a quick reply, so you can answer enquiries in seconds.</p>'),

            $this->a('ow-vacancies', 'ow-property-photos',
                'Add photos to your properties and units',
                'Use the Property Photos page to see what is missing and snap photos straight from your phone.',
                '<h3>Why photos matter</h3><p>Listings with real photos get far more applications, and real photos prevent "this isn\'t the unit I saw" disputes. Your photos are used on your vacancies page, on House Hunt and in your share links.</p>'
                . '<h3>See what is missing</h3><p>Go to <strong>Properties → Property Photos</strong>. Each property shows how complete its photos are, and properties that need attention are listed first. Click a property to open its photo manager.</p>'
                . '<h3>Two kinds of photo</h3><ul><li><strong>Building photo</strong>: one clear exterior shot of the whole building (or the entrance or common area). It is the cover image for all of that property\'s vacancies. Use <strong>Add building photo</strong>, or <strong>Replace building photo</strong> to change it.</li><li><strong>Unit photos</strong>: interior photos of each unit, such as the living room, bedrooms, kitchen and bathroom. Vacant units without photos are shown first. Use <strong>Add unit photos</strong>, or <strong>Add more photos</strong> to add to them.</li></ul>'
                . '<h3>Shoot from your phone</h3><p>On your phone you can take the photo right there with the camera, or pick one from your gallery. Photos <strong>save automatically</strong> as you add them and are resized for you, so large phone photos upload quickly and load fast for tenants.</p>'
                . '<h3>Remove a photo</h3><p>Click <strong>Remove</strong> on a photo and confirm. This permanently deletes it from the listing.</p>'
                . '<p><strong>Tip:</strong> natural daylight, a tidy room and one photo per room work better than many dark ones.</p>'),

            $this->a('ow-vacancies', 'ow-photo-rooms-notes',
                'Label photos by room and add a short note',
                'Tag each photo with its room so tenants know what they are looking at, and add a short note to any photo.',
                '<h3>Snap a room</h3><p>In a unit\'s photo section, the <strong>Snap a room</strong> chips list the rooms that unit has, based on its bedrooms, bathrooms and kitchens (a 2-bedroom unit shows <em>Bedroom 1</em> and <em>Bedroom 2</em>). Tap a chip, take the photo, and it is labelled with that room automatically. A chip turns <strong>green with a tick</strong> once that room has a photo, so you can see at a glance what is left.</p>'
                . '<h3>Re-label a photo</h3><p>Every photo has a room dropdown (<strong>Tag the room</strong>). Use it to set, change or clear the room on any photo, including ones you uploaded in bulk earlier. You don\'t need to delete and re-take anything.</p>'
                . '<h3>Add a note</h3><p>Under each photo there is an <strong>Add a note…</strong> box for a short caption such as "new tiles" or "view from balcony". It saves on its own. Tenants see the room and your note when they open the photo, for example <em>Kitchen · new tiles</em>.</p>'
                . '<p>Room tags and notes are optional. You can still just snap and go. They simply make your listing clearer and more trustworthy.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 3 · TENANTS
    // ══════════════════════════════════════════════════════════════════════
    private function tenants(): array
    {
        return [
            $this->a('ow-tenants', 'ow-add-tenant',
                'Add a tenant to a unit',
                'Create a tenant and place them in a unit in one step.',
                '<h3>Add a tenant</h3><ol><li>Go to <strong>Tenants → All Tenants</strong> and choose <strong>Add</strong> (or assign from within a unit).</li><li>Enter the tenant\'s name, phone and email, and pick the property and vacant unit.</li><li>Set the tenancy start date and any opening balance.</li><li>Save.</li></ol><h3>What happens next</h3><p>The tenant gets a login automatically — see <em>How tenants get their login</em>. From then on, rent invoices for their unit are generated each month and they can pay in their own tenant portal.</p>'),
            $this->a('ow-tenants', 'ow-tenant-credentials',
                'How tenants get their login (and the first-login reset)',
                'Credentials are sent by email and SMS, and the tenant sets their own password.',
                '<h3>Automatic credentials</h3><p>When you add a tenant (or assign an applicant to a unit), the system creates their account, generates a temporary password, and <strong>sends it by both email and SMS</strong>. You don\'t need to share anything manually.</p><h3>First login is secured</h3><p>The first time a tenant signs in, they\'re <strong>required to set their own password</strong> before they can do anything else. This means the temporary password can\'t be reused and only the tenant knows their final password.</p><p>If a tenant didn\'t receive their details, you can resend them — see <em>Resend login details</em>.</p>'),
            $this->a('ow-tenants', 'ow-resend-login',
                'Resend login details (one tenant or in bulk)',
                'Re-send credentials to a tenant who didn\'t get them.',
                '<h3>Resend to one tenant</h3><ol><li>Go to <strong>Tenants → All Tenants</strong>.</li><li>Open the tenant and use <strong>Resend login</strong>.</li></ol><p>A fresh temporary password is generated and sent by email and SMS; they\'ll be asked to set their own on next login.</p><h3>Resend to many at once</h3><p>Onboarding a whole building? Use <strong>bulk resend</strong> from the tenants list to send credentials to everyone who needs them in one action — handy right after a bulk import.</p>'),
            $this->a('ow-tenants', 'ow-onboarding-card',
                'Hand tenants the app: the onboarding card',
                'Print a QR card for a property so tenants set up the app themselves.',
                '<h3>The tenant onboarding card</h3><p>Once your tenants are <strong>added to their units</strong>, you can hand them a simple way to get started — no in-person training needed. On a property\'s page, use <strong>Tenant onboarding</strong> to open a printable card with a <strong>QR code</strong>.</p><h3>How to use it</h3><ol><li>Add your tenants to their units first (they each get a welcome SMS/email with a temporary password).</li><li>Open the property and click <strong>Tenant onboarding</strong>, then <strong>Print</strong>.</li><li>Pin the card on the property\'s notice board.</li></ol><p>A tenant scans the QR with their phone camera, is offered to <strong>install the app</strong> (or just sign in), signs in with their welcome details, sets their own password, and is walked through paying rent by a short first-login guide. Installing the app gives them the best experience — and it stays with them.</p>'),
            $this->a('ow-tenants', 'ow-edit-tenant',
                'Edit a tenant\'s details',
                'Update a tenant\'s contact info and profile.',
                '<h3>Edit a tenant</h3><ol><li>Go to <strong>Tenants → All Tenants</strong>.</li><li>Open the tenant and choose <strong>Edit</strong>.</li><li>Update their name, phone, email or other profile details, then save.</li></ol><h3>Changing rent?</h3><p>Rent isn\'t edited on the tenant — it lives on the <strong>unit</strong>. To change what a tenant pays, edit the unit in <strong>All Unit</strong>. This keeps a single source of truth so figures never disagree between pages.</p>'),
            $this->a('ow-tenants', 'ow-tenant-documents',
                'Tenant documents & KYC',
                'Collect and view the documents you require from a tenant.',
                '<h3>Documents</h3><p>You can require documents (ID, references, and so on) from tenants. What\'s requested is configured once in <strong>Settings → document configuration</strong> and applies to new tenants automatically, so you don\'t re-ask each time.</p><h3>View a tenant\'s documents</h3><ol><li>Open the tenant from <strong>All Tenants</strong>.</li><li>Go to their <strong>Documents</strong> tab to view, download or manage what they\'ve provided.</li></ol>'),
            $this->a('ow-tenants', 'ow-close-tenancy',
                'Move a tenant out (close a tenancy)',
                'End a tenancy cleanly and free up the unit.',
                '<h3>Settle up first</h3><p>Closing a tenancy is the <em>last</em> step of moving out. If the tenant gave notice, raise the <strong>final rent invoice</strong> and <strong>settle the deposit</strong> first — see the <em>Deposits &amp; moving out</em> guides. When you close, the move-out figures are pre-filled from the deposit settlement you recorded, so you don\'t retype them.</p><h3>We\'ll remind you to close</h3><p>A tenancy stays linked to you until <em>you</em> close it — the system never auto-closes, because closing settles the deposit and ends a real relationship, so it stays your decision. As a tenant\'s move-out date arrives, we prompt you: a <strong>"ready to close"</strong> nudge on your dashboard, a dot on their <strong>Profile</strong> tab, and a banner on their profile with a one-click <strong>Close</strong>. If you\'ve been reminded and still haven\'t closed, the tenant can gently nudge you from their side too — so nobody is left hanging in limbo.</p><h3>Close a tenancy</h3><ol><li>Open the tenant from <strong>All Tenants</strong>.</li><li>Use the close/move-out action; the refund and any charges are pre-filled from the recorded settlement (adjust if needed).</li><li>Confirm.</li></ol><p>If a <strong>deposit is still held</strong> when you close, we show a <strong>soft warning</strong> so it isn\'t forgotten — but we don\'t block you. Whether and when to refund is your call, and the deposit stays on record as <em>due for settlement</em> until you settle it (see <em>Security deposits</em>).</p><p>The unit becomes vacant and available for a new tenant, while the past tenancy is preserved.</p><h3>Tenant History</h3><p><strong>Tenants → Tenant History</strong> keeps every past tenancy and its closing details, so you always have the record for reports or reference even after the unit is re-let.</p>'),
            $this->a('ow-tenants', 'ow-transfer-unit',
                'Move a tenant to another unit (transfer)',
                'Move a tenant within the same property without closing their tenancy — history and account carry over.',
                '<h3>When to use it</h3><p>A tenant is staying with you but changing units — a bigger apartment, a swap, a re-shuffle. Instead of closing their tenancy and creating a new one (which loses continuity), use <strong>Transfer</strong>: the same tenant, the same account and history, now in a different unit.</p><h3>How to transfer</h3><ol><li>Open the tenant from <strong>All Tenants</strong> and go to their <strong>Profile</strong> tab (transfer is available while the tenancy is active).</li><li>Click <strong>Transfer unit</strong>.</li><li>Pick a <strong>vacant unit in the same property</strong> (transfers are within one property; free up a unit first if none is vacant).</li><li>Review the new unit\'s rent and deposit, add an optional note, and confirm.</li></ol><p>The old unit becomes vacant, the new unit\'s <strong>rent, deposit and due date apply going forward</strong>, and recurring rent re-points automatically. The tenancy is never closed.</p><h3>Standing invoices carry over</h3><p>Any <strong>unpaid invoices stay on the tenant\'s account</strong> after the move — nothing is auto-cancelled. The transfer screen lists them with the total so you can decide: settle them first, or arrange off-system. This is a deliberate, informed decision, not an automatic write-off.</p><h3>Bill the new unit now (optional)</h3><p>By default the next monthly run bills the new unit — but you can bill immediately, exactly like move-in:</p><ul><li><strong>Full month\'s rent</strong>, or <strong>pro-rate for the days left this month</strong> (the screen shows the day count and amount).</li><li>Tick <strong>Also collect the deposit</strong> to add a deposit line (shown only when the unit has one configured and none is already held).</li></ul><p>Whatever you choose is created as a normal invoice — the tenant is notified with an SMS pay-link, email and in-app, and it never double-bills a month already invoiced. <em>Tip: if you already billed the old unit for this month, choose pro-rate or "don\'t bill now" so the tenant isn\'t charged a full month twice.</em></p><h3>What happens to the deposit</h3><p>A deposit you were already <strong>holding is not auto-adjusted</strong> — settle any difference with the tenant off-system. A deposit you choose to collect on the transfer follows the normal lifecycle: it shows on the <strong>Deposits Held</strong> page as <strong>Awaiting payment</strong> until the tenant pays, then graduates to <strong>Held</strong> automatically. See <em>Security deposits: how held deposits work</em>.</p>'),
            $this->a('ow-tenants', 'ow-bulk-import',
                'Bulk import tenants from a spreadsheet',
                'Onboard many tenants and units at once — preview first, then confirm.',
                '<h3>When to use it</h3><p>Moving an existing portfolio onto the system? Import everyone from a spreadsheet instead of adding them one by one.</p><h3>How it works</h3><ol><li>Go to <strong>Tenants → import</strong> and download the template.</li><li>Fill one row per tenant-in-a-unit (it can create the property, the unit, the tenant and an opening balance together).</li><li>Upload the file — you get a <strong>row-by-row preview with nothing written yet</strong>, flagging any problems.</li><li>Fix flagged rows if needed, then <strong>Confirm</strong>. The import runs in the background; you can watch progress and download an errors report.</li></ol><p>After importing, use <strong>bulk resend logins</strong> to send everyone their credentials.</p>'),
            $this->a('ow-tenants', 'ow-tenant-applications',
                'Approve applicants (Tenant Applications)',
                'Screen, approve, get the agreement signed and the move-in payment made — from one card.',
                '<h3>Where applications arrive</h3><p>When someone applies from your vacancy link, QR poster or a listing, you get an in-app notification, an email and — if you have SMS credits — an <strong>SMS (1 credit)</strong>. The applicant appears as a card under <strong>Tenants → Tenant Applications</strong>. (On a property with <strong>Instant booking</strong> on, they are approved automatically — see <em>Instant booking</em>.)</p>'
                . '<h3>1. Screen the applicant (optional, recommended)</h3><p>On the card, press <strong>Screen applicant</strong> in the <em>Rental Credibility Check</em> panel. It looks up how this person has actually paid rent on the platform, by their phone number:</p><ul><li><strong>Record found</strong> — you see a score out of 100 and a grade (A–E, e.g. "B · Good payer"). This uses one screening from your monthly allowance or credits.</li><li><strong>No rental record yet</strong> — they\'re new to the platform. <strong>You are not charged.</strong> A new renter is not a bad renter; weigh their references and documents.</li></ul><p>The result is saved on the card, so screening the same applicant again never costs twice.</p>'
                . '<h3>2. Approve &amp; assign</h3><p>Press <strong>Approve &amp; Assign</strong>, choose the unit and enter the rent and lease start (pre-filled with the move-in date the applicant asked for, if they gave one). The deposit is pre-filled from your <strong>deposit rule</strong> (you can adjust it for this one tenancy). Two boxes are ticked by default:</p><ul><li><strong>Require a signed agreement before move-in</strong> — they get their login and an agreement to sign in their portal.</li><li><strong>Require payment before move-in</strong> — after signing, they get <strong>one invoice for the deposit plus the first rent</strong> with an M-Pesa pay link. Choose whether the first month is <strong>pro-rated</strong> from the lease start or charged in full.</li></ul><p>While this happens the unit shows as <strong>Reserved — application in progress</strong> on your vacancy page, so nobody else can apply for it. Nothing is billed until the move-in invoice.</p>'
                . '<h3>3. Payment secures the unit</h3><p>A signature alone doesn\'t move a tenant in — <strong>the payment does</strong>. The moment the move-in invoice is paid (by M-Pesa, or when you mark it paid for cash), the tenancy goes live, the deposit is recorded as <strong>held</strong>, and monthly rent bills automatically from the next month — the move-in month is never billed twice. You\'re notified in-app, by email and SMS.</p><p>Untick <strong>Require payment before move-in</strong> if you\'ll collect in cash and move them in yourself: the tenancy then goes live as soon as they sign, and you raise the move-in invoice.</p>'
                . '<h3>While you wait</h3><ul><li><strong>Resend agreement</strong> — sends a fresh agreement (e.g. they lost the link or declined) and renews the reservation.</li><li><strong>Signed on paper — skip e-signature</strong> — moves them straight to the payment step.</li><li><strong>Move in without payment</strong> — starts the tenancy now; the move-in invoice stays open for them to pay. If they paid you cash, mark the invoice paid instead — that also records the deposit as held.</li><li><strong>Re-reserve unit</strong> — the reservation lasts 7 days to sign and 3 days to pay; if it ran out, this reserves it again. A lapsed reservation relists the unit, but they can still pay while it stays free.</li></ul>'
                . '<h3>Drop an application</h3><p><strong>Drop</strong> declines the applicant politely by email and cleans up: any unsigned agreement is cancelled, an <strong>unpaid</strong> move-in invoice is removed, the unit frees up, and an account created just for this application is removed. Existing accounts with history are never deleted. A booking that has <strong>already been paid</strong> can\'t be dropped — move them in, or refund them first.</p><h3>If a paid unit is no longer free</h3><p>Paying is refused once a unit has gone to someone else. In the rare case a payment lands anyway, the tenancy is <strong>not</strong> activated: you and our team are alerted that a refund may be due.</p>'),
            $this->a('ow-tenants', 'ow-instant-booking',
                'Instant booking',
                'Let applicants book a unit without waiting for you — approved on the spot, signed, then secured by payment.',
                '<h3>What it does</h3><p>With <strong>Instant booking</strong> on for a property, an applicant is approved the moment they apply. They sign the tenancy agreement, then pay the deposit plus first rent — and the tenancy starts the moment it\'s paid. It\'s exactly the same steps as approving by hand, minus the wait for you. Applicants see <strong>Book now — instant approval</strong> on your vacancy page, and can pick the day they want to move in (up to 90 days ahead) — their lease and first rent start that day.</p>'
                . '<h3>Turn it on</h3><p>Go to <strong>Tenants → Bookings &amp; Deposits</strong>. A setup checklist shows what\'s needed — the switch for each property unlocks once the required items are done:</p><ul><li><strong>A way to receive the move-in payment</strong> — your M-Pesa Till/Paybill, or the Transaction plan.</li><li><strong>A deposit rule</strong> — see <em>Your deposit rule</em>.</li><li><strong>A tenancy agreement template</strong> — every instant booking is signed.</li></ul><p>Recommended: agreements available to send (each booking uses one), your phone number for alerts, and screening.</p>'
                . '<h3>Options</h3><ul><li><strong>Screen each instant booking</strong> — runs a rental credibility check from your allowance. A poor result waits for your review instead of booking; someone with no record yet still books.</li><li><strong>First rent</strong> — pro-rated from the move-in day, or a full month.</li></ul>'
                . '<h3>Safety built in</h3><p>Every booking is checked again as it arrives. If anything isn\'t right, the application simply waits for you under <strong>Tenant Applications</strong> and your notification says why — <strong>you never lose an applicant</strong>. That happens when, for example: your M-Pesa was switched off or no M-Pesa account covers that property, you\'re out of agreements, the screening needs your eyes, the email belongs to an existing account the applicant isn\'t logged into, or the same phone number is already holding another unit. You can still drop an instant booking before it\'s paid.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 4 · DEPOSITS & MOVING OUT
    // ══════════════════════════════════════════════════════════════════════
    private function deposits(): array
    {
        return [
            $this->a('ow-deposits', 'ow-deposit-policy',
                'Your deposit rule',
                'One deposit rule for all your units — set once, applied everywhere, never drifting.',
                '<h3>One rule for every unit</h3><p>Choose it right on your dashboard setup checklist (<strong>Choose your deposit rule</strong>), or under <strong>Tenants → Bookings &amp; Deposits</strong> for more options. You decide how much deposit your tenants pay:</p><ul><li><strong>One month\'s rent</strong> — the most common in Kenya; the tenant pays two months up front (deposit + first rent). It scales with each unit\'s rent.</li><li><strong>Several months\' rent</strong>, or <strong>a percentage of rent</strong>.</li><li><strong>A fixed amount</strong> — the same figure for every unit (usually wrong if your units have different rents).</li><li><strong>No deposit</strong> — tenants pay only the first rent to move in.</li></ul>'
                . '<h3>See before you save</h3><p>Each option shows a worked example using your own typical rent. Press <strong>Save</strong> to see how many units get a new deposit (open <em>Show unit by unit</em> for the detail), then <strong>Confirm</strong>. From then on the deposit is written into every unit — including new units and imports — and the deposit field on unit forms becomes read-only with a link back here, so units can never drift from your policy.</p>'
                . '<h3>What it changes — and what it doesn\'t</h3><p>The policy sets the deposit new tenants agree to: it pre-fills approvals, goes into the agreement, and is collected with the first rent on the move-in invoice. <strong>Existing tenancies keep the deposit they agreed to.</strong> When approving one applicant by hand you can still adjust their deposit for that tenancy only.</p>'),
            $this->a('ow-deposits', 'ow-first-invoice',
                'Charge the first invoice when a tenant moves in',
                'Bill rent (and an optional deposit) right away instead of waiting for the 1st.',
                '<h3>Bill at move-in</h3><p><em>Approving an applicant with <strong>Require payment before move-in</strong> ticked? You don\'t need this — their move-in invoice (deposit + first rent) is created automatically after they sign, and paying it moves them in. See <strong>Approve applicants</strong>.</em></p><p>When you add a tenant or assign an applicant to a unit without that, a <strong>first-invoice</strong> pop-up appears so you can bill straight away instead of waiting for the automatic monthly run. You choose how much:</p><ul><li><strong>Full month</strong> — the whole month\'s rent.</li><li><strong>Pro-rated to month-end</strong> — only the days left in the month (the system shows the working, e.g. 11 of 30 days).</li><li><strong>Custom amount</strong> — type any figure, for person-to-person cases (a tenant who transferred and already paid, a side agreement).</li><li><strong>No charge this period</strong> — skip it; the normal monthly invoice starts next cycle.</li></ul><h3>Add the deposit on the same invoice</h3><p>Tick <strong>Also collect security deposit</strong> to add a deposit line to this first invoice — the familiar "rent plus deposit" first payment. The amount is pre-filled from what you configured for the unit; you can change it. See <em>Security deposits: how held deposits work</em>.</p><h3>What the tenant sees</h3><p>The invoice appears in their portal immediately and they\'re notified by SMS (with a pay link), email and in-app. Don\'t worry about doubling up — if the monthly run has already billed this month, the pop-up says so and won\'t bill twice.</p>'),
            $this->a('ow-deposits', 'ow-deposits-held',
                'Security deposits: how held deposits work',
                'The deposit is the tenant\'s money that you hold and return — recorded, never counted as income.',
                '<h3>How deposits work here</h3><p><strong>You</strong> hold the deposit and <strong>you</strong> return it at move-out. Centresidence keeps the record — who paid what, when, and what\'s still held. We don\'t hold the money for you; we keep an honest ledger of it. That\'s the fair, simple model, and it\'s framed that way to your tenants too.</p><h3>Setting the amount</h3><p>You set one <strong>deposit rule</strong> for all your units — for example one month\'s rent, so the tenant\'s first payment is two months (rent + deposit). See <em>Your deposit rule</em>. It\'s collected as a line on the move-in invoice (see <em>Charge the first invoice</em>) and recorded as <strong>held</strong> only once the tenant actually pays it — not the moment it\'s invoiced.</p><h3>It is not income</h3><p>A held deposit is a <strong>liability</strong> — the tenant\'s money in your safekeeping — so it is never charged a fee/commission and never counted in your earnings or rental-income reports. Because in day-to-day money terms it did land in your account, your <strong>wallet balance still includes it</strong> (so your totals match your bank/M-Pesa), but it\'s clearly <strong>labelled</strong> as held — "includes KSh X held deposits — not income" — so you\'re never misled into treating it as profit.</p><h3>The Deposits Held register</h3><p><strong>Tenants → Deposits Held</strong> is the full list: each tenant, unit, amount and when it was collected, with a running "you are holding KSh X across N tenants" summary. When you settle a deposit at move-out it drops out of the held total. It\'s also shown as a pill on each tenant\'s <strong>Payments &amp; Deposit</strong> tab.</p><h3>Awaiting payment (invoiced, not yet collected)</h3><p>A deposit you\'ve <strong>invoiced but the tenant hasn\'t paid yet</strong> isn\'t "held" (you don\'t hold money you haven\'t received), so it stays out of the held total above. But it isn\'t hidden either: it appears on the same page tagged <strong>Unpaid</strong>, with an <strong>Awaiting payment</strong> filter and a note showing the pending amount, plus a link straight to the invoice. The default <strong>All</strong> view lists these alongside your held deposits so nothing is missed. Once the tenant pays, the deposit moves from <strong>Awaiting payment</strong> to <strong>Held</strong> on its own.</p><h3>Due for settlement</h3><p>If you close a tenancy while still holding the deposit, it doesn\'t disappear — it\'s flagged <strong>Due for settlement</strong> so you can finish the job. On <strong>Deposits Held</strong> that deposit gets a <strong>Due</strong> badge, an alert at the top of the page, and a <strong>"Due for settlement"</strong> filter to list only these, each with a <strong>Settle</strong> shortcut straight to the refund. It\'s a record-keeping nudge, not a penalty: the point is that no tenant\'s money is quietly left held after they\'ve moved on.</p>'),
            $this->a('ow-deposits', 'ow-vacation-notice',
                'When a tenant gives notice to vacate',
                'The tenant files notice from their portal; you acknowledge it and plan the move-out.',
                '<h3>The tenant files notice</h3><p>A tenant can give <strong>notice to vacate</strong> from their portal. Your account has a notice period (30 days by default); when they file, the system shows them the earliest valid move-out date. A shorter notice is allowed but is clearly <strong>flagged as short notice</strong> so you can decide how to handle it (for example, charging rent through the notice period from the deposit).</p><h3>You\'re told right away</h3><p>You\'re notified by in-app bell, email and SMS, and it surfaces in two places: a <strong>nudge on your dashboard</strong>, and a banner on the tenant\'s <strong>Payments &amp; Deposit</strong> tab showing the move-out date, when it was filed, the required period and any message they left.</p><h3>Acknowledge it</h3><p>Click <strong>Acknowledge</strong> on that banner to confirm you\'ve seen it — the tenant is told (bell, email and SMS) that you\'ve acknowledged their notice, closing the loop. Acknowledging doesn\'t end the tenancy; it just confirms receipt. The notice then anchors the rest of move-out: the <strong>final rent invoice</strong> and the <strong>deposit settlement</strong>.</p><p>Tenants with a pending notice show a red <strong>Needs attention</strong> marker in your tenants list so nothing slips.</p>'),
            $this->a('ow-deposits', 'ow-final-invoice',
                'Raise the final (pro-rated) rent invoice at move-out',
                'Bill the last part-month — do this before you settle the deposit.',
                '<h3>The final invoice</h3><p>When a tenant is moving out mid-month, use <strong>Final rent invoice</strong> on the notice banner (their <strong>Payments &amp; Deposit</strong> tab). A pop-up offers:</p><ul><li><strong>Pro-rated</strong> — rent for the days they actually occupied this month (the system shows the days and amount).</li><li><strong>Custom amount</strong> — an agreed final figure settled off-system.</li></ul><p>It won\'t double-bill: if this month\'s rent was already invoiced, it tells you and won\'t charge again.</p><h3>Do it before you settle</h3><p>Generate the final invoice <strong>first</strong>. Once it exists as an unpaid invoice, it shows up as a tick-able <strong>arrears line</strong> in the deposit-settlement screen, so the deposit can absorb it cleanly. The natural order is: <strong>final invoice → settle the deposit → close the tenancy</strong>.</p>'),
            $this->a('ow-deposits', 'ow-deposit-settlement',
                'Settle the deposit at move-out',
                'Deduct what\'s owed, refund the rest, and let the tenant confirm they received it.',
                '<h3>Settle up</h3><p>On the tenant\'s <strong>Payments &amp; Deposit</strong> tab, use <strong>Settle deposit</strong> (shown while a deposit is held). You\'ll see the amount held and build the statement:</p><ol><li><strong>Tick any arrears</strong> to clear from the deposit (including the final invoice you just raised).</li><li><strong>Add deduction lines</strong> for damage, agreed charges or other — each with a description and amount.</li><li>The <strong>refund updates live</strong> = held − deductions. You can\'t deduct more than you hold; if the damage exceeds the deposit, charge the excess separately.</li><li>Record how you refunded — method, reference and date.</li></ol><p>Arrears you tick are marked paid <em>from the deposit</em> (no fee, no double charge — it just reclassifies held money to the rent it settled). Manual damage/charge lines don\'t touch any invoice.</p><h3>The tenant confirms</h3><p>The tenant is prompted (bell, email, SMS) to <strong>Confirm receipt</strong> or <strong>Report an issue</strong>. This is a shared record and a paper trail, not a ruling — because the money doesn\'t pass through us, only the tenant can confirm it actually arrived. If they report an issue, <strong>you respond</strong> to it; your response doesn\'t close it — only the tenant confirming receipt does. Disputed settlements show on your dashboard until you\'ve responded.</p><h3>After settling</h3><p>The held deposit drops to zero, a "Deposit settled · refunded KSh X" pill replaces the settle button, and the tenant\'s notice is marked complete. You\'re now ready to <strong>close the tenancy</strong> — which pre-fills its figures from this settlement.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 5 · RENT, INVOICES & CHARGES
    // ══════════════════════════════════════════════════════════════════════
    private function billing(): array
    {
        return [
            $this->a('ow-billing', 'ow-how-rent-billed',
                'How monthly rent invoices are generated',
                'Rent invoices are raised automatically each cycle from the unit\'s rent.',
                '<h3>Automatic rent</h3><p>Once a unit has a tenant and recurring rent is on, an invoice is generated automatically each cycle (on the 1st) from the unit\'s rent amount. The tenant sees it in their portal and can pay it.</p><h3>Turn it on</h3><p>Check <strong>Billing Center → Recurring Setting</strong> so recurring rent is enabled. If a unit\'s rent looks wrong on an invoice, fix the rent on the unit in <strong>All Unit</strong> — future invoices will use the new figure.</p>'),
            $this->a('ow-billing', 'ow-manual-invoice',
                'Create a one-off (instant) invoice',
                'Bill a tenant for something outside the normal monthly rent.',
                '<h3>Raise a manual invoice</h3><ol><li>Go to <strong>Billing Center → All Invoices</strong>.</li><li>Create a new invoice, pick the tenant/unit, and add the line items and amounts.</li><li>Choose the invoice type (e.g. rent, deposit, a custom charge) and save.</li></ol><p>The tenant can pay it from their portal just like a rent invoice. Use this for deposits, one-off repairs you\'re passing on, or any ad-hoc charge.</p>'),
            $this->a('ow-billing', 'ow-invoice-types',
                'Invoice types',
                'Define the kinds of charges you raise.',
                '<h3>Invoice types</h3><p>Invoice types label what a charge is for (rent, deposit, penalty, a custom category, and so on). A sensible default set is provided automatically, and you can add your own.</p><ol><li>Go to <strong>Settings → invoice types</strong> (or add one inline while creating an invoice).</li><li>Add or edit a type and save.</li></ol><p>Types keep your reports meaningful — earnings can be understood by what they were for.</p>'),
            $this->a('ow-billing', 'ow-invoice-prefix',
                'Your invoice numbers and line notes',
                'Brand every invoice number with your own prefix, set in one place.',
                '<h3>Your own invoice prefix</h3><p>Every invoice is numbered <strong>PREFIX-00000123</strong>. Until you choose one, the prefix is made from your business name — for example <em>Selman Heights</em> becomes <strong>SH</strong>, so tenants see your brand rather than a generic code.</p>'
                . '<ol><li>Go to <strong>Settings → Invoice Type</strong>.</li><li>Under <strong>Invoice number prefix</strong>, type letters and numbers (up to 12) and save.</li></ol>'
                . '<p>That one setting is used for every new invoice — manual, recurring and move-in. The prefix field on the invoice forms just shows it. Clear it to go back to the default from your business name (set your business name in <strong>Profile → Print Details</strong>). Invoices already sent keep their numbers.</p>'
                . '<h3>Line notes are optional</h3><p>Each invoice line has an optional note. Leave it blank and the invoice reads <em>Billed for December 2026</em> (the month it covers), so nothing looks missing.</p>'),
            $this->a('ow-billing', 'ow-rent-charges',
                'Set rent & recurring charges',
                'Control the amount billed each cycle and any add-ons.',
                '<h3>The base rent</h3><p>A unit\'s rent is the core recurring charge and is set on the unit in <strong>All Unit</strong>. That figure drives each monthly invoice.</p><h3>Recurring settings</h3><p><strong>Billing Center → Recurring Setting</strong> is where recurring billing is switched on and configured for your account, so invoices generate reliably every cycle without you lifting a finger.</p>'),
            $this->a('ow-billing', 'ow-record-payment',
                'Record a manual payment / mark an invoice paid',
                'Log rent you received in cash or outside the system.',
                '<h3>Mark as paid</h3><ol><li>Go to <strong>Billing Center → All Invoices</strong>.</li><li>Open the invoice the tenant paid.</li><li>Record the payment / mark it paid, noting the method and amount.</li></ol><p>This keeps the tenant\'s balance and your reports accurate even when money came to you directly (e.g. cash). Online payments are recorded automatically when the tenant pays in their portal.</p>'),
            $this->a('ow-billing', 'ow-receipts',
                'Receipts',
                'Where receipts come from and how tenants get them.',
                '<h3>Receipts</h3><p>When an invoice is paid, a receipt is available against it. Tenants can view and download their receipts from their portal, and you can view them from the invoice in <strong>All Invoices</strong>.</p>'),
            $this->a('ow-billing', 'ow-expenses',
                'Track expenses',
                'Log what you spend so your profit is accurate.',
                '<h3>Expenses</h3><ol><li>Go to <strong>Billing Center → Expenses</strong>.</li><li>Add an expense with its type, amount and date (attach a note if useful).</li></ol><p>Expense types are configurable in <strong>Settings → expense types</strong>. Your <strong>Loss / Profit</strong> report uses income minus these expenses, so keeping them current makes that report trustworthy.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 5 · GETTING PAID — WALLET, M-PESA, WITHDRAWALS
    // ══════════════════════════════════════════════════════════════════════
    private function payments(): array
    {
        return [
            $this->a('ow-payments', 'ow-how-tenants-pay',
                'How your tenants pay you',
                'The two payment paths, decided by your pricing mode.',
                '<h3>It depends on your mode</h3><ul><li><strong>Subscription / Free mode</strong> — the tenant pays into <em>your own</em> connected payment account. Money reaches you directly; the system records the payment.</li><li><strong>Transaction mode</strong> — the tenant pays via an M-Pesa prompt into the Centresidence account. A 1% fee is taken and the rest lands in your in-app <strong>wallet</strong> to withdraw.</li></ul><p>Either way the tenant just opens the invoice in their portal and pays. See <em>Subscription vs Transaction mode</em> to understand the trade-off, and <em>Set up your payment gateway</em> for subscription mode.</p><h3>Several invoices in one prompt</h3><p>A tenant who owes more than one invoice (paying ahead, or catching up on rent plus a water bill) can tick them and pay them together with <strong>one M-Pesa prompt and one PIN</strong>. The total is worked out by the system, never typed in. Each invoice is still settled on its own: it shows as paid on its own, gets its own receipt, and counts in your reports exactly as a single payment would. It works from the tenant portal and from the payment link in your rent SMS, in both pricing modes.</p>'),
            $this->a('ow-payments', 'ow-transaction-fee',
                'The 1% transaction fee explained',
                'What the fee is, when it applies, and when it doesn\'t.',
                '<h3>When the 1% applies</h3><p>The 1% fee applies <strong>only in transaction mode</strong>, because that\'s when rent is collected through the Centresidence account. It\'s taken at the moment of payment, and your wallet is credited with the remaining 99%.</p><h3>When it doesn\'t</h3><p>In subscription or free mode, rent goes straight to your own account and never passes through Centresidence — so there\'s no 1% at all (you\'re on a monthly plan instead).</p>'),
            $this->a('ow-payments', 'ow-wallet',
                'Your wallet explained',
                'The in-app balance where transaction-mode rent and other income collect.',
                '<h3>What the wallet is</h3><p>In transaction mode, your net rent (and net income from tokens and marketplace sales) is credited to your <strong>Wallet</strong> as a withdrawable balance. Open <strong>Wallet</strong> to see the balance and a line-by-line history of what came in.</p><h3>Reading a rent credit</h3><p>Each rent payment shows as a single entry with its breakdown: gross rent, the 1% fee, any financing/infrastructure deductions, and the net that was added. Tap an entry to see the detail.</p>'),
            $this->a('ow-payments', 'ow-withdraw',
                'Withdraw your money to M-Pesa',
                'Move your wallet balance to your phone.',
                '<h3>Request a withdrawal</h3><ol><li>Go to <strong>Wallet</strong> and choose <strong>Withdraw</strong>.</li><li>Enter the amount (up to your available balance) and confirm your payout number.</li><li>Submit the request.</li></ol><h3>What happens</h3><p>Your request is reviewed and then paid out to M-Pesa. The money stays reserved while it\'s in flight and only leaves your balance once the payout is confirmed — if a payout ever fails, the amount is returned to your balance automatically.</p>'),
            $this->a('ow-payments', 'ow-rent-deductions',
                'Rent & deductions (financing and infrastructure)',
                'See exactly what came out of each rent payment and why.',
                '<h3>Where deductions show</h3><p>If you\'re financing infrastructure, part of your rent may go toward the facility repayment and running (infrastructure) costs before the rest lands in your wallet. <strong>Financing → Rent &amp; deductions</strong> breaks down every rent payment: rent in, module/infrastructure costs, financing repayment, any overdue recovery, and the net you kept.</p><h3>A fair ceiling</h3><p>Total deductions from a single rent payment are capped, so you always keep a meaningful share of the rent even when several costs compete for it.</p>'),
            $this->a('ow-payments', 'ow-payment-gateway',
                'Set up how you get paid (M-Pesa Till/Paybill)',
                'Add your Till or Paybill in seconds — right from your dashboard, or in Settings.',
                '<h3>The quick way — from your dashboard</h3><p>When you\'re getting started, your dashboard shows a <strong>"A few steps to start collecting rent"</strong> checklist. On the <strong>"Set up how you get paid"</strong> step, click <strong>Set up here</strong>, choose <strong>Till number</strong> or <strong>Paybill</strong>, type your number (and the account number for a Paybill), and press <strong>Save &amp; activate</strong>. That\'s it — rent is now paid straight to that M-Pesa. You only ever enter your own Till or Paybill; the technical connection is handled for you.</p><h3>From Settings (more options)</h3><ol><li>Go to <strong>Settings → gateway</strong>.</li><li>Open <strong>M-Pesa</strong>, add an account, choose Till or Paybill and enter the number.</li><li>Activate and save.</li></ol><p>Use this if you want to manage more than one account or change details later. In <strong>transaction mode</strong> you don\'t need any of this — rent flows through Centresidence into your wallet instead.</p><h3>More than one account? Say which properties each is for</h3><p>Each account has a <strong>Label</strong> (optional — e.g. "Rent – Riverside"; tenants see it next to the number) and a <strong>Use for</strong> setting:</p><ul><li><strong>All properties</strong> — the default. Your main account.</li><li><strong>Specific properties</strong> — tick the properties this account serves. A property ticked here uses this account <em>instead of</em> your All-properties account.</li></ul><p>The system then picks the right account from the property on each invoice, so <strong>your tenants never have to choose</strong> — they just see "Paying to: Paybill 400200 · Acc 77 (Rent – Riverside)". To keep it that way, each property can be served by only one active account, and only one active account can be set to All properties; Settings tells you if two overlap. If a property ends up with no account (for example every account is set to other properties), you\'re warned on save — tenants there can\'t pay by M-Pesa until you cover it. Switching a property\'s own account off sends its payments back to your All-properties account.</p><h3>Changing it later</h3><p>You can update your Till/Paybill anytime in <strong>Settings → gateway</strong>. Always double-check the number — rent is paid exactly where you point it.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 6 · MARKETPLACE (MY SHOP)
    // ══════════════════════════════════════════════════════════════════════
    private function shop(): array
    {
        return [
            $this->a('ow-shop', 'ow-list-product',
                'List a product for sale',
                'Offer goods to your tenants through your shop.',
                '<h3>Add a product</h3><ol><li>Go to <strong>My Shop</strong> and add a product.</li><li>Give it a name, description, price, a photo and a category.</li><li>Publish it.</li></ol><p>Tenants can browse and buy your products from their portal. Payment works like rent: in transaction mode the net proceeds land in your wallet.</p>'),
            $this->a('ow-shop', 'ow-product-orders',
                'Manage product orders',
                'Track and progress the orders tenants place.',
                '<h3>Orders</h3><p><strong>My Shop → Product Orders</strong> lists every order and its status. From here you mark a <strong>paid</strong> order delivered, or handle a cancellation. An unpaid order cannot be marked delivered: the tenant pays for it in the app first, and that payment is what gets released to you.</p><p>Payment status and fulfilment status are separate: an order can be <em>paid</em> while still being <em>dispatched</em> and <em>delivered</em> — so you always know both where the money is and where the goods are.</p>'),
            $this->a('ow-shop', 'ow-dispatch',
                'Dispatch & deliver an order',
                'Move a paid order from dispatched to delivered — yourself or via a caretaker.',
                '<h3>Fulfilment steps</h3><p>A paid order moves <strong>awaiting dispatch → dispatched → delivered</strong>. Delivery completes the order. Your on-site <strong>caretaker (maintainer)</strong> can handle these steps, or you can. Each step notifies the tenant automatically.</p><h3>Who dispatches</h3><p>Use <strong>Product Orders → dispatch settings</strong> to control how dispatch is handled for your shop. Fulfilment never changes the payment status, so money and delivery stay independent.</p>'),
            $this->a('ow-shop', 'ow-refunds',
                'Cancellations & refunds',
                'Cancel an order and confirm a refund when needed.',
                '<h3>Cancel / refund</h3><ol><li>Open the order in <strong>Product Orders</strong>.</li><li>Cancel it, and where a refund is due, confirm the refund.</li></ol><p>Confirming a refund reverses the sale\'s money correctly, including any commission that was taken, so your balances stay accurate.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 7 · FINANCING
    // ══════════════════════════════════════════════════════════════════════
    private function financing(): array
    {
        return [
            $this->a('ow-financing', 'ow-financing-what',
                'What financing is & why it needs transaction mode',
                'Fund smart meters and locks now, repay from rent over time.',
                '<h3>The idea</h3><p>Financing lets you deploy smart infrastructure — water and gas meters, smart locks — without paying the full cost upfront. A finance partner funds it, and you repay over time. That infrastructure also turns utilities into prepaid, recurring income.</p><h3>Why transaction mode</h3><p>Repayment is deducted from your rent <strong>at source</strong> — safely and automatically — so the rent has to flow through the system. That\'s why financing requires <strong>transaction mode</strong>; you\'ll be prompted to switch when you apply.</p>'),
            $this->a('ow-financing', 'ow-financing-apply',
                'Browse offers & apply for financing',
                'Pick a module, see the live cost breakdown, and submit.',
                '<h3>Apply</h3><ol><li>Go to <strong>Financing → Browse offers</strong>.</li><li>Choose a module and the property/units to deploy on.</li><li>Review the live breakdown — hardware, installation, any platform fee, your optional down-payment, the amount financed and the estimated monthly repayment.</li><li>Submit. If you\'re not already in transaction mode, you\'ll switch as part of applying.</li></ol><p>The finance partner reviews your application against their rules and, once approved and funded, the equipment is installed.</p>'),
            $this->a('ow-financing', 'ow-financing-downpayment',
                'Down payment, partial financing & self-finance',
                'Reduce what you borrow, or pay for it yourself.',
                '<h3>Pay some upfront</h3><p>On the application you can add a <strong>down-payment</strong> and finance only the remainder, which lowers your monthly repayment. Buttons let you quickly set a half down-payment or finance the whole thing.</p><h3>Self-finance</h3><p>Prefer not to borrow at all? Choose <strong>self-finance</strong> to pay for the deployment yourself and skip the facility entirely — you still get the smart infrastructure and its recurring income.</p>'),
            $this->a('ow-financing', 'ow-facility-repayment',
                'Your facility & how repayment works',
                'Track a live loan and understand each deduction.',
                '<h3>My financing</h3><p><strong>Financing → My financing</strong> shows your live facilities: amount financed, what\'s outstanding, the schedule and progress. Repayment is taken from your rent each cycle, up to a set share, so it never swallows all of your rent.</p><h3>Interest &amp; costs</h3><p>The partner sets the rate and terms. Running (infrastructure) costs for the equipment are billed separately and also recovered from rent. See <em>Rent &amp; deductions</em> to view every deduction line by line.</p>'),
            $this->a('ow-financing', 'ow-settle-early',
                'Settle early or accelerate repayment',
                'Clear a facility ahead of schedule if your partner allows it.',
                '<h3>Settle early</h3><p>If your finance partner permits it, you can pay a facility off early. Open the facility in <strong>My financing</strong> and choose <strong>Settle early</strong> — you\'ll see an itemised payoff (outstanding principal, interest to date, any early-settlement fee) and can pay it.</p><h3>Accelerate</h3><p>Where enabled, <strong>Accelerate</strong> lets more of each rent payment go toward the facility so it clears faster. Both options depend on your partner\'s terms.</p>'),
            $this->a('ow-financing', 'ow-infra-bill',
                'Pay an infrastructure bill',
                'Settle the running costs of your smart equipment.',
                '<h3>Infrastructure costs</h3><p>Smart equipment has ongoing software and gateway costs. These are normally recovered from rent, but if a bill is outstanding you can settle it directly from the financing area using <strong>pay</strong> on the bill. Keeping these current keeps your equipment fully in service.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 8 · TENANT SCREENING
    // ══════════════════════════════════════════════════════════════════════
    private function screening(): array
    {
        return [
            $this->a('ow-screening', 'ow-screen-run',
                'Screen a tenant: run a lookup',
                'Check an applicant\'s objective rental payment record before you sign.',
                '<h3>Run a screening</h3><ol><li>Go to <strong>Tenants → Screen a Tenant</strong>.</li><li>Enter the person\'s phone number and run the lookup.</li><li>You get their objective payment record and score summary.</li></ol><p><strong>Screening someone who applied?</strong> Use the <em>Screen applicant</em> button right on their card in <strong>Tenants → Tenant Applications</strong> — the result stays on the card. See <em>Approve applicants</em>.</p><p>The record is built from how they\'ve actually paid rent across the system — factual behaviour, not opinions — so it\'s a fair, consistent signal when deciding whether to sign someone.</p>'),
            $this->a('ow-screening', 'ow-screen-score',
                'What the score & band mean',
                'How to read the 0–100 rental score.',
                '<h3>The score</h3><p>The score is a transparent 0–100 rating of rental payment behaviour, with a band (e.g. good/fair) and a breakdown of the factors behind it — on-time rate, lateness, arrears and tenure. It\'s <strong>explainable</strong>: you can see <em>why</em> it is what it is.</p><h3>Thin files</h3><p>A tenant with very little history sits near a neutral middle rather than being scored too high or too low — so a brand-new tenant is never unfairly branded either way.</p>'),
            $this->a('ow-screening', 'ow-screen-credits',
                'Screening credits, the free allowance & miss-is-free',
                'What a lookup costs and when it\'s free.',
                '<h3>Coverage</h3><p>Depending on your plan, screening may be included, or drawn from a small monthly free allowance and then from purchased <strong>screening credits</strong>. You can top up credits when you need more.</p><h3>You\'re never charged for a miss</h3><p>If there\'s no record anywhere in the system for that number, the lookup is <strong>free</strong> — you only ever spend a credit when there\'s an actual record to see.</p>'),
            $this->a('ow-screening', 'ow-screen-disputes',
                'When a tenant disputes their record',
                'How disputes work and your part in them.',
                '<h3>Fairness &amp; disputes</h3><p>Because the record is about a real person, tenants can see that they were screened and can raise a <strong>dispute</strong> if they believe something is wrong. Disputes are handled transparently, and you may be asked to confirm details of a tenancy so the objective record stays accurate for everyone.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 9 · AGREEMENTS & E-SIGNING
    // ══════════════════════════════════════════════════════════════════════
    private function agreements(): array
    {
        return [
            $this->a('ow-agreements', 'ow-agreement-template',
                'Set up your agreement template',
                'Create a reusable lease you can send to any tenant.',
                '<h3>Templates</h3><p>Go to <strong>Settings → Agreement</strong> (or the Agreements area) to set up a reusable template. A sensible starter template is provided automatically, so you can send straight away and refine later.</p><ol><li>Open your template and edit its wording, or upload your own agreement PDF.</li><li>Save it — you can reuse it for every tenant.</li></ol>'),
            $this->a('ow-agreements', 'ow-agreement-send',
                'Send an agreement to a tenant',
                'Fire off a lease for the tenant to sign in their portal.',
                '<h3>Send it</h3><ol><li>From the Agreements area, choose <strong>Send</strong> and pick the tenant.</li><li>The template auto-fills their details; review and send.</li></ol><p>The tenant receives it in their portal to review and sign. Sending uses your free monthly allowance first, then a purchased <strong>agreement credit</strong> — see <em>Agreement credits</em>.</p>'),
            $this->a('ow-agreements', 'ow-agreement-sign',
                'How signing works (OTP + certificate)',
                'Secure, verifiable in-portal signing that replaced paper and DocuSign.',
                '<h3>The tenant signs</h3><p>The tenant opens the agreement, requests a one-time code by SMS, enters it and signs — all in their portal. On signing, a <strong>certified, tamper-evident PDF</strong> is produced with a verification code, and every step is recorded in an audit trail.</p><h3>Verify later</h3><p>Anyone can confirm a signed agreement is genuine using its verification code, so the document stands on its own without a third-party service.</p>'),
            $this->a('ow-agreements', 'ow-agreement-credits',
                'Agreement credits',
                'Buy credits to send agreements beyond your free allowance.',
                '<h3>Credits</h3><p>Each account gets a small free monthly allowance of agreement sends. Beyond that, top up <strong>agreement credits</strong> (they don\'t expire). Some plans include unlimited sending. Buy credits from the Agreements area when you need more; one credit covers one send.</p>'),
        ];
    }
    // ══════════════════════════════════════════════════════════════════════
    // 10 · LISTINGS (HOUSE HUNT)
    // ══════════════════════════════════════════════════════════════════════
    private function listings(): array
    {
        return [
            $this->a('ow-listings', 'ow-publish-listing',
                'Publish a vacant unit (for rent or sale)',
                'Advertise an empty unit on House Hunt to find a tenant or buyer.',
                '<h3>Create a listing</h3><ol><li>Go to <strong>My Listing → Upload List</strong>.</li><li>Pick the vacant unit (or property, for a sale), choose whether it\'s <strong>to rent</strong> or <strong>for sale</strong>, and set the price.</li><li>Add a strong description and photos, then publish.</li></ol><p>Your listing appears publicly on House Hunt where seekers can browse it and enquire or apply.</p>'),
            $this->a('ow-listings', 'ow-manage-listings',
                'Manage your listings & photos',
                'Edit, refresh or take down a listing.',
                '<h3>Your listings</h3><p><strong>My Listing → All List</strong> shows everything you\'ve published. Open any listing to edit its details, update photos and price, or unpublish it once the unit is taken.</p><p>Keep photos current — the same images you use on the unit are reused here, so good unit photos pay off twice.</p>'),
            $this->a('ow-listings', 'ow-listing-contacts',
                'Enquiries & applications from listings',
                'Handle interest from people who saw your listing.',
                '<h3>Contacts</h3><p><strong>My Listing → Contact List</strong> collects enquiries from your listings. When someone applies to rent, they also appear under <strong>Tenants → Tenant Applications</strong>, where you can assign them to the unit and onboard them automatically. See <em>Approve applicants</em>.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 11 · MAINTENANCE & CARETAKERS
    // ══════════════════════════════════════════════════════════════════════
    private function maintenance(): array
    {
        return [
            $this->a('ow-maintenance', 'ow-add-maintainer',
                'Add a caretaker (maintainer)',
                'Give an on-site person their own login to help run a property.',
                '<h3>Add a caretaker</h3><ol><li>Go to <strong>Maintenance → Maintainers</strong> and add one.</li><li>Enter their name and contact details and save.</li></ol><p>They get their own login to handle maintenance requests and, if you use the shop, to dispatch and deliver orders on your behalf — without needing your full owner access.</p>'),
            $this->a('ow-maintenance', 'ow-maintenance-requests',
                'Handle maintenance requests',
                'Track repairs from reported to resolved.',
                '<h3>Requests</h3><p>Tenants raise maintenance requests from their portal; they land in <strong>Maintenance → Maintenance Request</strong>. Open a request to review it, assign your caretaker, update its status as work progresses, and close it when done. The tenant can follow the status from their side.</p>'),
            $this->a('ow-maintenance', 'ow-tickets-topics',
                'Tickets & topics',
                'Support-style conversations, organised by topic.',
                '<h3>Tickets</h3><p><strong>Maintenance → Tickets</strong> handles back-and-forth queries. Tickets are organised by <strong>topic</strong>; a default set of topics is provided, and you can manage your own in <strong>Settings → ticket topics</strong>. Reply to a ticket to keep the conversation in one place.</p>'),
            $this->a('ow-maintenance', 'ow-notice-board',
                'Post to the notice board',
                'Broadcast a message to your tenants.',
                '<h3>Notice board</h3><ol><li>Go to <strong>Maintenance → Notice Board</strong>.</li><li>Write your notice and publish it.</li></ol><p>Tenants see your notices in their portal — handy for water shut-offs, reminders, or building-wide announcements.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 12 · SMS CREDITS & NOTIFICATIONS
    // ══════════════════════════════════════════════════════════════════════
    private function sms(): array
    {
        return [
            $this->a('ow-sms', 'ow-sms-buy',
                'SMS credits: buy & check your balance',
                'Top up the credits that power text messages to tenants.',
                '<h3>SMS credits</h3><p>Text messages (like sending a tenant their login by SMS) draw on <strong>SMS credits</strong>. See your balance and top up in <strong>Billing Center → SMS Credits</strong>.</p><ol><li>Open SMS Credits.</li><li>Choose a quantity and pay.</li></ol><p>Your balance keeps both any monthly granted credits and purchased credits; granted ones are used first so you never lose credits you paid for at renewal.</p><p><strong>Cheaper on a paid plan:</strong> owners on a paid plan (subscription or transaction) buy SMS at a lower rate per credit than the standard — the SMS Credits page shows your rate and how much you save versus standard, so upgrading pays for itself the more you message.</p>'),
            $this->a('ow-sms', 'ow-sms-what-sends',
                'What sends an SMS',
                'Know when a credit is used.',
                '<h3>When credits are used</h3><p>A credit is spent when the system sends a tenant a text — for example delivering login credentials, or notifications you\'ve chosen to send by SMS. Email notifications don\'t use SMS credits. If you\'re ever low, the system lets you know so a message isn\'t missed.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 13 · REPORTS
    // ══════════════════════════════════════════════════════════════════════
    private function reports(): array
    {
        return [
            $this->a('ow-reports', 'ow-rental-income-tax',
                'Rental income tax (MRI) report',
                'Your monthly rental income figures and tax, prepared automatically from the rent you received — you file on iTax.',
                '<h3>What it is</h3><p>If you let residential property in Kenya you file a <strong>Monthly Rental Income (MRI)</strong> return on iTax by the <strong>20th of the following month</strong>. Go to <strong>Report → Rental Income Tax</strong>: we work out each month\'s figures for you from the rent paid through Centresidence.</p>'
                . '<h3>What counts</h3><ul><li><strong>Rent received in that month</strong> — by the date the money arrived, not the month it was billed. Unpaid invoices don\'t count.</li><li><strong>Residential units only</strong> — commercial units are left out (set each property\'s use on the property form).</li><li><strong>Rent only</strong> — deposits are never income, and late fees or other charges aren\'t rent.</li></ul><p>Rent you received outside Centresidence isn\'t included — add it when you file.</p>'
                . '<h3>Every month, automatically</h3><p>On the 1st we send you last month\'s figures — rent received, the tax, and the due date — with a PDF and an Excel copy (in-app and by email), and a reminder a few days before the 20th if you haven\'t marked it filed — in-app, by email, and by SMS if you have SMS credits (1 credit). You can add your <strong>accountant\'s email</strong> so they get a copy too, or switch the monthly message off. You can open or download any month at any time either way.</p>'
                . '<h3>Mark it filed</h3><p>Once you\'ve filed on iTax, press <strong>Mark as filed</strong> (add the KRA payment reference if you like). The figures for that month are then kept exactly as filed. Made a mistake? <strong>Undo</strong> it.</p>'
                . '<p><em>You file the return yourself — we never file on your behalf.</em></p>'),
            $this->a('ow-reports', 'ow-report-earning',
                'Earnings & Loss / Profit reports',
                'See what you\'ve earned and what you\'ve kept.',
                '<h3>Earnings</h3><p><strong>Report → Earning</strong> summarises rent and other income over a period. <strong>Loss / Profit By Month</strong> takes that income and subtracts your recorded <strong>expenses</strong>, so it\'s only as accurate as the expenses you log — see <em>Track expenses</em>.</p><p>Use the date filters to focus on a month, quarter or year.</p>'),
            $this->a('ow-reports', 'ow-report-occupancy-lease-tenant',
                'Occupancy, Lease & Tenant reports',
                'Understand how full you are and who\'s renting.',
                '<h3>The other reports</h3><ul><li><strong>Occupancy</strong> — how many of your units are occupied vs vacant.</li><li><strong>Lease</strong> — active tenancies and their terms.</li><li><strong>Tenant</strong> — a view across your tenants.</li></ul><p>Together they give you a quick read on portfolio health at any time.</p>'),
            $this->a('ow-reports', 'ow-report-export',
                'Export or print a report',
                'Take a report out as a PDF.',
                '<h3>Export</h3><p>Most reports offer an <strong>export</strong> or <strong>print</strong> action to produce a PDF you can save or share (for example with an accountant). Set your date range first, then export so the file matches what\'s on screen.</p>'),
        ];
    }

    // ══════════════════════════════════════════════════════════════════════
    // 14 · SETTINGS, PROFILE & SUBSCRIPTION
    // ══════════════════════════════════════════════════════════════════════
    private function settings(): array
    {
        return [
            $this->a('ow-settings', 'ow-profile-password',
                'Update your profile & change your password',
                'Keep your details current and your account secure.',
                '<h3>Profile</h3><p><strong>Profile → My Profile</strong> is where you update your name, contact details and profile photo. Large photos are shrunk in your browser before upload, so they save quickly.</p><h3>Password</h3><p><strong>Profile → Change Password</strong> lets you set a new password any time. Choose something strong and unique.</p>'),
            $this->a('ow-settings', 'ow-settings-currency-tax',
                'Currency, tax & expense/invoice types',
                'Set the defaults that shape your billing.',
                '<h3>Money settings</h3><ul><li><strong>Currency</strong> — the currency your amounts are shown in.</li><li><strong>Tax</strong> — configure any tax you apply to charges.</li><li><strong>Invoice types</strong> and <strong>Expense types</strong> — the categories behind your invoices and expenses; sensible defaults are provided and you can add your own.</li></ul><p>Find these under <strong>Settings</strong>. Getting them right up front keeps every invoice and report consistent.</p>'),
            $this->a('ow-settings', 'ow-settings-email',
                'Email & email templates',
                'Control the emails your account sends.',
                '<h3>Mail settings</h3><p>Under <strong>Settings → Mail</strong> you can manage email configuration and the <strong>email templates</strong> used for messages sent from your account, so what your tenants receive reads the way you want.</p>'),
            $this->a('ow-settings', 'ow-subscription',
                'Your subscription & plan',
                'See your plan, switch pricing mode, and understand your monthly billing.',
                '<h3>My Subscription</h3><p><strong>My Subscription</strong> shows your current plan and pricing mode. From here you can move between <strong>subscription</strong> and <strong>transaction</strong> mode (remember: financing needs transaction mode, and you can\'t leave it while a facility is active).</p><h3>What you pay</h3><p>On a subscription plan you see your plan price plus any smart-module running costs bundled into a monthly figure. In transaction mode there\'s no subscription — you pay the 1% per rent payment instead. See <em>Subscription vs Transaction mode</em>.</p>'),
        ];
    }
}
