<?php
/**
 * evo-saas-demo seed and scenario tool. Runs in the `evo-seed` container (compose.yaml), called
 * by bin/demo.sh:
 *
 *   seed                  Frame & Light: Latte templates, sections, articles and courses with their
 *                         `access_level` (aPaywall's TV), pictures, the level groups and the
 *                         private Gold lessons, the members-only page, the three tier readers, the
 *                         membership manager, MCP tokens and the Inspector catalogue; idempotent
 *                         (natural keys)
 *   verify                privateweb flags, the readers' levels, apaywall:check, no aPaywall
 *                         warnings, the site settings, the MCP tokens
 *   e2e                   scenarios 11, 13, 14: download link, course bought once, refund revokes both
 *   billing               the Stripe Billing mock through aFina's RecurringPayments and aFinaStripe: subscribe,
 *                         upgrade, downgrade, the clock, cancel (a fresh subscriber each run)
 *   subscribe [PRICE]     a subscription Checkout through aFina (price_silver_monthly by default): prints
 *                         the mock's pay page to finish by hand
 *   clock SUB ACTION      a button of the mock's Subscriptions page for subscription SUB: advance_paid,
 *                         advance_fail, retry_paid, retry_fail, cancel_at_period_end, keep, resend, replay
 *   tier EMAIL LEVEL      give a reader a level of aPaywall's `levels` (free|silver|gold here):
 *                         \UserManager::setGroups with the reader's full group list
 *   level EMAIL           a reader's level code (verify saves it before it changes the level)
 *   tokens                the eMCP tokens of the admin and the membership manager
 *   page-id PATH          the document id of a site path (/basics/light-and-exposure/)
 *   clear-cache           clear the CMS caches, the page cache included
 *   order [--as READER] [--items SKU:QTY,...] [--method card|giftcard] [--giftcard CODE|latest] [--unpaid]
 *                         a store order through the site like a browser (cart, checkout, Pay on the
 *                         Stripe Checkout mock), as a signed-in demo reader: a test order
 *   status ORDER          payments, the sCommerce ledger, refunds, gift cards and deliveries of ORDER
 *   refund ORDER [AMOUNT|rest] [--twice]
 *                         the admin refunds the card payment on the order screen of the EVO manager
 *
 * The seed also builds the store: sCommerce products (Virtual), aFina's Stripe connections on the
 * local mock, the card and gift card payment methods, and the demo orders (SEED_ORDERS).
 *
 * Each step that touches EVO runs in its own PHP process as www-data, like web requests. The levels
 * and their user groups are aPaywall's `levels` setting (docker/evo/aPaywall.php); prices and the
 * document groups each level reads live in the stand package, EvoSaasDemo\Tiers.
 */

declare(strict_types=1);

const SITE_NAME = 'Frame & Light';
const SENDER = 'hello@framelight.example.test';
const STATE_FILE = '/var/www/html/core/custom/demo-seed.json';
const COVERS = '/var/www/html/assets/site/covers';
/** The Latte sources in the image (docker/site/views); the web container copies them to views/. */
const VIEWS = '/usr/local/share/evo-demo/views';
/** Templates of cacheable pages, held in the database (see stepSite). */
const CACHED_TEMPLATES = ['site-article'];

/**
 * Sections of the start page: alias => [title, intro, level of their articles]. Every article is a public
 * document: below its level aPaywall shows the first paragraph and the upgrade block.
 */
const SECTIONS = [
    'basics' => ['Basics', 'Light, exposure and framing, explained from the start. Free for everyone.', 'free'],
    'critiques' => ['Critiques', 'Real frames, looked at closely: what works, what does not, and what to try next.', 'silver'],
    'techniques' => ['Techniques', 'Step-by-step methods for sharper, cleaner and better lit pictures.', 'silver'],
    'courses' => ['Courses', 'Video courses in short lessons. The course pages are open; the lessons are included in Gold.', 'gold'],
];

/** Document groups of earlier versions of the stand, removed on a re-seed (the articles were private until aPaywall). */
const RETIRED_DOCUMENT_GROUPS = ['Member articles'];

/** Articles by section: alias => [title, intro, paragraphs]. Short, original texts. */
const ARTICLES = [
    'basics' => [
        'light-and-exposure' => ['Light and exposure', 'Every photograph is a measured amount of light. Here is how the camera measures it.', [
            'A camera does one thing: it lets light fall on a sensor for a while. Exposure is the total amount of light that arrives, and three controls decide it: how wide the lens opens, how long the shutter stays open, and how strongly the sensor amplifies the signal.',
            'Open the aperture by one stop and you double the light. Halve the shutter time and you take that stop away again. The picture looks equally bright, but it is not the same picture: depth of field and motion have changed.',
            'Start by letting the camera choose the exposure, then watch what it picked. When a bright sky turns your subject into a silhouette, the meter did exactly what it was built to do. Exposure compensation is how you tell it what you meant.',
        ]],
        'aperture-and-depth-of-field' => ['Aperture and depth of field', 'Why a wide aperture blurs the background, and when you want it not to.', [
            'The aperture is a hole of adjustable size. The f-number is the focal length divided by its diameter, which is why a small number means a large opening.',
            'A wide opening gives a shallow zone of sharpness: the eyes are crisp, the ears are already soft. Close the aperture and the zone grows, until diffraction starts to soften everything a little.',
            'For a portrait try f/2.8 and focus on the nearest eye. For a landscape try f/8 and focus a third of the way into the scene.',
        ]],
        'framing-a-subject' => ['Framing a subject', 'Where you put the subject matters as much as what it is.', [
            'Placing a subject in the middle of the frame is not wrong; it is calm and direct. Moving it off centre adds tension and leaves room for what the subject looks at.',
            'Look at the edges before you press the shutter. A branch cutting into the corner or a horizon that tilts by two degrees pulls the eye away from what you wanted to show.',
            'Get closer than feels polite. Most first pictures are taken from too far away.',
        ]],
        'white-balance' => ['White balance in plain words', 'Light has a colour. Your eyes ignore it; your camera has to be told.', [
            'Candle light is orange, shade under a blue sky is blue, and your brain corrects both without asking. The sensor records them as they are.',
            'Automatic white balance guesses well in daylight and badly at sunset, where it tends to remove the warmth you came for. Daylight or cloudy presets keep it.',
            'Shoot raw and the choice stays open: white balance is then a slider, not a decision.',
        ]],
    ],
    'critiques' => [
        'a-street-portrait-at-dusk' => ['A street portrait at dusk', 'A strong face, a busy background, and light that is fading by the minute.', [
            'The reader sent a portrait of a flower seller taken just after sunset. The expression is the reason the picture works: a half smile, eyes straight into the lens.',
            'The background competes. A red shop sign sits right next to her head, and at f/5.6 it is sharp enough to read. One step to the left would have put a dark doorway behind her instead.',
            'The light is soft and blue, and the white balance kept it. Warming it by a few hundred kelvin in the raw file would bring the skin back without losing the evening mood.',
        ]],
        'a-misty-lake-at-sunrise' => ['A misty lake at sunrise', 'Quiet, almost monochrome, and one jetty too many.', [
            'Fog does half the work in a landscape: it simplifies. The reader used it well, with layers of trees fading into grey.',
            'Two jetties enter the frame from the left and both lead the eye out of the picture. Cropping the lower one gives the image a single line to follow.',
            'The exposure is a little dark. Fog fools the meter into making white look grey; plus two thirds of a stop would have kept it white.',
        ]],
        'a-market-stall-in-harsh-noon-light' => ['A market stall in harsh noon light', 'Hard shadows, bright fruit, and a lesson in where to stand.', [
            'Noon light is often called bad light. It is only hard light, and hard light suits strong shapes and saturated colour, which a fruit stall has plenty of.',
            'The problem is the seller: his eyes are in deep shadow under the awning. Either fill them with a reflector or let them go completely and make the picture about the fruit.',
            'A lower angle would have hidden the plastic crates in the foreground and put the oranges against the dark awning instead.',
        ]],
    ],
    'techniques' => [
        'focus-stacking-for-landscapes' => ['Focus stacking for landscapes', 'Sharp from the flowers at your feet to the mountains, without f/22.', [
            'Take three to six frames from a tripod, moving the focus from near to far, with the same exposure for each.',
            'Software then picks the sharpest part of every frame and blends them. Wind is the enemy: moving grass leaves ghosts.',
            'Use f/8 or f/11, where the lens is at its sharpest, and let the stack provide the depth.',
        ]],
        'using-a-reflector' => ['Using a reflector', 'The cheapest light you will ever own.', [
            'A reflector bounces existing light back into the shadows. White is soft and natural, silver is strong and crisp, gold warms the skin.',
            'Hold it below the face and slightly to the side, and watch the shadows under the eyes lift. Too low and the light starts to look like a campfire story.',
            'Outdoors, put the sun behind your subject and use the reflector as the main light. The hair glows and nobody squints.',
        ]],
        'reading-the-histogram' => ['Reading the histogram', 'The graph that tells you whether your highlights survived.', [
            'The histogram counts pixels by brightness: shadows on the left, highlights on the right. It is a better judge of exposure than a bright screen in sunlight.',
            'A peak pressed against the right edge means clipped highlights: pure white with no detail left. Against the left edge, pure black.',
            'There is no correct shape. A snow scene sits to the right, a night street to the left. What matters is what touches the edges.',
        ]],
    ],
];

/** Gold courses: alias => [title, intro, description, document group, lessons alias => [title, intro, paragraphs]]. */
const COURSES = [
    'night-photography' => ['Night photography', 'From the first long exposure to star trails and city lights, in three lessons.',
        'Night photography is mostly patience and a tripod. This course starts with long exposures, moves to the night sky and ends in the city, where artificial light is the subject.',
        'Course: Night photography', [
            'long-exposures-after-dark' => ['Long exposures after dark', 'Tripod, remote release and the first thirty-second exposure.', [
                'Set the camera on a tripod, switch off stabilisation and use a two-second timer so your finger does not shake the picture.',
                'Start at ISO 400, f/8 and thirty seconds, then adjust one value at a time and compare the results on the histogram.',
                'Focus manually: autofocus hunts in the dark. Use live view, zoom in on a distant light and turn the ring until it is a point.',
            ]],
            'star-trails-and-the-milky-way' => ['Star trails and the Milky Way', 'Two ways to photograph the sky: frozen points or long arcs.', [
                'To keep stars as points, divide 500 by your focal length: on a 20 mm lens, about twenty-five seconds is the limit before they streak.',
                'For trails, take a hundred thirty-second frames in a row and stack them. The sky turns around the pole star.',
                'Find a dark place, check the moon calendar, and give your eyes twenty minutes to adapt.',
            ]],
            'city-lights-and-light-trails' => ['City lights and light trails', 'Traffic as a brush, the blue hour as a background.', [
                'Arrive for the blue hour, about twenty minutes after sunset, when the sky still has colour and the street lights are on.',
                'A bridge over a busy road gives you lines of red and white. Four to eight seconds is long enough for a car to cross the frame.',
                'Bracket the exposures: the brightest signs and the darkest corners rarely fit in one frame.',
            ]],
        ]],
    'portraits' => ['Portraits', 'Window light, posing and a single flash: portraits that look like the person.',
        'A good portrait is a conversation that the camera happens to record. This course covers the light, the pose and the simplest studio you can build at home.',
        'Course: Portraits', [
            'window-light-portraits' => ['Window light portraits', 'The best soft box is the window you already have.', [
                'Place your subject a metre from a window with no direct sun, turned forty-five degrees towards it.',
                'The far side of the face falls into shadow. Keep it for drama, or fill it with a white sheet of card.',
                'Expose for the bright side of the face and let the room behind go dark.',
            ]],
            'posing-hands-and-shoulders' => ['Posing hands and shoulders', 'Small changes that make people look relaxed.', [
                'Turn the shoulders away from the camera and the face back towards it. The body looks slimmer and the pose has direction.',
                'Give hands something to do: a cup, a collar, a pocket. Hands with no task look like they are waiting.',
                'Talk the whole time. People stiffen in silence.',
            ]],
            'a-one-light-studio' => ['A one-light studio', 'One flash, one umbrella, one wall.', [
                'Put the flash in a shoot-through umbrella, high and to one side, aimed down at the face.',
                'Keep the subject two metres from the wall so the shadow falls on the floor, not behind the head.',
                'Set the camera to its sync speed and f/5.6, and change only the flash power until the skin looks right.',
            ]],
        ]],
];

/** Site pages: alias => [title, template alias, content]. All uncached: they depend on the reader or the request. */
const PAGES = [
    'pricing' => ['Tiers and prices', 'site-pricing', ''],
    'login' => ['Sign in', 'site-login', ''],
    'register' => ['Join free', 'site-login', ''],
    'reset-password' => ['Choose a new password', 'site-login', ''],
    'account' => ['Your account', 'site-account', ''],
    'members-only' => ['Members only', 'site-members-only', ''],
    'not-found' => ['Page not found', 'site-page', '<p>We could not find this page. <a href="/">Back to Frame &amp; Light</a>.</p>'],
];

const TEMPLATES = [
    'site-home' => 'Site: home', 'site-section' => 'Site: section', 'site-article' => 'Site: article', 'site-course' => 'Site: course',
    'site-lesson' => 'Site: lesson', 'site-pricing' => 'Site: pricing', 'site-login' => 'Site: sign in', 'site-account' => 'Site: account',
    'site-members-only' => 'Site: members only', 'site-page' => 'Site: page',
    'site-store' => 'Site: store', 'site-cart' => 'Site: cart', 'site-checkout' => 'Site: checkout', 'site-thank-you' => 'Site: thank you',
    'site-pay' => 'Site: pay', 's_commerce_product' => 'Store: product (sCommerce)',
];

/** The three tier readers: role 0, e-mail as username; their tier is their EVO group. */
const READERS = [
    'jana' => ['email' => 'jana.test@example.test', 'first_name' => 'Jana', 'last_name' => 'Free', 'tier' => 'free'],
    'silvia' => ['email' => 'silvia.test@example.test', 'first_name' => 'Silvia', 'last_name' => 'Silver', 'tier' => 'silver'],
    'gustav' => ['email' => 'gustav.test@example.test', 'first_name' => 'Gustav', 'last_name' => 'Gold', 'tier' => 'gold'],
];

/** The store pages besides the store itself (its category page): alias => [title, template]. All uncached. */
const STORE_PAGES = [
    'cart' => ['Your cart', 'site-cart'],
    'checkout' => ['Checkout', 'site-checkout'],
    'thank-you' => ['Thank you', 'site-thank-you'],
    'pay' => ['Pay your order', 'site-pay'],
];

/** What a product page says after the intro, per kind (the products themselves: EvoSaasDemo\Catalogue). */
const PRODUCT_NOTES = [
    'pack' => 'A set of presets for Lightroom Classic and Capture One, with before-and-after examples. Yours to keep, no subscription.',
    'raw' => 'Practice files in RAW to edit along with the articles. Yours to keep, no subscription.',
    'course' => 'All lessons of the course, yours to keep: bought once, no subscription. Gold members already have every course.',
    'gift' => 'A code worth 25.00 EUR, mailed after payment. It pays preset packs, RAW sets and courses in this store, not subscriptions.',
];

const STRIPE_ACCOUNT = 'acct_demo_framelight';

/** Who may refund on the order screen: the Administrator holds both, the Membership manager none. */
const REFUND_PERMISSIONS = ['scommerce_payment_refund', 'afina_refund'];

/**
 * The demo orders, placed through the store in this order (LENS-1001 ... on a fresh database): a pack
 * by card (scenario 11), a gift card by card and a pack paid with its mailed code (scenario 16), and a
 * RAW set the admin refunds in full on the order screen, the form posted twice (scenario 14).
 * `expect`: the aFina payment methods of the order and the gift cards it issues.
 */
const SEED_ORDERS = [
    'pack' => ['reader' => 'jana', 'method' => 'card', 'items' => [['PACK-GOLDEN-HOUR', 1]], 'expect' => ['methods' => ['card'], 'giftcards' => 0]],
    'gift' => ['reader' => 'jana', 'method' => 'card', 'items' => [['GIFT-25', 1]], 'expect' => ['methods' => ['card'], 'giftcards' => 1]],
    'redeem' => ['reader' => 'jana', 'method' => 'giftcard', 'giftcard' => 'latest', 'items' => [['PACK-FILM-MONO', 1]],
        'expect' => ['methods' => ['giftcard'], 'giftcards' => 0]],
    'refund' => ['reader' => 'silvia', 'method' => 'card', 'items' => [['RAW-STREET-01', 1]], 'expect' => ['methods' => ['card'], 'giftcards' => 0]],
];

const MANAGER = ['username' => 'manager', 'email' => 'manager@example.test', 'name' => 'Mira Manager', 'role' => 'Membership manager'];

/** Content, readers and their groups, document access; no templates, code, settings or roles. */
const MANAGER_PERMISSIONS = ['frames', 'home', 'help', 'about', 'error_dialog', 'widget_recent_info', 'widget_online_info',
    'change_password', 'save_password', 'view_document', 'new_document', 'edit_document', 'save_document', 'publish_document',
    'delete_document', 'view_unpublished', 'empty_cache', 'file_manager', 'assets_images', 'new_user', 'edit_user', 'save_user',
    'delete_user', 'access_permissions', 'manage_groups', 'manage_document_permissions', 'emcp'];

$action = $argv[1] ?? 'seed';

// ------------------------------------------------------------------ helpers (no EVO needed)

function say(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

function fail(string $line): never
{
    fwrite(STDERR, 'FAILED: ' . $line . PHP_EOL);
    exit(1);
}

function secretFile(string $env): string
{
    $file = (string) getenv($env);
    $value = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : '';
    return $value !== '' ? $value : fail("$env is not readable");
}

/** @return array{status:int, json:mixed, body:string, headers:array<string,string>} */
function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30, ?string $cookies = null): array
{
    $ch = curl_init($url);
    $responseHeaders = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        }]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    if ($cookies !== null) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookies);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookies);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['status' => 0, 'json' => null, 'body' => $error, 'headers' => []];
    }
    return ['status' => $status, 'json' => json_decode((string) $raw, true), 'body' => (string) $raw, 'headers' => $responseHeaders];
}

function state(?array $merge = null): array
{
    $state = is_file(STATE_FILE) ? (json_decode((string) file_get_contents(STATE_FILE), true) ?: []) : [];
    if ($merge !== null) {
        $state = array_replace_recursive($state, $merge);
        file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        @chown(STATE_FILE, 'www-data');
        @chmod(STATE_FILE, 0640);
    }
    return $state;
}

/** Runs one step of this script in a fresh PHP process, as www-data like the site itself. */
function step(string $name, string ...$args): void
{
    passthru(stepCommand($name, ...$args), $code);
    if ($code !== 0) {
        fail("step $name exited with $code");
    }
}

function stepCommand(string $name, string ...$args): string
{
    return 'su -s /bin/sh www-data -c ' . escapeshellarg('php ' . escapeshellarg(__FILE__) . ' step ' . escapeshellarg($name)
        . ($args ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : ''));
}

function publicUrl(): string
{
    return rtrim((string) (getenv('EVO_PUBLIC_URL') ?: 'http://localhost:8631'), '/');
}

// ------------------------------------------------------------------------- EVO-side steps

function bootEvo(): void
{
    define('EVO_API_MODE', true);
    define('IN_INSTALL_MODE', false);
    define('IN_MANAGER_MODE', true);
    chdir('/var/www/html/core');
    require '/var/www/html/core/bootstrap.php';
    evo();
}

function db(): \Illuminate\Database\Connection
{
    return \Illuminate\Support\Facades\DB::connection();
}

/** Only the columns a table has: the schema differs a little between CMS versions. */
function columns(string $table, array $row): array
{
    static $listing = [];
    $listing[$table] ??= array_flip(db()->getSchemaBuilder()->getColumnListing($table));
    return array_intersect_key($row, $listing[$table]);
}

function setting(string $name, string $value): void
{
    db()->table('system_settings')->updateOrInsert(['setting_name' => $name], ['setting_value' => $value]);
}

function templateId(string $alias): int
{
    return (int) db()->table('site_templates')->where('templatealias', $alias)->value('id');
}

/** A document, found by alias and parent; created or updated to the given fields. */
function page(string $alias, int $parent, array $fields): int
{
    $now = time();
    $fields += ['published' => 1, 'cacheable' => 0, 'searchable' => 1, 'richtext' => 0, 'hidemenu' => 0, 'isfolder' => 0,
        'type' => 'document', 'contentType' => 'text/html', 'alias_visible' => 1, 'editedon' => $now];
    $id = db()->table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');
    if ($id === null) {
        $id = db()->table('site_content')->insertGetId($fields + ['alias' => $alias, 'parent' => $parent, 'createdon' => $now,
            'publishedon' => $now, 'content' => '', 'introtext' => '', 'createdby' => 1, 'editedby' => 1, 'publishedby' => 1]);
    } else {
        db()->table('site_content')->where('id', $id)->update($fields);
    }
    return (int) $id;
}

function paragraphs(array $texts): string
{
    return implode("\n", array_map(static fn (string $p) => '<p>' . htmlspecialchars($p, ENT_QUOTES | ENT_HTML5) . '</p>', $texts));
}

function levels(): \Elcreator\aPaywall\Levels\Levels
{
    return paywall()->levels();
}

/** aPaywall's access level TV on the article, course and lesson templates, its options from the levels (as `apaywall:tv`). */
function accessTv(): int
{
    $templates = array_map('templateId', ['site-article', 'site-course', 'site-lesson']);
    return app(\Elcreator\aPaywall\Support\TvSync::class)->sync(levels(), (string) config('cms.settings.aPaywall.tv', 'access_level'),
        'Access level', 'Readers below this level see the first paragraph and an upgrade offer instead of the text.', $templates);
}

function setAccess(int $tv, int $document, string $level): void
{
    db()->table('site_tmplvar_contentvalues')->updateOrInsert(['tmplvarid' => $tv, 'contentid' => $document], ['value' => $level]);
}

/** A cover picture drawn with GD (the stand's own artwork, no third-party photos). */
function drawCover(string $alias, string $scene, string $label): void
{
    $file = COVERS . "/$alias.jpg";
    if (is_file($file)) {
        return;
    }
    [$w, $h] = [1200, 750];
    $img = imagecreatetruecolor($w, $h);
    $rgb = static fn (string $hex) => array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    $c = static fn (string $hex, int $alpha = 0) => imagecolorallocatealpha($img, ...[...$rgb($hex), $alpha]);
    $seed = crc32($alias);
    $palettes = ['day' => ['#9cc3d5', '#f6e7c1', '#4f6d5a', '#2f4538'], 'dusk' => ['#2b3a55', '#c47a1c', '#3c3241', '#1d1a24'],
        'night' => ['#0f1724', '#1d2a3a', '#22303f', '#101820'], 'studio' => ['#e9e1d4', '#c9b79c', '#7a5c3e', '#3a2c20']];
    [$sky, $glow, $land, $deep] = $palettes[$scene];
    for ($y = 0; $y < $h; $y++) { // vertical gradient sky -> glow
        $t = min(1, $y / ($h * 0.7));
        $a = $rgb($sky);
        $b = $rgb($glow);
        imageline($img, 0, $y, $w, $y, imagecolorallocate($img, (int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t)));
    }
    if ($scene === 'night') {
        mt_srand($seed);
        for ($i = 0; $i < 160; $i++) {
            imagefilledellipse($img, mt_rand(0, $w), mt_rand(0, (int) ($h * 0.6)), 3, 3, $c('#f3efe6', mt_rand(0, 60)));
        }
        imagefilledellipse($img, 900, 160, 90, 90, $c('#ffe7b0'));
    } elseif ($scene === 'studio') {
        imagefilledellipse($img, 600, 330, 260, 300, $c($land));
        imagefilledellipse($img, 600, 760, 640, 520, $c($deep));
        imagefilledrectangle($img, 80, 80, 240, 300, $c('#ffffff', 60));
    } else {
        imagefilledellipse($img, 300 + $seed % 600, 300, 160, 160, $c('#fff3cf', 20));
    }
    if ($scene !== 'studio') {
        $points = [0, $h];
        mt_srand($seed);
        for ($x = 0; $x <= $w; $x += 120) {
            array_push($points, $x, (int) ($h * 0.55 + mt_rand(-70, 70)));
        }
        array_push($points, $w, $h);
        imagefilledpolygon($img, $points, $c($land));
        imagefilledrectangle($img, 0, (int) ($h * 0.82), $w, $h, $c($deep));
    }
    imagestring($img, 5, 30, 30, 'Frame & Light', $c('#ffffff'));
    imagestring($img, 5, 30, $h - 40, $label, $c('#ffffff'));
    @mkdir(COVERS, 0775, true);
    imagejpeg($img, $file, 84);
    imagedestroy($img);
}

/** Templates, sections, articles, courses and lessons, pages, the site settings. */
function stepSite(): void
{
    $schema = db()->getSchemaBuilder();
    foreach (TEMPLATES as $alias => $name) {
        if (templateId($alias) === 0) {
            db()->table('site_templates')->insert(['templatename' => $name, 'templatealias' => $alias, 'description' => 'views/' . $alias . '.latte',
                'content' => '', 'selectable' => 1, 'createdon' => time(), 'editedon' => time()]);
        }
        // Template code lives in views/<alias>.latte, pinned to Latte (Evolution CMS 3.5 template source "file").
        // Except the article: the core never caches a page rendered from a file template (it sets cacheable = 0),
        // so the article template is held in the database, loaded from the same file on every seed run.
        $inDatabase = in_array($alias, CACHED_TEMPLATES, true);
        db()->table('site_templates')->where('templatealias', $alias)->update(array_filter([
            'templatesource' => $schema->hasColumn('site_templates', 'templatesource') ? ($inDatabase ? 'db' : 'file') : null,
            'templatefileextension' => $schema->hasColumn('site_templates', 'templatefileextension') ? ($inDatabase ? '' : 'latte') : null,
            'content' => $inDatabase ? (string) file_get_contents(VIEWS . "/$alias.latte") : null], static fn ($v) => $v !== null));
    }
    $tv = accessTv();
    $root = 1;
    // The start page's alias stays out of the section URLs (/basics/light-and-exposure/).
    db()->table('site_content')->where('id', $root)->update(['pagetitle' => SITE_NAME, 'longtitle' => 'A photography school',
        'introtext' => 'Articles on light, exposure and composition, critiques and video courses.', 'alias' => 'home', 'alias_visible' => 0,
        'template' => templateId('site-home'), 'cacheable' => 0, 'published' => 1, 'content' => '', 'editedon' => time()]);

    $ids = ['sections' => [], 'articles' => [], 'courses' => [], 'lessons' => []];
    $menu = 1;
    foreach (SECTIONS as $alias => [$title, $intro, $access]) {
        $ids['sections'][$alias] = page($alias, $root, ['pagetitle' => $title, 'introtext' => $intro, 'isfolder' => 1,
            'template' => templateId('site-section'), 'menuindex' => $menu++]);
    }
    foreach (ARTICLES as $section => $articles) {
        $access = SECTIONS[$section][2];
        $n = 0;
        foreach ($articles as $alias => [$title, $intro, $body]) {
            // Basics stay cacheable on purpose: verify proves the page cache never hands one reader's variant to another.
            $id = page($alias, $ids['sections'][$section], ['pagetitle' => $title, 'introtext' => $intro, 'content' => paragraphs($body),
                'template' => templateId('site-article'), 'menuindex' => $n++, 'cacheable' => $section === 'basics' ? 1 : 0]);
            setAccess($tv, $id, $access);
            drawCover($alias, $section === 'basics' ? 'day' : ($section === 'critiques' ? 'dusk' : 'studio'), $title);
            $ids['articles'][$alias] = $id;
        }
    }
    $n = 0;
    foreach (COURSES as $course => [$title, $intro, $description, , $lessons]) {
        $courseId = page($course, $ids['sections']['courses'], ['pagetitle' => $title, 'introtext' => $intro,
            'content' => paragraphs([$description]), 'template' => templateId('site-course'), 'menuindex' => $n++, 'isfolder' => 1]);
        setAccess($tv, $courseId, 'gold');
        drawCover($course, $course === 'night-photography' ? 'night' : 'studio', $title);
        $ids['courses'][$course] = $courseId;
        $m = 0;
        foreach ($lessons as $alias => [$lessonTitle, $lessonIntro, $body]) {
            $id = page($alias, $courseId, ['pagetitle' => $lessonTitle, 'introtext' => $lessonIntro, 'content' => paragraphs($body),
                'template' => templateId('site-lesson'), 'menuindex' => $m++]);
            setAccess($tv, $id, 'gold');
            drawCover($alias, $course === 'night-photography' ? 'night' : 'studio', $lessonTitle);
            $ids['lessons'][$alias] = $id;
        }
    }
    $pages = [];
    $i = 50;
    foreach (PAGES as $alias => [$title, $template, $content]) {
        $pages[$alias] = page($alias, 0, ['pagetitle' => $title, 'template' => templateId($template), 'hidemenu' => 1, 'menuindex' => $i++,
            'searchable' => in_array($alias, ['pricing', 'register'], true) ? 1 : 0, 'content' => $content]);
    }
    $settings = [
        'site_name' => SITE_NAME, 'friendly_urls' => '1', 'use_alias_path' => '1', 'friendly_url_suffix' => '/',
        // The page cache is on (off on a fresh install), so the cacheable Basics articles really come from it.
        'enable_cache' => '1', 'cache_type' => '2',
        'chunk_processor' => 'aLatteX', 'error_page' => (string) $pages['not-found'], 'site_start' => (string) $root,
        // A refused member page answers 401 with the upsell page (Members only), not the sign-in form.
        'unauthorized_page' => (string) $pages['members-only'], 'server_protocol' => 'http',
        // Every mail of the site goes to Mailpit.
        'email_method' => 'smtp', 'smtp_host' => 'mailpit', 'smtp_port' => '1025', 'smtp_auth' => '0', 'smtp_secure' => 'none',
        'smtp_autotls' => '0', 'emailsender' => SENDER,
    ];
    foreach ($settings as $name => $value) {
        setting($name, $value);
    }
    state(['evo' => $ids + ['pages' => $pages, 'access_tv' => $tv]]);
    say('EVO: Latte templates ' . implode(', ', array_keys(TEMPLATES)));
    say('EVO: sections ' . implode(', ', array_keys(SECTIONS)) . '; ' . count($ids['articles']) . ' articles, ' . count($ids['courses'])
        . ' courses with ' . count($ids['lessons']) . ' lessons; TV access_level; pictures drawn with GD');
    say('EVO: pages ' . implode(', ', array_keys($pages)) . '; unauthorized_page = members-only; mail to Mailpit from ' . SENDER);
}

/**
 * Levels as EVO groups: the user group of each level (aPaywall's `levels`), a private document group per
 * course (its lessons), web access between them, privateweb. The articles stay public (teaser).
 */
function stepTiers(): void
{
    $state = state()['evo'];
    $userGroups = [];
    foreach (levels()->groupNames() as $name) {
        $userGroups[$name] = (int) (db()->table('membergroup_names')->where('name', $name)->value('id')
            ?? db()->table('membergroup_names')->insertGetId(['name' => $name]));
    }
    // Earlier stands kept the members' articles private: they leave that group, so the core no longer answers 401
    // there. Any other document in it stays, and so do the group and its access.
    foreach (db()->table('documentgroup_names')->whereIn('name', RETIRED_DOCUMENT_GROUPS)->pluck('id') as $retired) {
        $members = db()->table('document_groups')->where('document_group', $retired)->pluck('document')->all();
        $plan = \EvoSaasDemo\RetiredGroup::plan($members, array_values($state['articles']));
        db()->table('document_groups')->where('document_group', $retired)->whereIn('document', $plan['remove'])->delete();
        if ($plan['drop']) {
            db()->table('membergroup_access')->where('documentgroup', $retired)->delete();
            db()->table('documentgroup_names')->where('id', $retired)->delete();
        }
    }
    $documentGroups = [];
    $members = [];
    // One group per course (lessons only; the course page stays public), so a single course can later be sold on its own.
    foreach (COURSES as [, , , $group, $lessons]) {
        foreach (array_keys($lessons) as $alias) {
            $members[$group][] = $state['lessons'][$alias];
        }
    }
    foreach ($members as $group => $documents) {
        $id = db()->table('documentgroup_names')->where('name', $group)->value('id')
            ?? db()->table('documentgroup_names')->insertGetId(columns('documentgroup_names', ['name' => $group, 'private_memgroup' => 0, 'private_webgroup' => 1]));
        $documentGroups[$group] = (int) $id;
        db()->table('document_groups')->where('document_group', $id)->whereNotIn('document', $documents)->delete();
        foreach ($documents as $document) {
            db()->table('document_groups')->updateOrInsert(['document_group' => $id, 'document' => $document]);
        }
    }
    $access = \EvoSaasDemo\Tiers::accessByGroup(app(\EvoSaasDemo\Site::class)->levels());
    foreach ($access as $userGroup => $groups) {
        foreach ($groups as $group) {
            db()->table('membergroup_access')->updateOrInsert(['membergroup' => $userGroups[$userGroup], 'documentgroup' => $documentGroups[$group]],
                ['context' => 1]); // 1 = web
        }
    }
    // A course bought on its own: aPaywall adds the buyer to the product's user group, which reads that course's lessons only.
    foreach (paywallProducts() as $sku => $product) {
        if (!isset($product['group'])) {
            continue;
        }
        $group = (string) $product['group'];
        isset($documentGroups[$group]) || fail("$sku: no course document group named \"$group\"");
        $userGroups[$group] = (int) (db()->table('membergroup_names')->where('name', $group)->value('id')
            ?? db()->table('membergroup_names')->insertGetId(['name' => $group]));
        db()->table('membergroup_access')->updateOrInsert(['membergroup' => $userGroups[$group], 'documentgroup' => $documentGroups[$group]], ['context' => 1]);
        say("Store: $sku adds its buyer to user group \"$group\", which reads only that course's lessons");
    }
    // Saved past the manager, so the core does not derive privateweb itself: recompute it (3.5.9+), for the seed's own
    // documents only, so nothing else on the site changes its privacy.
    $seeded = array_merge(array_values($state['articles']), array_values($state['courses']), array_values($state['lessons']));
    foreach ($seeded as $document) {
        \EvolutionCMS\Support\DocumentPrivacy::refresh((int) $document, \EvolutionCMS\Support\DocumentPrivacy::WEB);
    }
    evo()->clearCache('full');
    state(['tiers' => ['user_groups' => $userGroups, 'document_groups' => $documentGroups]]);
    foreach (levels()->all() as $level) {
        foreach ($level->groups as $userGroup) {
            say("Levels: $level->code = user group \"$userGroup\" (#{$userGroups[$userGroup]})"
                . (($access[$userGroup] ?? []) === [] ? '' : ', reads ' . implode(', ', array_map(static fn ($g) => "\"$g\"", $access[$userGroup]))));
        }
    }
    say('Tiers: privateweb recomputed (DocumentPrivacy::refresh) on ' . count($seeded) . ' seeded documents: '
        . db()->table('site_content')->whereIn('id', $seeded)->where('privateweb', 1)->count() . ' private');
}

/** aPaywall's `products` as the stand installs them (the entrypoint copies the settings into core/custom). */
function paywallProducts(): array
{
    $settings = require '/var/www/html/core/custom/config/cms/settings/aPaywall.php';
    return $settings['products'] ?? [];
}

/** The files of the download products, in aPaywall's download store (core/storage/app/paywall). */
function stepDownloads(): void
{
    $root = '/var/www/html/core/storage/app/paywall';
    foreach (\EvoSaasDemo\DownloadFiles::bundles(paywallProducts()) as $path => $zip) {
        $file = "$root/$path";
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        file_put_contents($file, $zip);
        @chown(dirname($file), 'www-data');
        @chown($file, 'www-data');
        say("Store: download file $path (" . strlen($zip) . ' bytes)');
    }
}

/** A reader or manager account: an EVO user that can sign in (verified). */
function user(array $c, string $password, ?string $username = null): int
{
    $username ??= $c['email'];
    $id = db()->table('users')->where('username', $username)->value('id');
    $hash = evo()->getPasswordHash()->HashPassword($password);
    if ($id === null) {
        $id = db()->table('users')->insertGetId(['username' => $username, 'password' => $hash, 'cachepwd' => '',
            'refresh_token' => '', 'access_token' => '', 'valid_to' => null, 'verified_key' => '']);
        db()->table('user_attributes')->insert(columns('user_attributes', ['internalKey' => $id, 'fullname' => "{$c['first_name']} {$c['last_name']}",
            'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => '', 'mobilephone' => '',
            'city' => '', 'street' => '', 'zip' => '', 'country' => '', 'state' => '', 'fax' => '', 'photo' => '', 'sessionid' => '',
            'role' => 0, 'verified' => 1, 'createdon' => time(), 'editedon' => time()]));
    } else {
        db()->table('users')->where('id', $id)->update(['password' => $hash]);
    }
    return (int) $id;
}

/**
 * Gives a user a level: \UserManager::setGroups replaces every group, so the groups that are not level groups go
 * back in. The access revision tells aPaywall to reload the reader's session groups on their next request.
 */
function setTier(int $userId, string $tier): array
{
    $before = paywall()->level($userId);
    $levelGroupIds = db()->table('membergroup_names')->whereIn('name', levels()->groupNames())->pluck('id')->map(static fn ($v) => (int) $v)->all();
    $group = levels()->get($tier)?->groups[0] ?? null;
    $target = $group === null ? null : (int) db()->table('membergroup_names')->where('name', $group)->value('id');
    $current = db()->table('member_groups')->where('member', $userId)->pluck('user_group')->map(static fn ($v) => (int) $v)->all();
    \UserManager::setGroups(['id' => $userId, 'groups' => \EvoSaasDemo\Tiers::mergeGroups($current, $levelGroupIds, $target)]);
    app(\Elcreator\aPaywall\Access\AccessRevision::class)->bump($userId);
    return [$before, paywall()->level($userId)];
}

/** The readers, the Membership manager role and its user. */
function stepUsers(): void
{
    $readers = [];
    foreach (READERS as $key => $r) {
        $id = user($r, secretFile(strtoupper($key) . '_PASSWORD_FILE'));
        setTier($id, $r['tier']);
        $readers[$key] = $id;
        say(sprintf('EVO: reader %-26s #%-3d %s', $r['email'], $id, paywall()->level($id)));
    }
    $role = db()->table('user_roles')->where('name', MANAGER['role'])->value('id')
        ?? db()->table('user_roles')->insertGetId(['name' => MANAGER['role'],
            'description' => 'Content, readers and their groups (tiers), document access; no templates, code or system settings']);
    db()->table('role_permissions')->where('role_id', $role)->whereNotIn('permission', MANAGER_PERMISSIONS)->delete();
    foreach (MANAGER_PERMISSIONS as $permission) {
        db()->table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission' => $permission], ['updated_at' => now()]);
    }
    $manager = user(['email' => MANAGER['email'], 'first_name' => 'Mira', 'last_name' => 'Manager'], secretFile('MANAGER_PASSWORD_FILE'), MANAGER['username']);
    db()->table('user_attributes')->where('internalKey', $manager)->update(['role' => $role, 'fullname' => MANAGER['name']]);
    state(['evo' => ['readers' => $readers, 'manager' => ['id' => $manager, 'role' => (int) $role]]]);
    say('EVO: manager user ' . MANAGER['username'] . " (#$manager), role " . MANAGER['role'] . " (#$role): " . implode(', ', MANAGER_PERMISSIONS));
}

/** eMCP tokens: the admin and the membership manager. Plain text only in the state file. */
function stepTokens(): void
{
    $state = state();
    $out = [];
    foreach (['admin' => 1, 'manager' => $state['evo']['manager']['id']] as $who => $userId) {
        $existing = $state['mcp'][$who] ?? null;
        $valid = $existing !== null && db()->table('emcp_tokens')->where('id', $existing['id'])->whereNull('revoked_at')->exists();
        if (!$valid) {
            $user = \EvolutionCMS\Models\User::query()->findOrFail($userId);
            $scopes = $who === 'admin' ? ['mcp:read', 'mcp:call', 'mcp:write'] : ['mcp:read', 'mcp:call'];
            $issued = app(\EvolutionCMS\eMCP\Services\TokenService::class)->issue($user, "evo-saas-demo $who", $scopes, null);
            $existing = ['id' => $issued['token']->id ?? $issued['id'] ?? null, 'token' => $issued['plaintext'], 'scopes' => $scopes, 'user' => $userId];
        }
        $out[$who] = $existing;
    }
    state(['mcp' => $out]);
    say('eMCP: tokens for admin (' . implode(' ', $out['admin']['scopes']) . ') and membership manager (' . implode(' ', $out['manager']['scopes'])
        . '); endpoint ' . publicUrl() . '/mcp/content; bin/demo.sh credentials prints them');
}

/** A throwaway buyer for the e2e checks: same password as Jana, the given level. */
function stepE2eReader(string $key, string $email, string $tier): void
{
    $id = user(['email' => $email, 'first_name' => 'E2E', 'last_name' => ucfirst($tier)], secretFile('JANA_PASSWORD_FILE'));
    setTier($id, $tier);
    // The group is what makes the buyer a trusted test reader (EvoSaasDemo\TestUsers); only the seed adds it.
    $group = \EvoSaasDemo\TestUsers::E2E_GROUP;
    $groupId = db()->table('membergroup_names')->where('name', $group)->value('id') ?? db()->table('membergroup_names')->insertGetId(['name' => $group]);
    db()->table('member_groups')->updateOrInsert(['user_group' => $groupId, 'member' => $id], []);
    echo json_encode($id) . PHP_EOL;
}

/**
 * Every order of the shop goes through aPaywall's reconciler again (idempotent). Paid test orders from before
 * the test environment took purchase rights have no delivery for aPaywall, and aFina has no replay for them.
 */
function stepReconcile(): void
{
    $loader = app(\Elcreator\aPaywall\Integration\Afina\OrderLoader::class);
    $reconciler = app(\Elcreator\aPaywall\Purchases\PurchaseReconciler::class);
    $seen = 0;
    foreach (db()->table('s_orders')->orderBy('id')->pluck('id') as $id) {
        $order = $loader->load((string) $id);
        $order !== null && $reconciler->apply($order);
        $seen++;
    }
    say("Store: $seen existing orders reconciled with the purchase rights");
}

function stepTier(string $email, string $tier): void
{
    levels()->has($tier) || fail('the level is one of ' . implode(', ', levels()->codes()));
    $id = (int) db()->table('user_attributes')->where('email', $email)->value('internalKey');
    $id > 0 || fail("no user with the e-mail $email");
    [$before, $after] = setTier($id, $tier);
    $groups = app(\Elcreator\aPaywall\Access\MembershipRepository::class)->groupNames($id);
    say("$email: $before -> $after (groups: " . (implode(', ', $groups) ?: 'none') . ')');
    say('The reader\'s next request counts with the new level, in the same session: aPaywall reloads the session\'s');
    say('groups on every page (no new sign-in).');
}

function stepLevel(string $email): void
{
    $id = (int) db()->table('user_attributes')->where('email', $email)->value('internalKey');
    $id > 0 || fail("no user with the e-mail $email");
    say(paywall()->level($id));
}

/** Prints 1 when the reader is in the user group (a course bought on its own), else 0. */
function stepHasGroup(string $email, string $group): void
{
    $id = (int) db()->table('user_attributes')->where('email', $email)->value('internalKey');
    $id > 0 || fail("no user with the e-mail $email");
    say(db()->table('member_groups')->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
        ->where('member_groups.member', $id)->where('membergroup_names.name', $group)->exists() ? '1' : '0');
}

function stepVerify(): void
{
    $state = state();
    $ok = true;
    $check = static function (string $what, bool $pass) use (&$ok): void {
        say(($pass ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $ok && $pass;
    };
    $flags = db()->table('site_content')->pluck('privateweb', 'id')->map(static fn ($v) => (int) $v)->all();
    $private = array_values($state['evo']['lessons']);
    $public = array_merge(array_values($state['evo']['articles']), array_values($state['evo']['courses']));
    $check('privateweb = 1 on ' . count($private) . ' Gold lessons',
        array_sum(array_map(static fn ($id) => $flags[$id] ?? 0, $private)) === count($private));
    $check('privateweb = 0 on ' . count($public) . ' articles and course pages (the members\' articles show a teaser)',
        array_sum(array_map(static fn ($id) => $flags[$id] ?? 0, $public)) === 0);
    $levels = [];
    foreach (ARTICLES as $section => $articles) {
        foreach (array_keys($articles) as $alias) {
            $levels[SECTIONS[$section][2]][] = paywall()->requiredLevel($state['evo']['articles'][$alias]);
        }
    }
    $levels['gold'] = array_map(static fn ($id) => paywall()->requiredLevel($id), array_values($state['evo']['lessons']));
    foreach ($levels as $need => $found) {
        $check(count($found) . " pages need $need (aPaywall)", array_unique($found) === [$need]);
    }
    $check('unauthorized_page is Members only', (int) evo()->getConfig('unauthorized_page') === $state['evo']['pages']['members-only']);
    foreach (READERS as $key => $r) {
        $level = paywall()->level($state['evo']['readers'][$key]);
        $check("{$r['email']} is $level (seeded {$r['tier']})", $level === $r['tier']);
    }
    // aPaywall's snippets print nothing on a failure and log it: no warning may be there.
    $warnings = db()->table('event_log')->where('source', 'aPaywall')->count();
    $check("no aPaywall warning in the event log ($warnings)", $warnings === 0);
    foreach (['admin', 'manager'] as $who) {
        $check("eMCP token of $who is valid", db()->table('emcp_tokens')->where('id', $state['mcp'][$who]['id'] ?? 0)->whereNull('revoked_at')->exists());
    }
    $ok || fail('a check failed; see above (bin/demo.sh tier resets a reader, bin/demo.sh seed the rest)');
}

/** The document id behind a site path, walking the aliases from the start page. */
function stepPageId(string $path): void
{
    $parent = 1;
    $id = 0;
    foreach (array_values(array_filter(explode('/', trim($path, '/')))) as $alias) {
        $id = (int) db()->table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');
        $parent = $id;
    }
    say((string) $id);
}

function inspectorCatalogue(): void
{
    $mcp = state()['mcp'];
    $file = '/inspector-home/mcp.json';
    $url = publicUrl() . '/mcp/content';
    $servers = ['evo-saas-manager' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['manager']['token']]],
        'evo-saas-admin' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['admin']['token']]]];
    if (is_dir(dirname($file))) {
        file_put_contents($file, json_encode(['mcpServers' => $servers], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        chmod($file, 0644);
        say('MCP Inspector: servers evo-saas-manager and evo-saas-admin in its catalogue (' . $url . ')');
    }
}

// ------------------------------------------------------------------------------- the store

function stepJson(string $name, string ...$args): mixed
{
    $out = trim((string) shell_exec(stepCommand($name, ...$args)));
    $lines = explode("\n", $out);
    return json_decode((string) end($lines), true);
}

function artisan(string $command): string
{
    // Steps already run as www-data, where su would wait for a password.
    $run = posix_geteuid() === 0 ? 'su -s /bin/sh www-data -c ' . escapeshellarg("php artisan $command") : "php artisan $command";
    return (string) shell_exec("cd /var/www/html/core && $run 2>&1");
}

/** aFina's deliveries now (the worker runs them too, every few seconds): the sCommerce ledger, aVoucher's gift cards. */
function deliverNow(): void
{
    artisan('afina:deliver --limit=100');
}

/** @template T @param callable():T $probe @return T|null */
function waitFor(callable $probe, int $seconds, int $pause = 2): mixed
{
    $until = time() + $seconds;
    do {
        $value = $probe();
        if ($value) {
            return $value;
        }
        sleep($pause);
    } while (time() < $until);
    return null;
}

function money(string|float|int $amount): string
{
    return number_format((float) $amount, 2, '.', '');
}

function minor(string|float|int $amount): int
{
    return (int) round(((float) $amount) * 100);
}

function mask(string $code): string
{
    return preg_replace('~-[A-Z0-9]{4}-[A-Z0-9]{4}-~', '-****-****-', $code);
}

function connections(): \Elcreator\aFina\Connections\ConnectionRepository
{
    return app(\Elcreator\aFina\Connections\ConnectionRepository::class);
}

function connection(string $account, string $environment): \Elcreator\aFina\Connections\Connection
{
    foreach (connections()->list('stripe') as $existing) {
        if ($existing->accountKey() === $account && $existing->environment() === $environment) {
            return $existing;
        }
    }
    return connections()->upsert(new \Elcreator\aFina\Connections\ConnectionChange('stripe', 'payment', $environment, $account, 'active',
        ['account_id' => $account, 'environment' => $environment]));
}

/** A product picture drawn with GD (the stand's own artwork, no third-party photos). */
function drawProduct(string $file, string $kind, string $label): void
{
    if (is_file($file)) {
        return;
    }
    [$w, $h] = [1200, 750];
    $img = imagecreatetruecolor($w, $h);
    $rgb = static fn (string $hex) => array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    $c = static fn (string $hex, int $alpha = 0) => imagecolorallocatealpha($img, ...[...$rgb($hex), $alpha]);
    [$top, $bottom, $ink] = ['pack' => ['#f2c27b', '#8f5510', '#3a2410'], 'raw' => ['#5d6670', '#1f2328', '#f3efe6'],
        'course' => ['#1d2a3a', '#0f1724', '#ffe7b0'], 'gift' => ['#2f5130', '#1f3a20', '#f4e3b5']][$kind];
    for ($y = 0; $y < $h; $y++) {
        $t = $y / $h;
        $a = $rgb($top);
        $b = $rgb($bottom);
        imageline($img, 0, $y, $w, $y, imagecolorallocate($img, (int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t)));
    }
    match ($kind) {
        // A strip of film frames: one preset per frame.
        'pack' => (static function () use ($img, $c, $ink): void {
            imagefilledrectangle($img, 120, 250, 1080, 500, $c($ink, 30));
            for ($x = 150; $x < 1060; $x += 180) {
                imagefilledrectangle($img, $x, 290, $x + 150, 460, $c('#fff3cf', 20 + ($x % 70)));
            }
        })(),
        // A contact sheet: the RAW files of the set.
        'raw' => (static function () use ($img, $c): void {
            for ($row = 0; $row < 3; $row++) {
                for ($col = 0; $col < 5; $col++) {
                    imagefilledrectangle($img, 150 + $col * 185, 150 + $row * 150, 300 + $col * 185, 270 + $row * 150, $c('#9aa3ad', ($row * 5 + $col) * 6));
                }
            }
        })(),
        // A night sky with the moon: the Night photography course.
        'course' => (static function () use ($img, $c, $ink): void {
            mt_srand(7);
            for ($i = 0; $i < 140; $i++) {
                imagefilledellipse($img, mt_rand(0, 1200), mt_rand(0, 480), 3, 3, $c('#f3efe6', mt_rand(0, 60)));
            }
            imagefilledellipse($img, 880, 200, 150, 150, $c($ink));
        })(),
        // A gift card with a ribbon.
        'gift' => (static function () use ($img, $c, $ink): void {
            imagefilledrectangle($img, 300, 200, 900, 560, $c($ink));
            imagefilledrectangle($img, 570, 200, 630, 560, $c('#c47a1c'));
            imagefilledrectangle($img, 300, 350, 900, 410, $c('#c47a1c'));
        })(),
    };
    imagestring($img, 5, 30, 30, 'Frame & Light', $c('#ffffff'));
    imagestring($img, 5, 30, $h - 40, $label, $c('#ffffff'));
    @mkdir(dirname($file), 0775, true);
    imagejpeg($img, $file, 84);
    imagedestroy($img);
}

/** The store: its category page and the store pages, the sCommerce products (Virtual) with pictures. */
function stepStore(): void
{
    $store = page('store', 1, ['pagetitle' => 'Store', 'introtext' => 'Preset packs, RAW practice files, a course and gift cards, bought once.',
        'template' => templateId('site-store'), 'isfolder' => 1, 'menuindex' => 40]);
    $pages = ['store' => $store];
    $i = 60;
    foreach (STORE_PAGES as $alias => [$title, $template]) {
        $pages[$alias] = page($alias, 0, ['pagetitle' => $title, 'template' => templateId($template), 'hidemenu' => 1, 'menuindex' => $i++,
            'searchable' => 0]);
    }
    $products = [];
    foreach (\EvoSaasDemo\Catalogue::PRODUCTS as $sku => $item) {
        $product = \Seiger\sCommerce\Models\sProduct::query()->where('sku', $sku)->first() ?? new \Seiger\sCommerce\Models\sProduct();
        $product->sku = $sku;
        $product->alias = strtolower($sku);
        $product->price_regular = (float) $item['price'];
        $product->currency = 'EUR';
        $product->published = 1;
        $product->availability = 1;
        // Everything here is delivered online: no shipping, no stock.
        $product->mode = \Seiger\sCommerce\Models\sProduct::MODE_VIRTUAL;
        $product->inventory = 0;
        $product->save();
        $id = (int) $product->id;
        db()->table('s_product_translates')->updateOrInsert(['product' => $id, 'lang' => 'base'], ['pagetitle' => $item['title'],
            'introtext' => $item['intro'], 'content' => '<p>' . htmlspecialchars($item['intro']) . '</p><p>'
                . htmlspecialchars(PRODUCT_NOTES[$item['kind']]) . '</p>', 'created_at' => now(), 'updated_at' => now()]);
        $pivot = [];
        $schema = db()->getSchemaBuilder();
        if ($schema->hasColumn('s_product_category', 'position')) {
            $pivot['position'] = 0;
        }
        if ($schema->hasColumn('s_product_category', 'scope')) {
            $pivot['scope'] = 'primary';
        }
        db()->table('s_product_category')->updateOrInsert(['product' => $id, 'category' => $store], $pivot);
        $file = strtolower($sku) . '.jpg';
        drawProduct("/var/www/html/assets/sgallery/product/$id/$file", $item['kind'], $item['title']);
        $product->cover = "assets/sgallery/product/$id/$file";
        $product->save();
        // $product->link would be built from the alias listing of this process, which does not know the new store page yet.
        $products[$sku] = ['id' => $id, 'url' => '/store/' . $product->alias . '/'];
    }
    state(['evo' => ['pages' => $pages, 'products' => $products]]);
    foreach ($products as $sku => $p) {
        say(sprintf('sCommerce: %-16s #%-2d %-36s %6s EUR  %s', $sku, $p['id'], \EvoSaasDemo\Catalogue::PRODUCTS[$sku]['title'],
            \EvoSaasDemo\Catalogue::PRODUCTS[$sku]['price'], $p['url']));
    }
    say('sCommerce: every product is Virtual (no delivery, no stock); store pages ' . implode(', ', array_keys($pages)));
}

/** Stripe (test and live) in aFina, the card and gift card payment methods, the refund permissions. */
function stepConnections(): void
{
    $stripe = connection(STRIPE_ACCOUNT, 'test');
    if (connections()->credentials($stripe->id()) === []) {
        connections()->replaceCredentials($stripe->id(), $stripe->credentialsRevision(), [
            'secret_key' => secretFile('STRIPE_SECRET_KEY_FILE'), 'webhook_secret' => secretFile('STRIPE_WEBHOOK_SECRET_FILE')]);
    }
    // aFina adds sCommerce methods only from a live connection. Its key is fake and api.stripe.com
    // resolves to nowhere on the stand: live orders are refused, test orders use the test connection.
    $live = connection(STRIPE_ACCOUNT, 'live');
    if (connections()->credentials($live->id()) === []) {
        connections()->replaceCredentials($live->id(), $live->credentialsRevision(), [
            'secret_key' => 'sk_live_' . str_repeat('0', 8) . 'fake_demo_key_never_valid', 'webhook_secret' => 'whsec_fake_live_demo']);
    }
    // The Checkout mock reads connections.stripe.public_id (aFina's webhook path) from this state file.
    state(['connections' => ['stripe' => ['id' => $stripe->id(), 'public_id' => $stripe->publicId()],
        'stripe_live' => ['id' => $live->id(), 'public_id' => $live->publicId()]]]);
    $role = (int) (db()->table('user_roles')->where('name', 'Administrator')->value('id') ?? 1);
    foreach (REFUND_PERMISSIONS as $permission) {
        db()->table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission' => $permission], ['updated_at' => now()]);
    }
    say("aFina: Stripe test connection {$stripe->id()} (webhook /afina/finance/webhooks/{$stripe->publicId()}),"
        . " live connection {$live->id()} (fake key: live payments are refused on the stand)");
    say("EVO: role Administrator (#$role) may refund on the order screen: " . implode(', ', REFUND_PERMISSIONS));
}

/** The payment methods, in checkout order: card (from the live Stripe connection), then the gift card. */
function paymentMethods(): void
{
    $live = state()['connections']['stripe_live']['id'];
    say('  ' . trim(artisan("afina:scommerce-payment-method $live card --position=1 --title=Card")));
    say('  ' . trim(artisan('avoucher:giftcards:payment-method')));
}

/** The refund permissions per role, for verify: the Administrator holds both, the Membership manager none. */
function stepPermissions(): void
{
    $roles = ['admin' => (int) (db()->table('user_roles')->where('name', 'Administrator')->value('id') ?? 1),
        'manager' => (int) db()->table('user_roles')->where('name', MANAGER['role'])->value('id')];
    echo json_encode(array_map(static fn (int $role) => db()->table('role_permissions')->where('role_id', $role)
        ->whereIn('permission', REFUND_PERMISSIONS)->orderBy('permission')->pluck('permission')->all(), $roles)) . PHP_EOL;
}

/** What the store sells: every published sCommerce product with its SKU and mode, for verify. */
function stepProducts(): void
{
    echo json_encode(\Seiger\sCommerce\Models\sProduct::query()->orderBy('id')->get(['sku', 'mode', 'published', 'price_regular'])
        ->map(static fn ($p) => ['sku' => (string) $p->sku, 'virtual' => (int) $p->mode === \Seiger\sCommerce\Models\sProduct::MODE_VIRTUAL,
            'published' => (int) $p->published === 1, 'price' => money($p->price_regular)])->all()) . PHP_EOL;
}

/**
 * Frees the gift card holds an earlier, interrupted run left when it placed ORDER: its browser session is
 * gone, so the card would stay blocked until the hold expires (30 minutes). Holds are taken at checkout,
 * so only unpaid holds from the minutes before the order count. Prints how many as JSON.
 */
function stepReleaseHolds(string $ref): void
{
    $order = findOrder($ref) ?? fail("unknown order $ref");
    $placed = \Illuminate\Support\Carbon::parse($order->created_at);
    $uuids = db()->table('avoucher_redemptions')->where('status', \Elcreator\aVoucher\Redemption\GiftCardBalance::HELD)->whereNull('order_local_id')
        ->whereBetween('created_at', [$placed->copy()->subMinutes(10), $placed->copy()->addSecond()])->pluck('uuid');
    $balance = app(\Elcreator\aVoucher\Redemption\GiftCardBalance::class);
    echo json_encode($uuids->filter(static fn ($uuid) => $balance->release((string) $uuid))->count()) . PHP_EOL;
}

/** Everything about one order, as JSON for the orchestrator. ORDER is the number (LENS-1001), an id or an identifier. */
function stepInspect(string $ref): void
{
    $order = findOrder($ref);
    if ($order === null) {
        echo json_encode(null) . PHP_EOL;
        return;
    }
    $db = db();
    $summary = (new \Seiger\sCommerce\Payment\PaymentFlow())->summary($order);
    $out = [
        'id' => (int) $order->id,
        'number' => \Seiger\sCommerce\Services\OrderReferenceFormatter::referenceWithPrefix($order->reference) ?? (string) $order->id,
        'identifier' => (string) $order->identifier,
        'environment' => (string) ($order->meta['integration']['environment'] ?? 'live'),
        'email' => (string) ($order->user_info['email'] ?? ''),
        'total' => money($order->cost),
        'payment_method' => (string) ($order->payment_info['method'] ?? ''),
        'payment_message' => (string) ($order->payment_info['message'] ?? ''),
        'payment_code' => (string) ($order->payment_info['error_code'] ?? ''),
        'lines' => array_map(static fn ($l) => ['sku' => $l['sku'] ?? '', 'quantity' => (int) ($l['quantity'] ?? 1), 'sum' => money($l['sumAsFloat'] ?? 0)],
            (array) $order->products),
        'status' => (int) $order->status,
        'payment_status' => (int) $order->payment_status,
        'captured' => money($summary->capturedMinor / 100),
        'refunded' => money($summary->refundedMinor / 100),
        'outstanding' => money($summary->outstandingMinor() / 100),
        'ledger' => $db->table('s_order_payments')->where('order_id', $order->id)->orderBy('id')->get()
            ->map(static fn ($p) => "{$p->provider} {$p->kind} {$p->status} " . money($p->amount))->all(),
        'ledger_refunds' => $db->table('s_order_payments')->where('order_id', $order->id)->where('kind', 'refund')->orderBy('id')->get()
            ->map(static fn ($p) => ['provider' => $p->provider, 'status' => $p->status, 'amount' => money($p->amount), 'reference' => $p->provider_ref])->all(),
    ];
    $payments = $db->table('afina_payments')->where('commerce_source', 'scommerce')->where('order_local_id', (string) $order->id)->orderBy('id')->get();
    $out['afina'] = $payments->map(static fn ($p) => ['uuid' => $p->uuid, 'status' => $p->status, 'method' => $p->method_code ?? '',
        'remote' => $p->remote_payment_id, 'amount' => money(($p->amount_minor ?? 0) / 100), 'environment' => $p->environment])->all();
    $out['refunds'] = $db->table('afina_refunds as r')->join('afina_payments as p', 'p.id', '=', 'r.payment_id')
        ->whereIn('p.uuid', $payments->pluck('uuid')->all() ?: [''])->orderBy('r.id')
        ->get(['r.uuid', 'r.status', 'r.amount_minor', 'r.provider_refund_id', 'p.remote_payment_id'])
        ->map(static fn ($r) => ['uuid' => $r->uuid, 'status' => $r->status, 'amount' => money($r->amount_minor / 100),
            'provider_refund_id' => $r->provider_refund_id, 'session' => $r->remote_payment_id])->all();
    $events = $db->table('afina_events')->whereIn('event_type', ['PaymentCaptured', 'PaymentRefunded'])
        ->whereIn('source_entity_id', $payments->pluck('uuid')->all() ?: [''])->orderBy('created_at')->get(['event_id', 'event_type']);
    $out['events'] = $events->pluck('event_type')->all();
    $out['deliveries'] = $db->table('afina_deliveries')->whereIn('event_id', $events->pluck('event_id')->all() ?: [''])
        ->orderBy('created_at')->get(['consumer_id', 'status', 'attempts', 'last_error'])->map(static fn ($r) => (array) $r)->all();
    $out['giftcards'] = $db->table('avoucher_gift_cards')->where('order_source', 'scommerce')->where('order_local_id', (string) $order->id)->count();
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

function findOrder(string $ref): ?\Seiger\sCommerce\Models\sOrder
{
    $q = \Seiger\sCommerce\Models\sOrder::query()->whereNull('deleted_at');
    if (preg_match('~^[A-Z]+-(\d+)$~i', $ref, $m)) {
        return (clone $q)->where('reference', $m[1])->first();
    }
    return ctype_digit($ref) ? (clone $q)->find((int) $ref) : (clone $q)->where('identifier', $ref)->first();
}

// --------------------------------------------------------------- the store, like a browser

/** A browser on the site: one cookie jar (one EVO session). */
final class Reader
{
    private string $jar;
    private string $base;

    public function __construct(public readonly string $name)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'reader');
        $this->base = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo');
    }

    public function get(string $path): array
    {
        return http('GET', $this->base . $path, ['Accept: text/html'], null, 30, $this->jar);
    }

    /** The CSRF token of the session, from a store page (only store pages carry it). */
    public function token(): string
    {
        $page = $this->get('/cart/');
        preg_match('~<meta name="csrf-token" content="([^"]*)"~', $page['body'], $m) || fail("no CSRF token on the cart page (HTTP {$page['status']})");
        return html_entity_decode($m[1]);
    }

    public function json(string $path, array $data): array
    {
        return http('POST', $this->base . $path, ['Content-Type: application/json', 'Accept: application/json',
            'X-CSRF-TOKEN: ' . $this->token()], json_encode($data), 60, $this->jar);
    }

    public function form(string $path, array $data): array
    {
        $data['_token'] = $this->token();
        return http('POST', $this->base . $path, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($data), 60, $this->jar);
    }

    public function login(string $login, string $password): void
    {
        $page = $this->get('/login/');
        preg_match('~name="_token" value="([^"]*)"~', $page['body'], $m) || fail('no sign-in form on /login/');
        http('POST', $this->base . '/asocialauth/credentials/login', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['_token' => html_entity_decode($m[1]), 'login' => $login, 'password' => $password, 'return' => '/account/']), 30, $this->jar);
        str_contains($this->get('/account/')['body'], 'Signed in as') || fail("$login could not sign in");
    }
}

/** A browser in the EVO manager, signed in as one manager user: the order screen of Commerce and its buttons. */
final class ManagerSession
{
    private string $jar;
    private string $base;
    private string $token;

    public function __construct(public readonly string $username, string $password)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'mgr');
        $this->base = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo');
        http('GET', "$this->base/manager/", [], null, 30, $this->jar);
        http('POST', "$this->base/manager/?a=0", [...$this->origin(), 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['username' => $username, 'password' => $password, 'ajax' => 1, 'rememberme' => 0]), 30, $this->jar);
        $page = http('GET', "$this->base/manager/", [], null, 30, $this->jar);
        preg_match('~name="csrf-token" content="([^"]+)"~', $page['body'], $m)
            || fail("$username could not sign in to the EVO manager (HTTP {$page['status']})");
        $this->token = html_entity_decode($m[1]);
    }

    /**
     * The payments ledger of the order screen: per row its columns and, if this user is offered it,
     * the refund form (nonce and the refundable amount it is prefilled with).
     *
     * @return list<array{id: int, kind: string, status: string, amount: string, provider: string, refund: ?string, refundable: ?string}>
     */
    public function payments(int $orderId): array
    {
        $page = http('GET', $this->module() . "&get=order&i=$orderId", [], null, 30, $this->jar);
        str_contains($page['body'], 'data-order-payments') || fail("the order screen of order #$orderId did not open for $this->username (HTTP {$page['status']})");
        preg_match_all('~<tr data-payment="(\d+)"[^>]*>(.*?)</tr>~s', $page['body'], $rows, PREG_SET_ORDER);
        return array_map(static function (array $row): array {
            preg_match_all('~<td[^>]*>(.*?)</td>~s', $row[2], $cells);
            $cell = static fn (int $n) => trim(preg_replace('~\s+~', ' ', strip_tags($cells[1][$n] ?? '')));
            preg_match('~data-payment-form="refund">.*?data-payment-amount value="([0-9.]*)".*?data-payment-action="refund" data-nonce="([0-9a-f]+)"~s', $row[2], $form);
            return ['id' => (int) $row[1], 'kind' => $cell(1), 'status' => $cell(2), 'amount' => $cell(3), 'provider' => $cell(4),
                'refund' => $form[2] ?? null, 'refundable' => $form[1] ?? null];
        }, $rows);
    }

    /** What the Refund button posts (sCommerce orderPaymentAction): the answer's success, state and message. */
    public function refund(int $orderId, int $paymentId, string $nonce, string $amount, string $reason): array
    {
        $r = http('POST', $this->module() . '&get=orderPaymentAction', [...$this->origin(), 'Accept: application/json', 'X-Requested-With: XMLHttpRequest',
            'Content-Type: application/x-www-form-urlencoded'], http_build_query(['_token' => $this->token, 'action' => 'refund',
            'order' => $orderId, 'payment' => $paymentId, 'nonce' => $nonce, 'amount' => $amount, 'reason' => $reason]), 60, $this->jar);
        return ['http' => $r['status']] + (is_array($r['json']) ? $r['json'] : ['success' => false, 'message' => substr(strip_tags($r['body']), 0, 300)]);
    }

    /** The manager refuses a POST whose Origin and Referer are not the site's published address. */
    private function origin(): array
    {
        return ['Origin: ' . publicUrl(), 'Referer: ' . publicUrl() . '/manager/'];
    }

    /** The Commerce module; a module's id is the md5 of its (English) name. */
    private function module(): string
    {
        return "$this->base/manager/index.php?a=112&_token=" . rawurlencode($this->token) . '&id=' . md5('Commerce');
    }
}

function checkoutMock(): string
{
    return rtrim((string) (getenv('STRIPE_CHECKOUT_URL') ?: 'http://stripe-checkout:8080'), '/');
}

/** The Checkout mock as the browser reaches it. */
function checkoutMockPublic(): string
{
    return rtrim((string) (getenv('STRIPE_CHECKOUT_PUBLIC_URL') ?: 'http://localhost:8634'), '/');
}

/** The refunds of a Checkout Session's PaymentIntent, read from the Refunds API like aFinaStripe's findRefund(). */
function mockRefunds(string $session): array
{
    $intent = (string) (http('GET', checkoutMock() . "/sessions/$session")['json']['payment_intent'] ?? '');
    if ($intent === '') {
        return [];
    }
    $r = http('GET', checkoutMock() . '/v1/refunds?' . http_build_query(['payment_intent' => $intent, 'limit' => 100]),
        ['Authorization: Bearer ' . secretFile('STRIPE_SECRET_KEY_FILE')]);
    return $r['status'] === 200 ? (array) ($r['json']['data'] ?? []) : fail("Refunds API of the Checkout mock: HTTP {$r['status']} {$r['body']}");
}

/** One refund as the Checkout mock's session page reports it: the refund, its webhook log and how many wait for a resend. */
function mockRefund(string $session, string $id): ?array
{
    foreach ((array) (http('GET', checkoutMock() . "/sessions/$session")['json']['refunds'] ?? []) as $refund) {
        if ($refund['id'] === $id) {
            return $refund;
        }
    }
    return null;
}

/** What the reader does on the Checkout mock's pay page: Pay (card 4242). Returns the URL Checkout sends the reader back to. */
function mockPay(string $session): string
{
    $r = http('POST', checkoutMock() . "/pay/$session", ['Content-Type: application/x-www-form-urlencoded'], 'action=pay');
    in_array($r['status'], [200, 303], true) || fail("Checkout mock pay: HTTP {$r['status']} " . substr($r['body'], 0, 300));
    $back = $r['headers']['location'] ?? null;
    foreach ((array) ((http('GET', checkoutMock() . "/sessions/$session")['json'] ?? [])['log'] ?? []) as $hook) {
        say("  Stripe mock: signed {$hook['event']} -> aFina webhook HTTP {$hook['status']}");
        $hook['status'] === 200 || fail('the aFina webhook refused the event: ' . ($hook['response'] ?? ''));
    }
    $back !== null || fail('Stripe Checkout sent the reader nowhere after paying');
    str_starts_with($back, publicUrl() . '/thank-you/?order=') || fail("Stripe Checkout does not return to the thank-you page: $back");
    say("  Stripe mock: paid, the reader returns to $back");
    return $back;
}

function sayHooks(array $log): void
{
    foreach ($log as $hook) {
        say("  Stripe mock: signed {$hook['event']} -> aFina webhook HTTP {$hook['status']}");
        $hook['status'] === 200 || fail('the aFina webhook refused the event: ' . ($hook['response'] ?? ''));
    }
}

/** Gift card codes in Mailpit for an address, newest first: code => subject. */
function mailedCodes(string $email): array
{
    $mailpit = rtrim((string) (getenv('MAILPIT_URL') ?: 'http://mailpit:8025'), '/');
    $list = http('GET', $mailpit . '/api/v1/search?' . http_build_query(['query' => "to:$email", 'limit' => 50]))['json']['messages'] ?? [];
    $codes = [];
    foreach ($list as $message) {
        $body = http('GET', $mailpit . '/api/v1/message/' . $message['ID'])['json'] ?? [];
        preg_match_all('~\bTEST-[A-Z0-9]{4}(?:-[A-Z0-9]{4})+\b~', ($body['Text'] ?? '') . ' ' . strip_tags($body['HTML'] ?? ''), $m);
        foreach ($m[0] as $code) {
            $codes[$code] ??= $message['Subject'] ?? '';
        }
    }
    return $codes;
}

function inspect(string $ref): ?array
{
    return stepJson('inspect', $ref);
}

/** The reader's browser, signed in (one per reader and run, so the session keeps its gift card holds and last order). */
/** The account data of a seed reader or of an e2e buyer registered for this run. */
function readerSpec(string $key, ?array $register = null): array
{
    static $extra = [];
    if ($register !== null) {
        $extra[$key] = $register;
    }
    return READERS[$key] ?? $extra[$key] ?? fail("unknown reader $key; the readers are " . implode(', ', array_keys(READERS)));
}

function reader(string $key): Reader
{
    static $readers = [];
    if (!isset($readers[$key])) {
        $spec = readerSpec($key);
        $readers[$key] = new Reader($key);
        $readers[$key]->login($spec['email'], secretFile($spec['password_env'] ?? strtoupper($key) . '_PASSWORD_FILE'));
    }
    return $readers[$key];
}

/** @return array<string, string> method code (card, giftcard, ...) => sCommerce key, from the checkout form */
function paymentKeys(string $html): array
{
    preg_match_all('~name="payment\[method\]" value="([^"]+)"~', $html, $m);
    $keys = [];
    foreach ($m[1] as $key) {
        $keys[str_contains($key, 'giftcard') ? 'giftcard' : (str_contains($key, 'card') ? 'card' : $key)] = html_entity_decode($key);
    }
    return $keys;
}

/**
 * Places an order through the store like a browser: the cart, the checkout, and Pay on the Stripe
 * Checkout mock. A gift card is entered in the checkout's field and chosen as the method; what it
 * leaves due is paid by card from the order's pay page. Returns the order number.
 */
function storeOrder(array $spec, ?string $key = null): string
{
    $reader = reader($spec['reader']);
    $c = readerSpec($spec['reader']);
    $reader->json('/scommerce/remove-from-cart', ['productId' => 'all']);
    foreach ($spec['items'] as [$sku, $qty]) {
        $id = state()['evo']['products'][$sku]['id'] ?? fail("unknown SKU $sku; the store sells " . implode(', ', \EvoSaasDemo\Catalogue::skus()));
        $r = $reader->json('/scommerce/add-to-cart', ['productId' => $id, 'optionId' => 0, 'quantity' => $qty, 'trigger' => 'buy']);
        ($r['json']['success'] ?? false) || fail("add-to-cart $sku: HTTP {$r['status']} " . substr($r['body'], 0, 300));
    }
    $checkout = $reader->get('/checkout/');
    $checkout['status'] === 200 || fail("checkout page HTTP {$checkout['status']}");
    if (!empty($spec['giftcard'])) {
        $code = $spec['giftcard'];
        if ($code === 'latest') {
            $code = array_key_first(mailedCodes($c['email'])) ?? fail('no gift card code in Mailpit for ' . $c['email']);
        }
        $r = $reader->form('/avoucher/giftcard', ['giftcard_code' => $code]);
        say('  store: gift card ' . mask($code) . " -> HTTP {$r['status']} " . ($r['json']['message'] ?? ''));
        $r['status'] === 200 || fail('the gift card was not accepted: ' . substr($r['body'], 0, 300));
    }
    $methods = paymentKeys($checkout['body']);
    $method = $methods[$spec['method']] ?? fail("payment method {$spec['method']} is not offered at checkout; offered: " . implode(', ', array_keys($methods)));
    $data = ['user' => ['first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email']],
        'payment' => ['method' => $method]];
    // The waiver checkbox of aPaywall, required for downloads and courses (not for a gift card).
    if (array_filter($spec['items'], static fn ($item) => (\EvoSaasDemo\Catalogue::product($item[0])['kind'] ?? '') !== 'gift')) {
        $data['paywall_withdrawal_waiver'] = '1';
    }
    $r = $reader->json('/scommerce/set-order-data', $data);
    ($r['json']['success'] ?? false) || fail('set-order-data: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 400));
    $r = $reader->json('/scommerce/process-order', []);
    $placed = $r['json'] ?? [];
    isset($placed['order']) || fail('process-order: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 400));
    $i = inspect((string) ($placed['order']['identifier'] ?? '')) ?? fail('the placed order is not in the database');
    say("  store: order {$i['number']} placed ({$i['environment']}, {$i['total']} EUR): checkout answered "
        . (($placed['success'] ?? false) ? 'success' : 'payment refused') . ' - ' . ($placed['message'] ?? '')
        . (isset($placed['redirectTo']) ? "; redirect {$placed['redirectTo']}" : ''));
    if ($key !== null) {
        // `complete` turns true only when every step below is done; a later run resumes an order left before that.
        state(['orders' => [$key => ['number' => $i['number'], 'identifier' => $i['identifier'], 'id' => $i['id'], 'reader' => $spec['reader'],
            'complete' => false]]]);
        // Test hook for that resume: stop as if the run were killed right after the order was placed.
        if (getenv('SEED_STOP_AFTER_PLACE') === $key) {
            say("  seed: stopped after placing $key (SEED_STOP_AFTER_PLACE)");
            exit(75);
        }
    }
    if (!empty($spec['unpaid'])) {
        return $i['number'];
    }
    completeOrder($spec, $i, $reader, (string) ($placed['redirectTo'] ?? ''), $methods);
    if ($key !== null) {
        state(['orders' => [$key => ['complete' => true]]]);
    }
    return $i['number'];
}

/**
 * Everything after placing an order: what a gift card leaves due paid by card on the Checkout mock, the
 * aFina deliveries, and for a gift card product its code on the thank-you page. With an empty $redirect
 * (a resumed order) the payment starts again from the order's pay page, in this run's browser session.
 *
 * @param array<string, string> $methods method code => sCommerce key
 */
function completeOrder(array $spec, array $i, Reader $reader, string $redirect, array $methods): void
{
    $resumed = $redirect === '';
    $back = null;
    if ($spec['method'] === 'giftcard') {
        // What the gift card covers is captured with the order; only what it leaves due goes to the card.
        $i = waitFor(static function () use ($i) {
            deliverNow();
            $now = inspect($i['identifier']);
            return (float) $now['outstanding'] <= 0 ? $now : null;
        }, 10) ?? inspect($i['identifier']);
    }
    if ((float) $i['outstanding'] > 0) {
        if (!str_contains($redirect, '/pay/cs_')) {
            // A gift card covered part of it (redirect to the pay page): the rest by card there.
            $r = $reader->json('/scommerce/pay-order/' . rawurlencode($methods['card'] ?? fail('the pay page offers no card payment')), ['order' => $i['identifier']]);
            $redirect = (string) ($r['json']['redirectTo'] ?? '');
            say("  store: pay page, card for the rest -> HTTP {$r['status']}" . ($redirect !== '' ? "; redirect $redirect" : ' ' . substr($r['body'], 0, 300)));
        }
        preg_match('~/pay/(cs_[A-Za-z0-9_]+)~', $redirect, $m) || fail("order {$i['number']}: no Stripe Checkout redirect");
        $back = mockPay($m[1]);
        // Back before the store's ledger has the payment: the thank-you page must not ask for it a second time.
        $landing = $reader->get((string) parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY))['body'];
        $seen = str_contains($landing, 'data-payment-processing') ? 'payment being processed' : (str_contains($landing, 'your order is paid') ? 'paid' : 'placed');
        say("  store: thank-you page right after the return: $seen" . (str_contains($landing, 'href="/pay/?order=') ? ', offers to pay again' : ', no second payment offered'));
        str_contains($landing, 'href="/pay/?order=') && fail("order {$i['number']}: the thank-you page offers another payment while the first is on its way");
    }
    // The ledger row and the gift card are aFina deliveries.
    $i = waitFor(static function () use ($i) {
        deliverNow();
        $now = inspect($i['identifier']);
        return $now !== null && (float) $now['outstanding'] <= 0 && !array_filter($now['deliveries'], static fn ($d) => $d['status'] !== 'succeeded') ? $now : null;
    }, 90) ?? fail("order {$i['number']} is not paid in the ledger: " . json_encode(inspect($i['identifier'])));
    $gift = array_filter($spec['items'], static fn ($l) => (\EvoSaasDemo\Catalogue::product($l[0])['kind'] ?? '') === 'gift') !== [];
    if ($gift && $resumed) {
        // A resumed order: aVoucher shows the codes on the thank-you page only to the session that placed it.
        $email = readerSpec($spec['reader'])['email'];
        $codes = waitFor(static function () use ($i, $email) {
            deliverNow();
            return inspect($i['identifier'])['giftcards'] > 0 ? (mailedCodes($email) ?: null) : null;
        }, 60) ?? [];
        say('  store: gift card issued; Mailpit holds ' . count($codes) . " code(s) for $email (the thank-you page shows them to the placing session only)");
        $codes !== [] || fail('no gift card code was mailed');
    } elseif ($gift) {
        // The browser lands on the thank-you page, which shows the codes of the order this session placed.
        $path = $back !== null ? parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY) : '/thank-you/';
        $codes = waitFor(static function () use ($reader, $path) {
            deliverNow();
            preg_match_all('~\bTEST-[A-Z0-9]{4}(?:-[A-Z0-9]{4})+\b~', $reader->get($path)['body'], $m);
            return array_values(array_unique($m[0])) ?: null;
        }, 60) ?? [];
        say('  store: thank-you page shows ' . count($codes) . ' gift card code(s)' . ($codes ? ': ' . implode(', ', array_map('mask', $codes)) : ''));
        $codes !== [] || fail('the thank-you page shows no gift card code');
    }
}

/** Finishes a demo order an earlier run placed but did not complete (it was stopped or failed after process-order). */
function resumeOrder(string $key, array $spec): void
{
    $o = state()['orders'][$key];
    $i = inspect($o['number']) ?? fail("order $key ({$o['number']}) is gone");
    say("Order $key {$i['number']} was not completed by an earlier run: resuming (captured {$i['captured']} of {$i['total']} EUR)");
    $reader = reader($spec['reader']);
    // A payment the earlier run left on its way is booked first; the pay page offers nothing until then.
    $finished = false;
    $pay = waitFor(static function () use ($reader, $i, &$finished) {
        deliverNow();
        $page = $reader->get('/pay/?order=' . rawurlencode($i['identifier']));
        $state = preg_match('~data-payment-state="(\w+)"~', $page['body'], $m) ? $m[1] : '';
        $state === 'held' && fail("order {$i['number']}: a captured payment is not in the ledger: " . json_encode(inspect($i['identifier'])));
        if ($state === 'stale' && !$finished) {
            // The earlier run's Checkout session is still open: it is paid, never a second one opened.
            $finished = true;
            foreach (inspect($i['identifier'])['afina'] as $p) {
                in_array($p['status'], ['created', 'unknown', 'pending'], true) && str_starts_with((string) $p['remote'], 'cs_') && mockPay($p['remote']);
            }
        }
        return str_contains($page['body'], 'data-payment-processing') ? null : $page;
    }, 60) ?? fail("order {$i['number']}: a payment stays on its way: " . json_encode(inspect($i['identifier'])));
    $methods = payMethodKeys($pay['body']);
    $i = inspect($i['identifier']);
    if ((float) $i['outstanding'] > 0 && $spec['method'] === 'giftcard') {
        // The earlier run's hold went with its browser session: the code goes in again through aVoucher's
        // form on the pay page, which posts it with the order to sCommerce's pay link of the gift card.
        $code = $spec['giftcard'] === 'latest' ? (array_key_first(mailedCodes(readerSpec($spec['reader'])['email'])) ?? fail('no gift card code in Mailpit'))
            : $spec['giftcard'];
        say('  store: gift card holds of the interrupted run released: ' . (int) stepJson('release-holds', $i['identifier']));
        preg_match('~<form method="post" action="([^"]+)" class="avoucher-giftcard-pay".*?name="order" value="([^"]+)"~s', $pay['body'], $f)
            || fail('the pay page offers no gift card');
        $r = $reader->form((string) parse_url(html_entity_decode($f[1]), PHP_URL_PATH), ['order' => html_entity_decode($f[2]), 'giftcard_code' => $code]);
        say('  store: pay page, gift card ' . mask($code) . " -> HTTP {$r['status']} " . ($r['json']['message'] ?? (($r['json']['success'] ?? false) ? 'paid ' . ($r['json']['giftcard']['paid'] ?? '') . ' EUR' : '')));
        ($r['json']['success'] ?? false) || fail('the gift card did not pay the order: ' . substr($r['body'], 0, 300));
        $i = inspect($i['identifier']);
    }
    completeOrder($spec, $i, $reader, '', $methods);
    state(['orders' => [$key => ['complete' => true]]]);
}

/** @return array<string, string> method code => sCommerce key, from the buttons of the pay page */
function payMethodKeys(string $html): array
{
    preg_match_all('~data-pay-method="([^"]+)"~', $html, $m);
    $keys = [];
    foreach ($m[1] as $key) {
        $keys[str_contains($key, 'giftcard') ? 'giftcard' : (str_contains($key, 'card') ? 'card' : $key)] = html_entity_decode($key);
    }
    return $keys;
}

function report(array $i): void
{
    $lines = implode(', ', array_map(static fn ($l) => "{$l['sku']} x{$l['quantity']}", $i['lines']));
    say("== Order {$i['number']} (#{$i['id']}, {$i['environment']}): {$i['total']} EUR, {$i['email']}, $lines");
    if ($i['payment_message'] !== '' && (float) $i['captured'] < (float) $i['total']) {
        say("  checkout   payment method {$i['payment_method']}: {$i['payment_message']}" . ($i['payment_code'] !== '' ? " ({$i['payment_code']})" : ''));
    }
    foreach ($i['afina'] as $p) {
        say("  aFina      payment {$p['uuid']} {$p['method']} {$p['status']} {$p['amount']} EUR");
    }
    foreach ($i['refunds'] as $r) {
        say("  refund     {$r['amount']} EUR {$r['status']} (aFina), Stripe refund " . ($r['provider_refund_id'] ?? '-'));
    }
    say('  ledger     ' . ($i['ledger'] ? implode('; ', $i['ledger']) : 'no payments') . "; captured {$i['captured']}"
        . ((float) $i['refunded'] > 0 ? ", refunded {$i['refunded']}" : '') . ", outstanding {$i['outstanding']} EUR");
    if ($i['giftcards'] > 0) {
        say("  aVoucher   {$i['giftcards']} gift card(s) issued");
    }
    say('  events     ' . ($i['events'] ? implode(', ', $i['events']) : 'none'));
    foreach ($i['deliveries'] as $d) {
        $error = $d['last_error'] ? ' - ' . preg_replace('/\s+/', ' ', substr((string) $d['last_error'], 0, 220)) : '';
        say(sprintf('  delivery   %-32s %s after %d attempt(s)%s', $d['consumer_id'], $d['status'], $d['attempts'], $error));
    }
}

/** The admin's browser in the EVO manager (one per run). */
function admin(): ManagerSession
{
    static $admin = null;
    return $admin ??= new ManagerSession('admin', secretFile('EVO_ADMIN_PASSWORD_FILE'));
}

/**
 * One Refund on the order screen as the admin, on the order's card row; `rest` refunds what is left.
 * $twice posts the same form again, as a double click: it must not refund twice.
 */
function managerRefund(array $order, string $amount, string $reason, bool $twice): array
{
    $rows = array_values(array_filter(admin()->payments((int) $order['id']), static fn ($r) => $r['refund'] !== null && str_starts_with($r['provider'], 'stripe')));
    $row = $rows[0] ?? fail("the order screen of {$order['number']} offers the admin no Refund on a Stripe row");
    $amount = $amount === 'rest' ? (string) $row['refundable'] : $amount;
    $earlier = inspect($order['number'])['refunds'];
    $before = count($earlier);
    // Declined refunds never reached the Stripe mock.
    $beforeMock = count(array_filter($earlier, static fn ($r) => $r['status'] !== 'failed'));
    $first = admin()->refund((int) $order['id'], $row['id'], $row['refund'], $amount, $reason);
    say("  manager: admin refunds $amount EUR of the {$row['provider']} row ({$row['amount']}) -> HTTP {$first['http']} "
        . ($first['state'] ?? '-') . ': ' . ($first['message'] ?? ''));
    ($first['success'] ?? false) || fail('the refund was refused');
    $refunds = inspect($order['number'])['refunds'];
    $refund = end($refunds) ?: fail('aFina recorded no refund');
    sayHooks(waitFor(static function () use ($refund) {
        $log = mockRefund($refund['session'], (string) $refund['provider_refund_id'])['log'] ?? [];
        return count($log) >= 2 ? $log : null;
    }, 20, 1) ?? fail('the Checkout mock posted fewer than 2 webhooks for refund ' . $refund['provider_refund_id']));
    if ($twice) {
        $again = admin()->refund((int) $order['id'], $row['id'], $row['refund'], $amount, $reason);
        $count = count(inspect($order['number'])['refunds']) - $before;
        $atMock = count(mockRefunds($refund['session'])) - $beforeMock;
        say("  manager: the same form posted again (double click) -> HTTP {$again['http']} " . ($again['state'] ?? '-')
            . "; refunds of this form: $count at aFina, $atMock at the Stripe mock");
        (($again['state'] ?? '') === $first['state'] && $count === 1 && $atMock === 1) || fail('the second post of the same form refunded again');
    }
    waitFor(static function () use ($order) {
        deliverNow();
        $i = inspect($order['number']);
        return count($i['ledger_refunds']) >= count(array_filter($i['refunds'], static fn ($r) => $r['status'] === 'confirmed'))
            && !array_filter($i['refunds'], static fn ($r) => !in_array($r['status'], ['confirmed', 'failed'], true)) ? $i : null;
    }, 90) ?? fail("the refund of {$order['number']} did not reach the sCommerce ledger: " . json_encode(inspect($order['number'])['refunds']));
    return $first;
}

/** The refund order: aFina, the Checkout mock's Refunds API and the sCommerce ledger list the same refund, once. */
function verifyRefunds(callable $line): void
{
    $o = state()['orders']['refund'] ?? null;
    if ($o === null) {
        $line(false, 'no refund order yet: run the seed');
        return;
    }
    $i = inspect($o['number']);
    // A refund the provider declined moved no money; only the others count.
    $i['refunds'] = array_values(array_filter($i['refunds'], static fn ($r) => $r['status'] !== 'failed'));
    $mock = [];
    foreach (array_unique(array_column($i['refunds'], 'session')) as $session) {
        foreach (mockRefunds($session) as $refund) {
            $mock[$refund['id']] = $refund;
        }
    }
    $ledger = array_column($i['ledger_refunds'], null, 'reference');
    foreach ($i['refunds'] as $r) {
        $remote = $mock[$r['provider_refund_id']] ?? null;
        $row = $ledger[$r['provider_refund_id']] ?? null;
        $line($r['status'] === 'confirmed' && ($remote['status'] ?? '') === 'succeeded' && ($remote['amount'] ?? 0) === minor($r['amount'])
            && $row !== null && $row['amount'] === $r['amount'] && $row['status'] === 'refunded',
            "{$o['number']}: refund {$r['amount']} EUR {$r['provider_refund_id']}: aFina {$r['status']}, Refunds API of the Stripe mock "
            . ($remote['status'] ?? 'missing') . ', sCommerce ledger ' . ($row ? "{$row['provider']} {$row['status']} {$row['amount']}" : 'missing'));
    }
    $line(count($i['refunds']) === 1 && count($mock) === 1 && $i['refunded'] === $i['total'] && in_array('PaymentRefunded', $i['events'], true),
        "{$o['number']}: 1 refund form posted twice, " . count($i['refunds']) . ' aFina refund(s), ' . count($mock)
        . " at the Stripe mock; refunded {$i['refunded']} of {$i['total']} EUR; PaymentRefunded published");
    $roles = stepJson('permissions');
    $line(array_diff(REFUND_PERMISSIONS, $roles['admin'] ?? []) === [] && ($roles['manager'] ?? null) === [],
        'roles: Administrator ' . implode(', ', $roles['admin'] ?? []) . '; Membership manager ' . (implode(', ', $roles['manager'] ?? []) ?: 'no refund permission'));
}

/** The seeded store orders and the store's invariants; a line per check. */
function verifyStore(): bool
{
    $ok = true;
    $line = static function (bool $good, string $what) use (&$ok): void {
        say(($good ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $good && $ok;
    };
    say('== Store orders');
    foreach (SEED_ORDERS as $key => $spec) {
        $o = state()['orders'][$key] ?? null;
        $i = $o !== null ? inspect($o['number']) : null;
        if ($i === null) {
            $line(false, "$key: no order yet (run the seed)");
            continue;
        }
        $methods = array_column($i['afina'], 'method');
        // Refunds (the refund order, or `bin/demo.sh refund`) count as outstanding in sCommerce's balance, not here.
        $statuses = array_column($i['afina'], 'status');
        $paid = minor($i['captured']) === minor($i['total']) && $statuses !== [] && array_diff($statuses, ['captured', 'failed']) === [];
        $line($i['environment'] === 'test' && $paid
            && $methods === $spec['expect']['methods'] && $i['giftcards'] === $spec['expect']['giftcards']
            && !array_filter($i['deliveries'], static fn ($d) => $d['status'] !== 'succeeded'),
            "$key: {$i['number']} {$i['total']} EUR (" . implode(', ', array_map(static fn ($l) => $l['sku'], $i['lines'])) . '), test order, paid by '
            . implode(' + ', $methods) . ", captured {$i['captured']}, refunded {$i['refunded']}, {$i['giftcards']} gift card(s), "
            . count($i['deliveries']) . ' deliveries succeeded');
    }
    verifyRefunds($line);
    $email = READERS['jana']['email'];
    $codes = mailedCodes($email);
    $line($codes !== [], 'Mailpit: ' . count($codes) . " gift card code(s) mailed to $email" . ($codes ? ' (' . implode(', ', array_map('mask', array_keys($codes))) . ')' : ''));
    // A gift card is a payment method of the sCommerce checkout; tiers are subscriptions, never store products.
    $products = stepJson('products') ?? [];
    $skus = array_column($products, 'sku');
    $line($skus !== [] && array_diff($skus, \EvoSaasDemo\Catalogue::skus()) === [] && !array_filter($products, static fn ($p) => !$p['virtual']),
        'store: ' . count($skus) . ' Virtual products (' . implode(', ', $skus) . '); no tier or subscription is a store product, so no gift card can pay one');
    return $ok;
}

/** The path and query of a link on the site, for a reader's browser. */
function sitePath(string $url): string
{
    return (parse_url(html_entity_decode($url), PHP_URL_PATH) ?? '/') . (($q = parse_url(html_entity_decode($url), PHP_URL_QUERY)) ? "?$q" : '');
}

/** @return list<string> the signed download links of a page, as paths */
function downloadLinks(string $html, ?string $sku = null): array
{
    $found = [];
    preg_match_all('~<li class="paywall-download" data-sku="([^"]+)">(.*?)</li>~s', $html, $items, PREG_SET_ORDER);
    foreach ($items as [, $itemSku, $body]) {
        if ($sku !== null && strcasecmp($itemSku, $sku) !== 0) {
            continue;
        }
        preg_match_all('~href="([^"]*paywall/download/[^"]+)"~', $body, $m);
        $found = [...$found, ...array_map('sitePath', $m[1])];
    }
    return $found;
}

/** Creates an e2e buyer on the given level (a step process) and registers it for storeOrder(); returns its reader key. */
function e2eBuyer(string $key, string $tier): string
{
    $email = "$key.test@example.test";
    $spec = ['email' => $email, 'first_name' => 'E2E', 'last_name' => ucfirst($tier), 'tier' => $tier, 'password_env' => 'JANA_PASSWORD_FILE'];
    stepJson('e2e-reader', $key, $email, $tier);
    readerSpec($key, $spec);
    return $key;
}

/** Scenarios 11, 13 and 14 on the running stand: downloads, a course bought on its own, and the refund taking both back. */
function e2e(): bool
{
    $ok = true;
    $line = static function (bool $good, string $what) use (&$ok): void {
        say(($good ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $good && $ok;
    };
    $lesson = '/courses/night-photography/long-exposures-after-dark/';
    $other = '/courses/portraits/window-light-portraits/';
    // Buyers made for this run: a reader's earlier purchases would keep access after the refunds below.
    $run = base_convert((string) time(), 10, 36);
    $jana = reader(e2eBuyer("e2e-free-$run", 'free'));
    $silvia = reader(e2eBuyer("e2e-silver-$run", 'silver'));
    $guest = static fn (string $path): int => http('GET', 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo') . $path, [], null, 30)['status'];
    $link = static function (Reader $r, string $sku, string $page) {
        return waitFor(static function () use ($r, $sku, $page) {
            deliverNow();
            return downloadLinks($r->get($page)['body'], $sku)[0] ?? null;
        }, 90, 3);
    };

    say('== Scenario 11: a pack bought once, its download');
    $pack = inspect(storeOrder(['reader' => $jana->name, 'method' => 'card', 'items' => [['PACK-GOLDEN-HOUR', 1]]]));
    $line($pack['environment'] === 'test', "{$pack['number']} is a test order (orders.environments holds test)");
    $url = $link($jana, 'PACK-GOLDEN-HOUR', '/thank-you/');
    $line($url !== null, 'the thank-you page offers the download link');
    $file = $url !== null ? $jana->get($url) : ['status' => 0, 'body' => ''];
    $line($file['status'] === 200 && str_starts_with($file['body'], 'PK'), "the buyer gets the file (HTTP {$file['status']}, a zip)");
    $line($url !== null && $silvia->get($url)['status'] === 403 && $guest($url) === 403, 'another reader and a visitor with the link get 403');
    $line(downloadLinks($jana->get('/account/')['body'], 'PACK-GOLDEN-HOUR') !== [], 'the account lists the download');

    say('== Scenario 13: a course bought once, for a Free reader');
    $line($jana->get($lesson)['status'] === 401 && $jana->get($other)['status'] === 401, 'before: both courses are closed to Jana (Free)');
    $course = inspect(storeOrder(['reader' => $jana->name, 'method' => 'card', 'items' => [['COURSE-NIGHT', 1]]]));
    $open = waitFor(static function () use ($jana, $lesson) {
        deliverNow();
        return $jana->get($lesson)['status'] === 200 ? true : null;
    }, 90, 3);
    $line($open === true, "after {$course['number']}: the lessons of Night photography are open");
    $line($jana->get($other)['status'] === 401, 'the lessons of the other course stay closed');

    say('== Scenario 14: refunds of one-off purchases');
    $film = inspect(storeOrder(['reader' => $silvia->name, 'method' => 'card', 'items' => [['PACK-FILM-MONO', 1]]]));
    $filmUrl = $link($silvia, 'PACK-FILM-MONO', '/thank-you/');
    $line($filmUrl !== null && $silvia->get($filmUrl)['status'] === 200, "{$film['number']}: the link works before the refund");
    managerRefund($film, 'rest', 'requested_by_customer', false);
    $line(waitFor(static function () use ($silvia, $filmUrl) {
        deliverNow();
        return $filmUrl !== null && $silvia->get($filmUrl)['status'] === 403 ? true : null;
    }, 90, 3) === true && downloadLinks($silvia->get('/account/')['body'], 'PACK-FILM-MONO') === [], 'after the refund the same link answers 403 and the account no longer lists it');
    managerRefund($course, 'rest', 'requested_by_customer', false);
    $line(waitFor(static function () use ($jana, $lesson) {
        deliverNow();
        return $jana->get($lesson)['status'] === 401 ? true : null;
    }, 90, 3) === true, "after refunding {$course['number']} the course is closed again");
    $line($jana->get($url ?? '/')['status'] === 200, 'the pack of the other order stays downloadable');
    return $ok;
}

/** The mock's state of a subscription: its public form, card, webhook log and invoices (GET /subscriptions/{id}). */
function mockSubscription(string $sub): array
{
    $r = http('GET', checkoutMock() . "/subscriptions/$sub");
    return $r['status'] === 200 ? (array) $r['json'] : fail("Billing mock: no subscription $sub (HTTP {$r['status']})");
}

/** A button of the mock's Subscriptions page: advance_paid|advance_fail|retry_paid|retry_fail|cancel_at_period_end|keep|resend|replay. */
function mockClock(string $sub, string $action): array
{
    $r = http('POST', checkoutMock() . "/subscriptions/$sub", ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['action' => $action]));
    $r['status'] === 200 || fail("Billing mock: $action on $sub answered HTTP {$r['status']}");
    preg_match('~<div class="status" id="note">([^<]*)</div>~', $r['body'], $m);
    say('  Stripe mock: ' . str_replace('_', ' ', $action) . ($m ? ': ' . html_entity_decode($m[1], ENT_QUOTES) : ''));
    return mockSubscription($sub);
}

/**
 * SAAS03: the Billing mock through aFina's RecurringPayments and aFinaStripe as the site will call them: a subscription
 * Checkout paid on the mock, an upgrade now, a downgrade at the period end, the clock (a renewal paid, one declined and
 * retried), cancel at the period end and back, a duplicate webhook, cancel now. Every webhook must be taken, and the
 * states and invoices aFina records must match the mock's. A fresh subscriber ref per run; nothing else is touched.
 */
function stepBilling(): void
{
    $ok = true;
    $line = static function (bool $good, string $what) use (&$ok): void {
        say(($good ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $good && $ok;
    };
    [$stripe, $context] = recurring();
    $billing = app(\Elcreator\aFina\Finance\Subscriptions\RecurringPayments::class);
    $states = app(\Elcreator\aFina\Finance\Subscriptions\SubscriptionStates::class);
    $run = 'saas03-' . base_convert((string) time(), 10, 36);
    $sub = '';
    $state = static function () use (&$sub, $states, $stripe) {
        return $states->find($stripe->id(), $sub);
    };
    // The web container takes the webhooks; aFina's state follows within seconds.
    $until = static fn (callable $probe) => waitFor($probe, 30, 1);
    // The mock answers an API call first and posts its webhooks after: wait for exactly these events, in this order, each taken.
    $taken = static function (int $from, string ...$events) use (&$sub, $line): int {
        $mock = waitFor(static fn () => ($m = mockSubscription($sub))['undelivered'] === 0 && count($m['log']) >= $from + count($events) ? $m : null, 20, 1)
            ?? mockSubscription($sub);
        $new = array_slice($mock['log'], $from);
        $line(array_column($new, 'event') === $events && array_filter($new, static fn ($h) => $h['status'] !== 200) === [],
            'webhooks taken: ' . (implode(', ', array_map(static fn ($h) => "{$h['event']} {$h['status']}", $new)) ?: 'none') . (array_column($new, 'event') === $events ? '' : '; expected ' . implode(', ', $events)));
        return count($mock['log']);
    };
    $paid = static function () use (&$sub, $stripe): array {
        return db()->table('afina_subscription_invoices as i')->join('afina_payments as p', 'p.id', '=', 'i.payment_id')
            ->where('i.connection_id', $stripe->id())->where('i.subscription_ref', $sub)->orderBy('i.id')->pluck('p.amount_minor', 'i.invoice_ref')
            ->map(static fn ($minor) => (int) $minor)->all();
    };
    $ok200 = \Elcreator\aFina\Finance\Data\OutcomeStatus::CONFIRMED;
    // aFina orders states by Stripe's clock in whole seconds; a person never acts twice in one second either.
    $pause = static fn () => sleep(1);

    say("== Subscribe: Silver monthly through Checkout (subscriber $run)");
    $checkout = $billing->checkout($context(), $run, 'price_silver_monthly', publicUrl() . '/account/?subscribed=1', publicUrl() . '/pricing/', "$run-checkout");
    $line($checkout->status === \Elcreator\aFina\Finance\Data\OutcomeStatus::PENDING && str_starts_with((string) $checkout->redirectUrl, checkoutMockPublic() . '/pay/cs_test_'),
        "checkout: {$checkout->status->value}, the reader goes to {$checkout->redirectUrl}");
    $session = (string) $checkout->checkoutRef;
    $back = http('POST', checkoutMock() . "/pay/$session", ['Content-Type: application/x-www-form-urlencoded'], 'action=pay');
    $sub = (string) (http('GET', checkoutMock() . "/sessions/$session")['json']['subscription'] ?? '');
    $line($back['status'] === 303 && ($back['headers']['location'] ?? '') === publicUrl() . '/account/?subscribed=1' && $sub !== '',
        "Subscribe on the mock: subscription $sub, back to " . ($back['headers']['location'] ?? '-'));
    $seen = $taken(0, 'customer.subscription.created', 'invoice.paid', 'checkout.session.completed');
    $s = $until(static fn () => ($s = $state()) !== null && $s->status === 'active' ? $s : null);
    $line($s !== null && $s->priceRef === 'price_silver_monthly' && $s->localRef === $run && $s->planRef === 'prod_silver',
        'aFina holds it: ' . ($s === null ? 'nothing' : "{$s->status}, {$s->priceRef}, {$s->currentPeriodStart} - {$s->currentPeriodEnd}"));
    $line(array_values($until($paid) ?? []) === [690], 'its first invoice is an aFina payment of 6.90 EUR');

    say('== Upgrade to Gold now');
    $pause();
    $r = $billing->changePriceNow($context(), $sub, 'price_gold_monthly', "$run-up");
    $line($r->status === $ok200 && $r->state?->priceRef === 'price_gold_monthly' && $r->state->currentPeriodEnd === $s->currentPeriodEnd,
        "changePriceNow: {$r->status->value}, " . ($r->state?->priceRef ?? '-') . ', the renewal date kept');
    $top = $until(static fn () => count($paid()) === 2 ? array_values($paid())[1] : null);
    $line($top !== null && $top > 0 && $top < 1490, "the prorated top-up is paid: $top cents");
    $seen = $taken($seen, 'invoice.paid', 'customer.subscription.updated');

    say('== Downgrade to Silver at the period end');
    $pause();
    $r = $billing->schedulePriceChange($context(), $sub, 'price_silver_monthly', "$run-down");
    $line($r->status === $ok200 && $r->state?->priceRef === 'price_gold_monthly' && $r->state->pendingChange?->priceRef === 'price_silver_monthly'
        && $r->state->pendingChange->effectiveAt === $s->currentPeriodEnd, "schedulePriceChange: {$r->status->value}, Gold until {$s->currentPeriodEnd}, then "
        . ($r->state?->pendingChange?->priceRef ?? '-'));
    $seen = $taken($seen, 'customer.subscription.updated');

    say('== The clock: Advance period (paid)');
    $pause();
    mockClock($sub, 'advance_paid');
    $renewed = $until(static fn () => ($x = $state()) !== null && $x->currentPeriodStart === $s->currentPeriodEnd ? $x : null);
    $line($renewed !== null && $renewed->priceRef === 'price_silver_monthly' && $renewed->pendingChange === null && $renewed->status === 'active',
        'the next period at the scheduled Silver price: ' . ($renewed === null ? 'not seen' : "{$renewed->priceRef}, {$renewed->currentPeriodStart} - {$renewed->currentPeriodEnd}"));
    $line(($until(static fn () => count($paid()) === 3 ? array_values($paid())[2] : null)) === 690, 'the renewal is an aFina payment of 6.90 EUR');
    $seen = $taken($seen, 'customer.subscription.updated', 'invoice.paid');

    say('== Cancel at the period end, then take it back');
    $pause();
    $r = $billing->cancel($context(), $sub, true, "$run-cancel");
    $line($r->status === $ok200 && $r->state?->cancelAtPeriodEnd === true && $r->state->status === 'active', "cancel at the period end: {$r->status->value}, still active");
    $pause();
    $r = $billing->resume($context(), $sub, "$run-resume");
    $line($r->status === $ok200 && $r->state?->cancelAtPeriodEnd === false, "resume: {$r->status->value}, nothing set to cancel");
    // aFinaStripe releases the downgrade's schedule before it sets the cancel: three updates.
    $seen = $taken($seen, 'customer.subscription.updated', 'customer.subscription.updated', 'customer.subscription.updated');

    say('== The clock: Advance period (declined), then Retry (paid)');
    $pause();
    mockClock($sub, 'advance_fail');
    $line(($until(static fn () => $state()?->status === 'past_due' ? true : null)) === true, 'aFina sees it past_due');
    $failed = db()->table('afina_subscription_invoices')->where('connection_id', $stripe->id())->where('subscription_ref', $sub)->whereNull('payment_id')->count();
    $line($failed === 1, "the declined renewal is recorded without a payment ($failed open invoice)");
    $seen = $taken($seen, 'customer.subscription.updated', 'invoice.payment_failed');
    $pause();
    mockClock($sub, 'retry_paid');
    $line(($until(static fn () => $state()?->status === 'active' && count($paid()) === 4 ? true : null)) === true, 'Retry paid: active again, the invoice paid');
    $seen = $taken($seen, 'invoice.paid', 'customer.subscription.updated');

    say('== A webhook delivered twice');
    $before = [$states->revision($stripe->id(), $sub), count($paid())];
    $pause();
    mockClock($sub, 'replay');
    $seen = $taken($seen, 'customer.subscription.updated');
    sleep(2);
    $line([$states->revision($stripe->id(), $sub), count($paid())] === $before, 'the duplicate changes nothing (state revision and payments as before)');

    say('== Cancel now');
    $pause();
    $r = $billing->cancel($context(), $sub, false, "$run-end");
    $line($r->status === $ok200 && $r->state?->status === 'canceled', "cancel now: {$r->status->value}, " . ($r->state?->status ?? '-'));
    $taken($seen, 'customer.subscription.deleted');
    $read = $billing->subscription($context(), $sub);
    $line($read->status === 'canceled' && $read->canceledAt !== null, "a fresh read agrees: {$read->status} at {$read->canceledAt}");

    $ok || fail('a Billing check failed; see above');
    say("All Billing checks passed. The subscription is on the mock's Subscriptions page: " . checkoutMockPublic() . "/subscriptions#$sub");
}

/** @return array{0: \Elcreator\aFina\Connections\Connection, 1: \Closure(): \Elcreator\aFina\Finance\Data\ExecutionContext} the Stripe test connection, a context per call */
function recurring(): array
{
    $stripe = connections()->get((string) (state()['connections']['stripe']['id'] ?? fail('no Stripe test connection: run bin/demo.sh seed')));
    return [$stripe, static fn () => new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $stripe->id(), $stripe->accountKey(), (string) \Illuminate\Support\Str::uuid())];
}

/** A subscription Checkout through aFina for a fresh test subscriber, to finish by hand on the mock's pay page. */
function stepSubscribe(string $price): void
{
    preg_match('~^price_[a-z_]+$~', $price) || fail('PRICE is like price_gold_monthly');
    [, $context] = recurring();
    $run = 'manual-' . base_convert((string) time(), 10, 36);
    $checkout = app(\Elcreator\aFina\Finance\Subscriptions\RecurringPayments::class)
        ->checkout($context(), $run, $price, publicUrl() . '/account/?subscribed=1', publicUrl() . '/pricing/', "$run-checkout");
    $checkout->status === \Elcreator\aFina\Finance\Data\OutcomeStatus::PENDING || fail('aFina did not open the checkout: ' . ($checkout->errorCode ?? $checkout->status->value));
    say("Subscriber $run: open {$checkout->redirectUrl} and press Subscribe.");
    say('Its clock is then on ' . checkoutMockPublic() . '/subscriptions');
}

function parseOrderOptions(array $args): array
{
    $spec = ['reader' => 'jana', 'method' => 'card', 'items' => [['PACK-GOLDEN-HOUR', 1]]];
    for ($k = 0; $k < count($args); $k++) {
        switch ($args[$k]) {
            case '--as':
                $spec['reader'] = strtolower((string) ($args[++$k] ?? ''));
                isset(READERS[$spec['reader']]) || fail('--as is one of ' . implode(', ', array_keys(READERS)));
                break;
            case '--items':
                $spec['items'] = array_map(static function (string $pair): array {
                    [$sku, $qty] = array_pad(explode(':', trim($pair)), 2, '1');
                    \EvoSaasDemo\Catalogue::product(strtoupper($sku)) !== null
                        || fail("unknown SKU $sku; the store sells " . implode(', ', \EvoSaasDemo\Catalogue::skus()));
                    return [strtoupper($sku), max(1, (int) $qty)];
                }, explode(',', (string) ($args[++$k] ?? '')));
                break;
            case '--method':
                $spec['method'] = (string) ($args[++$k] ?? '');
                in_array($spec['method'], ['card', 'giftcard'], true) || fail('--method is card or giftcard');
                break;
            case '--giftcard':
                $spec['giftcard'] = (string) ($args[++$k] ?? '');
                $spec['giftcard'] = $spec['giftcard'] === 'latest' ? 'latest' : strtoupper($spec['giftcard']);
                $spec['method'] = 'giftcard';
                break;
            case '--unpaid':
                $spec['unpaid'] = true;
                break;
            default:
                fail("unknown option {$args[$k]}");
        }
    }
    return $spec;
}

/** The order of a seed key, or a fresh key for an order placed by hand. */
function nextKey(): string
{
    return 'cli-' . (count(array_filter(array_keys(state()['orders'] ?? []), static fn ($k) => str_starts_with($k, 'cli-'))) + 1);
}

if ($action === 'step') {
    bootEvo();
    $args = array_slice($argv, 3);
    match ($argv[2] ?? '') {
        'site' => stepSite(),
        'tiers' => stepTiers(),
        'downloads' => stepDownloads(),
        'users' => stepUsers(),
        'tokens' => stepTokens(),
        'tier' => stepTier($args[0], $args[1]),
        'e2e-reader' => stepE2eReader($args[0], $args[1], $args[2]),
        'reconcile' => stepReconcile(),
        'level' => stepLevel($args[0]),
        'has-group' => stepHasGroup($args[0], $args[1]),
        'verify' => stepVerify(),
        'page-id' => stepPageId($args[0]),
        'clear-cache' => evo()->clearCache('full'),
        'store' => stepStore(),
        'connections' => stepConnections(),
        'payment-methods' => paymentMethods(),
        'permissions' => stepPermissions(),
        'products' => stepProducts(),
        'inspect' => stepInspect($args[0]),
        'release-holds' => stepReleaseHolds($args[0]),
        'billing' => stepBilling(),
        'subscribe' => stepSubscribe($args[0]),
        default => fail('unknown step ' . ($argv[2] ?? '')),
    };
    exit(0);
}

// The orchestrating process does not boot EVO; it only needs the stand's plain classes (Catalogue).
require_once '/var/www/html/core/vendor/autoload.php';

if (!is_file(STATE_FILE) && $action === 'seed') {
    state([]);
    @chown(STATE_FILE, 'www-data');
}

switch ($action) {
    case 'seed':
        step('site');
        step('tiers');
        step('downloads');
        step('users');
        step('tokens');
        inspectorCatalogue();
        step('store');
        step('connections');
        say('sCommerce payment methods:');
        step('payment-methods');
        step('reconcile');
        step('clear-cache');
        // The site's pages, aliases and settings for the web container (its own cache files).
        artisan('cache:clear-full');
        // The web container rebuilds its alias listing on the next request; the store pages answer once it has.
        waitFor(static fn () => http('GET', 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo') . '/cart/')['status'] === 200, 60, 1)
            ?? fail('the cart page does not answer 200 after the seed');
        $ok = true;
        foreach (SEED_ORDERS as $key => $spec) {
            say();
            $number = state()['orders'][$key]['number'] ?? null;
            if ($number !== null && inspect($number) !== null && (state()['orders'][$key]['complete'] ?? true) === false) {
                resumeOrder($key, $spec);
            } elseif ($number !== null && inspect($number) !== null) {
                say("Order $key exists: $number");
            } else {
                say("-- Demo order: $key");
                $number = storeOrder($spec, $key);
            }
            // Refunded in full by the admin, the form posted twice; a run that stopped before the refund finishes it here.
            if ($key === 'refund' && !array_filter(inspect($number)['refunds'], static fn ($r) => $r['status'] !== 'failed')) {
                managerRefund(state()['orders'][$key], 'rest', 'requested_by_customer', true);
            }
            $i = inspect($number);
            report($i);
            $ok = (float) $i['captured'] === (float) $i['total'] && $ok;
        }
        $ok || fail('a demo order did not end as expected; see above');
        say();
        say('Seed complete. bin/demo.sh credentials prints the sign-ins and tokens; docs/scenarios/ has the walkthroughs.');
        exit(0);

    case 'verify':
        // The levels against the EVO groups, as a site owner would check them.
        passthru('cd /var/www/html/core && su -s /bin/sh www-data -c ' . escapeshellarg('php artisan apaywall:check'), $code);
        $code === 0 || fail('apaywall:check');
        step('verify');
        verifyStore() || fail('a store check failed; see above (bin/demo.sh seed places missing demo orders)');
        exit(0);

    case 'e2e':
        // The same stand and readers as `seed`; the course order is refunded again, so verify still sees Jana locked.
        e2e() || fail('an e2e check failed; see above');
        exit(0);

    case 'billing':
        step('billing');
        exit(0);

    case 'subscribe':
        step('subscribe', $argv[2] ?? 'price_silver_monthly');
        exit(0);

    case 'clock':
        $sub = $argv[2] ?? fail('usage: clock SUB ACTION');
        $state = mockClock($sub, $argv[3] ?? fail('usage: clock SUB ACTION'));
        $s = $state['subscription'];
        say(sprintf('%s %s %s, %s - %s%s; card %s; %d webhook(s) waiting', $s['id'], $s['status'], $s['items']['data'][0]['price']['id'],
            gmdate('Y-m-d', $s['items']['data'][0]['current_period_start']), gmdate('Y-m-d', $s['items']['data'][0]['current_period_end']),
            $s['cancel_at_period_end'] ? ', cancels at the period end' : '', $state['card'], $state['undelivered']));
        exit(0);

    case 'order':
        $number = storeOrder(parseOrderOptions(array_slice($argv, 2)), nextKey());
        report(inspect($number));
        exit(0);

    case 'status':
        report(inspect($argv[2] ?? fail('usage: status ORDER')) ?? fail('unknown order ' . $argv[2]));
        exit(0);

    case 'refund':
        $args = array_slice($argv, 2);
        $twice = in_array('--twice', $args, true);
        $args = array_values(array_diff($args, ['--twice']));
        $i = inspect($args[0] ?? fail('usage: refund ORDER [AMOUNT|rest] [--twice]')) ?? fail('unknown order ' . $args[0]);
        $amount = $args[1] ?? 'rest';
        $amount === 'rest' || preg_match('~^\d+(\.\d{1,2})?$~', $amount) || fail('AMOUNT is like 2.50, or rest');
        managerRefund($i, $amount === 'rest' ? 'rest' : money($amount), 'requested_by_customer', $twice);
        report(inspect($i['number']));
        exit(0);

    case 'tier':
        step('tier', $argv[2] ?? fail('usage: tier EMAIL free|silver|gold'), $argv[3] ?? fail('usage: tier EMAIL free|silver|gold'));
        exit(0);

    case 'level':
        step('level', $argv[2] ?? fail('usage: level EMAIL'));
        exit(0);

    case 'page-id':
        step('page-id', $argv[2] ?? fail('usage: page-id PATH'));
        exit(0);

    case 'clear-cache':
        step('clear-cache');
        exit(0);

    case 'tokens':
        foreach (state()['mcp'] ?? [] as $who => $t) {
            say(sprintf('%-8s %s  (%s)', $who, $t['token'], implode(' ', $t['scopes'])));
        }
        exit(0);
}

fail('usage: seed.php seed|verify|e2e|billing|subscribe|clock|tier|level|tokens|page-id|clear-cache|order|status|refund');
